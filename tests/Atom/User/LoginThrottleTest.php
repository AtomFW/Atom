<?php

declare(strict_types=1);

namespace Tests\Atom\User;

use App\Models\User;
use Atom\Security\SharedCounter;
use Atom\User\LoginThrottle;
use Atom\User\PasswordHasher;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Database\TestDatabases;
use Tests\Atom\Kernel\TestApplication;

final class LoginThrottleTest extends TestCase
{
    use TestApplication;
    use TestDatabases;

    private const array BCRYPT = ['driver' => 'bcrypt', 'bcryptCost' => 4];

    private string $directory;
    private SharedCounter $counter;

    protected function setUp(): void
    {
        $this->directory = \dirname(__DIR__, 3) . '/runtime/temp/login_throttle_' . \bin2hex(\random_bytes(6));
        $this->counter = new SharedCounter($this->directory);
    }

    protected function tearDown(): void
    {
        \array_map(\unlink(...), \glob($this->directory . '/*') ?: []);
        if (\is_dir($this->directory)) {
            \rmdir($this->directory);
        }
    }

    public function testAccountIsBlockedAfterTheLimitAndReleasedAfterTheTime(): void
    {
        $throttle = $this->throttle();
        for ($i = 0; $i < 5; $i++) {
            self::assertTrue($throttle->allows('a@example.com', '192.0.2.1', 1000 + $i));
        }

        self::assertFalse($throttle->allows('a@example.com', '192.0.2.1', 1010));
        self::assertFalse($throttle->allows(' A@Example.com ', '192.0.2.1', 1010), 'Other spelling is the same account');
        self::assertTrue($throttle->allows('b@example.com', '192.0.2.1', 1010));
        self::assertTrue($throttle->allows('a@example.com', '192.0.2.2', 1010), 'The owner can still sign in');
        self::assertTrue($throttle->allows('a@example.com', '192.0.2.1', 1900));
        self::assertSame(15, $throttle->minutes());
    }

    public function testOneAddressCannotTryManyAccounts(): void
    {
        $allowed = 0;
        for ($i = 0; $i < 100; $i++) {
            $allowed += (int) $this->throttle()->allows("user{$i}@example.com", '192.0.2.1', 1000);
        }
        self::assertSame(20, $allowed);

        $allowed = 0;
        for ($i = 0; $i < 100; $i++) {
            $allowed += (int) $this->throttle()->allows("user{$i}@example.com", \sprintf('2001:db8:1:2::%x', $i + 1), 1000);
        }
        self::assertSame(20, $allowed, 'One customer has a whole /64 network');
    }

    public function testManyAddressesCannotTryOneAccountWithoutEnd(): void
    {
        $allowed = 0;
        for ($i = 0; $i < 100; $i++) {
            $allowed += (int) $this->throttle()->allows('a@example.com', "192.0.2.{$i}", 1000);
        }

        self::assertSame(50, $allowed);
    }

    public function testOneComputerCannotLockOutTheOwnerOfTheAccount(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->throttle()->allows('a@example.com', '192.0.2.1', 1000);
        }

        self::assertTrue($this->throttle()->allows('a@example.com', '198.51.100.7', 1000));
    }

    public function testCorrectPasswordClearsTheAccountButNotTheAddress(): void
    {
        $throttle = $this->throttle();
        for ($i = 0; $i < 4; $i++) {
            $throttle->allows('a@example.com', '192.0.2.1');
        }
        $throttle->succeeded('a@example.com', '192.0.2.1');
        for ($i = 0; $i < 5; $i++) {
            self::assertTrue($throttle->allows('a@example.com', '192.0.2.1'));
        }

        // An office behind one address: successful logins must not use up its limit.
        for ($i = 0; $i < 60; $i++) {
            self::assertTrue($throttle->allows("worker{$i}@example.com", '198.51.100.1'), "Worker {$i}");
            $throttle->succeeded("worker{$i}@example.com", '198.51.100.1');
        }
    }

    public function testLimitCanBeSwitchedOff(): void
    {
        $throttle = LoginThrottle::fromConfig(['on' => false, 'maxAttempts' => 1], $this->counter);

        for ($i = 0; $i < 10; $i++) {
            self::assertTrue($throttle->allows('a@example.com', '192.0.2.1'));
        }
        self::assertDirectoryDoesNotExist($this->directory);
    }

    public function testMissingAccountIsCheckedAsLongAsAnExistingOne(): void
    {
        $hasher = new PasswordHasher(['driver' => 'bcrypt', 'bcryptCost' => 9]);
        $hash = $hasher->hash('Correct#1');
        $hasher->verify('warm-up', $hash);

        $existing = self::duration(static fn(): bool => $hasher->verify('Wrong#1', $hash));
        $missing = self::duration(static fn(): bool => $hasher->verify('Wrong#1', ''));

        self::assertGreaterThan($existing * 0.4, $missing);
        self::assertFalse($hasher->verify('', ''));
    }

    public function testOlderHashIsRecognised(): void
    {
        $hasher = new PasswordHasher(self::BCRYPT);
        $old = $hasher->hash('Correct#1');

        self::assertFalse($hasher->needsRehash($old));
        self::assertTrue(new PasswordHasher(['driver' => 'bcrypt', 'bcryptCost' => 5])->needsRehash($old));
        if (\defined('PASSWORD_ARGON2ID')) {
            self::assertTrue(new PasswordHasher()->needsRehash($old));
        }
    }

    public function testBlockedAccountIsNotAllowedToSignIn(): void
    {
        $this->startApplication(self::migratedDatabase('sqlite'));
        $user = new User();
        foreach (['active', 'pending_verification'] as $status) {
            $user->statusId = allowed('users.status_id')->id($status);
            self::assertTrue($user->isAllowedToSignIn(), $status);
        }

        // A number that is not on the list keeps the person out too.
        foreach ([null, 0, 999, ...allowed('users.status_id')->ids('inactive', 'suspended', 'temporary_banned', 'permanent_banned')] as $status) {
            $user->statusId = $status;
            self::assertFalse($user->isAllowedToSignIn(), "Status {$status}");
        }
    }

    private function throttle(): LoginThrottle
    {
        return LoginThrottle::fromConfig(['on' => true, 'maxAttempts' => 5, 'decaySeconds' => 900], $this->counter);
    }

    private static function duration(callable $work): float
    {
        $times = [];
        for ($i = 0; $i < 3; $i++) {
            $start = \hrtime(true);
            $work();
            $times[] = \hrtime(true) - $start;
        }

        return (float) \min($times);
    }
}
