<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Atom;
use Atom\Controller;
use Atom\Exception\ForbiddenException;
use Atom\Exception\PasswordRequiredException;
use Atom\Exception\TooManyRequestsException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\UserAuth\PasswordConfirmation;
use Atom\Modules\UserAuth\UserModel;
use Atom\Permission\ConfirmPassword;
use Atom\Permission\PublicRoute;
use Atom\Permission\RequirePermission;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Kernel\TestApplication;

/**
 * Typing the password again, and what routes need from the visitor.
 */
final class PasswordConfirmationTest extends TestCase
{
    use TestApplication;

    /**
     * @param array<string, mixed> $settings
     */
    private function open(array $settings = [], int $maxAttempts = 5): Atom
    {
        $app = $this->startApplication(null, [
            'auth' => [
                'hashing' => ['driver' => 'bcrypt', 'bcryptCost' => 4],
                'lockout' => ['on' => true, 'maxAttempts' => $maxAttempts, 'decaySeconds' => 60, 'maxAttemptsPerAddress' => 1000],
                'passwordConfirmation' => $settings,
            ],
            'permission' => ['roles' => ['user' => ['allow' => ['money.send']]]],
        ]);
        $this->startSession($app);
        $app->user = new PasswordPerson(\random_int(1000, 999_999_999));
        $app->router->post('/send', static fn(): string => 'sent', ['permission' => 'money.send', 'confirmPassword' => true]);
        $app->router->get('/page', static fn(): string => 'page', ['confirmPassword' => true]);
        $app->router->get('/controller', [PasswordController::class, 'secret']);

        return $app;
    }

    public function testOperationNeedsAPasswordTypedAMomentAgo(): void
    {
        $app = $this->open();
        $password = PasswordConfirmation::forApplication($app);
        self::assertSame(403, $this->send('POST', '/send')[0]);
        self::assertSame(403, $this->send('GET', '/controller')[0]);
        self::assertFalse($password->confirm('wrong'));
        self::assertSame(403, $this->send('POST', '/send')[0]);
        self::assertTrue($password->confirm('secret'));
        self::assertSame(200, $this->send('POST', '/send')[0]);
        self::assertSame(200, $this->send('GET', '/controller')[0]);

        $password->forget();
        self::assertSame(403, $this->send('POST', '/send')[0]);
    }

    public function testConfirmationEndsWithTimeAnotherPersonAndANewPassword(): void
    {
        $app = $this->open(['seconds' => 60]);
        $password = PasswordConfirmation::forApplication($app);
        $user = $app->user;
        self::assertInstanceOf(PasswordPerson::class, $user);

        $password->remember();
        self::assertTrue($password->isConfirmed());
        foreach ([-60, -3600, 10] as $shift) {
            $kept = $app->session->peek('password_confirmation');
            $app->session->set('password_confirmation', [...$kept, 'at' => \time() + $shift]);
            self::assertFalse($password->isConfirmed());
            $password->remember();
        }

        $app->user = new PasswordPerson($user->id + 1);
        self::assertFalse($password->isConfirmed());
        $app->user = $user;
        self::assertTrue($password->isConfirmed());
        $user->hash = \password_hash('another', \PASSWORD_BCRYPT, ['cost' => 4]);
        self::assertFalse($password->isConfirmed());
    }

    public function testGuestsAndProgramsAreRefused(): void
    {
        $app = $this->open();
        $password = PasswordConfirmation::forApplication($app);
        $password->remember();
        $app->permissionLimit = ['*'];
        self::assertFalse($password->isConfirmed());
        try {
            $password->assertConfirmed();
            self::fail('A key is not a person who types a password.');
        } catch (ForbiddenException) {
        }
        $app->permissionLimit = null;
        $app->user = null;
        $this->expectException(ForbiddenException::class);
        $password->confirm('secret');
    }

    public function testGuessingIsStopped(): void
    {
        $app = $this->open(maxAttempts: 3);
        $password = PasswordConfirmation::forApplication($app);
        for ($i = 0; $i < 3; $i++) {
            self::assertFalse($password->confirm("wrong{$i}"));
        }
        $this->expectException(TooManyRequestsException::class);
        $password->confirm('secret');
    }

    public function testPageGoesToTheConfiguredAddressAndComesBackOnlyHere(): void
    {
        $app = $this->open(['page' => '/confirm']);
        [$status, , $response] = $this->send('GET', '/page?tab=2');
        self::assertSame(302, $status);
        self::assertSame('/confirm?back=%2Fpage%3Ftab%3D2', $response->getHeader('Location'));
        self::assertSame(403, $this->send('POST', '/send')[0]);

        $password = PasswordConfirmation::forApplication($app);
        foreach (['/page?tab=2' => '/page?tab=2', '//evil.test' => '/', '/\\evil.test' => '/', 'https://evil.test' => '/', "/a\r\nX: y" => '/', '' => '/'] as $given => $expected) {
            $app->request = Request::fromRequest('GET', '/confirm', query: ['back' => $given]);
            self::assertSame($expected, $password->backAddress());
        }
        $this->expectException(PasswordRequiredException::class);
        $app->request = Request::fromRequest('POST', '/send');
        $password->assertConfirmed();
    }

    public function testNeedsOfGroupsRoutesAndCodeAddUp(): void
    {
        $router = $this->open()->router;
        $router->group('/admin', static function ($router): void {
            $router->get('/one', static fn(): string => '', ['permission' => 'b.c']);
            $router->get('/two', #[RequirePermission('c.d')] #[ConfirmPassword] static fn(): string => '');
        }, ['permission' => 'a.b']);
        $router->get('/public', #[PublicRoute] static fn(): string => '');
        $router->get('/forgotten', static fn(): string => '');

        $found = [];
        foreach ($router->review() as $route) {
            $access = $route['access'];
            $found[$route['address']] = [$access->permissions, $access->needsPassword, $access->isPublic, $access->isOpen()];
        }
        self::assertSame([['a.b', 'b.c'], false, false, false], $found['/admin/one']);
        self::assertSame([['a.b', 'c.d'], true, false, false], $found['/admin/two']);
        self::assertSame([[], false, true, true], $found['/public']);
        self::assertSame([[], false, false, true], $found['/forgotten']);
        self::assertSame([['money.send'], true, false, false], $found['/send']);
        self::assertSame([['money.send'], true, false, false], $found['/controller']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function contradictions(): iterable
    {
        yield 'public with a permission' => [['public' => true, 'permission' => 'a.b']];
        yield 'public with a password' => [['public' => true, 'confirmPassword' => true]];
        yield 'misspelt option' => [['confirmPasword' => true]];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('contradictions')]
    public function testContradictoryOptionsAreRefused(array $options): void
    {
        $router = $this->open()->router;
        $this->expectException(InvalidArgumentException::class);
        $router->get('/x', static fn(): string => '', $options);
    }
}

final class PasswordPerson extends UserModel
{
    public string $hash;

    public function __construct(public int $id = 0)
    {
        $this->hash = \password_hash('secret', \PASSWORD_BCRYPT, ['cost' => 4]);
    }

    #[Override]
    public static function tableName(): string
    {
        return 'users';
    }

    #[Override]
    public function getDisplayName(): string
    {
        return 'Anna';
    }

    #[Override]
    public function passwordHash(): string
    {
        return $this->hash;
    }

    #[Override]
    public function roleNames(): array
    {
        return [];
    }
}

final class PasswordController extends Controller
{
    #[RequirePermission('money.send')]
    #[ConfirmPassword]
    public function secret(Request $request, Response $response): string
    {
        return 'secret';
    }
}
