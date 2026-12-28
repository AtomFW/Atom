<?php

declare(strict_types=1);

namespace Atom\User;

use Atom\Atom;
use Atom\Config\Settings;
use Atom\Security\RateLimiter;
use Atom\Security\SharedCounter;
use SensitiveParameter;

/**
 * Stops guessing of passwords, configured in `config/auth.php` (`lockout`).
 *
 * Attempts are counted for the pair of account and address, for the address (one computer trying many accounts), and
 * for the account (many computers trying one account). An account that does not exist is counted in the same way, so the
 * answer does not reveal which accounts exist.
 */
final readonly class LoginThrottle
{
    public function __construct(
        private SharedCounter $counter,
        private bool $enabled = true,
        private int $maxAttempts = 5,
        private int $decaySeconds = 900,
        private int $maxAttemptsPerAddress = 20,
        private int $maxAttemptsPerAccount = 50,
    ) {
    }

    /**
     * @param array<string, mixed>|null $lockout The `lockout` part of `config/auth.php`; read from the application when omitted
     */
    public static function fromConfig(?array $lockout = null, ?SharedCounter $counter = null): self
    {
        if ($lockout === null) {
            $auth = isset(Atom::$app) && isset(Atom::$app->config) ? Atom::$app->config->get('auth') : [];
            $lockout = Settings::of($auth)->section('lockout')->all();
        }

        $settings = Settings::of($lockout);
        $attempts = \clamp($settings->int('maxAttempts', 5), 1, 1000);

        return new self(
            counter: $counter ?? SharedCounter::inRuntime('login'),
            enabled: $settings->bool('on', true),
            maxAttempts: $attempts,
            decaySeconds: \clamp($settings->int('decaySeconds', 900), 1, 604_800),
            maxAttemptsPerAddress: \max($attempts, $settings->int('maxAttemptsPerAddress', $attempts * 4)),
            maxAttemptsPerAccount: \max($attempts, $settings->int('maxAttemptsPerAccount', $attempts * 10)),
        );
    }

    /**
     * Counts one attempt and tells whether the password may be checked. Call it before checking, so that many requests
     * sent at the same moment cannot pass together.
     */
    public function allows(#[SensitiveParameter] string $account, string $address, ?int $now = null): bool
    {
        if (!$this->enabled) {
            return true;
        }

        // A blocked pair does not reach the counter of the account, so one computer cannot lock out its owner.
        return \array_all(
            [
                [self::pairKey($account, $address), $this->maxAttempts],
                [self::addressKey($address), $this->maxAttemptsPerAddress],
                [self::accountKey($account), $this->maxAttemptsPerAccount],
            ],
            fn(array $limit): bool => $this->counter->increment($limit[0], $this->decaySeconds, now: $now) <= $limit[1],
        );
    }

    /**
     * Forgets the attempts of this account after a correct password. The address gets back only this one attempt,
     * because an attacker could otherwise clear its count by signing in to their own account.
     */
    public function succeeded(#[SensitiveParameter] string $account, string $address): void
    {
        if ($this->enabled) {
            $this->counter->forget(self::pairKey($account, $address));
            $this->counter->forget(self::accountKey($account));
            $this->counter->increment(self::addressKey($address), $this->decaySeconds, by: -1);
        }
    }

    public function minutes(): int
    {
        return (int) \ceil($this->decaySeconds / 60);
    }

    private static function pairKey(#[SensitiveParameter] string $account, string $address): string
    {
        return self::accountKey($account) . '|' . self::addressKey($address);
    }

    private static function accountKey(#[SensitiveParameter] string $account): string
    {
        return 'account:' . \mb_strtolower(\trim($account));
    }

    private static function addressKey(string $address): string
    {
        return 'address:' . RateLimiter::networkOf($address);
    }
}
