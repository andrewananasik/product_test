<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Payment\GatewayClient;
use App\Payment\RefundPaymentBooking;
use App\Payment\RefundPaymentBookingHandler;
use App\Payment\SendRefundNotice;
use App\Registration\SendRegistrationConfirmation;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Messenger\Envelope;

final class PaymentBookingControllerTest extends WebTestCase
{
    private const SECRET = 'payment-test-secret';
    private const AMOUNT = ['value' => '1500.00', 'currency' => 'RUB'];
    private KernelBrowser $client;
    private MockClock $clock;
    private string $eventId;
    private array $payments = [];
    private array $refunds = [];
    private int $createRequests = 0;
    private bool $loseFirstCreateResponse = false;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clock = new MockClock('2026-11-17T10:00:00+00:00');
        static::getContainer()->set('clock', $this->clock);
        $http = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            self::assertSame('POST', $method);
            $body = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(self::AMOUNT, $body['amount']);
            if ('https://gateway.test/v1/payments' === $url) {
                ++$this->createRequests;
                $orderId = $body['metadata']['order_id'];
                self::assertContains('Idempotency-Key: '.$orderId, $options['headers']);
                $payment = $this->payments[$orderId] ??= [
                    'id' => \sprintf('91d1c0df-d732-413a-9ebd-%012d', \count($this->payments) + 1),
                    'amount' => $body['amount'],
                    'metadata' => $body['metadata'],
                ];
                if ($this->loseFirstCreateResponse && 1 === $this->createRequests) {
                    return new JsonMockResponse(['error' => 'interrupted'], ['http_code' => 503]);
                }

                return new JsonMockResponse($payment);
            }

            self::assertSame('https://gateway.test/v1/refunds', $url);
            $payment = array_find($this->payments, static fn (array $payment): bool => $payment['id'] === $body['payment_id']);
            self::assertNotNull($payment);
            self::assertContains('Idempotency-Key: refund-'.$payment['metadata']['order_id'], $options['headers']);
            $this->refunds[] = $body;

