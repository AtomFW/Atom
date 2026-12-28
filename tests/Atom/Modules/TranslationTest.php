<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Atom;
use Atom\Cache\MemoryCacheManager;
use Atom\Config\Config;
use Atom\DataBase\Database;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Log\T4LOG;
use Atom\Modules\Translation\Locale;
use Atom\Modules\Translation\PluralRules;
use Atom\Modules\Translation\Translation;
use Atom\Modules\Translation\TranslationCatalog;
use Atom\Modules\Translation\TranslationCommands;
use Atom\Modules\Translation\TranslationException;
use Atom\Modules\Translation\TranslationSettings;
use Atom\Modules\Translation\TranslationStore;
use Atom\Modules\Translation\TranslationText;
use Atom\Modules\Translation\Translator;
use Atom\Quick\Quick;
use Atom\Quick\QuickAtomData;
use Atom\Router;
use Atom\Terminal\Terminal;
use Atom\User\UserModel;
use InvalidArgumentException;
use LogicException;
use MessageFormatter;
use Override;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Tests\Atom\Database\TestDatabases;
use Tests\Atom\Kernel\CompleteApplication;

/**
 * Texts from files and from the database, the language of the visitor and texts for JavaScript.
 */
final class TranslationTest extends TestCase
{
    use TestDatabases;

    private string $directory;
    private ?Atom $previousApp = null;

    /** @var array<string, mixed> */
    private array $previousConfig = [];
    private string $previousRoot = '';

    protected function setUp(): void
    {
        $this->directory = \str_replace('\\', '/', \dirname(__DIR__, 3)) . '/runtime/temp/translation_' . \bin2hex(\random_bytes(4));
        $this->previousApp = isset(Atom::$app) ? Atom::$app : null;
        $this->previousConfig = (array) new ReflectionProperty(Config::class, 'from')->getValue();
        // Another test may have left an application without a database.
        /** @var Atom $app */
        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        Atom::$app = $app;
        $this->previousRoot = Atom::$ROOT_DIR;
        $this->write('pl/cart.php', "<?php return ['title' => 'Koszyk', 'only' => 'Tylko po polsku', 'hello' => 'Cześć, {name}!',"
            . " 'items' => ['one' => '{count} rzecz', 'few' => '{count} rzeczy', 'many' => '{count} rzeczy (wiele)', 'other' => '{count} rzeczy (ułamek)', '=0' => 'pusto'],"
            . " 'buttons' => ['pay' => 'Zapłać <b>teraz</b>']];");
        $this->write('en/cart.json', '{"title": "Cart", "hello": "Hello, {name}!", "items": {"one": "one thing", "other": "{count} things", "=0": "empty"},'
            . ' "buttons": {"pay": "Pay"}, "english": "Only English"}');
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(Config::class, 'from')->setValue(null, $this->previousConfig);
        if ($this->previousApp !== null) {
            Atom::$app = $this->previousApp;
        }
        Atom::$ROOT_DIR = $this->previousRoot;
        self::remove($this->directory);
    }

    public function testGivesTextsWithValuesAndForms(): void
    {
        $translator = $this->translator();
        self::assertSame('Koszyk', $translator->text('cart.title'));
        self::assertSame('Cart', $translator->text('cart.title', locale: 'en'));
        self::assertSame('Cześć, Ala {name}!', $translator->text('cart.hello', ['name' => 'Ala {name}']), 'A value is never searched for names.');
        self::assertSame('Zapłać <b>teraz</b>', $translator->text('cart.buttons.pay'));

        $forms = \array_map(static fn(int|float $count): string => $translator->text('cart.items', ['count' => $count]), [0, 1, 2, 5, 22, 12, 1.5, -1, 0.0]);
        self::assertSame(['pusto', '1 rzecz', '2 rzeczy', '5 rzeczy (wiele)', '22 rzeczy', '12 rzeczy (wiele)', '1.5 rzeczy (ułamek)', '-1 rzecz', 'pusto'], $forms);
        self::assertSame('one thing', $translator->text('cart.items', ['count' => 1], 'en'));
    }

