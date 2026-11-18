<?php

declare(strict_types=1);

namespace App\Controller;

use App\Registration\EventRegistrations;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class MyRegistrationsController extends AbstractController
{
    #[Route('/api/me/registrations', name: 'api_my_registrations', methods: ['GET'])]
    public function __invoke(#[CurrentUser] UserInterface $participant, EventRegistrations $registrations): JsonResponse
    {
        $response = $this->json(['registrations' => $registrations->forParticipant($participant->getUserIdentifier())]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
