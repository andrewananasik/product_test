<?php

declare(strict_types=1);

namespace App\Payment;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class GatewayNotification
{
    public function __construct(public string $id, public string $type, public string $event, public array $object)
    {
    }
}
