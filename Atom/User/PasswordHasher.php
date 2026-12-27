<?php

declare(strict_types=1);

namespace Atom\User;

use Atom\Atom;
use SensitiveParameter;

/**
 * Hashes and checks passwords with the algorithm and cost from `config/auth.php` (`hashing`).
 */
final readonly class PasswordHasher
{
    /**
     * @param array<string, mixed> $policy Keys `driver` (`argon2id` or `bcrypt`), `memoryCost`, `timeCost` and `bcryptCost`
     */
    public function __construct(private array $policy = [])
    {
    }

    public static function fromConfig(): self
    {
        $auth = isset(Atom::$app) && isset(Atom::$app->config) ? Atom::$app->config->get('auth') : [];

        return new self(\is_array($auth) && \is_array($auth['hashing'] ?? null) ? $auth['hashing'] : []);
    }

    public function hash(#[SensitiveParameter] string $password): string
    {
        [$algorithm, $options] = $this->algorithm();

        return \password_hash($password, $algorithm, $options);
    }

    /**
     * Pass `''` as the hash when the account does not exist: the answer is `false`, but it takes as long as for
     * an existing account, so the time does not reveal which accounts exist.
     */
    public function verify(#[SensitiveParameter] string $password, #[SensitiveParameter] string $hash): bool
    {
        if ($hash === '') {
            $this->hash($password);
            return false;
        }

        return \password_verify($password, $hash);
    }

    /**
     * Tells whether the hash was made with an older algorithm or cost than the settings ask for. Such a password
     * should be hashed again after a successful login, the only moment when its plain text is known.
     */
    public function needsRehash(#[SensitiveParameter] string $hash): bool
    {
        [$algorithm, $options] = $this->algorithm();

        return \password_needs_rehash($hash, $algorithm, $options);
    }

    /**
     * @return array{string, array<string, int>}
     */
    private function algorithm(): array
    {
        $driver = \strtolower((string) ($this->policy['driver'] ?? 'argon2id'));
        if ($driver === 'argon2id' && \defined('PASSWORD_ARGON2ID')) {
            return [\PASSWORD_ARGON2ID, [
                'memory_cost' => \clamp((int) ($this->policy['memoryCost'] ?? 65536), 8192, 4_194_304),
                'time_cost' => \clamp((int) ($this->policy['timeCost'] ?? 4), 1, 64),
            ]];
        }

        return [\PASSWORD_BCRYPT, ['cost' => \clamp((int) ($this->policy['bcryptCost'] ?? 12), 4, 31)]];
    }
}
