<?php

declare(strict_types=1);

namespace Atom\Modules\KeyRotation;

use Atom\Config\Env\EnvEditor;
use Atom\Config\Env\EnvFile;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Keys of this application in `.env` and the steps of changing them.
 *
 * Every step saves the keys and the stage of the change in one write of the file, so an interrupted change can always be
 * finished or undone. Every step may also be repeated.
 */
final readonly class RotationKeys
{
    public const string NAME = 'KEY_ROTATION_NAME';
    public const string ROLE = 'KEY_ROTATION_ROLE';
    public const string PEERS = 'KEY_ROTATION_PEERS';
    public const string STATE = 'KEY_ROTATION_STATE';
    public const string IDENTITY = 'KEY_ROTATION_PRIVATE_KEY';

    /** Keys used for other things than connections between applications; changing them here would do harm. */
    private const string REFUSED_NAMES = '/^(?:KEY_ROTATION|CLUSTER|UPDATER|WEBHOOK|APP_WEB_PUSH|LOG|UID|DB|REDIS|SESSION|CACHE|MAIL|OAUTH|SECURITY|AUTH)_|^EXCHANGE_(?!SHARED_SECRET$)|_ALT$/';

    private EnvEditor $env;

    /**
     * @param list<string> $names Variables with keys that this application allows to change
     */
    public function __construct(string $root, private KeyRing $ring, public array $names)
    {
        $this->env = new EnvEditor($root);
        foreach ($names as $name) {
            if (\preg_match('/^[A-Z][A-Z0-9_]*_(?:SECRET|KEY|TOKEN)$/D', $name) !== 1 || \preg_match(self::REFUSED_NAMES, $name) === 1) {
                throw new InvalidArgumentException(
                    "KEY_ROTATION_KEYS must not contain {$name}. It may have ATPI_HMAC_SECRET, EXCHANGE_SHARED_SECRET and own variables ending with _SECRET, _KEY or _TOKEN.",
                );
            }
        }
    }

    public static function newKey(): string
    {
        return \bin2hex(\random_bytes(32));
    }

    public function name(): string
    {
        return $this->ring->value(self::NAME);
    }

    /**
     * @return array<string, RotationPeer>
     */
    public function peers(): array
    {
        return RotationPeer::parseList($this->ring->value(self::PEERS));
    }

    public function current(string $name): string
    {
        return $this->ring->value($name);
    }

    public function next(string $name): string
    {
        return $this->ring->value($name . KeyRing::ALTERNATE);
    }

    /**
     * @return array{string, RotationStage} Identifier of the change and its stage
     */
    public function state(): array
    {
        return self::parseState($this->ring->value(self::STATE));
    }

    public function sign(string $text): string
    {
        return \bin2hex(\sodium_crypto_sign_detached($text, \sodium_crypto_sign_secretkey(self::keyPair($this->identity()))));
    }

    /**
     * @throws RotationException When the application has no identity yet
     */
    public function publicKey(): string
    {
        return self::publicKeyOf($this->identity());
    }

    /**
     * Saves settings made by a person, such as the name and the list of applications.
     *
     * @param Closure(): array<string, string> $change
     */
    public function configure(Closure $change): void
    {
        $this->edit(static fn(): array => $change());
    }

    /**
     * Accepts the new keys and makes a new identity of this application. An older unfinished change is forgotten.
     *
     * @param array<string, string> $keys
     * @param array<string, string> $publicKeys Next public keys of other applications, by their names
     * @return string Next public key of this application
     */
    public function prepare(string $id, #[SensitiveParameter] array $keys, array $publicKeys = []): string
    {
        $identity = self::newKey();
        $this->edit(function () use ($id, $keys, $publicKeys, $identity): array {
            $values = [self::STATE => self::writeState($id, RotationStage::Prepared), self::alternate(self::IDENTITY) => $identity];
            foreach ($this->names as $name) {
                $values[self::alternate($name)] = $keys[$name] ?? '';
            }

            return [...$values, self::PEERS => $this->peersWith($publicKeys)];
        }, [...$this->names, self::IDENTITY]);

        return self::publicKeyOf($identity);
    }

    /**
     * @param array<string, string> $publicKeys
     */
    public function rememberPublicKeys(array $publicKeys): void
    {
        $this->edit(fn(): array => [self::PEERS => $this->peersWith($publicKeys)]);
    }

    /**
     * Writes only how far the coordinator has gone.
     */
    public function mark(string $id, RotationStage $stage): void
    {
        $this->edit(static fn(): array => [self::STATE => self::writeState($id, $stage)]);
    }

    /**
     * Starts to use the new keys; the previous ones are still accepted.
     */
    public function commit(string $id): void
    {
        $this->step($id, [RotationStage::Prepared, RotationStage::Committing], RotationStage::Committed, $this->swapped(...));
    }

    /**
     * Goes back to the previous keys; the new ones are still accepted.
     */
    public function revert(string $id, RotationStage $next = RotationStage::Prepared): void
    {
        $this->step($id, [RotationStage::Committed], $next, $this->swapped(...));
    }

    /**
     * Stops accepting the second key: the previous one after a commit, the new one before it.
     */
    public function clear(string $id, RotationStage ...$allowed): void
    {
        $this->step($id, $allowed, RotationStage::Idle, function (): array {
            $values = [self::alternate(self::IDENTITY) => ''];
            foreach ($this->names as $name) {
                $values[self::alternate($name)] = '';
            }
            $peers = \array_map(static fn(RotationPeer $peer): RotationPeer => $peer->withAlternate(''), $this->peers());

            return [...$values, self::PEERS => RotationPeer::writeList($peers)];
        });
    }

    /**
     * @param array<array-key, RotationStage> $from
     * @param Closure(): array<string, string> $change
     */
    private function step(string $id, array $from, RotationStage $to, Closure $change): void
    {
        $this->edit(function () use ($id, $from, $to, $change): array {
            [$currentId, $stage] = $this->state();
            if ($stage === $to && ($to === RotationStage::Idle || $currentId === $id)) {
                return [];
            }
            if ($currentId !== $id || !\in_array($stage, $from, true)) {
                throw new RotationException("The application {$this->name()} does not take part in this change of keys.", isMismatch: true);
            }

            return [...$change(), self::STATE => self::writeState($id, $to)];
        });
    }

    /**
     * @return array<string, string>
     */
    private function swapped(): array
    {
        $values = [self::PEERS => RotationPeer::writeList(\array_map(static fn(RotationPeer $peer): RotationPeer => $peer->swapped(), $this->peers()))];
        foreach ([...$this->names, self::IDENTITY] as $name) {
            // An application may use only some of the keys of the others; the rest stays as it is.
            if ($this->next($name) !== '') {
                $values[$name] = $this->next($name);
                $values[self::alternate($name)] = $this->current($name);
            }
        }

        return $values;
    }

    /**
     * @param Closure(EnvFile): array<string, string> $change
     * @param list<string> $changedLater
     */
    private function edit(Closure $change, array $changedLater = []): void
    {
        $this->env->change($change, 'key-rotation', $changedLater);
    }

    /**
     * @param array<string, string> $publicKeys
     */
    private function peersWith(array $publicKeys): string
    {
        return RotationPeer::writeList(\array_map(
            static fn(RotationPeer $peer): RotationPeer => isset($publicKeys[$peer->name]) ? $peer->withAlternate($publicKeys[$peer->name]) : $peer,
            $this->peers(),
        ));
    }

    private function identity(): string
    {
        $key = $this->ring->value(self::IDENTITY);

        return \preg_match('/^[0-9a-f]{64}$/D', $key) === 1
            ? $key
            : throw new RotationException('This application has no identity yet. Run: php atom.php keys:setup --name=<name of this application>');
    }

    private static function alternate(string $name): string
    {
        return $name . KeyRing::ALTERNATE;
    }

    public static function publicKeyOf(#[SensitiveParameter] string $identity): string
    {
        return \bin2hex(\sodium_crypto_sign_publickey(self::keyPair($identity)));
    }

    /**
     * @return non-empty-string
     */
    private static function keyPair(#[SensitiveParameter] string $identity): string
    {
        $seed = (string) \hex2bin($identity);

        return $seed !== '' ? \sodium_crypto_sign_seed_keypair($seed) : throw new RotationException('The private key of the application is empty or has a wrong form.');
    }

    private static function writeState(string $id, RotationStage $stage): string
    {
        return $stage === RotationStage::Idle ? '' : "{$id}:{$stage->value}";
    }

    /**
     * @return array{string, RotationStage}
     */
    private static function parseState(string $text): array
    {
        [$id, $stage] = [...\explode(':', $text, 2), ''];
        $stage = RotationStage::tryFrom($stage) ?? RotationStage::Idle;

        return $stage === RotationStage::Idle ? ['', $stage] : [$id, $stage];
    }
}
