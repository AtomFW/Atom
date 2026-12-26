<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Atom;
use Atom\DataBase\Database;
use Atom\DataBase\DbModel;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\Model;
use Atom\Modules\Translation\ContentTranslations;
use Atom\Modules\Translation\FrameworkText;
use Atom\Modules\Translation\HasTranslations;
use Atom\Modules\Translation\Translation;
use Atom\Modules\Translation\TranslationExchange;
use Atom\Modules\Translation\TranslationException;
use Atom\Modules\Translation\TranslationUsage;
use Atom\Modules\Translation\Translator;
use Atom\Terminal\Terminal;
use Closure;
use InvalidArgumentException;
use LogicException;
use Override;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Atom\Database\TestDatabases;
use Tests\Atom\Kernel\TestApplication;

/**
 * Content of the database, numbers and dates, texts of the framework, languages in addresses, and tools for translators.
 */
final class TranslationToolsTest extends TestCase
{
    use TestApplication;
    use TestDatabases;

    /**
     * @param array<string, mixed> $translation
     */
    private function open(array $translation = [], ?Database $database = null): Atom
    {
        $directory = $this->texts(['pl/cart.php' => "<?php return ['title' => 'Koszyk', 'items' => ['one' => '{count} rzecz', 'few' => '{count} rzeczy', 'many' => '{count} rzeczy', 'other' => '{count} rzeczy']];",
            'en/cart.php' => "<?php return ['title' => 'Cart'];"], keepExisting: true);

        return $this->startApplication($database, [
            'app' => ['locale' => 'pl', 'fallbackLocale' => 'en', 'debug' => false],
            'translation' => ['locales' => 'pl,en,de,pt-BR', 'directory' => $directory, 'missing' => 'fallback', ...$translation],
        ], ['Translation']);
    }

    /**
     * @param array<string, string> $files
     */
    private function texts(array $files, bool $keepExisting = false): string
    {
        if ($this->appDirectory === '') {
            $this->appDirectory = \str_replace('\\', '/', \dirname(__DIR__, 3)) . '/runtime/temp/app_' . \bin2hex(\random_bytes(5));
        }
        foreach ($files as $name => $content) {
            $file = "{$this->appDirectory}/lang/{$name}";
            if ($keepExisting && \is_file($file)) {
                continue;
            }
            if (!\is_dir(\dirname($file))) {
                \mkdir(\dirname($file), recursive: true);
            }
            \file_put_contents($file, $content);
        }

        return $this->appDirectory . '/lang';
    }

    private function translator(): Translator
    {
        return Atom::$app->translator ?? throw new RuntimeException('No translator.');
    }

    private function products(string $driver): Database
    {
        $database = self::migratedDatabase($driver);
        $database->rawExecute('DELETE FROM ' . $database->quotedTable('content_translations'));
        $products = $database->quotedTable('test_products');
        $database->rawExecute("DROP TABLE IF EXISTS {$products}");
        $database->rawExecute("CREATE TABLE {$products} (id INTEGER PRIMARY KEY, name VARCHAR(100) NOT NULL, long_text VARCHAR(200) NOT NULL)");
        foreach ([1 => 'Krzesło', 2 => 'Stół', 3 => 'Lampa'] as $id => $name) {
            $database->insertRow('test_products', ['id' => $id, 'name' => $name, 'long_text' => "Opis: {$name}"]);
        }

        return $database;
    }