            return new JsonMockResponse([
                'id' => '79ab143f-990d-4f9e-bf4d-4f5534645a7a',
                'status' => 'succeeded',
                'payment_id' => $body['payment_id'],
                'amount' => $body['amount'],
            ]);
        });
        static::getContainer()->set(GatewayClient::class, new GatewayClient(
            $http, 'https://gateway.test', 'https://gateway.test', 'test-shop', self::SECRET,
            'https://eventhub-api.test/api/payments/gateway-webhook', 'https://eventhub.test',
        ));

        $this->eventId = 'payment-test-'.bin2hex(random_bytes(8));
        static::getContainer()->get(Connection::class)->insert('event_inventory', [
            'event_id' => $this->eventId,
            'capacity' => 1,
            'content' => json_encode(['startsAt' => '2026-11-19T10:00:00+00:00', 'priceMinor' => 150000], \JSON_THROW_ON_ERROR),
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->eventId)) {
            $database = static::getContainer()->get(Connection::class);
            $database->delete('payment_bookings', ['event_id' => $this->eventId]);
            $database->delete('registrations', ['event_id' => $this->eventId]);
            $database->delete('event_inventory', ['event_id' => $this->eventId]);
        }

        parent::tearDown();
    }

    public function testCheckoutReservesTheOnlySeatForFifteenMinutesAndReusesTheSamePayment(): void
    {
        $this->client->request('POST', $this->eventUrl().'/registrations/checkout');
        self::assertResponseStatusCodeSame(401);
        $this->client->request('POST', $this->eventUrl().'/registrations', server: $this->auth('alice'));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('payment_required', $this->payload()['error']);
        $this->client->jsonRequest('POST', $this->eventUrl().'/registrations/group', ['emails' => ['one@example.test']], $this->auth('alice'));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('payment_required', $this->payload()['error']);

        $alice = $this->checkout('alice');
        self::assertSame('pending', $alice['status']);
        self::assertSame($this->clock->now()->getTimestamp() + 900, new \DateTimeImmutable($alice['expiresAt'])->getTimestamp());
        self::assertSame($alice, $this->checkout('alice', 200));
        self::assertSame(1, $this->createRequests);
        $this->assertInventory(available: 0, registered: 0);
        self::assertArrayNotHasKey('paymentBooking', $this->snapshot('bob'));
        self::assertSame('sold_out', $this->checkout('bob', 409)['error']);
        $this->clock->sleep(899);
        $this->assertInventory(available: 0, registered: 0);
        $this->clock->sleep(1);
        $this->assertInventory(available: 1, registered: 0);
        self::assertSame('expired', $this->snapshot('alice')['paymentBooking']['status']);
        self::assertNotSame($alice['id'], $this->checkout('bob')['id']);
    }

    public function testRetryAfterGatewayFailureKeepsTheOriginalHoldAndPayment(): void
    {
        $this->loseFirstCreateResponse = true;
        self::assertSame('gateway_unavailable', $this->checkout('alice', 503)['error']);
        $this->assertInventory(available: 0, registered: 0);
        $hold = $this->snapshot('alice')['paymentBooking'];
        self::assertNull($hold['checkoutUrl']);
        $this->clock->sleep(30);
        $payment = $this->checkout('alice', 200);
        self::assertSame($hold['id'], $payment['id']);
        self::assertSame($hold['expiresAt'], $payment['expiresAt']);
        self::assertSame('https://gateway.test/pay/'.$this->payments[$hold['id']]['id'], $payment['checkoutUrl']);
        self::assertCount(1, $this->payments);
    }

    public function testOnlyTheSignedPaymentConfirmsAndLatePaymentRestoresAnAvailableSeatOnce(): void
    {
        $alice = $this->checkout('alice');
        $this->clock->sleep(901);
        $this->notify($alice['id'], status: 401, signed: false);
        $this->notify($alice['id'], status: 422, amount: ['value' => '1.00', 'currency' => 'RUB']);
        $this->assertInventory(available: 1, registered: 0);
        $this->notify($alice['id']);
        self::assertCount(1, $this->messages('registration_mail', SendRegistrationConfirmation::class));
        self::assertSame([], $this->messages('payment_refunds', RefundPaymentBooking::class));
        $this->notify($alice['id']);
        self::assertSame([], $this->messages('registration_mail', SendRegistrationConfirmation::class));
        $this->assertInventory(available: 0, registered: 1);
        $snapshot = $this->snapshot('alice');
        self::assertNotNull($snapshot['registrationId']);
        self::assertSame('confirmed', $snapshot['paymentBooking']['status']);

        $this->client->request('GET', '/api/me/registrations', server: $this->auth('alice'));
        self::assertResponseIsSuccessful();
        self::assertContains($snapshot['registrationId'], array_column($this->payload()['registrations'], 'registrationId'));
    }

    public function testLatePaymentRefundsOnceWhenBobHoldsTheSeat(): void
    {
        $alice = $this->checkout('alice');
        $this->clock->sleep(901);
        $this->checkout('bob');
        $this->notify($alice['id']);
        $refundMessages = $this->messages('payment_refunds', RefundPaymentBooking::class);
        self::assertCount(1, $refundMessages);
        $this->notify($alice['id']);
        self::assertSame([], $this->messages('payment_refunds', RefundPaymentBooking::class));
        self::assertSame('refund_pending', $this->snapshot('alice')['paymentBooking']['status']);
        self::assertSame('pending', $this->snapshot('bob')['paymentBooking']['status']);
        $this->assertInventory(available: 0, registered: 0);
        $handler = static::getContainer()->get(RefundPaymentBookingHandler::class);
        $handler($refundMessages[0]);
        $handler($refundMessages[0]);
        self::assertCount(1, $this->refunds);
        self::assertCount(1, $this->messages('registration_mail', SendRefundNotice::class));
        self::assertSame([], $this->messages('registration_mail', SendRegistrationConfirmation::class));
        self::assertSame('refunded', $this->snapshot('alice')['paymentBooking']['status']);
    }

    public function testGatewayCancellationReleasesTheHoldImmediately(): void
    {
        $alice = $this->checkout('alice');
        $this->notify($alice['id'], paymentStatus: 'canceled');
        $this->assertInventory(available: 1, registered: 0);
        self::assertSame('cancelled', $this->snapshot('alice')['paymentBooking']['status']);
    }

    public function testOnlyOwnerCanCancelHoldAndLatePaymentIsRefundedWithoutBookingASeat(): void
    {
        $alice = $this->checkout('alice');
        $path = $this->eventUrl().'/registrations/checkout/'.$alice['id'];
        $this->client->request('DELETE', $path, server: $this->auth('bob'));
        self::assertResponseStatusCodeSame(404);
        $this->assertInventory(available: 0, registered: 0);

        $this->client->request('DELETE', $path, server: $this->auth('alice'));
        self::assertResponseStatusCodeSame(204);
        $this->client->request('DELETE', $path, server: $this->auth('alice'));
        self::assertResponseStatusCodeSame(204);
        $this->assertInventory(available: 1, registered: 0);
        self::assertSame('cancelled', $this->snapshot('alice')['paymentBooking']['status']);

        $this->notify($alice['id']);
        self::assertCount(1, $this->messages('payment_refunds', RefundPaymentBooking::class));
        $this->notify($alice['id']);
        self::assertSame([], $this->messages('payment_refunds', RefundPaymentBooking::class));
        self::assertSame('refund_pending', $this->snapshot('alice')['paymentBooking']['status']);
        $this->assertInventory(available: 1, registered: 0);

        $bob = $this->checkout('bob');
        $this->notify($bob['id']);
        $this->client->request('DELETE', $this->eventUrl().'/registrations/checkout/'.$bob['id'], server: $this->auth('bob'));
        self::assertResponseStatusCodeSame(409);
        $this->assertInventory(available: 0, registered: 1);
    }

    public function testCancellationAtTheRefundBoundaryAndAfter(): void
    {
        $alice = $this->checkout('alice');
        $this->notify($alice['id']);
        $aliceRegistration = $this->snapshot('alice')['registrationId'];
        $this->clock->modify('2026-11-18T10:00:00+00:00');
        $this->client->request('GET', '/api/me/registrations', server: $this->auth('alice'));
        self::assertResponseIsSuccessful();
        self::assertTrue(array_column($this->payload()['registrations'], 'refundOnCancellation', 'registrationId')[$aliceRegistration]);
        $this->client->request('DELETE', $this->eventUrl().'/registrations/'.$aliceRegistration, server: $this->auth('alice'));
        self::assertResponseStatusCodeSame(204);
        self::assertResponseHeaderSame('X-EventHub-Refund-Status', 'refund_pending');
        self::assertCount(1, $this->messages('payment_refunds', RefundPaymentBooking::class));
        self::assertSame('refund_pending', $this->snapshot('alice')['paymentBooking']['status']);

        $bob = $this->checkout('bob');
        $this->notify($bob['id']);
        $bobRegistration = $this->snapshot('bob')['registrationId'];
        $this->clock->sleep(1);
        $this->client->request('GET', '/api/me/registrations', server: $this->auth('bob'));
        self::assertResponseIsSuccessful();
        self::assertFalse(array_column($this->payload()['registrations'], 'refundOnCancellation', 'registrationId')[$bobRegistration]);
        $this->client->request('DELETE', $this->eventUrl().'/registrations/'.$bobRegistration, server: $this->auth('bob'));
        self::assertResponseStatusCodeSame(204);
        self::assertResponseHeaderSame('X-EventHub-Refund-Status', 'cancelled_no_refund');
        self::assertSame([], $this->messages('payment_refunds', RefundPaymentBooking::class));
        self::assertSame('cancelled_no_refund', $this->snapshot('bob')['paymentBooking']['status']);
        $this->assertInventory(available: 1, registered: 0);
    }

    private function checkout(string $participant, int $status = 201): array
    {
        $this->client->request('POST', $this->eventUrl().'/registrations/checkout', server: $this->auth($participant));
        self::assertResponseStatusCodeSame($status);

        return $this->payload()['paymentBooking'] ?? $this->payload();
    }

    private function notify(string $order, int $status = 204, bool $signed = true, array $amount = self::AMOUNT, string $paymentStatus = 'succeeded'): void
    {
        $payment = array_replace($this->payments[$order], [
            'status' => $paymentStatus,
            'amount' => $amount,
            'captured_at' => $this->clock->now()->format('Y-m-d\TH:i:s.v\Z'),
        ]);
        $id = 'notification-'.$payment['id'];
        $body = json_encode(['id' => $id, 'type' => 'notification', 'event' => 'payment.'.$paymentStatus, 'object' => $payment], \JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/api/payments/gateway-webhook', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GATEWAY_EVENT_ID' => $id,
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $signed ? self::SECRET : 'wrong-secret'),
        ], content: $body);
        self::assertResponseStatusCodeSame($status);
    }

    private function assertInventory(int $available, int $registered): void
    {
        $this->client->request('GET', $this->eventUrl().'/availability');
        self::assertResponseIsSuccessful();
        self::assertSame($available, $this->payload()['available']);
        self::assertSame($registered, $this->payload()['registered']);
    }

    private function snapshot(string $participant): array
    {
        $this->client->request('GET', $this->eventUrl(), server: $this->auth($participant));
        self::assertResponseIsSuccessful();

        return $this->payload();
    }

    private function messages(string $transport, string $messageClass): array
    {
        $messages = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), static::getContainer()->get('messenger.transport.'.$transport)->getSent());

        return array_values(array_filter($messages, static fn (object $message): bool => $message instanceof $messageClass));
    }

    private function payload(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function eventUrl(): string
    {
        return '/api/events/'.$this->eventId;
    }

    private function auth(string $participant): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer local-demo-'.$participant];
    }
}
