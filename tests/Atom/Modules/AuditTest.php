<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Atom;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\Modules\Audit\Audit;
use Atom\Modules\Audit\AuditCheckInterface;
use Atom\Modules\Audit\AuditContext;
use Atom\Modules\Audit\Check\FilesCheck;
use Atom\Modules\Audit\Finding;
use Atom\Modules\Audit\RenamedNames;
use Atom\Modules\Audit\Severity;
use Atom\Permission\PublicRoute;
use Atom\Terminal\Terminal;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Atom\Kernel\TestApplication;

final class AuditTest extends TestCase
{
    use TestApplication;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = \strtr(\dirname(__DIR__, 3), '\\', '/') . '/runtime/temp/audit_' . \bin2hex(\random_bytes(5));
        \mkdir($this->root, recursive: true);
    }

    protected function tearDown(): void
    {
        self::removeDirectory($this->root);
    }

    public function testFindsOldNamesInTheCodeOfTheProject(): void
    {
        $this->write('Atom/Modules/Mail/Mail.php', '<?php');
        $this->write('Atom/Router.php', '<?php');
        $this->write('app/Models/User.php', '<?php');
        $this->write('app/Controllers/ShopController.php', <<<'PHP'
            <?php
            namespace App\Controllers;
            use Atom\Component\Mail\Mail;
            use Atom\router;
            use App\Models\{User, Order};
            use App\Models\Missing as Other;
            // Atom\Images\Old stays only in a comment, as well as $app->shrink
            final class ShopController
            {
                public function cart(): void
                {
                    $this->app->dom->loadHtml('$app->logEvent');
                    \Atom\Atom::$app->updater()->status();
                    atom_exchange();
                    $this->atom_exchange();
                    $page->dom->text();
                }
            }
            PHP);
        $this->write('resources/Views/shop.runner.php', "<p>\n{{ \$app->shrink->on }} \$page->shrink\n</p>");

        self::assertSame([
            'app/Controllers/ShopController.php:3 Atom\Component\Mail\Mail does not exist. Write Atom\Modules\Mail\Mail instead.',
            'app/Controllers/ShopController.php:4 Atom\router is written with other letter case than its file, so Linux does not find it. Write Atom\Router instead.',
            'app/Controllers/ShopController.php:6 App\Models\Missing does not exist. Correct or remove this name.',
            'app/Controllers/ShopController.php:12 The application no longer has dom. Use atom_module(Dom::class)->html($html).',
            'app/Controllers/ShopController.php:13 The application no longer has updater(). Use atom_module(Updater::class)->manager().',
            'app/Controllers/ShopController.php:14 The function atom_exchange() no longer exists. Use atom_module(AtomExchange::class).',
            'resources/Views/shop.runner.php:2 The application no longer has shrink. Use atom_module(Shrink::class)->minifier().',
        ], $this->audit('outdated'));
    }

    public function testFindsOldSettingsAndDirectories(): void
    {
        $this->write('.env', "APP_NAME=Shop\nAPP_DOM=true\n");
        $this->write('config/app.php', "<?php return ['servers' => []];");
        $this->write('Atom/Cron/Cron.php', '<?php');
        $this->write('Atom/Modules/String/notes.txt', 'Written by a person');

        self::assertSame([
            '.env:2 APP_DOM is no longer read, so this setting does nothing. Write MODULE_DOM instead.',
            'config/app.php The section "servers" is no longer read. Move it to the section "servers" of config/cluster.php.',
            'Atom/Cron This directory was left by an older version of Atom and nothing uses it. Delete it.',
        ], $this->audit('outdated'));
        self::assertStringNotContainsString('APP_DOM', \implode("\n", $this->audit('env')));
    }

    public function testNewNamesReallyExist(): void
    {
        foreach (RenamedNames::CLASSES as $old => $new) {
            $path = \dirname(__DIR__, 3) . '/' . \strtr($new, '\\', '/');
            self::assertTrue(\str_ends_with($new, '\\') ? \is_dir($path) : \is_file("{$path}.php"), $new);
            self::assertFileDoesNotExist(\dirname(__DIR__, 3) . '/' . \strtr($old, '\\', '/') . '.php');
        }
    }

    public function testFindsBrokenConfiguration(): void
    {
        $this->write('config/app.php', "<?php\nreturn ['env' => ;");
        $this->write('config/cache.php', "<?php return ['default' => 'fast', 'choices' => ['file' => []]];");
        $this->write('config/auth.php', "<?php return ['default' => ['provider' => 'user', 'password' => 'admin'], 'provider' => ['user' => []], 'password' => []];");
        $this->write('config/mail.php', "<?php\nthrow new RuntimeException('Password: secret-value');");
        $this->write('config/uid.php', '<?php $a = 1;');

        $found = \implode("\n", $this->audit('config'));
        self::assertStringContainsString('config/app.php:2 PHP cannot read the file: syntax error', $found);
        self::assertStringContainsString('config/cache.php The default "fast" is not in the list of choices.', $found);
        self::assertStringContainsString('config/auth.php The default "admin" is not in the list of choices.', $found);
        self::assertStringNotContainsString('The default "user"', $found);
        self::assertStringContainsString('config/mail.php:2 Reading the file ends with RuntimeException.', $found);
        self::assertStringNotContainsString('secret-value', $found);
        self::assertStringContainsString('config/uid.php The file must return an array, but returns int.', $found);
        self::assertStringContainsString('config/session.php The file is missing, so the application does not start.', $found);
        self::assertStringContainsString('config/quick.php The file is missing, so the settings built into Atom are used.', $found);
    }

    public function testChecksOwnFilesOnlyWhenTheApplicationReadsThemAll(): void
    {
        $this->write('config/shop.php', '<?php $a = 1;');
        $this->write('config/app.php', '<?php return [];');
        self::assertStringNotContainsString('config/shop.php', \implode("\n", $this->audit('config')));

        $this->write('config/app.php', "<?php return ['autoLoadConfig' => true];");
        self::assertStringContainsString('config/shop.php The file must return an array, but returns int.', \implode("\n", $this->audit('config')));
    }

    public function testFindsCachedConfigurationOlderThanTheFiles(): void
    {
        foreach (\glob(\dirname(__DIR__, 3) . '/config/*.php') ?: [] as $file) {
            $this->write('config/' . \basename($file), "<?php return ['name' => 'one'];");
            $this->write('runtime/cache/config/' . \basename($file), "<?php return ['name' => 'one'];");
        }
        self::assertSame([], $this->audit('config'));

        $this->write('config/quick.php', "<?php return ['name' => 'two'];");
        self::assertSame([
            'runtime/cache/config The application still uses older settings than those in .env and config/. Files with differences: quick. Run: php atom.php config:clear',
        ], $this->audit('config'));
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $expected Places of the findings
     */
    #[DataProvider('securitySettings')]
    public function testFindsOpenDoors(array $files, array $expected): void
    {
        $this->write('config/app.php', "<?php return ['env' => 'production', 'uri' => 'https://shop.example', 'forceHttps' => true];");
        foreach ($files as $name => $values) {
            $this->write("config/{$name}.php", "<?php return [{$values}];");
        }
        $report = new Audit()->run(new AuditContext($this->root), ['security']);
        self::assertSame($expected, \array_map(static fn(Finding $finding): string => $finding->severity->value . ' ' . $finding->place, $report->all()));
        self::assertStringNotContainsString('abc123', (string) \json_encode($report->toArray()));
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>}>
     */
    public static function securitySettings(): iterable
    {
        yield 'everything set well' => [[], []];
        yield 'debugging in production' => [
            ['app' => "'debug' => true, 'uri' => 'https://shop.example', 'forceHttps' => true, 'security' => ['csrf' => ['on' => false], 'trustedProxies' => '0.0.0.0/0']"],
            ['error APP_DEBUG', 'error APP_SECURITY_CSRF', 'error APP_TRUSTED_PROXIES'],
        ];
        yield 'the same on the computer of a programmer' => [
            ['app' => "'env' => 'local', 'debug' => true, 'security' => ['csrf' => ['on' => false]]"],
            ['info APP_SECURITY_CSRF'],
        ];
        yield 'session' => [
            ['session' => "'secure' => false, 'httpOnly' => false, 'sameSite' => 'none'"],
            ['error SESSION_SECURE', 'warning SESSION_HTTP_ONLY'],
        ];
        yield 'agents without a key' => [
            [
                'mcp' => "'on' => true, 'auth' => ['on' => false, 'allowedIps' => '*'], 'permissions' => ['allowTerminalCommands' => true]",
                'modul' => "'enabled' => ['McpServer' => ['on' => true]]",
            ],
            ['error MCP_AUTH_ON', 'warning MCP_ALLOWED_IPS', 'warning MCP_ALLOW_TERMINAL'],
        ];
        yield 'agents when the module is off' => [['mcp' => "'on' => true, 'auth' => ['on' => false]"], []];
        yield 'keys and other websites' => [
            ['atpi' => "'cors' => ['allowOrigin' => '*', 'allowCredentials' => true], 'auth' => ['hmacSecret' => 'abc123']"],
            ['error ATPI_CORS_ORIGIN', 'warning ATPI_HMAC_SECRET'],
        ];
        yield 'ATPI open to every website' => [['atpi' => "'cors' => ['allowOrigin' => '*']"], ['info ATPI_CORS_ORIGIN']];
        yield 'ATPI for one website' => [['atpi' => "'cors' => ['allowOrigin' => 'https://a.example', 'allowCredentials' => true]"], []];
        yield 'database' => [
            ['database' => "'default' => 'mysql', 'choices' => ['mysql' => ['driver' => 'mysql', 'user' => 'root', 'password' => '']]"],
            ['error DB_PASSWORD', 'warning DB_USERNAME'],
        ];
        $guard = "'enabled' => ['AccessGuard' => ['on' => true]]";
        $website = "'env' => 'production', 'uri' => 'https://shop.example', 'forceHttps' => true";
        yield 'salts known from the code' => [
            [
                'modul' => $guard,
                'logger' => "'agentLog' => ['on' => true, 'salt' => 'atom-agent-telemetry']",
                'app' => "{$website}, 'security' => ['blocker' => ['fingerprintSalt' => 'atom-access-guard-fp-v1']]",
            ],
            ['warning LOG_AGENT_SALT', 'warning SECURITY_FINGERPRINT_SALT'],
        ];
        yield 'known salt of a log that is off' => [['logger' => "'agentLog' => ['on' => false, 'salt' => 'atom-agent-telemetry']"], []];
        yield 'short salt' => [['logger' => "'agentLog' => ['on' => true, 'salt' => 'abc123']"], ['warning LOG_AGENT_SALT']];
        yield 'drawn salts' => [['modul' => $guard, 'logger' => "'agentLog' => ['on' => true, 'salt' => '']"], []];
        yield 'drawn salts in a cluster' => [['modul' => $guard, 'cluster' => "'on' => true"], ['info SECURITY_FINGERPRINT_SALT']];
    }

    public function testComparesModulesWithTheirEntries(): void
    {
        $this->write('Atom/Modules/Mail/Mail.php', '<?php');
        $this->write('Atom/Modules/Queue/Queue.php', '<?php');
        $this->write('Atom/Modules/Contract/Module.php', '<?php');
        $this->write('config/modul.php', "<?php return ['enabled' => ['Mail' => ['on' => false], 'String' => ['on' => true]], 'required' => ['Mail']];");

        self::assertSame([
            'config/modul.php The module String is on, but it is not installed, so the application does not start. Remove its entry.',
            'config/modul.php The module Mail is required, but it is off, so the application does not start. Switch it on or remove it from "required".',
            'config/modul.php The module Queue has no entry, so it is off. Copy its entry from config/modul.php of this version of Atom.',
        ], $this->audit('modules'));
    }

    public function testFindsPrivateFilesOpenToEverybody(): void
    {
        foreach (['public/index.php', 'public/copy.sql', 'public/.env', 'public/.htaccess', 'storage/public/old.zip', '.htaccess', '.git/config'] as $file) {
            $this->write($file, '');
        }
        $this->write('.gitignore', "/vendor/\n");
        \mkdir($this->root . '/runtime');

        self::assertSame([
            'public/.env Anybody may download this from the website. Move it outside this directory.',
            'public/copy.sql Anybody may download this from the website. Move it outside this directory.',
            'storage/public/old.zip Anybody may download this from the website. Move it outside this directory.',
            '.gitignore Git does not ignore .env, so passwords may be sent with the code. Add the line .env to .gitignore.',
        ], $this->audit('files'));

        $this->write('.gitignore', "/vendor/\n.env\n");
        self::assertCount(3, $this->audit('files'));
    }

    public function testRightsToWriteOnAShareOfWindowsAreNotGuessed(): void
    {
        self::assertTrue(FilesCheck::isWindowsShare('//server/project/runtime', true));
        self::assertTrue(FilesCheck::isWindowsShare('\\\\server\\project', true));
        self::assertFalse(FilesCheck::isWindowsShare('C:/project/runtime', true));
        self::assertFalse(FilesCheck::isWindowsShare('//var/www/runtime', false));
    }

    public function testComparesInstalledLibrariesWithTheLockFile(): void
    {
        $composer = ['name' => 'a/b', 'require' => ['php' => '^8.6.0', 'x/one' => '^1.0']];
        $lock = ['content-hash' => \md5((string) \json_encode($composer)), 'packages' => [['name' => 'x/one', 'version' => '1.2.0'], ['name' => 'x/two', 'version' => '3.0']]];
        $this->write('composer.json', (string) \json_encode($composer));
        $this->write('composer.lock', (string) \json_encode($lock));
        $this->write('vendor/composer/installed.json', (string) \json_encode(['packages' => [
            ['name' => 'x/one', 'version' => '1.1.0', 'require' => ['ext-does-not-exist' => '*']],
        ]]));

        $found = \implode("\n", $this->audit('server'));
        self::assertStringContainsString('vendor Installed libraries differ from composer.lock: x/one, x/two (missing). Run: composer install', $found);
        self::assertStringContainsString('ext-does-not-exist The PHP extension does-not-exist is missing. Needed by: x/one.', $found);
        self::assertStringNotContainsString('composer.json was changed', $found);

        $this->write('composer.json', (string) \json_encode(['require' => ['php' => '^99.0']] + $composer));
        $found = \implode("\n", $this->audit('server'));
        self::assertStringContainsString('composer.json was changed, but composer.lock was not.', $found);
        self::assertStringContainsString('is too old; at least 99.0 is needed.', $found);
    }

    public function testShowsMissingMigrationsWithoutChangingTheDatabase(): void
    {
        $this->write('migrations/m0001_shop.sql', 'CREATE TABLE shop (id INT)');
        $this->write('Atom/Modules/Mail/Mail.php', '<?php');
        $this->write('Atom/Modules/Mail/migration/0001_letters.sql', 'CREATE TABLE letters (id INT)');
        $this->write('config/modul.php', "<?php return ['enabled' => ['Mail' => true]];");
        $database = new Database(new DateTime(), ['dsn' => 'sqlite::memory:']);

        $found = \implode("\n", $this->audit('services', static fn(): Database => $database));
        self::assertStringContainsString('migrations Migrations not applied: at0', $found);
        self::assertStringContainsString('migrations Migrations of modules not applied: Mail:0001_letters.', $found);
        self::assertSame(0, (int) $database->pdo->query('SELECT COUNT(*) FROM sqlite_master')->fetchColumn());
    }

    public function testDatabaseThatDoesNotAnswerIsAFindingWithoutDetails(): void
    {
        $found = $this->audit('services', static fn(): Database => throw new RuntimeException("Access denied for user 'shop'@'10.0.0.5'", 1045));
        self::assertCount(1, $found);
        self::assertStringContainsString('(RuntimeException, code 1045)', $found[0]);
        self::assertStringNotContainsString('shop', $found[0]);
    }

    public function testFindsRedisThatDoesNotAnswer(): void
    {
        $this->write('config/cache.php', "<?php return ['default' => 'redis', 'choices' => ['redis' => ['driver' => 'redis', 'host' => '127.0.0.1', 'port' => 1]]];");
        self::assertStringContainsString('Redis at 127.0.0.1:1 does not answer. It is chosen in: cache.', $this->audit('services')[0] ?? '');
    }

    public function testFindsMistakesInTemplates(): void
    {
        $this->write('resources/Views/home.runner.php', '@if($a) <p>');
        $this->write('resources/Views/home.php', '<p>');
        $found = $this->audit('views');
        self::assertCount(2, $found);
        self::assertStringContainsString('resources/Views/home.runner.php ', $found[0]);
        self::assertStringNotContainsString($this->root, $found[0]);
        self::assertStringContainsString('resources/Views/home.php This file is not used', $found[1]);
    }

    public function testShowsForgottenRoutesOfTheRunningApplication(): void
    {
        $app = $this->startApplication(null);
        $app->router->get('/open', static fn(): string => 'a');
        $app->router->get('/everybody', #[PublicRoute] static fn(): string => 'b');
        $app->router->get('/closed', static fn(): string => 'c', ['permission' => 'shop.read']);

        $report = new Audit()->run(new AuditContext($this->root, app: Atom::$app), ['routes']);
        self::assertSame(['GET /open'], \array_column(\array_map(static fn(Finding $finding): array => $finding->toArray(), $report->all()), 'place'));
    }

    public function testApplicationAddsItsOwnCheckAndOneBrokenCheckDoesNotStopTheRest(): void
    {
        $audit = new Audit();
        $audit->add(new class () implements AuditCheckInterface {
            public function area(): string
            {
                return 'shop';
            }

            public function check(AuditContext $context): iterable
            {
                yield Finding::info('Prices are old.');
                throw new RuntimeException('secret-value');
            }
        });
        $report = $audit->run(new AuditContext($this->root), ['shop']);
        self::assertSame([Severity::Error, Severity::Info], \array_column($report->all(), 'severity'));
        self::assertStringNotContainsString('secret-value', (string) \json_encode($report->toArray()));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('There is no area cars.');
        $audit->run(new AuditContext($this->root), ['cars']);
    }

    public function testCommandEndsWithOneOnlyWhenThereAreErrors(): void
    {
        $this->write('config/modul.php', "<?php return ['enabled' => ['Audit' => ['on' => true]]];");
        $this->write('resources/Views/home.runner.php', '<p>');
        $this->write('resources/Views/home.php', '<p>');
        $terminal = new Audit()->registerCommands(new Terminal(projectRoot: $this->root, colorsEnabled: false));

        self::assertSame(0, $terminal->run(['atom.php', 'audit', '--area=views']));
        self::assertStringContainsString('This file is not used', $terminal->getOutputBuffer());
        self::assertSame(1, $terminal->run(['atom.php', 'audit', '--area=views', '--strict']));

        $terminal->clearOutputBuffer();
        self::assertSame(0, $terminal->run(['atom.php', 'audit', '--area=views', '--level=error', '--json']));
        self::assertSame(['errors' => 0, 'warnings' => 0, 'infos' => 0, 'areas' => ['views' => []]], \json_decode(\trim($terminal->getOutputBuffer()), true));

        $this->write('resources/Views/home.runner.php', '@if($a)');
        self::assertSame(1, $terminal->run(['atom.php', 'audit', '--area=views']));
    }

    public function testCommandWorksInAProjectWithoutAnEntryOfTheModule(): void
    {
        $this->write('config/modul.php', "<?php return ['enabled' => ['String' => ['on' => true]]];");
        self::assertContains('audit', Terminal::forApplication($this->root)->getRegisteredCommands());

        $this->write('config/modul.php', "<?php return ['enabled' => ['Audit' => ['on' => false]]];");
        self::assertNotContains('audit', Terminal::forApplication($this->root)->getRegisteredCommands());
    }

    /**
     * @return list<string>
     */
    private function audit(string $area, ?\Closure $database = null): array
    {
        return \array_map(
            static fn(Finding $finding): string => \trim("{$finding->place} {$finding->message} {$finding->advice}"),
            new Audit()->run(new AuditContext($this->root, $database), [$area])->all(),
        );
    }

    private function write(string $file, string $text): void
    {
        $path = "{$this->root}/{$file}";
        if (!\is_dir(\dirname($path))) {
            \mkdir(\dirname($path), recursive: true);
        }
        \file_put_contents($path, $text);
    }
}
