<?php

declare(strict_types=1);

namespace Atom\Log;

use Atom\Config\Settings;

/**
 * Counts the same entry repeated by many requests, so the log gets it once together with the number of repetitions.
 *
 * The state is one small file shared by all processes. When it cannot be used, every entry counts as new.
 *
 * @phpstan-type Entry array{first: int, last: int, count: int, level: int, text: string}
 */
final class RepeatedEntries
{
    private const int MAX_ENTRIES = 100;
    private const int MAX_TEXT_BYTES = 300;

    /**
     * @param int $seconds How long the repetitions of one entry are only counted
     */
    public function __construct(
        private readonly string $path,
        private readonly int $seconds,
    ) {
    }

    /**
     * @return array{isNew: bool, finished: list<array{level: int, text: string}>} `finished` are summaries to write
     */
    public function register(string $key, int $level, string $text, ?int $now = null): array
    {
        $now ??= \time();
        $isNew = true;
        $finished = $this->change($now, static function (array $entries) use ($key, $level, $text, $now, &$isNew): array {
            if (isset($entries[$key])) {
                $isNew = false;
                $entries[$key]['count']++;
                $entries[$key]['last'] = $now;
            } elseif (\count($entries) < self::MAX_ENTRIES) {
                $entries[$key] = [
                    'first' => $now,
                    'last' => $now,
                    'count' => 0,
                    'level' => $level,
                    // The cut may split the last letter; `mb_strcut()` does not exist without the extension mbstring.
                    'text' => \mb_scrub(\substr($text, 0, self::MAX_TEXT_BYTES), 'UTF-8'),
                ];
            }

            return $entries;
        });

        return ['isNew' => $isNew, 'finished' => $finished];
    }

    /**
     * Returns summaries of entries whose time has passed. Cheap when there are none, so it may run in every request.
     *
     * @return list<array{level: int, text: string}>
     */
    public function finish(?int $now = null): array
    {
        $now ??= \time();
        \clearstatcache(true, $this->path);
        if (!\is_file($this->path) || \filesize($this->path) <= 2 || \filemtime($this->path) > $now - $this->seconds) {
            return [];
        }

        return $this->change($now, static fn(array $entries): array => $entries);
    }

    /**
     * @param callable(array<string, Entry>): array<string, Entry> $change
     * @return list<array{level: int, text: string}>
     */
    private function change(int $now, callable $change): array
    {
        $directory = \dirname($this->path);
        if (!\is_dir($directory) && !@\mkdir($directory, 0750, true) && !\is_dir($directory)) {
            return [];
        }

        $handle = @\fopen($this->path, 'c+b');
        if ($handle === false) {
            return [];
        }

        try {
            if (!\flock($handle, \LOCK_EX)) {
                return [];
            }

            $saved = \json_decode((string) \stream_get_contents($handle), true);
            $entries = [];
            $finished = [];
            foreach (Settings::of($saved)->all() as $key => $values) {
                $values = Settings::of($values);
                $entry = [
                    'first' => $values->int('first'),
                    'last' => $values->int('last'),
                    'count' => $values->int('count'),
                    'level' => $values->int('level'),
                    'text' => $values->string('text'),
                ];
                if ($now - $entry['first'] < $this->seconds) {
                    $entries[$key] = $entry;
                    continue;
                }
                if ($entry['count'] > 0) {
                    $finished[] = [
                        'level' => $entry['level'],
                        'text' => \sprintf(
                            'Repeated %d more time(s) from %s to %s: %s',
                            $entry['count'],
                            \date('H:i:s', $entry['first']),
                            \date('H:i:s', $entry['last']),
                            $entry['text'],
                        ),
                    ];
                }
            }

            $json = \json_encode($change($entries), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
            \ftruncate($handle, 0);
            \rewind($handle);
            \fwrite($handle, $json === false ? '[]' : $json);

            return $finished;
        } finally {
            \fclose($handle);
        }
    }
}
