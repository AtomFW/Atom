<?php

declare(strict_types=1);

namespace Atom\User;

use Atom\Atom;
use Atom\Config\Config;
use Atom\Config\Settings;
use Atom\DataBase\Row;
use Atom\Exception\ForbiddenException;
use Atom\Exception\HttpResponseException;
use Atom\Exception\PasswordRequiredException;
use Atom\Exception\TooManyRequestsException;
use Atom\Security\RateLimitDecision;
use LogicException;
use SensitiveParameter;

/**
 * Typing the password again before a sensitive operation (`passwordConfirmation` in `config/auth.php`):
 *
 *     #[ConfirmPassword]                                              // at a controller, a method or a function
 *     $app->router->post('/account/delete', ..., ['confirmPassword' => true]);
 *     PasswordConfirmation::forApplication(Atom::$app)->assertConfirmed();   // anywhere in code
 *
 * A confirmation is kept in the session of the visitor. It ends after `seconds`, when another person signs in and when
 * the password changes.
 */
final readonly class PasswordConfirmation
{
    private const string SESSION_KEY = 'password_confirmation';

    /**
     * @param int $seconds How long a typed password counts
     * @param string $page Address of a page that asks for the password; empty sends no redirect
     */
    public function __construct(
        private Atom $app,
        private int $seconds = 900,
        private string $page = '',
    ) {
    }

    public static function forApplication(Atom $app): self
    {
        $config = Settings::of(self::config());

        return new self($app, \max(30, $config->int('seconds', 900)), $config->string('page'));
    }

    /**
     * @return array<array-key, mixed> Part `passwordConfirmation` of `config/auth.php`
     */
    public static function config(): array
    {
        $auth = Config::isLoaded('auth') ? Config::get('auth') : [];
        $config = $auth['passwordConfirmation'] ?? [];

        return \is_array($config) ? $config : [];
    }

    /**
     * Tells whether the signed-in person typed the password a moment ago.
     */
    public function isConfirmed(): bool
    {
        $user = $this->person();
        $known = $user === null || !isset($this->app->session) ? null : $this->app->session->peek(self::SESSION_KEY);
        if ($user === null || !\is_array($known) || !\is_int($known['at'] ?? null) || !\is_string($known['mark'] ?? null)) {
            return false;
        }
        $age = \time() - $known['at'];

        return $age >= 0 && $age < $this->seconds && \hash_equals(self::markOf($user), $known['mark']);
    }

    /**
     * Stops an operation until the password is typed. With `page` set, an ordinary page goes there and gets the address to
     * come back to in the parameter `back`.
     *
     * @throws ForbiddenException When nobody is signed in, or a program came with a key or a token
     * @throws PasswordRequiredException
     */
    public function assertConfirmed(): void
    {
        if ($this->person() === null) {
            throw new ForbiddenException();
        }
        if ($this->isConfirmed()) {
            return;
        }
        $request = $this->app->currentRequest();
        if ($this->page !== '' && $request->isGet() && !$this->app->currentResponse()->isAtpiManaged()) {
            $query = $request->getQueryString();
            $back = $request->getSentPath() . ($query === '' ? '' : "?{$query}");
            throw HttpResponseException::redirect($this->page . (\str_contains($this->page, '?') ? '&' : '?') . 'back=' . \rawurlencode($back));
        }

        throw new PasswordRequiredException();
    }

    /**
     * Checks the password of the signed-in person and remembers a correct one. Attempts are counted, as at signing in.
     *
     * @throws ForbiddenException When nobody is signed in
     * @throws TooManyRequestsException After too many wrong passwords
     */
    public function confirm(#[SensitiveParameter] string $password): bool
    {
        $user = $this->person() ?? throw new ForbiddenException();
        $hash = $user->passwordHash()
            ?? throw new LogicException($user::class . ' must return the hash of the password in passwordHash().');
        // Counted apart from signing in, so somebody at an open computer cannot lock the owner out.
        $throttle = LoginThrottle::fromConfig();
        $account = 'confirm:' . Row::toString($user->{$user::primaryKey()});
        $address = $this->app->currentRequest()->getClientIp(trustProxy: true);
        if (!$throttle->allows($account, $address)) {
            $wait = $throttle->minutes() * 60;
            throw new TooManyRequestsException(
                new RateLimitDecision(false, 'password', '', 0, 0, 0, \time() + $wait, $wait),
                "Too many attempts. Try again in {$throttle->minutes()} minutes.",
            );
        }
        if (!PasswordHasher::fromConfig()->verify($password, $hash)) {
            return false;
        }
        $throttle->succeeded($account, $address);
        $this->remember();

        return true;
    }

    /**
     * Call it right after a person signed in with the password, so they are not asked for it again at once.
     */
    public function remember(): void
    {
        $user = $this->person() ?? throw new LogicException('Nobody is signed in.');
        $session = $this->app->session ?? throw new LogicException('The application has no session, so it cannot remember the typed password.');
        $session->set(self::SESSION_KEY, ['at' => \time(), 'mark' => self::markOf($user)]);
    }

    public function forget(): void
    {
        if (isset($this->app->session)) {
            $this->app->session->remove(self::SESSION_KEY);
        }
    }

    /**
     * Address from the parameter `back`, only within this application: a link made by somebody else cannot lead elsewhere.
     */
    public function backAddress(string $default = '/'): string
    {
        $back = $this->app->currentRequest()->input('back');

        return \is_string($back) && \preg_match('~^/(?![/\\\\])[^\\\\\p{Cc}]*$~Du', $back) === 1 ? $back : $default;
    }

    private function person(): ?UserModel
    {
        return $this->app->permissionLimit === null ? $this->app->user : null;
    }

    /**
     * Changes together with the person and the password, and reveals neither.
     */
    private static function markOf(UserModel $user): string
    {
        return \hash('sha256', $user::class . '|' . Row::toString($user->{$user::primaryKey()}) . '|' . ($user->passwordHash() ?? ''));
    }
}