    #[DataProvider('databases')]
    public function testContentIsShownInTheLanguageOfTheVisitor(string $driver): void
    {
        $database = $this->products($driver);
        $this->open(database: $database);
        $translator = $this->translator();
        $contents = $translator->contents();
        $contents->save('test_products', 1, 'en', ['name' => 'Chair', 'long_text' => 'Description: chair']);
        $contents->save('test_products', 2, 'en', ['name' => 'Table']);
        $contents->save('test_products', 2, 'de', ['name' => 'Tisch']);
        $rows = $database->fetchRows('test_products', orderBy: 'id');
        $names = static fn(?string $locale): array => \array_column($contents->rows('test_products', $rows, ['name'], $locale), 'name');

        self::assertSame(['Krzesło', 'Stół', 'Lampa'], $names('pl'));
        self::assertSame(['Chair', 'Table', 'Lampa'], $names('en'));
        self::assertSame(['Chair', 'Tisch', 'Lampa'], $names('de'), 'English is used instead of a missing German text.');
        self::assertSame('Opis: Krzesło', $contents->rows('test_products', $rows, ['name'], 'en')[0]['long_text']);
        self::assertSame(['en' => ['name' => 'Table'], 'de' => ['name' => 'Tisch']], [...['en' => [], 'de' => []], ...$contents->of('test_products', 2)]);

        $contents->save('test_products', 2, 'en', ['name' => 'Desk']);
        $contents->save('test_products', 1, 'en', ['long_text' => null]);
        self::assertSame(['Chair', 'Desk', 'Lampa'], $names('en'));
        self::assertSame(['en' => ['name' => 'Chair']], $contents->of('test_products', 1));

        // The original changed, so the translation has to be checked.
        $database->updateRows('test_products', ['name' => 'Fotel'], ['id' => 1]);
        self::assertSame([
            ['id' => '1', 'field' => 'name', 'is_missing' => false],
            ['id' => '3', 'field' => 'name', 'is_missing' => true],
        ], \iterator_to_array($contents->toDo('test_products', ['name'], 'en'), false));
        self::assertSame(2, $contents->delete('test_products', 2));
        self::assertSame(['Chair', 'Stół', 'Lampa'], $names('en'));
    }

    public function testModelKeepsTheOriginalAndShowsTranslations(): void
    {
        $database = $this->products('sqlite');
        $app = $this->open(database: $database);
        $products = TranslatedProduct::findAll();
        self::assertCount(3, $products);
        $products[0]->saveTranslations('en', ['name' => 'Chair', 'long_text' => 'Nice']);
        $app->locale = 'en';
        TranslatedProduct::withTranslations($products);
        $database->rawExecute('DELETE FROM ' . $database->quotedTable('content_translations'));
        self::assertSame(['Chair', 'Stół', 'Lampa'], \array_map(static fn(TranslatedProduct $one): string => $one->translated('name'), $products), 'Read once for the whole list.');
        self::assertSame('Nice', $products[0]->translated('long_text'));
        self::assertSame(['Krzesło', 'Opis: Krzesło'], [$products[0]->name, $products[0]->translated('long_text', 'pl')]);
        $this->expectException(LogicException::class);
        $products[0]->translated('price');
    }

    /**
     * @return iterable<string, array{Closure(ContentTranslations): mixed}>
     */
    public static function wrongContents(): iterable
    {
        yield 'main language' => [static fn($contents) => $contents->save('test_products', 1, 'pl', ['name' => 'x'])];
        yield 'language outside the list' => [static fn($contents) => $contents->save('test_products', 1, 'fr', ['name' => 'x'])];
        yield 'missing row' => [static fn($contents) => $contents->save('test_products', 99, 'en', ['name' => 'x'])];
        yield 'dangerous column' => [static fn($contents) => $contents->save('test_products', 1, 'en', ['name" --' => 'x'])];
        yield 'dangerous table' => [static fn($contents) => \iterator_to_array($contents->toDo('a b', ['name'], 'en'))];
        yield 'broken text' => [static fn($contents) => $contents->save('test_products', 1, 'en', ['name' => "\xff"])];
    }

    /**
     * @param Closure(ContentTranslations): mixed $mistake
     */
    #[DataProvider('wrongContents')]
    public function testWrongContentIsRefused(Closure $mistake): void
    {
        $this->open(database: $this->products('sqlite'));
        $this->expectException(TranslationException::class);
        $mistake($this->translator()->contents());
    }

    public function testMissingTableOfContentIsExplained(): void
    {
        $this->open(database: Database::fromExistingPdo(new PDO('sqlite::memory:')));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('module:migrate Translation');
        $this->translator()->contents()->of('products', 1);
    }

    public function testLabelsOfOwnAllowedValuesComeFromTheDatabase(): void
    {
        $database = self::migratedDatabase('sqlite');
        $id = new \Atom\AllowedValue\AllowedValueWriter($database)->add('users.status_id', 'on_leave', 'Na urlopie');
        $this->open(['database' => true], $database);
        $this->translator()->contents()->save('allowed_values', $id, 'en', ['value_label' => 'On leave']);
        $list = \allowed('users.status_id');
        self::assertSame('On leave', $list->label('on_leave', 'en'));
        self::assertSame('Na urlopie', $list->label('on_leave', 'pl'));

        // Another value with the same number must not get this translation.
        $database->updateRows('allowed_values', ['value_label' => 'Zwolniony'], ['id' => $id]);
        Atom::$app->allowedValues?->forget();
        self::assertSame('Zwolniony', \allowed('users.status_id')->label('on_leave', 'en'));
    }

