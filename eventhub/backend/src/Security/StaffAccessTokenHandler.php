<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final readonly class StaffAccessTokenHandler implements AccessTokenHandlerInterface
{
    private const array DEMO_ACCOUNTS = [
        'organizer-design' => ['role' => 'organizer', 'sha256' => '3b8415e0d3cc26964a03fc2c5bec96563b66cc359a76f4b2c466854e5dc69292'],
        'organizer-workshops' => ['role' => 'organizer', 'sha256' => '4b3af61a8b62b9a044f918ded5caca9d64193374486c82528981332f6175af9e'],
        'admin' => ['role' => 'admin', 'sha256' => '8f47afad845827fa9e2b49054cb4a5bdcaf60ea95d5c2b1a3783f6bcbb8412bd'],
    ];

    public function __construct(
        #[Autowire('%env(json:EVENTHUB_STAFF_ACCOUNTS)%')]
        private array $accounts,
        #[Autowire('%kernel.environment%')]
        private string $environment,
        #[Autowire('%env(bool:EVENTHUB_STAFF_DEMO)%')]
        private bool $demo,
    ) {
    }

    public function getUserBadgeFrom(string $accessToken): UserBadge
    {
        $hash = hash('sha256', $accessToken);
        $user = null;
        $accounts = match (true) {
            'test' === $this->environment => self::DEMO_ACCOUNTS,
            [] !== $this->accounts => $this->accounts,
            'dev' === $this->environment && $this->demo => self::DEMO_ACCOUNTS,
            default => [],
        };
        foreach ($accounts as $id => $account) {
            if (!\is_string($id) || !preg_match('/\A[a-z][a-z0-9_-]{0,99}\z/', $id)
                || !\is_array($account) || !\is_string($account['sha256'] ?? null)
                || !hash_equals($account['sha256'], $hash)) {
                continue;
            }

            $role = match ($account['role'] ?? null) {
                'organizer' => 'ROLE_ORGANIZER',
                'admin' => 'ROLE_ADMIN',
                default => null,
            };
            if (null === $role || null !== $user) {
                throw new BadCredentialsException();
            }
            $user = new InMemoryUser($id, null, [$role]);
        }

        if (null === $user) {
            throw new BadCredentialsException();
        }

        return new UserBadge($user->getUserIdentifier(), static fn (): InMemoryUser => $user);
    }
}
