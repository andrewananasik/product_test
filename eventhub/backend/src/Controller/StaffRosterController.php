<?php

declare(strict_types=1);

namespace App\Controller;

use App\Registration\StaffRoster;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/staff', name: 'api_staff_')]
final class StaffRosterController extends AbstractController
{
    private const array PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store'];

    #[Route('/session', name: 'session', methods: ['GET'])]
    public function session(#[CurrentUser] UserInterface $user): JsonResponse
    {
        return $this->json([
            'id' => $user->getUserIdentifier(),
            'role' => $this->isGranted('ROLE_ADMIN') ? 'admin' : 'organizer',
        ], headers: self::PRIVATE_HEADERS);
    }

    #[Route('/events', name: 'events', methods: ['GET'])]
    public function events(#[CurrentUser] UserInterface $user, StaffRoster $roster): JsonResponse
    {
        return $this->json(['events' => $roster->events($this->owner($user))], headers: self::PRIVATE_HEADERS);
    }

    #[Route('/events/{eventId}/participants', name: 'participants', requirements: ['eventId' => '[A-Za-z0-9_-]{1,100}'], methods: ['GET'])]
    public function participants(string $eventId, Request $request, #[CurrentUser] UserInterface $user, StaffRoster $roster): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $data = $roster->page($eventId, $this->owner($user), $page);

        return $this->json($data ?? ['error' => 'event_not_found'], null === $data ? 404 : 200, self::PRIVATE_HEADERS);
    }

    #[Route('/events/{eventId}/participants.csv', name: 'export', requirements: ['eventId' => '[A-Za-z0-9_-]{1,100}'], methods: ['GET'])]
    public function export(string $eventId, Request $request, #[CurrentUser] UserInterface $user, StaffRoster $roster): Response
    {
        $file = $roster->csv($eventId, $this->owner($user));
        if (null === $file) {
            return $this->json(['error' => 'event_not_found'], 404, self::PRIVATE_HEADERS);
        }
        if ($request->isMethod('HEAD')) {
            fclose($file);
            $file = null;
        }

        $response = new StreamedResponse(null === $file ? null : static function () use ($file): void {
            try {
                fpassthru($file);
            } finally {
                fclose($file);
            }
        }, headers: self::PRIVATE_HEADERS + ['Content-Type' => 'text/csv; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff']);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $eventId.'-participants.csv',
        ));

        return $response;
    }

    private function owner(UserInterface $user): ?string
    {
        return $this->isGranted('ROLE_ADMIN') ? null : $user->getUserIdentifier();
    }
}
