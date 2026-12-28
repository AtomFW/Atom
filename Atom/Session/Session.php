<?php

declare(strict_types=1);

namespace Atom\Session;

use Atom\Config\Settings;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Session\Store\SessionStoreInterface;

/**
 * Session manager with PHP 8.6 strict-mode cookie defaults and an in-memory fallback for the command line.
 *
 * PHP keeps the native session in the state of the process. On a persistent server (Swoole / OpenSwoole) one process
 * serves many visitors, so there the kernel creates a separate object for every request with `forRequest()`.
 */
final class Session
{
    protected const string FLASH_KEY = 'flash_messages';
    private const int DEFAULT_LIFETIME_MINUTES = 240;

    /** @var array<string, mixed> Messages already shown in this request, which a view may read more than once */
    private array $shownFlash = [];

    /** @var array<string, mixed> */
    private array $memoryStore = [];

    private bool $useMemoryFallback = false;

    private ?RequestSession $requestSession = null;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private array $config = [])
    {
    }

    /**
     * Creates the session of the visitor who sent `$request`. Its changes are stored by `save()`.
     *
     * @param array<string, mixed> $config
     */
    public static function forRequest(
        array $config,
        SessionStoreInterface $store,
        Request $request,
        Response $response,
    ): self {
        $session = new self($config);
        $session->requestSession = new RequestSession($store, $request, $response, $config);

        return $session;
    }

    /**
     * Stores the changes of a session created by `forRequest()`. PHP stores the native session by itself.
     */
    public function save(): bool
    {
        return $this->requestSession?->save() ?? true;
    }

    /**
     * Ensures that the session storage is active (native SAPI session or isolated in-memory store for CLI/Swoole).
     */
    private function ensureSessionStarted(bool $force = false): void
    {
        if ($this->requestSession !== null || $this->useMemoryFallback) {
            return;
        }

        if (\session_status() === \PHP_SESSION_ACTIVE && !$force) {
            return;
        }

        if (\PHP_SAPI === 'cli' || \headers_sent()) {
            $this->useMemoryFallback = true;
            if (isset($_SESSION)) {
                $this->memoryStore = Settings::of($_SESSION)->all();
            }
            return;
        }

        $cfg = $this->settings();
        $sessionName = self::cookieName($cfg);
        if ($sessionName !== '' && \session_status() !== \PHP_SESSION_ACTIVE) {
            \session_name($sessionName);
        }

        if (\session_status() !== \PHP_SESSION_ACTIVE) {
            \set_error_handler(static fn(): bool => true);
            try {
                $started = \session_start(self::nativeOptions($cfg));
            } finally {
                \restore_error_handler();
            }

            if (!$started) {
                $this->useMemoryFallback = true;
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        return isset($this->config['driver']) && \is_array($this->config['driver'])
            ? Settings::of([...$this->config, ...$this->config['driver']])->all()
            : $this->config;
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private static function cookieName(array $cfg): string
    {
        return Settings::of($cfg)->string('sessionName', 'ATOM_SESSION');
    }

    /**
     * @param array<string, mixed> $cfg
     * @return array<string, bool|int|string> Options of `session_start()`, where times are in seconds
     */
    private static function nativeOptions(array $cfg): array
    {
        $settings = Settings::of($cfg);
        $lifetime = \clamp($settings->int('lifetime', self::DEFAULT_LIFETIME_MINUTES), 1, 5_256_000) * 60;

        return [
            'cookie_lifetime' => empty($cfg['expireOnClose']) ? $lifetime : 0,
            'gc_maxlifetime' => $lifetime,
            'cookie_path' => $settings->string('path', '/'),
            'cookie_domain' => $settings->string('domain'),
            'cookie_secure' => $settings->bool('secure', true),
            'cookie_httponly' => $settings->bool('httpOnly', true),
            'cookie_samesite' => $settings->string('sameSite', 'Lax'),
            'use_strict_mode' => $settings->bool('useStrictMode', true),
        ];
    }

    /**
     * Regenerates the session ID to prevent session fixation.
     */
    public function newSession(): void
    {
        if ($this->requestSession !== null) {
            $this->requestSession->regenerate();
            return;
        }

        $this->ensureSessionStarted();
        if (!$this->useMemoryFallback && \session_status() === \PHP_SESSION_ACTIVE && !\headers_sent()) {
            \session_regenerate_id(true);
        }
    }

    /**
     * Stores a message until it is shown once, in this request or in a later one.
     */
    public function setFlash(string $key, mixed $message): void
    {
        $messages = $this->readFlash();
        $messages[$key] = ['value' => $message];
        $this->writeFlash($messages);
    }

    /**
     * Returns the message, or `false` when there is none. The first read removes it from the session,
     * and further reads in the same request still return it.
     */
    public function getFlash(string $key): mixed
    {
        $messages = $this->readFlash();
        if (isset($messages[$key])) {
            $this->shownFlash[$key] = $messages[$key]['value'] ?? false;
            unset($messages[$key]);
            $this->writeFlash($messages);
        }

        return $this->shownFlash[$key] ?? false;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readFlash(): array
    {
        $this->ensureSessionStarted();
        $messages = [];
        foreach (Settings::of($this->readRaw(self::FLASH_KEY))->all() as $key => $message) {
            if (\is_array($message)) {
                $messages[$key] = Settings::of($message)->all();
            }
        }

        return $messages;
    }

    /**
     * @param array<string, array<string, mixed>> $messages
     */
    private function writeFlash(array $messages): void
    {
        if ($messages === []) {
            $this->remove(self::FLASH_KEY);
            return;
        }

        $this->writeRaw(self::FLASH_KEY, $messages);
    }

    public function set(string $key, mixed $value): void
    {
        $this->ensureSessionStarted();
        $this->writeRaw($key, $value);
    }

    /**
     * Returns the stored value, or `null` when the key does not exist.
     */
    public function get(string $key): mixed
    {
        $this->ensureSessionStarted();
        return $this->readRaw($key);
    }

    /**
     * Reads like `get()`, but does not create a session for a visitor who has none yet, so no cookie is sent to them.
     */
    public function peek(string $key): mixed
    {
        $isNative = $this->requestSession === null && !$this->useMemoryFallback && \PHP_SAPI !== 'cli';
        if ($isNative && \session_status() !== \PHP_SESSION_ACTIVE) {
            $name = self::cookieName($this->settings());
            if (!isset($_COOKIE[$name !== '' ? $name : \session_name()])) {
                return null;
            }
        }

        return $this->get($key);
    }

    /**
     * Identifier of the session, or an empty string when the visitor has none. Treat it like a password.
     */
    public function getId(): string
    {
        if ($this->requestSession !== null) {
            return $this->requestSession->getId();
        }

        return $this->useMemoryFallback ? '' : (string) \session_id();
    }

    public function remove(string $key): void
    {
        if ($this->requestSession !== null) {
            $this->requestSession->remove($key);
            return;
        }

        $this->ensureSessionStarted();
        if ($this->useMemoryFallback) {
            unset($this->memoryStore[$key]);
            return;
        }

        unset($_SESSION[$key]);
    }

    /**
     * Removes the whole session of the visitor together with its cookie, for example after signing out.
     */
    public function destroy(): void
    {
        $this->shownFlash = [];
        if ($this->requestSession !== null) {
            $this->requestSession->destroy();
            return;
        }

        $this->ensureSessionStarted();
        if ($this->useMemoryFallback) {
            $this->memoryStore = [];
            return;
        }

        $name = (string) \session_name();
        $cookie = \session_get_cookie_params();
        \session_unset();
        \session_destroy();
        if (!\headers_sent()) {
            unset($cookie['lifetime']);
            \setcookie($name, '', [...$cookie, 'expires' => 1]);
        }
        unset($_COOKIE[$name]);
    }

    private function readRaw(string $key): mixed
    {
        if ($this->requestSession !== null) {
            return $this->requestSession->get($key);
        }

        if ($this->useMemoryFallback) {
            return $this->memoryStore[$key] ?? null;
        }

        return $_SESSION[$key] ?? null;
    }

    private function writeRaw(string $key, mixed $value): void
    {
        if ($this->requestSession !== null) {
            $this->requestSession->set($key, $value);
            return;
        }

        if ($this->useMemoryFallback) {
            $this->memoryStore[$key] = $value;
            return;
        }

        $_SESSION[$key] = $value;
    }
}
