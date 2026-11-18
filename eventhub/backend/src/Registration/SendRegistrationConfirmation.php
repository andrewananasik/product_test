<?php

declare(strict_types=1);

namespace App\Registration;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class SendRegistrationConfirmation
{
    public function __construct(public string $registrationId)
    {
    }
}
