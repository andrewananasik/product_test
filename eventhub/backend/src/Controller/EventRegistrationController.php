<?php

declare(strict_types=1);

namespace App\Controller;

use App\Payment\PaymentBookings;
use App\Registration\EventRegistrations;
use App\Registration\GroupRegistrationRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/events/{eventId}', requirements: ['eventId' => '[A-Za-z0-9_-]{1,100}'])]
final class EventRegistrationController extends AbstractController
{
    public function __construct(
        private readonly EventRegistrations $registrations,
        private readonly PaymentBookings $payments,
    ) {
    }

    #[Route('/registrations/group', name: 'api_event_register_group', methods: ['POST'], format: 'json')]
    public function registerGroup(
        string $eventId,
        #[CurrentUser] UserInterface $participant,
        #[MapRequestPayload(acceptFormat: 'json')] GroupRegistrationRequest $group,
    ): JsonResponse {
        $result = $this->registrations->registerGroup($eventId, $participant->getUserIdentifier(), $group->emails);

        return match ($result['status']) {
            'created' => $this->json([
                'applicationId' => $result['applicationId'],
                'registrationIds' => $result['registrationIds'],
            ], Response::HTTP_CREATED),
            'sold_out' => $this->json(['error' => 'insufficient_places', 'available' => $result['available']], Response::HTTP_CONFLICT),
            'duplicate_email' => $this->json(['error' => $result['status']], Response::HTTP_UNPROCESSABLE_ENTITY),
            'email_already_registered', 'email_has_payment_hold', 'payment_required', 'registration_not_open', 'event_started', 'schedule_unavailable' => $this->json(['error' => $result['status']], Response::HTTP_CONFLICT),
            'event_not_found' => $this->json(['error' => $result['status']], Response::HTTP_NOT_FOUND),
            'event_unpublished' => $this->json(['error' => $result['status']], Response::HTTP_GONE),
        };
    }

    #[Route('', name: 'api_event_detail', methods: ['GET'])]
    public function detail(string $eventId, #[CurrentUser] ?UserInterface $participant): JsonResponse
    {
        return $this->snapshotResponse($this->registrations->inventory($eventId, $participant?->getUserIdentifier(), includeContent: true));
    }

    #[Route('/availability', name: 'api_event_availability', methods: ['GET'])]
    public function availability(string $eventId): JsonResponse
    {
        $availability = $this->registrations->availability($eventId);

        return $this->snapshotResponse($availability);
    }

    #[Route('/registrations/current', name: 'api_event_current_registration', methods: ['GET'])]
    public function current(string $eventId, #[CurrentUser] UserInterface $participant): JsonResponse
    {
        $inventory = $this->registrations->inventory($eventId, $participant->getUserIdentifier(), includeContent: true);

        return $this->snapshotResponse($inventory);
    }

    #[Route('/registrations', name: 'api_event_register', methods: ['POST'])]
    public function register(string $eventId, #[CurrentUser] UserInterface $participant): JsonResponse
    {
        $result = $this->registrations->register($eventId, $participant->getUserIdentifier());

        return match ($result['status']) {
            'created' => $this->json(['registrationId' => $result['registrationId']], Response::HTTP_CREATED),
            'existing' => $this->json(['registrationId' => $result['registrationId']]),
            'sold_out', 'email_has_payment_hold', 'payment_required', 'registration_not_open', 'event_started', 'schedule_unavailable' => $this->json(['error' => $result['status']], Response::HTTP_CONFLICT),
            'event_not_found' => $this->json(['error' => 'event_not_found'], Response::HTTP_NOT_FOUND),
            'event_unpublished' => $this->json(['error' => 'event_unpublished'], Response::HTTP_GONE),
        };
    }

    #[Route('/registrations/{registrationId}', name: 'api_event_cancel_registration', requirements: ['registrationId' => Requirement::UUID_V4], methods: ['DELETE'])]
    public function cancel(string $eventId, string $registrationId, #[CurrentUser] UserInterface $participant): Response
    {
        $status = $this->registrations->cancel($eventId, $registrationId, $participant->getUserIdentifier());

        return match ($status) {
            'cancelled' => new Response(status: Response::HTTP_NO_CONTENT, headers: array_filter([
                'X-EventHub-Refund-Status' => $this->payments->cancellationRefundStatus($registrationId),
            ])),
            'registration_not_found' => $this->json(['error' => $status], Response::HTTP_NOT_FOUND),
            'event_started', 'schedule_unavailable' => $this->json(['error' => $status], Response::HTTP_CONFLICT),
        };
    }

    private function snapshotResponse(?array $snapshot): JsonResponse
    {
        $response = null === $snapshot
            ? $this->json(['error' => 'event_not_found'], Response::HTTP_NOT_FOUND)
            : $this->json($snapshot, isset($snapshot['error']) ? Response::HTTP_GONE : Response::HTTP_OK);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
