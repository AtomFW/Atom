<?php

declare(strict_types=1);

namespace Atom\Modules\UserAuth;

use Atom\Atom;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\Contract\AtomModuleInterface;
use Atom\Terminal\Terminal;
use Override;
use SensitiveParameter;

/**
 * Internal Atom authentication & user login module (`Atom\Modules\UserAuth`).
 *
 * Decouples user session hydration, `Account` management, password hashing, and `users` SQL
 * migrations (`ua0001`–`ua0004`) from the Atom kernel. Automatically operates in stateless,
 * zero-database mode whenever `noDB` or `microservice` mode is active.
 */
final class UserAuth implements AtomModuleInterface
{
    public const string VERSION = '1.0.0';

    private readonly Account $account;

    /** @var array<string, mixed> */
    private array $options;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(array $options = [])
    {
        $this->options = $options;
        $this->account = new Account();
    }

    #[Override]
    public function getName(): string
    {
        return 'UserAuth';
    }

    #[Override]
    public function getVersion(): string
    {
        return self::VERSION;
    }

    #[Override]
    public function dependencies(): array
    {
        return [];
    }

    public function account(): Account
    {
        return $this->account;
    }

    #[Override]
    public function boot(Atom $app): void
    {
        $app->account = $this->account;
        $app->user = null;

        $authConfig = $app->config->get('auth');
        $configuredModel = $this->options['userModel']
            ?? ($authConfig['driver']['provider']['model'] ?? '');

        if (\is_string($configuredModel) && $configuredModel !== '') {
            /** @var class-string<UserModel> $configuredModel */
            $app->userClass = $configuredModel;
        }

        // In noDB or microservice mode, Atom must remain 100% DB-stateless and never query `users`
        if (!$app->isDatabaseEnabled()) {
            return;
        }

        if (\filter_var(PasswordConfirmation::config()['route'] ?? false, \FILTER_VALIDATE_BOOL)) {
            $app->router->post('/_atom/confirm-password', self::confirmPassword(...), ['public' => true]);
        }

        $app->resolveUserWith($this->hydrateSessionUser(...));
        $this->hydrateSessionUser($app);
    }

    /**
     * Hydrates `$app->user` from the active session strictly when database usage is enabled.
     */
    public function hydrateSessionUser(Atom $app): void
    {
        if (!$app->isDatabaseEnabled() || !isset($app->session) || $app->userClass === '') {
            return;
        }

        $userId = $app->session->peek('user');
        if ($userId === false || $userId === null || $userId === '') {
            return;
        }

        $userClass = $app->userClass;
        if (!\is_subclass_of($userClass, UserModel::class)) {
            return;
        }

        $key = $userClass::primaryKey();
        $foundUser = $userClass::findOne([$key => $userId]);
        $app->user = $foundUser instanceof UserModel && $foundUser->isAllowedToSignIn() ? $foundUser : null;
    }

    /**
     * Answers with `{"confirmed": true}`, or with the status 422 when the password is wrong.
     *
     * @return array{confirmed: bool}
     */
    private static function confirmPassword(Request $request, Response $response): array
    {
        $password = $request->input('password');
        $isCorrect = PasswordConfirmation::forApplication(Atom::$app)->confirm(\is_string($password) ? $password : '');
        $response->statusCode($isCorrect ? 200 : 422);

        return ['confirmed' => $isCorrect];
    }

    /**
     * Hashes a plaintext password using `config/auth.php` Argon2id / Bcrypt policy.
     *
     * @param array<string, mixed> $hashingConfig
     */
    public function hashPassword(
        #[SensitiveParameter]
        string $plainPassword,
        array $hashingConfig = [],
    ): string {
        [$algorithm, $options] = self::hashingPolicy($hashingConfig);

        return \password_hash($plainPassword, $algorithm, $options);
    }

    /**
     * Verifies a plaintext password against a stored password hash.
     *
     * Pass `''` as the hash when the account does not exist: the answer is `false`, but it takes as long as for
     * an existing account, so the time does not reveal which accounts exist.
     *
     * @param array<string, mixed> $hashingConfig
     */
    public function verifyPassword(
        #[SensitiveParameter]
        string $plainPassword,
        #[SensitiveParameter]
        string $passwordHash,
        array $hashingConfig = [],
    ): bool {
        if ($passwordHash === '') {
            $this->hashPassword($plainPassword, $hashingConfig);
            return false;
        }

        return \password_verify($plainPassword, $passwordHash);
    }

    /**
     * Tells whether the hash was made with an older algorithm or cost than `config/auth.php` asks for. Such a password
     * should be hashed again after a successful login, the only moment when its plain text is known.
     *
     * @param array<string, mixed> $hashingConfig
     */
    public function needsRehash(#[SensitiveParameter] string $passwordHash, array $hashingConfig = []): bool
    {
        [$algorithm, $options] = self::hashingPolicy($hashingConfig);

        return \password_needs_rehash($passwordHash, $algorithm, $options);
    }

    /**
     * The `hashing` part of `config/auth.php`.
     *
     * @return array<string, mixed>
     */
    public static function configuredHashing(): array
    {
        $auth = isset(Atom::$app) && isset(Atom::$app->config) ? Atom::$app->config->get('auth') : [];

        return \is_array($auth) && \is_array($auth['hashing'] ?? null) ? $auth['hashing'] : [];
    }

    /**
     * @param array<string, mixed> $hashingConfig
     * @return array{string, array<string, int>}
     */
    private static function hashingPolicy(array $hashingConfig): array
    {
        $driver = \strtolower((string) ($hashingConfig['driver'] ?? 'argon2id'));
        if ($driver === 'argon2id' && \defined('PASSWORD_ARGON2ID')) {
            return [\PASSWORD_ARGON2ID, [
                'memory_cost' => \clamp((int) ($hashingConfig['memoryCost'] ?? 65536), 8192, 4_194_304),
                'time_cost' => \clamp((int) ($hashingConfig['timeCost'] ?? 4), 1, 64),
            ]];
        }

        return [\PASSWORD_BCRYPT, ['cost' => \clamp((int) ($hashingConfig['bcryptCost'] ?? 12), 4, 31)]];
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return $terminal->withCommand(
            'auth:status',
            function (array $args, Terminal $term): int {
                $userModel = \is_string($this->options['userModel'] ?? null) && $this->options['userModel'] !== ''
                    ? (string) $this->options['userModel']
                    : 'App\\Models\\User (via config/auth.php)';
                $hashDriver = \is_array($this->options['hashing'] ?? null)
                    ? (string) ($this->options['hashing']['driver'] ?? 'argon2id')
                    : 'argon2id';

                $term->table(
                    ['Property', 'Value'],
                    [
                        ['Module', $this->getName() . ' v' . $this->getVersion()],
                        ['User Model', $userModel],
                        ['Hash Driver', $hashDriver],
                        ['SQL Migrations', 'ua0001..ua0004 (Atom/Modules/UserAuth/migration)'],
                    ],
                );
                return 0;
            },
            'Display UserAuth module status, user model, and migration summary',
        );
    }
}
