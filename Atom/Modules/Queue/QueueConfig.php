<?php

declare(strict_types=1);

namespace Atom\Modules\Queue;

use Atom\Config\Settings;
use InvalidArgumentException;
use SensitiveParameter;
use Time\Duration;

/**
 * Immutable configuration DTO for QueueManager.
 */
final readonly class QueueConfig
{
    /** @var array<string, array{dsn: string, options?: array<string, mixed>}> */
    public array $drivers;

    /** @var array<string, array{message_class: string, expression: string, options?: array<string, mixed>}> */
    public array $scheduler;

    /** @var array{max_retries: int, delay_ms: int, multiplier: float} */
    public array $retryPolicy;

    /**
     * @param array<string, array{dsn: string, options?: array<string, mixed>}> $drivers
     * @param array<string, array{message_class: string, expression: string, options?: array<string, mixed>}> $scheduler
     * @param array{max_retries?: int, delay_ms?: int, multiplier?: float} $retryPolicy
     */
    public function __construct(
        array $drivers = [],
        array $scheduler = [],
        array $retryPolicy = ['max_retries' => 5, 'delay_ms' => 500, 'multiplier' => 2.0],
    ) {
        $this->drivers = $drivers;
        $this->scheduler = $scheduler;
        $this->retryPolicy = [
            'max_retries' => \clamp((int) ($retryPolicy['max_retries'] ?? 5), 0, 100),
            'delay_ms' => \clamp((int) ($retryPolicy['delay_ms'] ?? 500), 0, 3_600_000),
            'multiplier' => \max(1.0, (float) ($retryPolicy['multiplier'] ?? 2.0)),
        ];
    }

    /**
     * Creates the configuration from an array with the same names as the parameters of the constructor.
     *
     * @param array<string, mixed> $config
     * @throws InvalidArgumentException When there is a setting with an unknown name
     */
    public static function fromArray(#[SensitiveParameter] array $config): self
    {
        $unknown = \array_diff(\array_keys($config), ['drivers', 'scheduler', 'retryPolicy']);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown settings of the queue: ' . \implode(', ', $unknown) . '.');
        }

        $settings = Settings::of($config);
        $drivers = [];
        foreach ($settings->section('drivers')->all() as $name => $driver) {
            $driver = Settings::of($driver);
            $drivers[$name] = ['dsn' => $driver->string('dsn'), 'options' => $driver->section('options')->all()];
        }
        $scheduler = [];
        foreach ($settings->section('scheduler')->all() as $name => $entry) {
            $entry = Settings::of($entry);
            $scheduler[$name] = [
                'message_class' => $entry->string('message_class'),
                'expression' => $entry->string('expression'),
                'options' => $entry->section('options')->all(),
            ];
        }
        $retry = $settings->section('retryPolicy');

        return new self($drivers, $scheduler, [
            'max_retries' => $retry->int('max_retries', 5),
            'delay_ms' => $retry->int('delay_ms', 500),
            'multiplier' => $retry->float('multiplier', 2.0),
        ]);
    }

    public function baseRetryDelay(): Duration
    {
        return Duration::fromMilliseconds($this->retryPolicy['delay_ms']);
    }
}