    #[RequiresPhpExtension('intl')]
    public function testNumbersAndDatesFollowTheLanguage(): void
    {
        $this->open(['timeZone' => 'Europe/Warsaw']);
        $clean = static fn(string $text): string => \str_replace(["\u{A0}", "\u{202F}"], ' ', $text);
        $pl = $this->translator()->format();
        $en = $this->translator()->format('en');

        self::assertSame(['12 345,5', '12,345.5'], [$clean($pl->number('12345.5')), $en->number(12345.5)]);
        self::assertSame(['1,00', '25%', '12,5%'], [$pl->number(1, 2), $clean($pl->percent(0.25)), $clean($pl->percent('0.125', 1))]);
        self::assertSame(['12 345,50 zł', '€12.00'], [$clean($pl->money('12345.50', 'PLN')), $en->money(12, 'EUR')]);
        self::assertSame(['31 grudnia 2026', 'December 31, 2026'], [$pl->date('2026-12-31', 'long'), $en->date('2026-12-31', 'long')]);
        // 23:30 UTC is already the next day in Warsaw.
        self::assertSame('1 stycznia 2027', $pl->date('2026-12-31 23:30:00', 'long'));
        self::assertSame('00:30', $pl->time(\gmmktime(23, 30, 0, 12, 31, 2026)));
        self::assertStringContainsString('00:30', $pl->dateTime(new \DateTimeImmutable('2026-12-31 23:30 UTC')));
        self::assertSame('jabłka, gruszki i śliwki', $pl->list(['jabłka', 'gruszki', 'śliwki']));

        // PHP works in UTC, but people see the time zone of the application.
        self::assertSame(\defined('ATOM_TIMEZONE') ? \ATOM_TIMEZONE : 'UTC', \Atom\Modules\Translation\LocaleFormat::zoneToShow(''));
        self::assertSame('Europe/Warsaw', $this->translator()->forScript(['cart'])['timeZone']);

        $now = 1_800_000_000;
        self::assertSame('przed chwilą', $pl->ago($now - 20, $now));
        self::assertSame('3 godziny temu', $pl->ago($now - 3 * 3600 - 5, $now));
        self::assertSame('za 5 dni', $pl->ago($now + 5 * 86_400, $now));
        self::assertSame('1 year ago', $en->ago($now - 400 * 86_400, $now));

        foreach ([
            static fn() => $pl->number('12,5'),
            static fn() => $pl->number(\NAN),
            static fn() => $pl->money(1, 'zł'),
            static fn() => $pl->date('tomorrow'),
            static fn() => $pl->date(''),
            static fn() => $pl->date('2026-12-31', 'huge'),
        ] as $mistake) {
            try {
                $mistake();
                self::fail('The mistake was not noticed.');
            } catch (InvalidArgumentException) {
            }
        }
    }

    public function testFrameworkSpeaksTheLanguageOfTheVisitor(): void
    {
        $app = $this->open();
        $form = new class extends Model {
            public string $email = '';
            public string $name = 'ab';

            #[Override]
            public function rules(): array
            {
                return ['email' => [self::RULE_REQUIRED], 'name' => [[self::RULE_MIN, 'min' => 3]]];
            }

            #[Override]
            public static function attributes(): array
            {
                return ['email', 'name'];
            }
        };
        self::assertFalse($form->validate());
        self::assertSame(['To pole jest wymagane', 'Minimalna liczba znaków: 3'], [$form->getFirstError('email'), $form->getFirstError('name')]);
        self::assertSame('Nie masz uprawnień do otwarcia tej strony', FrameworkText::ofException(new ForbiddenException()));
        self::assertSame('Tylko dla redakcji', FrameworkText::ofException(new ForbiddenException('Tylko dla redakcji')));
        $app->locale = 'en';
        self::assertSame('This field is required', $form->errorMessage(Model::RULE_REQUIRED));

        // The application may write its own.
        $this->texts(['en/atom.php' => "<?php return ['rule' => ['required' => 'Fill it in']];"]);
        $this->open();
        Atom::$app->locale = 'en';
        self::assertSame('Fill it in', $form->errorMessage(Model::RULE_REQUIRED));
        self::assertSame('This field must be a number', $form->errorMessage(Model::RULE_FLOAT));
        $app->translator = null;
        Atom::$app = $app;
        self::assertSame('This field is required', $form->errorMessage(Model::RULE_REQUIRED));
    }

