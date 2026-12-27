<?php

declare(strict_types=1);

namespace Atom\Modules\KeyRotation;

use Atom\Config\Settings;
use RuntimeException;
use SensitiveParameter;

/**
 * Side of an application whose keys are changed by the coordinator.
 */
final readonly class RotationEndpoint
{
    private const int EXCHANGE_SECONDS = 60;

    public function __construct(
        private RotationKeys $keys,
        private RotationMessages $messages,
        private RotationMemory $memory,
    ) {
    }

    /**
     * Does one step and gives the signed answer.
     *
     * @throws RotationException When the message must not be answered, because its sender is not known
     */
    public function answer(string $text): string
    {
        $message = $this->messages->read($text);
        $from = $message['from'];
        try {
            $data = ['ok' => true, ...$this->perform($message['step'], $message['rotation'], $message['data'], $from)];
        } catch (RuntimeException $e) {
            $data = ['ok' => false, 'error' => $e->getMessage(), 'isMismatch' => $e instanceof RotationException && $e->isMismatch];
        }

        return $this->messages->write($from->name, $message['step'], $message['rotation'], $data, $message['id'])[0];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function perform(string $step, string $rotation, array $data, RotationPeer $from): array
    {
        if ($step !== 'test' && \preg_match('/^[0-9a-f]{16}$/D', $rotation) !== 1) {
            throw new RotationException('The change of keys has a wrong identifier.');
        }

        switch ($step) {
            case 'hello':
                return $this->hello($rotation);
            case 'prepare':
                return $this->prepare($rotation, $data, $from);
            case 'commit':
                $this->keys->commit($rotation);
                break;
            case 'revert':
                $this->keys->revert($rotation);
                break;
            case 'cancel':
                $this->keys->clear($rotation, RotationStage::Prepared);
                break;
            case 'finish':
                $this->keys->clear($rotation, RotationStage::Committed);
                $this->memory->save(['changedAt' => \time()]);
                break;
            case 'test':
                return $this->test($data);
            default:
                throw new RotationException("Unknown step '{$step}'. Update Atom in both applications.");
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function hello(string $rotation): array
    {
        [$secret, $public] = RotationMessages::exchangePair();
        $this->memory->save(['exchange' => ['rotation' => $rotation, 'secret' => $secret, 'until' => \time() + self::EXCHANGE_SECONDS]]);

        return ['exchange' => $public, 'names' => $this->keys->names];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function prepare(string $rotation, array $data, RotationPeer $from): array
    {
        $exchange = $this->memory->read()['exchange'] ?? null;
        $this->memory->save(['exchange' => null]);
        if (!\is_array($exchange) || $exchange['rotation'] !== $rotation || $exchange['until'] < \time()) {
            throw new RotationException('The change of keys must be started again.');
        }

        $message = Settings::of($data);
        $content = RotationMessages::decrypt(
            $message->string('box'),
            Settings::of($exchange)->string('secret'),
            $message->string('exchange'),
            "{$rotation}|{$from->name}|{$this->keys->name()}",
        );
        $keys = \array_map(self::assertKey(...), Settings::of($content)->section('keys')->all());
        $identity = self::assertKey($content['identity'] ?? null);
        if ($keys === []) {
            throw new RotationException('The new keys have a wrong form.');
        }
        if (\array_diff(\array_keys($keys), $this->keys->names) !== []) {
            throw new RotationException('This application does not allow to change some of these keys (KEY_ROTATION_KEYS).');
        }

        return ['identity' => $this->keys->prepare($rotation, $keys, [$from->name => $identity])];
    }

    private static function assertKey(#[SensitiveParameter] mixed $key): string
    {
        return \is_string($key) && \preg_match('/^[0-9a-f]{64}$/D', $key) === 1
            ? $key
            : throw new RotationException('The new keys have a wrong form.');
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function test(array $data): array
    {
        $challenge = Settings::of($data)->string('challenge');
        $proofs = \is_array($data['proofs'] ?? null) ? $data['proofs'] : [];
        $same = $answers = [];
        foreach (\array_intersect($this->keys->names, \array_keys($proofs)) as $name) {
            $key = $this->keys->current($name);
            $same[$name] = RotationProof::isCorrect($proofs[$name], RotationProof::QUESTION, $challenge, $name, $key);
            // Without the same key there is nothing to prove.
            if ($same[$name]) {
                $answers[$name] = RotationProof::make(RotationProof::ANSWER, $challenge, $name, $key);
            }
        }

        return ['same' => $same, 'proofs' => $answers];
    }
}
