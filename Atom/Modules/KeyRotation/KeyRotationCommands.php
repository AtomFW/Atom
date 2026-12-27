<?php

declare(strict_types=1);

namespace Atom\Modules\KeyRotation;

use Atom\Config\Config;
use Atom\Config\Settings;
use Atom\Modules\Cron\CronScheduler;
use Atom\Terminal\CommandInput;
use Atom\Terminal\Terminal;
use InvalidArgumentException;
use RuntimeException;
use Time\Duration;

/**
 * Commands `keys:*`.
 */
final readonly class KeyRotationCommands
{
    private const string TASK = 'atom:key-rotation';
    private const int TASK_SECONDS = 600;
    private const array PAUSES_SECONDS = [15, 45];

    public function __construct(private KeyRotation $module)
    {
    }

    public function register(Terminal $terminal): Terminal
    {
        return $terminal
            ->withCommand('keys:setup', $this->setup(...), 'Prepare this application for changing keys and show its public key [--name=] [--coordinator] [--member]')
            ->withCommand('keys:peer:add', $this->addPeer(...), 'Allow another application to change keys with this one: <name> <address> <public key>')
            ->withCommand('keys:peer:remove', $this->removePeer(...), 'Remove an application from the list: <name>')
            ->withCommand('keys:rotate', $this->rotate(...), 'Change the keys in all applications and test the connections')
            ->withCommand('keys:test', $this->test(...), 'Check that all applications answer and use the same keys')
            ->withCommand('keys:status', $this->status(...), 'Show the applications, the stage of the change and when the keys were changed')
            ->withCommand('keys:schedule', $this->schedule(...), 'Change the keys regularly from cron [--every=minutes] [--off]');
    }

    /**
     * @param list<string> $words
     */
    private function setup(array $words, Terminal $terminal): int
    {
        $input = CommandInput::read('keys:setup', $words, '', ['name', 'coordinator?', 'member?']);
        $keys = $this->keys($terminal);
        $ring = $this->module->ring($terminal->projectRoot());
        $name = $input->option('name') ?? $keys->name();
        if ($name === '') {
            throw new InvalidArgumentException('Give the name of this application: keys:setup --name=shop');
        }
        RotationPeer::assertName($name);

        $values = [RotationKeys::NAME => $name];
        if ($input->has('coordinator') || $input->has('member')) {
            $values[RotationKeys::ROLE] = $input->has('coordinator') ? 'coordinator' : 'member';
        }
        if ($ring->value(RotationKeys::IDENTITY) === '') {
            $values[RotationKeys::IDENTITY] = RotationKeys::newKey();
        }
        $keys->configure(static fn(): array => $values);

        $terminal->success("This application is ready as {$name}.");
        $terminal->writeln('Run in the other application, with the address of this one:');
        $terminal->writeln("  php atom.php keys:peer:add {$name} https://<address of this application> {$keys->publicKey()}");

        return 0;
    }

    /**
     * @param list<string> $words
     */
    private function addPeer(array $words, Terminal $terminal): int
    {
        $input = CommandInput::read('keys:peer:add', $words, '<name> <address> <publicKey>');
        $peer = new RotationPeer($input->argument('name'), \rtrim($input->argument('address'), '/'), \strtolower($input->argument('publicKey')));
        $keys = $this->keys($terminal);
        if ($peer->name === $keys->name()) {
            throw new InvalidArgumentException('This is the name of this application. Every application needs its own.');
        }

        $keys->configure(static fn(): array => [RotationKeys::PEERS => RotationPeer::writeList([...$keys->peers(), $peer->name => $peer])]);
        $terminal->success("Added {$peer->name}. When both applications have each other on the list, check them with keys:test in the coordinator.");

        return 0;
    }

    /**
     * @param list<string> $words
     */
    private function removePeer(array $words, Terminal $terminal): int
    {
        $name = CommandInput::read('keys:peer:remove', $words, '<name>')->argument('name');
        $keys = $this->keys($terminal);
        if (!isset($keys->peers()[$name])) {
            throw new InvalidArgumentException("There is no application {$name} on the list.");
        }

        $keys->configure(static fn(): array => [RotationKeys::PEERS => RotationPeer::writeList(\array_diff_key($keys->peers(), [$name => true]))]);
        $terminal->success("Removed {$name}. It still has the current keys, so change them now: keys:rotate");

        return 0;
    }

    /**
     * @param list<string> $words
     */
    private function rotate(array $words, Terminal $terminal): int
    {
        CommandInput::read('keys:rotate', $words);
        $this->assertCoordinator($terminal);
        $coordinator = $this->module->coordinator($terminal->projectRoot(), $terminal->info(...));
        $pauses = self::PAUSES_SECONDS;
        while (true) {
            try {
                $names = $coordinator->rotate();
                break;
            } catch (RuntimeException $e) {
                $terminal->logger()->error('Changing keys failed: ' . $e->getMessage());
                $terminal->error($e->getMessage());
                $pause = \array_shift($pauses);
                // Without an unfinished change the previous keys are in use, so the next run is soon enough.
                if ($pause === null || $this->keys($terminal)->state()[1] === RotationStage::Idle) {
                    return 1;
                }
                $terminal->info("Trying again in {$pause} s.");
                \sleep($pause);
            }
        }

        $terminal->logger()->info('Keys were changed and tested.', ['keys' => \implode(', ', $names)]);
        $terminal->success('Changed and tested: ' . \implode(', ', $names) . '.');

        return 0;
    }

    /**
     * @param list<string> $words
     */
    private function test(array $words, Terminal $terminal): int
    {
        CommandInput::read('keys:test', $words);
        $this->assertCoordinator($terminal);
        $results = $this->module->coordinator($terminal->projectRoot(), $terminal->info(...))->test();
        $rows = [];
        $isCorrect = $results !== [];
        foreach ($results as $name => $result) {
            if (\is_string($result)) {
                $rows[] = [$name, '-', CommandInput::clean($result)];
                $isCorrect = false;
                continue;
            }
            foreach ($result as $key => $isSame) {
                $rows[] = [$name, $key, $isSame ? 'the same' : 'DIFFERENT, run keys:rotate'];
                $isCorrect = $isCorrect && $isSame;
            }
            if ($result === []) {
                $rows[] = [$name, '-', 'answers, no common keys yet, run keys:rotate'];
                $isCorrect = false;
            }
        }
        $rows === [] ? $terminal->warn('No application is on the list.') : $terminal->table(['Application', 'Key', 'Result'], $rows);

        return $isCorrect ? 0 : 1;
    }

    /**
     * @param list<string> $words
     */
    private function status(array $words, Terminal $terminal): int
    {
        CommandInput::read('keys:status', $words);
        $this->loadConfig($terminal);
        $settings = KeyRotation::settings();
        $keys = $this->keys($terminal);
        $memory = new RotationMemory($terminal->projectRoot())->read();
        $time = static fn(mixed $value): string => \is_int($value) ? \date('Y-m-d H:i:s', $value) : 'never';

        $terminal->table(['Property', 'Value'], [
            ['Name', $keys->name() !== '' ? $keys->name() : 'not set, run keys:setup'],
            ['Role', $settings['isCoordinator'] ? 'coordinator' : 'member'],
            ['Applications', \implode(', ', \array_keys($keys->peers())) ?: 'none'],
            ['Keys', \implode(', ', $settings['names'])],
            ['Stage', $keys->state()[1]->value ?: 'no change in progress'],
            ['Last change', $time($memory['changedAt'] ?? null)],
            ...(isset($memory['error']) ? [['Last error', $time($memory['failedAt'] ?? null) . ' ' . CommandInput::clean(Settings::of($memory)->string('error'))]] : []),
        ]);

        return isset($memory['error']) ? 1 : 0;
    }

    /**
     * @param list<string> $words
     */
    private function schedule(array $words, Terminal $terminal): int
    {
        $input = CommandInput::read('keys:schedule', $words, '', ['every', 'off?']);
        $this->assertCoordinator($terminal);
        $scheduler = CronScheduler::fromConfig(pdo: $terminal->customPdo(), projectRoot: $terminal->projectRoot());
        if ($input->has('off')) {
            $scheduler->store()->deleteTask(self::TASK);
            $terminal->success('Keys are no longer changed by cron.');

            return 0;
        }

        $minutes = $input->number('every', 5, 525_600) ?? KeyRotation::settings()['intervalMinutes'];
        $scheduler->register(
            self::TASK,
            Duration::fromMinutes($minutes),
            'cli:keys:rotate',
            runAsync: false,
            timeoutSeconds: self::TASK_SECONDS,
            runImmediatelyOnNextTick: true,
        );
        $terminal->success("Keys will be changed every {$minutes} minutes, the first time at the next run of cron.php.");

        return 0;
    }

    private function keys(Terminal $terminal): RotationKeys
    {
        $this->loadConfig($terminal);

        return $this->module->keys($terminal->projectRoot());
    }

    private function assertCoordinator(Terminal $terminal): void
    {
        $this->loadConfig($terminal);
        if (!KeyRotation::settings()['isCoordinator']) {
            throw new InvalidArgumentException('Only the coordinator changes the keys. Set it with: keys:setup --coordinator');
        }
    }

    private function loadConfig(Terminal $terminal): void
    {
        if (!Config::isLoaded('rotation')) {
            Config::autoLoad($terminal->projectRoot(), true);
        }
    }
}