    public function testErrorPageIsTranslated(): void
    {
        $app = $this->open();
        [$status, $content] = $this->send('GET', '/nowhere', headers: ['Accept-Language' => 'en']);
        self::assertSame(404, $status);
        self::assertStringContainsString('The page was not found', (string) $content);
        $app->router->get('/closed', static fn(): string => '', ['permission' => 'a.b']);
        self::assertStringContainsString('Nie masz uprawnień', (string) $this->send('GET', '/closed', headers: ['Accept-Language' => 'pl'])[1]);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function addresses(): iterable
    {
        yield 'main language' => ['/shop/cart', 200, 'pl Koszyk'];
        yield 'another one' => ['/shop/en/cart?page=2', 200, 'en Cart'];
        yield 'with a country' => ['/shop/pt-BR/cart', 200, 'pt-BR Cart'];
        yield 'beginning of the application' => ['/shop/en', 200, 'en home'];
        yield 'main language with a prefix' => ['/shop/pl/cart?page=2', 301, '/shop/cart?page=2'];
        yield 'another domain' => ['/shop/pl//evil.test/x', 301, '/shop/evil.test/x'];
        yield 'another domain with a backslash' => ['/shop/pl/\\evil.test', 301, '/shop/evil.test'];
        yield 'language outside the list' => ['/shop/fr/cart', 404, ''];
        yield 'outside the application' => ['/en/cart', 404, ''];
        yield 'twice' => ['/shop/en/en/cart', 404, ''];
    }

    #[DataProvider('addresses')]
    public function testLanguageIsAPartOfTheAddress(string $address, int $status, string $expected): void
    {
        $app = $this->open(['detect' => 'path,header', 'pathBase' => '/shop']);
        $app->router->get('/shop/cart', static fn(): string => $app->translator?->locale() . ' ' . \t('cart.title'));
        $app->router->get('/shop/', static fn(): string => $app->translator?->locale() . ' home');
        // The browser wants another language, but the address decides.
        [$found, $content, $response] = $this->send('GET', $address, headers: ['Accept-Language' => 'de']);
        self::assertSame($status, $found);
        if ($expected !== '') {
            self::assertSame($expected, $status === 301 ? $response->getHeader('Location') : $content);
        }
    }

    public function testProtectedRouteStaysProtectedUnderEveryLanguage(): void
    {
        $app = $this->open(['detect' => 'path']);
        $app->router->get('/admin', static fn(): string => 'secret', ['permission' => 'admin.panel']);
        $app->atpi->get('/data', static fn(): array => ['locale' => $app->translator?->locale()]);
        foreach (['/admin', '/en/admin', '/de/admin'] as $address) {
            self::assertSame(403, $this->send('GET', $address)[0]);
        }
        self::assertSame(['locale' => 'pl'], $this->send('GET', '/atpi/data')[1]);
        self::assertSame(200, $this->send('GET', '/en/atpi/data')[0]);
    }

    public function testAlternateTagsNameEveryLanguage(): void
    {
        $app = $this->open(['detect' => 'path', 'locales' => 'pl,en']);
        $app->router->get('/cart', static fn(): string => $app->headTag);
        $tags = (string) $this->send('GET', '/en/cart?a=1&b=%22%3E', headers: ['Host' => 'sklep.test'])[1];
        self::assertStringContainsString('hreflang="pl" href="http://sklep.test/cart?a=1&amp;b=%22%3E"', $tags);
        self::assertStringContainsString('hreflang="en" href="http://sklep.test/en/cart?a=1', $tags);
        self::assertStringContainsString('hreflang="x-default" href="http://sklep.test/cart?a=1', $tags);
        self::assertSame(['/en/cart?x=1#sum', '/cart', '/en'], [
            $app->translator?->url('/cart?x=1#sum'),
            $app->translator?->url('/cart', 'pl'),
            $app->translator?->url('/', 'en'),
        ]);

        $app = $this->open(['detect' => 'path', 'locales' => 'pl,en', 'pathBase' => '/shop']);
        $app->router->get('/outside', static fn(): string => $app->headTag);
        self::assertSame('', (string) $this->send('GET', '/outside')[1]);
        self::assertStringNotContainsString('hreflang', (string) $this->send('GET', '/shop/nowhere')[1]);

        $app = $this->open(['locales' => 'pl,en']);
        $app->request = Request::fromRequest('GET', '/cart', ['lang' => 'en', 'a' => '1'], headers: ['Host' => 'sklep.test']);
        self::assertSame('http://sklep.test/cart?a=1&lang=en', $app->translator?->alternates()['en']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function formats(): iterable
    {
        yield 'csv' => ['csv'];
        yield 'json' => ['json'];
    }

    #[DataProvider('formats')]
    public function testTranslatorGetsAndGivesBackAFile(string $format): void
    {
        $directory = $this->texts(['pl/shop.php' => "<?php\n\n// Sklep\n\nreturn ['sum' => 'Razem: {sum}', 'formula' => '=1+1', 'quote' => 'Mówi \"tak\"; i \\'nie\\'', 'deep' => ['one_more' => \"Dwie\\nlinie\"]];"]);
        $this->open();
        $exchange = new TranslationExchange($this->translator());
        $file = $exchange->export('en', $format);
        self::assertSame(['texts' => [], 'problems' => []], $exchange->read('en', $file), 'Nothing changed yet.');
        self::assertStringNotContainsString('atom.', $file);
        self::assertStringNotContainsString('cart.title', $exchange->export('en', $format, onlyMissing: true));

        // The translator fills in the empty column.
        if ($format === 'csv') {
            self::assertStringContainsString("\"'=1+1\"", $file, 'A spreadsheet must not run it.');
            $file = \strtr($file, [
                'shop.sum;;Razem: {sum};' => 'shop.sum;;Razem: {sum};Total: {sum}',
                "shop.formula;;\"'=1+1\";" => "shop.formula;;\"'=1+1\";\"'=2+2\"",
                'cart.items;one;{count} rzecz;' => 'cart.items;one;{count} rzecz;{count} thing',
                'cart.items;other;{count} rzeczy;' => 'cart.items;other;{count} rzeczy;{count} things',
                "linie\";" => "linie\";\"Two\r\nlines\"",
            ]);
        } else {
            $data = \json_decode($file, true);
            $data['texts']['shop.sum']['to'] = 'Total: {sum}';
            $data['texts']['shop.formula']['to'] = '=2+2';
            $data['texts']['cart.items']['to'] = ['one' => '{count} thing', 'other' => '{count} things'];
            $data['texts']['shop.deep.one_more']['to'] = "Two\nlines";
            $file = (string) \json_encode($data);
        }
        ['texts' => $texts, 'problems' => $problems] = $exchange->read('en', $file);
        self::assertSame([], $problems);
        \ksort($texts);
        self::assertSame([
            'cart.items' => ['one' => '{count} thing', 'other' => '{count} things'],
            'shop.deep.one_more' => "Two\nlines",
            'shop.formula' => '=2+2',
            'shop.sum' => 'Total: {sum}',
        ], $texts);

        self::assertCount(2, $exchange->write('en', $texts));
        $this->open();
        self::assertSame('2 things', $this->translator()->text('cart.items', ['count' => 2], 'en'));
        $read = require "{$directory}/en/shop.php";
        self::assertSame('=2+2', $read['formula']);
        self::assertSame("Two\nlines", $read['deep']['one_more']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenFiles(): iterable
    {
        yield 'unknown name in braces' => ["key,form,en\ncart.title,,Basket {name}\n", '{name}'];
        yield 'unknown key' => ["key,form,en\ncart.none,,X\n", 'cart.none'];
        yield 'missing form' => ["key,form,en\ncart.items,one,{count} thing\n", '"other" is required'];
        yield 'text instead of forms' => ["key,form,en\ncart.items,,things\n", 'needs forms'];
        yield 'code in a form' => ["key,form,en\ncart.items,x' => system(1),{count}\ncart.items,other,{count}\n", 'must be texts named'];
    }

    #[DataProvider('brokenFiles')]
    public function testMistakesOfTheTranslatorAreNamed(string $file, string $expected): void
    {
        $this->open();
        $read = new TranslationExchange($this->translator())->read('en', $file);
        self::assertSame([], $read['texts']);
        self::assertStringContainsString($expected, $read['problems'][0]);
    }

    public function testWrittenFileCannotContainCode(): void
    {
        $directory = $this->texts([]);
        $this->open();
        $evil = "'; system('x'); // \\' <?php \$x {\$y}";
        new TranslationExchange($this->translator())->write('en', ['cart.title' => $evil]);
        self::assertSame($evil, (require "{$directory}/en/cart.php")['title']);
    }

    public function testUsageOfTextsIsFoundInCode(): void
    {
        $this->open();
        $directory = $this->appDirectory . '/code';
        \mkdir($directory);
        \file_put_contents("{$directory}/a.php", <<<'PHP'
            <?php
            // t('comment.only')
            echo t('php.direct'), $app->translator->text('php.method', []), \t('php.absolute');
            $name = $isNew ? 'list.new' : 'list.old';
            echo t("status.{$name}"), t('kind.' . $name), $other->text('not.asked');
            echo quick('Hello {{t:php.template}}');
            ?>
            <h1>{{t:view.title}}</h1>
            PHP);
        \file_put_contents("{$directory}/b.js", "/* t('js.comment') */\nlang.t('js.direct', {a: 1}); lang.t(`js.kind.\${kind}`); lang.t('js.sum.' + kind); split('x.y');\n// t('js.line')\n");
        \file_put_contents("{$directory}/c.txt", "t('text.file')");
        $usage = new TranslationUsage($this->appDirectory . '/lang');
        $usage->readDirectory($directory);

        self::assertSame(
            ['js.direct', 'php.absolute', 'php.direct', 'php.method', 'php.template', 'view.title'],
            (static function (array $asked): array {
                \sort($asked);

                return $asked;
            })(\array_keys($usage->asked())),
        );
        self::assertStringEndsWith('b.js:2', $usage->asked()['js.direct']);
        foreach (['list.new', 'status.any', 'kind.any', 'js.kind.any', 'js.sum.any', 'not.asked'] as $used) {
            self::assertTrue($usage->isUsed($used), $used);
        }
        foreach (['comment.only', 'js.comment', 'js.line', 'text.file', 'other.key'] as $unused) {
            self::assertFalse($usage->isUsed($unused), $unused);
        }
    }

    public function testCommandsExportImportAndFindUntranslatedContent(): void
    {
        $database = $this->products('sqlite');
        $this->open();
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
        $file = $this->appDirectory . '/en.csv';
        self::assertSame(0, $run('translation:export', 'en', $file)[0]);
        \file_put_contents($file, \str_replace('Koszyk;Cart', 'Koszyk;Basket', (string) \file_get_contents($file)));
        self::assertStringContainsString('cart.title: Basket', $run('translation:import', 'en', $file, '--preview')[1]);
        self::assertSame('Cart', $this->translator()->text('cart.title', locale: 'en'));
        self::assertSame(0, $run('translation:import', 'en', $file)[0]);
        $this->open(['locales' => 'pl,en']);
        \file_put_contents($file, "key,form,en\ncart.title,,{oops}\n");
        self::assertSame(1, $run('translation:import', 'en', $file)[0]);
        self::assertSame([1, true], [
            $run('translation:content', 'test_products', 'name,long_text', 'en')[0],
            \str_contains($run('translation:content', 'test_products', 'name', 'en')[1], 'missing'),
        ]);
    }
}

final class TranslatedProduct extends DbModel
{
    use HasTranslations;

    public int $id = 0;
    public string $name = '';
    public string $longText = '';

    #[Override]
    public static function tableName(): string
    {
        return 'test_products';
    }

    #[Override]
    public static function primaryKey(): string
    {
        return 'id';
    }

    #[Override]
    public static function attributes(): array
    {
        return ['id', 'name', 'longText'];
    }

    #[Override]
    public function rules(): array
    {
        return [];
    }

    #[Override]
    public static function translatedFields(): array
    {
        return ['name', 'long_text'];
    }
}
