<?php

declare(strict_types=1);

namespace Tests\Atom\User;

use App\Models\User;
use Atom\User\PasswordHasher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Database\TestDatabases;
use Tests\Atom\Kernel\TestApplication;

/**
 * Creating an account with the form `resources/Views/register.php` and the model `App\Models\User`.
 */
final class RegistrationTest extends TestCase
{
    use TestApplication;
    use TestDatabases;

    public function testFormHasAFieldAndAMessageForEveryRule(): void
    {
        $model = new User();
        self::assertFalse($model->validate());
        $page = self::render($model);

        foreach (\array_keys($model->rules()) as $attribute) {
            self::assertStringContainsString("name=\"{$attribute}\"", $page);
        }
        self::assertSame(\count($model->errors), \substr_count($page, $model->errorMessage(User::RULE_REQUIRED)));
    }

    #[DataProvider('databases')]
    public function testAddressTakenAfterTheCheckGivesAMessage(string $driver): void
    {
        $this->startApplication(self::migratedDatabase($driver));
        $first = self::person('somebody1');
        $second = self::person('somebody2');
        self::assertTrue($first->validate());
        self::assertTrue($second->validate());

        self::assertTrue($first->save());
        self::assertFalse($second->save());
        self::assertSame(['email'], \array_keys($second->errors));
        self::assertSame(1, User::count(['email' => 'somebody@example.com']));
        $saved = User::findOne(['email' => 'somebody@example.com']);
        self::assertInstanceOf(User::class, $saved);
        self::assertSame('somebody1', $saved->username);
        self::assertTrue(PasswordHasher::fromConfig()->verify('Password#1', $saved->password));

        // The corrected form is saved with the password that the person typed.
        $second->email = 'another@example.com';
        self::assertTrue($second->validate());
        self::assertTrue($second->save());
        self::assertTrue(PasswordHasher::fromConfig()->verify('Password#1', $second->password));
    }

    private static function person(string $name): User
    {
        $user = new User();
        $user->username = $name;
        $user->firstName = 'Some';
        $user->lastName = 'Body';
        $user->email = 'somebody@example.com';
        $user->password = $user->passwordConfirm = 'Password#1';

        return $user;
    }

    private static function render(User $model): string
    {
        \ob_start();
        try {
            require \dirname(__DIR__, 3) . '/resources/Views/register.php';
        } finally {
            $page = (string) \ob_get_clean();
        }

        return $page;
    }
}