    public function testMissingTextUsesOtherLanguageAndThenTheKey(): void
    {
        $translator = $this->translator(['missing' => 'fallback']);
        self::assertSame('Only English', $translator->text('cart.english'));
        self::assertSame('Tylko po polsku', $translator->text('cart.only', locale: 'en'));
        self::assertSame('cart.nothing', $translator->text('cart.nothing'));
        self::assertSame('cart.buttons', $translator->text('cart.buttons'));
        self::assertSame('Cześć, {name}!', $translator->text('cart.hello', ['name' => null]));
        self::assertTrue($translator->has('cart.english'));
        self::assertFalse($translator->has('cart.nothing'));
        self::assertFalse($translator->has('nothing'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, array<string, mixed>, bool}>
     */
    public static function missingTexts(): iterable
    {
        yield 'auto without debug' => [['missing' => 'auto'], 'cart.nothing', [], false];
        yield 'auto with debug' => [['missing' => 'auto', 'isDebug' => true], 'cart.nothing', [], true];
        yield 'auto with debug, in another language' => [['missing' => 'auto', 'isDebug' => true], 'cart.english', [], false];
        yield 'throw, in another language' => [['missing' => 'throw'], 'cart.english', [], true];
        yield 'missing value' => [['missing' => 'throw'], 'cart.hello', ['nam' => 'Ala'], true];
        yield 'missing count' => [['missing' => 'throw'], 'cart.items', [], true];
        yield 'count that is a text' => [['missing' => 'throw'], 'cart.items', ['count' => '3'], true];
        yield 'value that is a list' => [['missing' => 'fallback'], 'cart.hello', ['name' => ['Ala']], true];
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $values
     */
    #[DataProvider('missingTexts')]
    public function testSettingDecidesWhetherAMissingTextThrows(array $settings, string $key, array $values, bool $throws): void
    {
        if ($throws) {
            $this->expectException(TranslationException::class);
        }
        self::assertNotSame('', $this->translator($settings)->text($key, $values));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenFiles(): iterable
    {
        yield 'not an array' => ['bad.php', "<?php return 'text';"];
        yield 'broken JSON' => ['bad.json', '{"title": '];
        yield 'number' => ['bad.php', "<?php return ['title' => 5];"];
        yield 'dot in a key' => ['bad.php', "<?php return ['a.b' => 'x'];"];
        yield 'forms without other' => ['bad.php', "<?php return ['items' => ['one' => 'x']];"];
        yield 'form that is a list' => ['bad.php', "<?php return ['items' => ['one' => ['x'], 'other' => 'y']];"];
    }

    #[DataProvider('brokenFiles')]
    public function testMistakesInFilesNameTheFile(string $file, string $content): void
    {
        $this->write("pl/{$file}", $content);
        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage($file);
        $this->translator()->text('bad.title');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dangerousKeys(): iterable
    {
        foreach (['../secret.title', '..\\secret.title', 'pl/../../secret.title', "cart\0.title", '.title', 'cart.', '', 'C:.title'] as $key) {
            yield \var_export($key, true) => [$key];
        }
    }

    #[DataProvider('dangerousKeys')]
    public function testKeyNeverLeavesTheDirectory(string $key): void
    {
        $this->write('secret.php', "<?php return ['title' => 'SECRET'];");
        self::assertSame($key, $this->translator()->text($key));
        self::assertSame([], new TranslationCatalog([$this->directory . '/lang'])->group('..', 'secret'));
    }

    public function testCountryUsesTextsCommonForTheLanguage(): void
    {
        $this->write('pt/cart.php', "<?php return ['title' => 'Carrinho', 'hello' => 'Olá, {name}!'];");
        $this->write('pt-BR/cart.php', "<?php return ['hello' => 'Oi, {name}!'];");
        $translator = $this->translator(['locales' => ['pt_br'], 'missing' => 'throw']);
        self::assertSame(['Carrinho', 'Oi, Ana!'], [$translator->text('cart.title', locale: 'pt-BR'), $translator->text('cart.hello', ['name' => 'Ana'], 'pt-BR')]);
    }

    public function testModuleAddsTextsWithoutChangingTheOnesOfTheApplication(): void
    {
        $other = $this->directory . '/module';
        \mkdir($other . '/pl', recursive: true);
        \file_put_contents($other . '/pl/cart.php', "<?php return ['title' => 'Inny', 'extra' => 'Dodatek'];");
        $translator = $this->translator();
        self::assertFalse($translator->has('cart.extra'));
        $translator->catalog->addDirectory($other);
        self::assertSame(['Koszyk', 'Dodatek'], [$translator->text('cart.title'), $translator->text('cart.extra')]);
    }

    public function testUsingChangesTheLanguageOnlyForTheWork(): void
    {
        $translator = $this->translator();
        self::assertSame('Cart', $translator->using('en', static fn(): string => $translator->text('cart.title')));
        try {
            $translator->using('en', static fn(): never => throw new RuntimeException('x'));
        } catch (RuntimeException) {
            self::assertSame('pl', $translator->locale());
        }
        $this->expectException(InvalidArgumentException::class);
        $translator->setLocale('de');
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function acceptHeaders(): iterable
    {
        yield 'first' => ['en-US,en;q=0.9,pl;q=0.8', 'en'];
        yield 'heaviest' => ['en;q=0.3, pl;q=0.8', 'pl'];
        yield 'refused' => ['en;q=0, pt;q=0.1', 'pt-BR'];
        yield 'unknown' => ['de, fr;q=0.5', null];
        yield 'any' => ['*', null];
        yield 'empty' => ['', null];
        yield 'rubbish' => [';;,q=1,../../etc,' . "en\0", null];
        yield 'huge' => [\str_repeat('de,', 100_000) . 'en', null];
        yield 'case' => ['EN-gb', 'en'];
    }

    #[DataProvider('acceptHeaders')]
    public function testReadsLanguagesOfTheBrowser(string $header, ?string $expected): void
    {
        self::assertSame($expected, Locale::fromHeader($header, ['pl', 'en', 'pt-BR']));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function visitors(): iterable
    {
        yield 'nothing known' => [[], 'pl'];
        yield 'browser' => [['headers' => ['Accept-Language' => 'en']], 'en'];
        yield 'address' => [['query' => ['lang' => 'en'], 'cookies' => ['atom_lang' => 'pl']], 'en'];
        yield 'cookie before the browser' => [['cookies' => ['atom_lang' => 'en'], 'headers' => ['Accept-Language' => 'pl']], 'en'];
        yield 'language that is not on the list' => [['query' => ['lang' => 'de'], 'cookies' => ['atom_lang' => '../../x']], 'pl'];
        yield 'list in the address' => [['query' => ['lang' => ['en']]], 'pl'];
        yield 'account before the browser' => [['user' => 'en', 'headers' => ['Accept-Language' => 'pl']], 'en'];
    }

    /**
     * @param array<string, mixed> $visitor
     */
    #[DataProvider('visitors')]
    public function testRecognizesTheLanguageOfTheVisitor(array $visitor, string $expected): void
    {
        $app = $this->application();
        $app->router->get('/', static fn(Request $request): string => \t('cart.title') . '|' . $app->translator?->locale() . '|' . $request->getLocale());
        if (isset($visitor['user'])) {
            $app->user = new TranslationTestUser($visitor['user']);
        }
        $response = Response::createIsolated();
        $content = $app->handle(Request::fromRequest(
            'GET',
            '/',
            query: $visitor['query'] ?? [],
            headers: $visitor['headers'] ?? [],
            cookies: $visitor['cookies'] ?? [],
        ), $response);

        self::assertSame(($expected === 'en' ? 'Cart' : 'Koszyk') . "|{$expected}|{$expected}", $content);
        self::assertSame($expected, $response->getHeader('Content-Language'));
        self::assertSame(isset($visitor['query']['lang']) && $expected === 'en', $response->getHeader('Vary') === null);
    }

    public function testNextVisitorDoesNotGetTheLanguageOfThePreviousOne(): void
    {
        $app = $this->application();
        $app->router->get('/', static fn(): string => \t('cart.title'));
        $ask = static fn(string $language): mixed => $app->handle(Request::fromRequest('GET', '/', headers: ['Accept-Language' => $language]), Response::createIsolated());
        self::assertSame(['Cart', 'Koszyk', 'Cart'], [$ask('en'), $ask('pl'), $ask('en')]);
    }

    public function testRememberedLanguageGoesToTheCookie(): void
    {
        $app = $this->application();
        $app->router->get('/', static function () use ($app): string {
            $app->translator?->remember('en');

            return \t('cart.title');
        });
        $response = Response::createIsolated();
        self::assertSame('Cart', $app->handle(Request::fromRequest('GET', '/'), $response));
        self::assertSame(['atom_lang', 'en', false], [$response->getCookies()[0]['name'], $response->getCookies()[0]['value'], $response->getCookies()[0]['secure']]);
    }

    public function testViewsUseTexts(): void
    {
        $app = $this->application();
        $quick = new Quick(new QuickAtomData());
        self::assertSame('<b>Zapłać &lt;b&gt;teraz&lt;/b&gt;</b> pl', $quick->render('<b>{{t:cart.buttons.pay}}</b> {{atom.language}}'));
        self::assertSame('<script>let x = "Koszyk";</script>', $quick->render('<script>let x = {{js:t:cart.title}};</script>'));
        self::assertSame('Brak', $quick->render('{{t:cart.nothing ?? "Brak"}}'));
        self::assertSame('cart.nothing', $quick->render('{{t:cart.nothing}}'));

        $app->translator = null;
        $this->expectExceptionMessage('MODULE_TRANSLATION');
        $quick->render('{{t:cart.title}}');
    }

    public function testScriptGetsOnlyPublicGroups(): void
    {
        $this->write('pl/secret.php', "<?php return ['plan' => 'Tajne'];");
        $app = $this->application(['scriptGroups' => 'cart']);
        $ask = static function (string $address, array $query = [], array $headers = []) use ($app): array {
            $response = Response::createIsolated();
            $content = $app->handle(Request::fromRequest('GET', $address, query: $query, headers: $headers), $response);

            return [$response->getStatusCode(), $content, $response];
        };

        [$status, $content, $response] = $ask('/_atom/lang/en');
        $data = \json_decode((string) $content, true);
        self::assertSame([200, 'en', 'Cart', 'Tylko po polsku', 'one thing'], [$status, $data['locale'], $data['texts']['cart.title'], $data['texts']['cart.only'], $data['texts']['cart.items']['one']]);
        $etag = (string) $response->getHeader('ETag');
        self::assertSame([304, ''], \array_slice($ask('/_atom/lang/en', headers: ['If-None-Match' => $etag]), 0, 2));
        self::assertSame(200, $ask('/_atom/lang/pl', headers: ['If-None-Match' => $etag])[0]);

        self::assertSame(404, $ask('/_atom/lang/en', ['groups' => 'cart,secret'])[0]);
        self::assertSame(404, $ask('/_atom/lang/de')[0]);
        self::assertSame(404, $ask('/_atom/lang/..')[0]);
        self::assertArrayHasKey('secret.plan', $app->translator?->forScript(['secret'])['texts'] ?? []);

        self::assertSame(404, $this->closedApplicationStatus());
    }

    #[DataProvider('databases')]
    public function testTextsChangedInTheDatabase(string $driver): void
    {
        $database = self::migratedDatabase($driver);
        $translator = $this->translator(store: new TranslationStore($database));
        $translator->change('pl', 'cart.title', 'Twój koszyk 🛒');
        $translator->change('pl', 'cart.title', 'Twój koszyk');
        $translator->change('en', 'cart.items', ['one' => 'a thing', 'other' => '{count} pieces']);
        self::assertSame('Twój koszyk', $translator->text('cart.title'));
        self::assertSame('Cart', $translator->text('cart.title', locale: 'en'));
        self::assertSame('4 pieces', $translator->text('cart.items', ['count' => 4], 'en'));
        self::assertSame('Twój koszyk', $translator->forScript(['cart'])['texts']['cart.title']);
        self::assertTrue($translator->reset('pl', 'cart.title'));
        self::assertFalse($translator->reset('pl', 'cart.title'));
        self::assertSame('Koszyk', $translator->text('cart.title'));
        $translator->reset('en', 'cart.items');
    }

    /**
     * @return iterable<string, array{string, string|array<string, string>, string}>
     */
    public static function wrongChanges(): iterable
    {
        yield 'text that does not exist' => ['cart.nothing', 'x', 'no text'];
        yield 'unknown name' => ['cart.hello', 'Cześć, {password}!', '{password}'];
        yield 'text instead of forms' => ['cart.items', 'x', 'needs forms'];
        yield 'forms instead of a text' => ['cart.title', ['other' => 'x'], 'without forms'];
        yield 'forms without other' => ['cart.items', ['one' => 'x'], 'other'];
        yield 'wrong encoding' => ['cart.title', "\xff", 'UTF-8'];
    }

    /**
     * @param string|array<string, string> $text
     */
    #[DataProvider('wrongChanges')]
    public function testWrongChangeIsRefused(string $key, string|array $text, string $message): void
    {
        $translator = $this->translator(store: new TranslationStore(self::migratedDatabase('sqlite')));
        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage($message);
        $translator->change('pl', $key, $text);
    }

    public function testCacheIsUsedAndClearedAfterAChange(): void
    {
        $database = self::migratedDatabase('sqlite');
        $cache = new MemoryCacheManager();
        $store = new TranslationStore($database, $cache, 60);
        $translator = $this->translator(store: $store);
        self::assertSame('Koszyk', $translator->text('cart.title'));
        $database->insertRow('translations', ['locale' => 'pl', 'text_key' => 'cart.title', 'value' => '"Z boku"', 'updated_at' => 1]);
        self::assertSame('Koszyk', $translator->text('cart.title'));
        $translator->change('pl', 'cart.title', 'Nowy');
        self::assertSame('Nowy', $translator->text('cart.title'));
        $translator->reset('pl', 'cart.title');
    }

    public function testMissingTableAndMissingDatabaseAreExplained(): void
    {
        try {
            $this->translator()->change('pl', 'cart.title', 'x');
            self::fail('There is no database.');
        } catch (LogicException $e) {
            self::assertStringContainsString('TRANSLATION_DATABASE', $e->getMessage());
        }
        $store = new TranslationStore(Database::fromExistingPdo(new PDO('sqlite::memory:')));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('module:migrate Translation');
        $this->translator(store: $store)->text('cart.title');
    }

    #[RequiresPhpExtension('intl')]
    public function testOwnRulesOfNumbersAgreeWithIntl(): void
    {
        self::assertTrue(\class_exists(MessageFormatter::class));
        foreach (['pl', 'ru', 'uk', 'be', 'cs', 'sk', 'en', 'de', 'nl', 'sv', 'fi', 'et', 'no', 'nb', 'hu', 'bg', 'el', 'tr', 'ja', 'ko', 'zh', 'vi', 'th', 'id'] as $locale) {
            foreach ([...\range(0, 230), 1001, 1012, 1_000_000, 0.5, 1.5, 2.1, 22.5] as $number) {
                self::assertSame(PluralRules::category($locale, $number, true), PluralRules::category($locale, $number, false), "{$locale} {$number}");
            }
        }
        self::assertSame('many', PluralRules::category('ar', 11));
        $this->expectException(InvalidArgumentException::class);
        PluralRules::category('ar', 11, false);
    }

    public function testCheckFindsProblems(): void
    {
        $this->write('en/more.json', '{"a": "x", "b": {"other": "{count}"}, "c": "{first}"}');
        $this->write('pl/more.php', "<?php return ['a' => 'x', 'b' => ['one' => '', 'other' => ''], 'c' => '{last}'];");
        $problems = TranslationCommands::problems($this->translator());
        foreach (['en: "cart.only" is missing.', 'pl: "cart.english" is missing.', 'pl: "more.b" has no form for: few, many.', 'en: "more.b" has no form for: one.'] as $problem) {
            self::assertContains($problem, $problems);
        }
        self::assertCount(1, \array_filter($problems, static fn(string $problem): bool => \str_contains($problem, 'more.c')));
        self::assertCount(5, $problems, \implode("\n", $problems));
    }

    public function testCommands(): void
    {
        $this->configure(['database' => true]);
        Atom::$ROOT_DIR = $this->directory . '/';
        $database = self::migratedDatabase('sqlite');
        $pdo = $database->getNativeConnection();
        self::assertInstanceOf(PDO::class, $pdo);
        $run = static function (string ...$words) use ($pdo, $database): array {
            $terminal = new Translation()->registerCommands(new Terminal(colorsEnabled: false)->withPdo($pdo, $database->tablePrefix));
            \ob_start();
            try {
                $code = $terminal->run(['atom.php', ...$words]);
            } finally {
                \ob_end_clean();
            }

            return [$code, $terminal->getOutputBuffer()];
        };
        [$code, $text] = $run('translation:check');
        self::assertSame(1, $code);
        self::assertStringContainsString('"cart.only" is missing', $text);
        self::assertSame(0, $run('translation:set', 'en', 'cart.title', 'Basket')[0]);
        self::assertSame(0, $run('translation:set', 'en', 'cart.items', '{"one": "1", "other": "{count}"}')[0]);
        self::assertSame(['cart.items' => ['one' => '1', 'other' => '{count}'], 'cart.title' => 'Basket'], (static function () use ($database): array {
            $texts = new TranslationStore($database)->texts('en');
            \ksort($texts);

            return $texts;
        })());
        self::assertSame(0, $run('translation:reset', 'en', 'cart.title')[0]);
        self::assertSame(0, $run('translation:reset', 'en', 'cart.items')[0]);
        self::assertSame(1, $run('translation:reset', 'en', 'cart.items')[0]);
    }

    public function testTextsOfAtomAreComplete(): void
    {
        $settings = new TranslationSettings('pl', 'en', directory: \dirname(__DIR__, 3) . '/resources/lang');
        self::assertSame([], TranslationCommands::problems(new Translator($settings, new TranslationCatalog([$settings->directory]))));
    }

    public function testWrongSettingsAreExplained(): void
    {
        foreach ([['detect' => 'cokie'], ['missing' => 'ignore'], ['locales' => 'polski']] as $config) {
            try {
                TranslationSettings::fromConfig($config, [], '/x');
                self::fail(\json_encode($config, \JSON_THROW_ON_ERROR));
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        self::assertSame('/x/resources/lang', TranslationSettings::fromConfig([], [], '/x/')->directory);
        self::assertSame('C:/texts', TranslationSettings::fromConfig(['directory' => 'C:/texts/'], [], '/x/')->directory);
        self::assertSame([], TranslationText::placeholders('{} {1} { a }'));
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function translator(array $settings = [], ?TranslationStore $store = null): Translator
    {
        $all = new TranslationSettings(...['directory' => $this->directory . '/lang', ...$settings]);

        return new Translator($all, new TranslationCatalog([$all->directory]), $store);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configure(array $config): void
    {
        $loaded = new ReflectionProperty(Config::class, 'from');
        $loaded->setValue(null, [
            ...(array) $loaded->getValue(),
            'app' => ['locale' => 'pl', 'fallbackLocale' => 'en', 'debug' => false],
            'translation' => ['directory' => 'lang', 'locales' => 'pl,en', ...$config],
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function application(array $config = []): Atom
    {
        $this->configure($config);
        Atom::$ROOT_DIR = $this->directory . '/';
        /** @var Atom $app */
        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->log = new T4LOG(['logRootDir' => $this->directory . '/log/']);
        $app->router = new Router(Request::create(), Response::createIsolated());
        Atom::$app = CompleteApplication::of($app);
        new Translation()->boot($app);

        return $app;
    }

    private function closedApplicationStatus(): int
    {
        $response = Response::createIsolated();
        $this->application()->handle(Request::fromRequest('GET', '/_atom/lang/pl'), $response);

        return $response->getStatusCode();
    }

    private function write(string $file, string $content): void
    {
        $path = $this->directory . (\str_contains($file, '/') ? '/lang/' : '/') . $file;
        if (!\is_dir(\dirname($path))) {
            \mkdir(\dirname($path), recursive: true);
        }
        \file_put_contents($path, $content);
    }

    private static function remove(string $directory): void
    {
        foreach (\array_diff(\is_dir($directory) ? \scandir($directory) ?: [] : [], ['.', '..']) as $name) {
            $path = "{$directory}/{$name}";
            \is_dir($path) ? self::remove($path) : \unlink($path);
        }
        if (\is_dir($directory)) {
            \rmdir($directory);
        }
    }
}

final class TranslationTestUser extends UserModel
{
    public int $id = 5;

    public function __construct(public string $language) {}

    #[Override]
    public static function tableName(): string
    {
        return 'users';
    }

    #[Override]
    public function getDisplayName(): string
    {
        return 'Test';
    }
}
