<?php

declare(strict_types=1);

namespace Atom\Session;

use Atom\Config\Settings;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Session\Store\SessionStoreInterface;
use Random\Randomizer;
use SensitiveParameter;

/**
 * Session of one visitor on a persistent server, where one process serves many visitors.
 *
 * The visitor is recognised by the cookie of this request, never by the state of the process. The storage is read
 * on first use, and a visitor who stores nothing gets neither a session nor a cookie.
 */
final class RequestSession
{
    private const string ID_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    private const int MIN_ID_LENGTH = 32;
    private const int MAX_ID_LENGTH = 128;
    private const int BROWSER_SESSION_SECONDS = 86_400;

    private ?string $id = null;
    private bool $loaded = false;
    private int $expiresAt = 0;

    /** @var array<string, mixed> */
    private array $values = [];

    /** @var array<string, true> */
    private array $changedNames = [];

    private readonly string $cookieName;
    private readonly int $lifetimeSeconds;

    /**
     * @param array<string, mixed> $config Values of `config/session.php`
     */
    public function __construct(
        private readonly SessionStoreInterface $store,
        private readonly Request $request,
        private readonly Response $response,
        private readonly array $config = [],
    ) {
        $settings = Settings::of($config);
        $name = \preg_replace('/[^a-zA-Z0-9_\-]/', '', $settings->string('sessionName')) ?? '';
        $this->cookieName = $name !== '' ? $name : 'ATOM_SESSION';
        $this->lifetimeSeconds = \clamp($settings->int('lifetime', 240), 1, 5_256_000) * 60;
    }

    public function get(string $name): mixed
    {
        $this->load();

        return $this->values[$name] ?? null;
    }

    public function set(string $name, mixed $value): void
    {
        $this->load();
        $this->startWhenMissing();
        $this->values[$name] = $value;
        $this->changedNames[$name] = true;
    }

    public function remove(string $name): void
    {
        $this->load();
        if (!\array_key_exists($name, $this->values)) {
            return;
        }

        unset($this->values[$name]);
        $this->changedNames[$name] = true;
    }

    /**
     * Gives the visitor a new identifier and makes the previous one invalid.
     */
    public function regenerate(): void
    {
        $this->load();
        $previousId = $this->id;
        $this->start();
        foreach (\array_keys($this->values) as $name) {
            $this->changedNames[(string) $name] = true;
        }

        if ($this->save() && $previousId !== null) {
            $this->store->delete(self::storageKey($previousId));
        }
    }

    public function getId(): string
    {
        $this->load();

        return $this->id ?? '';
    }

    public function destroy(): void
    {
        $this->load();
        if ($this->id !== null) {
            $this->store->delete(self::storageKey($this->id));
            $this->sendCookie('', 1);
        }

        $this->id = null;
        $this->values = [];
        $this->changedNames = [];
    }

    /**
     * Stores the changes made since the last save. Returns `false` when the storage refused them.
     */
    public function save(): bool
    {
        if ($this->id === null || $this->changedNames === []) {
            return true;
        }

        $changed = [];
        $removed = [];
        foreach (\array_keys($this->changedNames) as $name) {
            $name = (string) $name;
            if (\array_key_exists($name, $this->values)) {
                $changed[$name] = $this->values[$name];
            } else {
                $removed[] = $name;
            }
        }

        $saved = $this->store->write(self::storageKey($this->id), $changed, $removed, $this->storageSeconds());
        if ($saved) {
            $this->changedNames = [];
        }

        return $saved;
    }

    /**
     * An identifier that is not in the storage is never accepted, so nobody can choose it for another person.
     */
    private function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $this->loaded = true;
        $id = $this->request->getCookie($this->cookieName);
        if (!\is_string($id) || \preg_match('/^[a-zA-Z0-9]{' . self::MIN_ID_LENGTH . ',' . self::MAX_ID_LENGTH . '}$/D', $id) !== 1) {
            return;
        }

        $stored = $this->store->read(self::storageKey($id));
        if ($stored === null) {
            return;
        }

        $this->id = $id;
        $this->values = $stored->values;
        $this->expiresAt = $stored->expiresAt;
        $this->forbidCaching();
        $this->prolongWhenHalfUsed();
    }

    private function prolongWhenHalfUsed(): void
    {
        if ($this->id === null || $this->expiresAt - \time() > \intdiv($this->storageSeconds(), 2)) {
            return;
        }

        $id = $this->id;
        $this->sendCookie($id, $this->cookieExpiry());
        $this->store->write(self::storageKey($id), [], [], $this->storageSeconds());
    }

    private function startWhenMissing(): void
    {
        if ($this->id === null) {
            $this->start();
        }
    }

    private function start(): void
    {
        $length = \clamp(Settings::of($this->config)->int('sidLength', 48), self::MIN_ID_LENGTH, self::MAX_ID_LENGTH);
        $this->id = new Randomizer()->getBytesFromString(self::ID_ALPHABET, $length);
        $this->sendCookie($this->id, $this->cookieExpiry());
        $this->forbidCaching();
    }

    /**
     * Pages of a visitor with a session must not be kept by a proxy or shown after signing out. Native sessions of PHP
     * send the same header.
     */
    private function forbidCaching(): void
    {
        if (!$this->response->hasHeader('Cache-Control')) {
            $this->response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
        }
    }

    private function cookieExpiry(): int
    {
        return $this->expiresWithBrowser() ? 0 : \time() + $this->lifetimeSeconds;
    }

    private function storageSeconds(): int
    {
        return $this->expiresWithBrowser() ? \max($this->lifetimeSeconds, self::BROWSER_SESSION_SECONDS) : $this->lifetimeSeconds;
    }

    private function expiresWithBrowser(): bool
    {
        return !empty($this->config['expireOnClose']);
    }

    private function sendCookie(#[SensitiveParameter] string $value, int $expires): void
    {
        $settings = Settings::of($this->config);
        $this->response->setCookie(
            name: $this->cookieName,
            value: $value,
            expires: $expires,
            path: $settings->string('path', '/'),
            domain: $settings->string('domain'),
            secure: $settings->bool('secure', true),
            httpOnly: $settings->bool('httpOnly', true),
            sameSite: \ucfirst(\strtolower($settings->string('sameSite', 'Lax'))),
        );
    }

    private static function storageKey(#[SensitiveParameter] string $id): string
    {
        return \hash('sha256', $id);
    }
}
