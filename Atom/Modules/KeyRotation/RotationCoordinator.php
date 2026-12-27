<?php

declare(strict_types=1);

namespace Atom\Modules\KeyRotation;

use Atom\Config\Env\EnvEditor;
use Atom\Config\Settings;
use Atom\HttpClient\Exception\HttpClientException;
use Atom\HttpClient\HttpClient;
use Closure;
use Throwable;

/**
 * Changes the keys in all applications from `KEY_ROTATION_PEERS` and in this one.
 *
 * First everybody accepts the new keys, then everybody uses them, then they are tested, and only then the previous ones are
 * removed. When something fails before the new keys are used, or the test shows different keys, the previous keys stay.
 * When an application stops answering in the middle, the next run finishes the change.
 */
final readonly class RotationCoordinator
{
    private const int ATTEMPTS = 5;

    /**
     * @param int $overlapSeconds How long the previous keys are still accepted after the change, for requests already on their way
     * @param Closure(string): void $report Told what is being done
     * @param int $pauseMilliseconds Wait before the second attempt to send a message; every next one is twice as long
     */
    public function __construct(
        private string $root,
        private RotationKeys $keys,
        private RotationMessages $messages,
        private RotationMemory $memory,
        private HttpClient $http,
        private string $path,
        private int $overlapSeconds,
        private Closure $report,
        private int $pauseMilliseconds = 400,
    ) {
    }

    /**
     * @return list<string> Names of the changed variables
     * @throws RotationException When the keys were not changed or the change is not finished
     */
    public function rotate(): array
    {
        $lock = new EnvEditor($this->root)->lock('key-rotation');
        try {
            if ($this->keys->peers() === []) {
                throw new RotationException('No application is on the list. Add one: php atom.php keys:peer:add <name> <address> <public key>');
            }

            $this->finishPrevious();
            $changed = $this->start();
            $this->memory->save(['changedAt' => \time(), 'failedAt' => null, 'error' => null]);

            return $changed;
        } catch (Throwable $e) {
            $this->memory->save(['failedAt' => \time(), 'error' => $e->getMessage()]);

            throw $e;
        } finally {
            \fclose($lock);
        }
    }

    /**
     * Asks every application whether it answers and uses the same keys.
     *
     * @return array<string, array<string, bool>|string> For every application: whether each key is the same, or the reason why it is not known
     */
    public function test(): array
    {
        $results = [];
        foreach ($this->keys->peers() as $peer) {
            try {
                $results[$peer->name] = $this->compareKeys($peer, '');
            } catch (RotationException $e) {
                $results[$peer->name] = $e->getMessage();
            }
        }

        return $results;
    }

    private function finishPrevious(): void
    {
        [$id, $stage] = $this->keys->state();
        if ($stage !== RotationStage::Idle) {
            ($this->report)('Finishing the previous change, which was interrupted.');
        }

        match ($stage) {
            RotationStage::Idle => null,
            RotationStage::Prepared => $this->cancel($id, RotationStage::Prepared),
            RotationStage::Committing => $this->useNewKeys($id),
            RotationStage::Committed => $this->testAndFinish($id),
            RotationStage::Finishing => $this->finish($id),
            RotationStage::Reverting => $this->undo($id),
        };
    }

    /**
     * @return list<string>
     */
    private function start(): array
    {
        $id = \bin2hex(\random_bytes(8));
        $keys = [];
        foreach ($this->keys->names as $name) {
            $keys[$name] = RotationKeys::newKey();
        }

        ($this->report)('Sending new keys to: ' . \implode(', ', \array_keys($this->keys->peers())) . '.');
        $identity = $this->keys->prepare($id, $keys);
        try {
            $publicKeys = [];
            foreach ($this->keys->peers() as $peer) {
                $publicKeys[$peer->name] = $this->sendKeys($peer, $id, $keys, $identity);
            }
            $this->keys->rememberPublicKeys($publicKeys);
        } catch (Throwable $e) {
            $this->cancel($id, RotationStage::Prepared);

            throw new RotationException("{$e->getMessage()} The keys were not changed.");
        }

        $this->useNewKeys($id);

        return \array_keys($keys);
    }

    /**
     * @param array<string, string> $keys
     * @return string Next public key of the application
     */
    private function sendKeys(RotationPeer $peer, string $id, array $keys, string $identity): string
    {
        $hello = $this->send($peer, 'hello', $id);
        $names = \is_array($hello['names'] ?? null) ? $hello['names'] : [];
        $common = \array_filter($keys, static fn(string $name): bool => \in_array($name, $names, true), \ARRAY_FILTER_USE_KEY);
        if ($common === []) {
            throw new RotationException("{$peer->name} does not have any key in common with this application (KEY_ROTATION_KEYS).");
        }

        [$secret, $public] = RotationMessages::exchangePair();
        $box = RotationMessages::encrypt(
            ['keys' => $common, 'identity' => $identity],
            $secret,
            Settings::of($hello)->string('exchange'),
            "{$id}|{$this->keys->name()}|{$peer->name}",
        );
        $next = $this->send($peer, 'prepare', $id, ['exchange' => $public, 'box' => $box], attempts: 1)['identity'] ?? '';

        return \is_string($next) ? $next : '';
    }

    private function useNewKeys(string $id): void
    {
        $this->keys->mark($id, RotationStage::Committing);
        foreach ($this->keys->peers() as $peer) {
            $this->sendOrUndo($peer, 'commit', $id);
        }
        $this->keys->commit($id);
        $this->testAndFinish($id);
    }

    private function testAndFinish(string $id): void
    {
        ($this->report)('Testing connections with the new keys.');
        foreach ($this->keys->peers() as $peer) {
            $results = $this->orLater(fn(): array => $this->compareKeys($peer, $id));
            $different = \array_keys($results, false, true);
            if ($different !== [] || $results === []) {
                $this->undo($id);

                throw new RotationException("After the change {$peer->name} had other keys (" . \implode(', ', $different) . '), so the previous keys were restored.');
            }
        }

        if ($this->overlapSeconds > 0) {
            ($this->report)("The previous keys are still accepted for {$this->overlapSeconds} s.");
            \sleep($this->overlapSeconds);
        }
        $this->finish($id);
    }

    private function finish(string $id): void
    {
        $this->keys->mark($id, RotationStage::Finishing);
        foreach ($this->keys->peers() as $peer) {
            $this->orLater(fn(): array => $this->sendIgnoringMismatch($peer, 'finish', $id));
        }
        $this->keys->clear($id, RotationStage::Finishing);
    }

    /**
     * Restores the previous keys everywhere.
     */
    private function undo(string $id): void
    {
        ($this->report)('Restoring the previous keys.');
        if ($this->keys->state()[1] === RotationStage::Committed) {
            $this->keys->revert($id, RotationStage::Reverting);
        } else {
            $this->keys->mark($id, RotationStage::Reverting);
        }
        foreach ($this->keys->peers() as $peer) {
            $this->orLater(fn(): array => $this->sendIgnoringMismatch($peer, 'revert', $id));
        }
        $this->cancel($id, RotationStage::Reverting);
    }

    /**
     * Forgets the new keys, which nobody uses. An application that does not answer now will forget them at the next change.
     */
    private function cancel(string $id, RotationStage $stage): void
    {
        foreach ($this->keys->peers() as $peer) {
            try {
                $this->send($peer, 'cancel', $id, attempts: 1);
            } catch (RotationException) {
                continue;
            }
        }
        $this->keys->clear($id, $stage);
    }

    /**
     * @return array<string, bool>
     */
    private function compareKeys(RotationPeer $peer, string $id): array
    {
        $challenge = \bin2hex(\random_bytes(16));
        $proofs = [];
        foreach ($this->keys->names as $name) {
            if ($this->keys->current($name) !== '') {
                $proofs[$name] = RotationProof::make(RotationProof::QUESTION, $challenge, $name, $this->keys->current($name));
            }
        }

        $answer = $this->send($peer, 'test', $id, ['challenge' => $challenge, 'proofs' => $proofs]);
        $received = Settings::of($answer['proofs'] ?? null)->all();
        $results = [];
        foreach (\is_array($answer['same'] ?? null) ? $answer['same'] : [] as $name => $isSame) {
            $results[(string) $name] = $isSame === true && isset($proofs[$name])
                && RotationProof::isCorrect($received[$name] ?? null, RotationProof::ANSWER, $challenge, (string) $name, $this->keys->current((string) $name));
        }

        return $results;
    }

    private function sendOrUndo(RotationPeer $peer, string $step, string $id): void
    {
        try {
            $this->orLater(fn(): array => $this->send($peer, $step, $id));
        } catch (RotationException $e) {
            if ($e->isMismatch) {
                $this->undo($id);

                throw new RotationException("{$e->getMessage()} The previous keys were restored.");
            }

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function sendIgnoringMismatch(RotationPeer $peer, string $step, string $id): array
    {
        try {
            return $this->send($peer, $step, $id);
        } catch (RotationException $e) {
            return $e->isMismatch ? [] : throw $e;
        }
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function orLater(Closure $work): mixed
    {
        try {
            return $work();
        } catch (RotationException $e) {
            throw $e->isMismatch ? $e : new RotationException(
                "{$e->getMessage()} The change is not finished: connections still work, but the previous keys are also accepted. The next run will finish it.",
            );
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function send(RotationPeer $peer, string $step, string $id, array $data = [], int $attempts = self::ATTEMPTS): array
    {
        for ($attempt = 1;; $attempt++) {
            try {
                return $this->sendOnce($peer, $step, $id, $data);
            } catch (RotationException $e) {
                if ($e->isMismatch || $attempt >= $attempts) {
                    throw $e;
                }
                \usleep($this->pauseMilliseconds * 1000 * 2 ** ($attempt - 1));
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function sendOnce(RotationPeer $peer, string $step, string $id, array $data): array
    {
        [$text, $messageId] = $this->messages->write($peer->name, $step, $id, $data);
        try {
            $response = $this->http->allowPrivateNetwork($peer->host())->post(\rtrim($peer->url, '/') . $this->path, $text);
        } catch (HttpClientException $e) {
            throw new RotationException("{$peer->name} does not answer: " . \rtrim($e->getMessage(), '.') . '.');
        }
        if ($response->status !== 200) {
            throw new RotationException("{$peer->name} refused the message (HTTP {$response->status}). The reason is in the log of that application.");
        }

        $answer = $this->messages->read($response->body);
        if ($answer['from']->name !== $peer->name || $answer['answerTo'] !== $messageId) {
            throw new RotationException("The answer does not come from {$peer->name}.");
        }
        if (($answer['data']['ok'] ?? false) !== true) {
            throw new RotationException("{$peer->name}: " . Settings::of($answer['data'])->string('error', 'unknown error'), ($answer['data']['isMismatch'] ?? false) === true);
        }

        return $answer['data'];
    }
}
