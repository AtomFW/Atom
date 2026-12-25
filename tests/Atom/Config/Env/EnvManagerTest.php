<?php

declare(strict_types=1);

namespace Tests\Atom\Config\Env;

use Atom\Config\Env\EnvAccessDeniedException;
use Atom\Config\Env\EnvManager;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class EnvManagerTest extends TestCase
{
    private const string OPEN = "MCP_ENV_ON=true\nMCP_ENV_READ_ONLY=false\n";
    private const string DATABASE = "DB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=shop\nDB_USERNAME=shop_user\nDB_PASSWORD='hidden value 1'\n";

    private string $root;

    /** @var array<string, string> Variables set by phpunit.xml, which would override the tested files */
    private array $processVariables = [];

    protected function setUp(): void
    {
        foreach (['DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $name) {
            $value = \getenv($name);
            if ($value !== false) {
                $this->processVariables[$name] = $value;
                \putenv($name);
            }
        }

        $this->root = \dirname(__DIR__, 4) . '/runtime/temp/env_manager_test_' . \bin2hex(\random_bytes(6));
        \mkdir($this->root . '/config', 0777, true);
        \file_put_contents($this->root . '/config/sample.php', <<<'PHP'
            <?php
            return [
                'locale' => env('APP_LOCALE', 'pl'),
                'zone' => env('APP_TO_TIMEZONE', 'Europe/Warsaw'),
                'name' => env('APP_NAME', 'Atom'),
                'shrink' => (bool) env('APP_SHRINK', false),
                'ttl' => (int) env('CACHE_DEFAULT_TTL', 3600),
                'debug' => (bool) env('APP_DEBUG', false),
                'cache' => ['default' => env('CACHE_DRIVER', 'file'), 'choices' => ['file' => [], 'redis' => []]],
                'db' => [env('DB_HOST'), env('DB_PORT'), env('DB_DATABASE'), env('DB_USERNAME'), env('DB_PASSWORD'), env('APP_NO_DB', false)],
                'mcp' => [env('MCP_ENV_ON', false), env('MCP_ENV_READ_ONLY', true), env('MCP_ENV_WRITABLE', ''), env('MCP_ENV_DENY', '')],
                'agents' => [env('MCP_ALLOW_CLASS_INVOCATION', false), env('MCP_AUTH_ON', true)],
            ];
            PHP);
    }

    protected function tearDown(): void
    {
        \putenv('APP_LOCALE');
        foreach ($this->processVariables as $name => $value) {
            \putenv("{$name}={$value}");
        }

        $tree = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($tree as $file) {
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir($this->root);
    }

    public function testReadsAndChangesOneVariableAndKeepsTheRest(): void
    {
        $env = $this->env(self::OPEN . self::DATABASE . "APP_LOCALE=pl # language\n");

        self::assertSame('pl', $env->get('APP_LOCALE')['value']);
        $change = $env->set('APP_LOCALE', 'en');

        self::assertSame([true, 'pl', 'en'], [$change['changed'], $change['previous'], $change['value']]);
        self::assertSame(self::OPEN . self::DATABASE . "APP_LOCALE=en # language\n", $this->content());
        self::assertSame('en', $env->get('APP_LOCALE')['value']);
        self::assertSame('read and write', $env->mode());
    }

    public function testNothingWorksUntilTheFileSwitchesTheModuleOn(): void
    {
        $env = $this->env("APP_LOCALE=pl\n", ['on' => true, 'readOnly' => false]);

        self::assertSame('off', $env->mode());
        foreach ([fn() => $env->get('APP_LOCALE'), fn() => $env->set('APP_LOCALE', 'en'), $env->list(...), $env->assertEnabled(...)] as $call) {
            self::assertStringContainsString('MCP_ENV_ON=true', $this->refusal($call));
        }
        self::assertSame("APP_LOCALE=pl\n", $this->content());
    }

    public function testProcessVariableCannotOpenTheModule(): void
    {
        \putenv('MCP_ENV_ON=true');
        $_ENV['MCP_ENV_ON'] = 'true';
        try {
            self::assertSame('off', $this->env("APP_LOCALE=pl\n")->mode());
        } finally {
            \putenv('MCP_ENV_ON');
            unset($_ENV['MCP_ENV_ON']);
        }
    }

    public function testReadOnlyModeRefusesEveryChange(): void
    {
        $env = $this->env("MCP_ENV_ON=true\nAPP_LOCALE=pl\n");

        self::assertSame('read-only', $env->mode());
        self::assertSame('pl', $env->get('APP_LOCALE')['value']);
        self::assertStringContainsString('read-only mode', $this->refusal(fn() => $env->set('APP_LOCALE', 'en')));

        $env = $this->env(self::OPEN . "APP_LOCALE=pl\n", ['readOnly' => true]);
        self::assertStringContainsString('config/mcp.php', $this->refusal(fn() => $env->set('APP_LOCALE', 'en')));
        self::assertStringContainsString('APP_LOCALE=pl', $this->content());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedVariables(): iterable
    {
        yield 'password' => ['DB_PASSWORD', 'password, token or key'];
        yield 'user name' => ['DB_USERNAME', 'user name'];
        yield 'database name' => ['DB_DATABASE', 'which database'];
        yield 'not used by the code' => ['CUSTOM_NOTE', 'no PHP file'];
    }

    #[DataProvider('refusedVariables')]
    public function testSensitiveVariablesAreNeitherReadNorChanged(string $key, string $reason): void
    {
        $content = self::OPEN . self::DATABASE . "CUSTOM_NOTE=hidden-note-1\n";
        $env = $this->env($content);

        self::assertStringContainsString($reason, $this->refusal(fn() => $env->get($key)));
        self::assertStringContainsString($reason, $this->refusal(fn() => $env->set($key, 'new-value-1')));
        self::assertSame($content, $this->content());

        $journal = $this->journal();
        self::assertCount(2, $journal);
        self::assertSame(['get', 'set'], \array_column($journal, 'action'));
        self::assertStringNotContainsString('new-value-1', \json_encode($journal) ?: '');
    }

    public function testAddressesAndSecuritySwitchesCanOnlyBeRead(): void
    {
        $env = $this->env(self::OPEN . self::DATABASE . "APP_DEBUG=false\n");

        self::assertSame('127.0.0.1', $env->get('DB_HOST')['value']);
        foreach (['DB_HOST' => '10.0.0.1', 'APP_DEBUG' => 'true', 'MCP_ENV_READ_ONLY' => 'false', 'MCP_ENV_DENY' => ''] as $key => $value) {
            self::assertStringContainsString('refused', $this->refusal(fn() => $env->set($key, $value)));
        }
    }

    public function testValueThatLooksLikeASecretIsRefusedUnderAnyName(): void
    {
        $secret = 'q7Zt2Lm9Xc4Vb8Nk1Ws5';
        $env = $this->env(self::OPEN . "APP_NAME={$secret}\n");

        foreach ([fn() => $env->get('APP_NAME'), fn() => $env->set('APP_NAME', 'Shop'), fn() => $env->set('APP_LOCALE', $secret)] as $call) {
            self::assertStringNotContainsString($secret, $this->refusal($call));
        }
        self::assertStringNotContainsString($secret, \json_encode($this->journal()) ?: '');
    }

    /**
     * @return iterable<string, array{string, string|int|float|bool, string}>
     */
    public static function unacceptableValues(): iterable
    {
        yield 'another line' => ['APP_NAME', "Shop\nMCP_ENV_READ_ONLY=false", 'single line'];
        yield 'reference to another variable' => ['APP_NAME', '${DB_PASSWORD}', 'must not contain'];
        yield 'configuration placeholder' => ['APP_NAME', '{{config:database.password}}', 'must not contain'];
        yield 'HTML' => ['APP_NAME', '<script>', 'must not contain'];
        yield 'too long' => ['APP_NAME', \str_repeat('ab ', 200), 'longer than'];
        yield 'word instead of a switch' => ['APP_SHRINK', 'off', 'true or false'];
        yield 'text instead of a number' => ['CACHE_DEFAULT_TTL', 'hour', 'whole number'];
        yield 'fraction instead of a whole number' => ['CACHE_DEFAULT_TTL', 1.5, 'whole number'];
        yield 'driver that does not exist' => ['CACHE_DRIVER', 'memcached', 'file, redis'];
        yield 'unknown time zone' => ['APP_TO_TIMEZONE', 'Europe/Nowhere', 'time zone'];
        yield 'not a language' => ['APP_LOCALE', 'polish!', 'language code'];
    }

    #[DataProvider('unacceptableValues')]
    public function testValueMustFitTheSetting(string $key, string|int|float|bool $value, string $reason): void
    {
        $env = $this->env(self::OPEN);

        try {
            $env->set($key, $value);
            self::fail('The value should have been rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
        }
        self::assertSame(self::OPEN, $this->content());
    }

    public function testNativeTypesAreWrittenInTheFormAtomUnderstands(): void
    {
        $env = $this->env(self::OPEN);
        $env->set('APP_SHRINK', true);
        $env->set('CACHE_DEFAULT_TTL', 60);
        $env->set('CACHE_DRIVER', 'redis');

        self::assertSame(self::OPEN . "APP_SHRINK=true\nCACHE_DEFAULT_TTL=60\nCACHE_DRIVER=redis\n", $this->content());
    }

    public function testOwnerListsNarrowWhatMayBeUsed(): void
    {
        $env = $this->env(self::OPEN . "MCP_ENV_WRITABLE=CACHE_*\nMCP_ENV_DENY=APP_NAME\nAPP_NAME=Shop\n");

        self::assertStringContainsString('MCP_ENV_DENY', $this->refusal(fn() => $env->get('APP_NAME')));
        self::assertStringContainsString('MCP_ENV_WRITABLE', $this->refusal(fn() => $env->set('APP_LOCALE', 'en')));
        self::assertTrue($env->set('CACHE_DRIVER', 'redis')['changed']);
    }

    public function testEveryChangeAndRefusalIsJournaled(): void
    {
        $env = $this->env(self::OPEN . "APP_LOCALE=pl\n");
        $env->set('APP_LOCALE', 'en');
        self::assertFalse($env->set('APP_LOCALE', 'en')['changed']);

        $journal = $this->journal();
        self::assertCount(1, $journal, 'Setting the same value again changes nothing.');
        self::assertSame(['test', 'set', 'APP_LOCALE', 'pl', 'en'], \array_map(
            static fn(string $field): mixed => $journal[0][$field],
            ['source', 'action', 'key', 'from', 'to'],
        ));
    }

    public function testChangeWaitsForTheLockAndGivesUp(): void
    {
        $env = $this->env(self::OPEN);
        \mkdir($this->root . '/runtime/temp', 0777, true);
        $other = \fopen($this->root . '/runtime/temp/env.lock', 'c');
        self::assertIsResource($other);
        \flock($other, \LOCK_EX);

        try {
            $env->set('APP_LOCALE', 'en');
            self::fail('The file is locked by someone else.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('in progress', $e->getMessage());
        } finally {
            \fclose($other);
        }
        self::assertSame(self::OPEN, $this->content());
    }

    public function testListShowsNamesAndAccessButNoValues(): void
    {
        $rows = $this->env(self::OPEN . self::DATABASE . "APP_LOCALE=pl\n")->list();
        $access = \array_column($rows, 'access', 'key');

        self::assertSame(['denied', 'read-only', 'writable'], [$access['DB_PASSWORD'], $access['DB_HOST'], $access['APP_LOCALE']]);
        self::assertArrayNotHasKey('APP_SHRINK', $access);
        self::assertStringNotContainsString('hidden value 1', \json_encode($rows) ?: '');
        self::assertContains('APP_SHRINK', \array_column($this->env(self::OPEN)->list(all: true), 'key'));
    }

    public function testValidationFindsEveryKindOfMistakeWithoutShowingValues(): void
    {
        $report = $this->env(
            "APP_LOCAEL=hidden-1\nAPP_SHRINK=off\nCACHE_DEFAULT_TTL=\nCACHE_DRIVER=hidden-2\nAPP_NAME=a\nAPP_NAME=b\n"
            . "DB_HOST=x\nDB_PORT=1\nDB_DATABASE=x\nDB_USERNAME=x\n",
        )->validate();
        $messages = \array_column($report['issues'], 'message', 'key');

        self::assertFalse($report['valid']);
        self::assertSame([4, 2, 10], [$report['errors'], $report['warnings'], $report['variables']]);
        self::assertStringContainsString('Did you mean APP_LOCALE', $messages['APP_LOCAEL']);
        self::assertStringContainsString('true or false', $messages['APP_SHRINK']);
        self::assertStringContainsString('read as 0', $messages['CACHE_DEFAULT_TTL']);
        self::assertStringContainsString('file, redis', $messages['CACHE_DRIVER']);
        self::assertStringContainsString('defined again', $messages['APP_NAME']);
        self::assertStringContainsString('required', $messages['DB_PASSWORD']);
        self::assertStringNotContainsString('hidden', \json_encode($report) ?: '');
        self::assertSame([1, 2, 3, 4, 6, null], \array_column($report['issues'], 'line'));
    }

    public function testValidationWorksWhenAccessIsOffAndAcceptsACorrectFile(): void
    {
        $report = $this->env("APP_NO_DB=true\nAPP_LOCALE=pl\n")->validate();

        self::assertTrue($report['valid']);
        self::assertSame([], $report['issues']);
    }

    public function testUnreadableFileIsReportedWithTheLineOnly(): void
    {
        $report = $this->env("APP_NO_DB=true\nAPP_NAME=hidden words here\n")->validate();

        self::assertFalse($report['valid']);
        self::assertSame(['APP_NAME', 2], [$report['issues'][0]['key'], $report['issues'][0]['line']]);
        self::assertStringNotContainsString('hidden', \json_encode($report) ?: '');
    }

    public function testValidationWarnsAboutSettingsThatWeakenTheProtection(): void
    {
        $report = $this->env(self::OPEN . "APP_NO_DB=true\nMCP_ALLOW_CLASS_INVOCATION=true\nMCP_AUTH_ON=false\n")->validate();

        self::assertTrue($report['valid']);
        self::assertSame(['MCP_ALLOW_CLASS_INVOCATION', 'MCP_AUTH_ON'], \array_column($report['issues'], 'key'));
    }

    public function testSingleVariableIsLookedUpInThePhpFiles(): void
    {
        $env = $this->env("APP_NO_DB=true\nCACHE_DRIVER=memcached\n");

        $known = $env->inspect('CACHE_DRIVER');
        self::assertSame([true, true, false], [$known['existsInCode'], $known['set'], $known['valid']]);
        self::assertSame(['config/sample.php:9'], $known['locations']);
        self::assertSame(['sample.cache.default'], $known['configPaths']);

        $unknown = $env->inspect('CACHE_DRIVRE');
        self::assertSame([false, false, false], [$unknown['existsInCode'], $unknown['set'], $unknown['valid']]);
        self::assertSame(['CACHE_DRIVER'], $unknown['similar']);
    }

    public function testNotesTellWhyTheRunningApplicationMayUseAnotherValue(): void
    {
        \putenv('APP_LOCALE=de');
        \mkdir($this->root . '/runtime/cache/config', 0777, true);
        \file_put_contents($this->root . '/runtime/cache/config/database.php', '<?php return [];');

        $notes = \implode(' ', $this->env(self::OPEN . "APP_LOCALE=pl\n")->get('APP_LOCALE')['notes']);
        self::assertStringContainsString('process variable', $notes);
        self::assertStringContainsString('config:clear', $notes);
    }

    public function testNameThatIsNotAVariableIsNotRepeated(): void
    {
        $env = $this->env(self::OPEN);

        foreach (['', 'A B', "APP_NAME\nX", 'APP_NAME=hidden', '../.env', \str_repeat('A', 101)] as $name) {
            try {
                $env->get($name);
                self::fail('The name should have been rejected.');
            } catch (InvalidArgumentException $e) {
                self::assertStringNotContainsString('hidden', $e->getMessage());
            }
        }
    }

    public function testShippedExampleIsCorrectForTheInstalledVersion(): void
    {
        $project = \dirname(__DIR__, 4);
        \copy($project . '/.env.example', $this->root . '/.env');
        \unlink($this->root . '/config/sample.php');
        foreach (\glob($project . '/config/*.php') ?: [] as $file) {
            \copy($file, $this->root . '/config/' . \basename($file));
        }

        $report = new EnvManager($this->root)->validate();
        $errors = \array_filter($report['issues'], static fn(array $issue): bool => $issue['severity'] === 'error');

        self::assertSame([], $errors, \json_encode($errors, \JSON_PRETTY_PRINT) ?: '');
        self::assertFalse(new EnvManager($this->root)->mode() !== 'off', 'The example must ship with the access switched off.');
    }

    /**
     * @param array<string, mixed> $restrictions
     */
    private function env(string $content, array $restrictions = []): EnvManager
    {
        \file_put_contents($this->root . '/.env', $content);

        return new EnvManager($this->root, $restrictions, 'test');
    }

    private function content(): string
    {
        return (string) \file_get_contents($this->root . '/.env');
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (EnvAccessDeniedException $e) {
            return $e->getMessage();
        }
        self::fail('The operation should have been refused.');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function journal(): array
    {
        $lines = \file($this->root . '/runtime/log/env_changes.log', \FILE_IGNORE_NEW_LINES) ?: [];

        return \array_map(static fn(string $line): array => (array) \json_decode($line, true, flags: \JSON_THROW_ON_ERROR), $lines);
    }
}
