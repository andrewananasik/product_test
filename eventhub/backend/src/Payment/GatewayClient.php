<?php

declare(strict_types=1);

namespace App\Payment;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class GatewayClient
{
    public function __construct(
        private HttpClientInterface $http,
        #[Autowire(env: 'PAYMENT_GATEWAY_URL')] private string $url,
        #[Autowire(env: 'PAYMENT_GATEWAY_PUBLIC_URL')] private string $publicGatewayUrl,
        #[Autowire(env: 'PAYMENT_GATEWAY_SHOP_ID')] private string $shopId,
        #[Autowire(env: 'PAYMENT_GATEWAY_SECRET')] private string $secret,
        #[Autowire(env: 'PAYMENT_GATEWAY_WEBHOOK_URL')] private string $webhookUrl,
        #[Autowire(env: 'EVENTHUB_PUBLIC_URL')] private string $siteUrl,
    ) {
    }

    public function create(array $booking): string
    {
        $eventUrl = rtrim($this->siteUrl, '/').'/events/'.rawurlencode($booking['event_id']);
        $query = http_build_query(['participant' => substr($booking['participant_id'], \strlen('demo-'))]);
        $payment = $this->post('/v1/payments', $booking['id'], [
            'amount' => self::amount((int) $booking['amount_minor']),
            'description' => 'Одно место на мероприятии EventHub',
            'metadata' => ['order_id' => $booking['id']],
            'return_url' => $eventUrl.'?'.$query,
            'notification_url' => $this->webhookUrl,
        ]);
        $id = $payment['id'] ?? null;
        if (!self::isUuid($id) || !self::matchesAmount($payment['amount'] ?? null, (int) $booking['amount_minor'])
            || ($payment['metadata']['order_id'] ?? null) !== $booking['id']) {
            throw new \UnexpectedValueException('Gateway returned an invalid payment.');
        }

        return $id;
    }

    public function checkoutUrl(string $paymentId): string
    {
        return rtrim($this->publicGatewayUrl, '/').'/pay/'.$paymentId;
    }

    public function refund(array $booking): string
    {
        $refund = $this->post('/v1/refunds', 'refund-'.$booking['id'], [
            'payment_id' => $booking['gateway_payment_id'],
            'amount' => self::amount((int) $booking['amount_minor']),
            'description' => 'Возврат оплаты EventHub',
        ]);
        $id = $refund['id'] ?? null;
        if (!self::isUuid($id) || 'succeeded' !== ($refund['status'] ?? null)
            || $booking['gateway_payment_id'] !== ($refund['payment_id'] ?? null)
            || !self::matchesAmount($refund['amount'] ?? null, (int) $booking['amount_minor'])) {
            throw new \UnexpectedValueException('Gateway returned an invalid refund.');
        }

        return $id;
    }

    public function validSignature(string $body, string $signature): bool
    {
        return '' !== $this->secret && hash_equals('sha256='.hash_hmac('sha256', $body, $this->secret), $signature);
    }

    public static function isUuid(mixed $id): bool
    {
        return \is_string($id) && 1 === preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $id);
    }

    public static function matchesAmount(mixed $amount, int $minor): bool
    {
        $expected = self::amount($minor);

        return \is_array($amount) && ($amount['value'] ?? null) === $expected['value'] && ($amount['currency'] ?? null) === $expected['currency'];
    }

    private static function amount(int $minor): array
    {
        return ['value' => \sprintf('%d.%02d', intdiv($minor, 100), $minor % 100), 'currency' => 'RUB'];
    }

    private function post(string $path, string $idempotencyKey, array $body): array
    {
        return $this->http->request('POST', rtrim($this->url, '/').$path, [
            'auth_basic' => [$this->shopId, $this->secret],
            'headers' => ['Idempotency-Key' => $idempotencyKey],
            'json' => $body,
            'timeout' => 3,
            'max_duration' => 4,
            'max_redirects' => 0,
        ])->toArray();
    }
}
