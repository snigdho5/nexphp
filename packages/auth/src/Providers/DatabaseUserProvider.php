<?php

declare(strict_types=1);

namespace Nex\Auth\Providers;

use Nex\Auth\Contracts\AuthenticatableInterface;
use Nex\Auth\Contracts\UserProviderInterface;
use Nex\Auth\GenericUser;
use Nex\Auth\Password;
use Nex\Database\Contracts\ConnectionInterface;

class DatabaseUserProvider implements UserProviderInterface
{
    private const string DUMMY_BCRYPT_HASH = '$2y$12$000000000000000000000uJ7Q6P5O4N3M2L1K0J9I8H7G6F5E4D3C';

    public function __construct(
        private ConnectionInterface $connection,
        private string $table = 'users'
    ) {
    }

    public function retrieveById(string|int $id): ?AuthenticatableInterface
    {
        $user = $this->connection->table($this->table)->where('id', $id)->first();
        return $user ? new GenericUser($user) : null;
    }

    public function retrieveByCredentials(array $credentials): ?AuthenticatableInterface
    {
        $query = $this->connection->table($this->table);
        $hasCriteria = false;

        foreach ($credentials as $key => $value) {
            if (!is_string($key) || $key === 'password' || $key === 'password_hash') {
                continue;
            }
            $query->where($key, $value);
            $hasCriteria = true;
        }

        if (!$hasCriteria) {
            return null;
        }

        $user = $query->first();
        return $user ? new GenericUser($user) : null;
    }

    public function validateCredentials(AuthenticatableInterface $user, array $credentials): bool
    {
        $plain = $credentials['password'] ?? null;
        if (!is_string($plain) || $plain === '') {
            Password::verify('dummy', self::DUMMY_BCRYPT_HASH);
            return false;
        }

        return Password::verify($plain, $user->getAuthPassword());
    }
}
