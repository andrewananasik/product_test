<?php

declare(strict_types=1);

namespace App\Controller;

use App\Payment\GatewayClient;
use App\Payment\GatewayNotification;
use App\Payment\PaymentBookings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class PaymentBookingController extends AbstractController
{
    public function __construct(private readonly PaymentBookings $bookings, private readonly GatewayClient $gateway)
    {
    }

    #[Route('/api/events/{eventId}/registrations/checkout', name: 'api_payment_checkout', requirements: ['eventId' => '[A-Za-z0-9_-]{1,100}'], methods: ['POST'], format: 'json')]
    public function checkout(string $eventId, #[CurrentUser] UserInterface $participant): JsonResponse
    {
        $result = $this->bookings->checkout($eventId, $participant->getUserIdentifier());
        if (isset($result['paymentBooking'])) {
            return $this->json(['paymentBooking' => $result['paymentBooking']], $result['created'] ? Response::HTTP_CREATED : Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
        }

        $status = match ($result['error']) {
            'event_not_found' => Response::HTTP_NOT_FOUND,
            'event_unpublished' => Response::HTTP_GONE,
            'gateway_unavailable' => Response::HTTP_SERVICE_UNAVAILABLE,
            default => Response::HTTP_CONFLICT,
        };

        return $this->json($result, $status, ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/api/events/{eventId}/registrations/checkout/{bookingId}', name: 'api_payment_cancel_hold', requirements: ['eventId' => '[A-Za-z0-9_-]{1,100}'], methods: ['DELETE'], format: 'json')]
    public function cancelHold(string $eventId, string $bookingId, #[CurrentUser] UserInterface $participant): Response
    {
        $error = GatewayClient::isUuid($bookingId)
            ? $this->bookings->cancelHold($eventId, $participant->getUserIdentifier(), $bookingId)
            : 'hold_not_found';

        return match ($error) {
            null => new Response(status: Response::HTTP_NO_CONTENT),
            'already_paid' => $this->json(['error' => $error], Response::HTTP_CONFLICT),
            default => $this->json(['error' => $error], Response::HTTP_NOT_FOUND),
        };
    }

    #[Route('/api/payments/gateway-webhook', name: 'api_payment_gateway_webhook', methods: ['POST'], format: 'json')]
    public function webhook(Request $request, #[MapRequestPayload(acceptFormat: 'json')] GatewayNotification $notification): Response
    {
        if (!$this->gateway->validSignature($request->getContent(), $request->headers->get('X-Gateway-Signature', ''))) {
            return $this->json(['error' => 'invalid_signature'], Response::HTTP_UNAUTHORIZED);
        }
        if ('notification' !== $notification->type || '' === $notification->id || $notification->id !== $request->headers->get('X-Gateway-Event-Id')) {
            return $this->json(['error' => 'invalid_notification'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->bookings->notification($notification->event, $notification->object);
        } catch (\UnexpectedValueException) {
            return $this->json(['error' => 'invalid_notification'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
