<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final readonly class DemoAccessTokenHandler implements AccessTokenHandlerInterface
{
    public static function emailFor(string $participantId): string
    {
        return $participantId.'@eventhub.test';
    }

    public function __construct(#[Autowire('%kernel.environment%')] private string $environment)
    {
    }

    public function getUserBadgeFrom(string $accessToken): UserBadge
    {
        if (!in_array($this->environment, ['dev', 'test'], true)) {
            throw new BadCredentialsException();
        }

        $participantId = match ($accessToken) {
            'local-demo-alice' => 'demo-alice',
            'local-demo-bob' => 'demo-bob',
            default => throw new BadCredentialsException(),
        };

        return new UserBadge($participantId);
    }
}
