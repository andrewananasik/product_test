<?php

declare(strict_types=1);

namespace App\Controller;

use App\Content\EventCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class EventCatalogController extends AbstractController
{
    #[Route('/api/events', name: 'api_event_catalog', methods: ['GET'], format: 'json')]
    public function __invoke(EventCatalog $catalog): JsonResponse
    {
        return $this->json(['events' => $catalog->published()], headers: ['Cache-Control' => 'no-store']);
    }
}
