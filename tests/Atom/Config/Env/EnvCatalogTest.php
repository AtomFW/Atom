<?php

declare(strict_types=1);

namespace Tests\Atom\Config\Env;

use Atom\Config\Env\EnvCatalog;
use Atom\Config\Env\EnvType;
use Atom\Config\Env\EnvUsageScanner;
use Atom\Config\Env\EnvDefinition;
use PhpToken;
use PHPUnit\Framework\TestCase;

final class EnvCatalogTest extends TestCase
{
    public function testFindsEveryWayOfReadingAVariableWithTypeAndDefault(): void
    {
        $found = $this->scan(<<<'PHP'
            <?php
            // env('ONLY_IN_COMMENT') is not used
            $a = (bool) env('SWITCH', false);
            $b = (int) \env('NUMBER', 1_000);
            $c = env('GUESSED_FROM_DEFAULT', 0.5);
            $d = EnvironmentVariables::getEnvironmentVariable('TEXT', 'abc');
            $e = $_ENV['SUPERGLOBAL'] ?? null;
            $f = env('COMPUTED', 'a' . 'b');
            $g = env('NEGATIVE', -5);
            $h = getenv('PATH_OF_PROCESS');
            $i = env($dynamic, 1);
            $j = "env('ONLY_IN_TEXT')";
            function env(string $key) {}
            PHP);

        self::assertSame(
            ['SWITCH', 'NUMBER', 'GUESSED_FROM_DEFAULT', 'TEXT', 'SUPERGLOBAL', 'COMPUTED', 'NEGATIVE'],
            \array_keys($found),
        );
        self::assertSame([EnvType::Boolean, false], [$found['SWITCH']->type, $found['SWITCH']->default]);
        self::assertSame([EnvType::Integer, 1000], [$found['NUMBER']->type, $found['NUMBER']->default]);
        self::assertSame([EnvType::Decimal, 0.5], [$found['GUESSED_FROM_DEFAULT']->type, $found['GUESSED_FROM_DEFAULT']->default]);
        self::assertSame([EnvType::Text, 'abc'], [$found['TEXT']->type, $found['TEXT']->default]);
        self::assertFalse($found['COMPUTED']->hasLiteralDefault);
        self::assertSame(-5, $found['NEGATIVE']->default);
        self::assertSame(['sample.php:3'], $found['SWITCH']->locations);
    }

    public function testConfigurationFilesGiveKeysAndDriverChoices(): void
    {
        $found = $this->scan(<<<'PHP'
            <?php
            return [
                'default' => env('CACHE_DRIVER', 'file'),
                'choices' => [
                    'file' => ['driver' => 'file', 'path' => env('CACHE_PATH')],
                    'redis' => ['driver' => 'redis', 'options' => ['ttl' => (int) env('CACHE_REDIS_TTL', 60)]],
                ],
            ];
            PHP, 'cache');

        self::assertSame(['file', 'redis'], $found['CACHE_DRIVER']->choices);
        self::assertSame(['cache.default'], $found['CACHE_DRIVER']->configPaths);
        self::assertSame(['cache.choices.redis.options.ttl'], $found['CACHE_REDIS_TTL']->configPaths);
        self::assertSame([], $found['CACHE_PATH']->choices);
    }

    public function testInstalledAtomKnowsItsOwnVariables(): void
    {
        $root = \dirname(__DIR__, 4);
        $catalog = new EnvCatalog($root);

        self::assertSame(EnvType::Boolean, $catalog->find('MCP_ENV_ON')?->type);
        self::assertContains('mcp.env.readOnly', $catalog->find('MCP_ENV_READ_ONLY')->configPaths ?? []);
        self::assertContains('redis', $catalog->find('CACHE_DRIVER')->choices ?? []);
        self::assertSame(['APP_LOCALE'], $catalog->suggest('APP_LOCAEL', 1));
        self::assertNull($catalog->find('PATH'));

        $places = \array_merge(...\array_map(static fn(EnvDefinition $d): array => $d->locations, \array_values($catalog->all())));
        self::assertSame([], \array_filter($places, static fn(string $place): bool => \preg_match('~(^|/)(vendor|tests)/~', $place) === 1));
    }

    /**
     * @return array<string, EnvDefinition>
     */
    private function scan(string $code, ?string $section = null): array
    {
        $found = new EnvUsageScanner('sample.php', $section)->scan(PhpToken::tokenize($code));

        return \array_combine(\array_map(static fn(EnvDefinition $d): string => $d->key, $found), $found);
    }
}
