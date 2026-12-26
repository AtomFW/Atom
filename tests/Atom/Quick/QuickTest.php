<?php

declare(strict_types=1);

namespace Tests\Atom\Quick;

use ArrayObject;
use Atom\Atom;
use Atom\Config\Config;
use Atom\Quick\Quick;
use Atom\Quick\QuickAtomData;
use Atom\Quick\QuickException;
use Atom\Support\DataRegistry;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

enum QuickTestStatus: string
{
    case Available = 'dostępny';
}

final class QuickTestProduct
{
    public string $name = 'Buty';
    public string $unset;
    public string $label { get => "{$this->name} 42"; }
    protected string $supplier = 'tajny dostawca';
    public int $calls = 0;

    public function isAvailable(): bool
    {
        return true;
    }

    public function getUnitPrice(): string
    {
        return '19,99 zł';
    }

    public function getDiscount(int $percent): int
    {
        return $percent;
    }

    public function delete(): void
    {
        ++$this->calls;
    }
}

final class QuickTest extends TestCase
{
    private ?Atom $previousApp = null;
    private mixed $previousConfig;

    protected function setUp(): void
    {
        $this->previousApp = isset(Atom::$app) ? Atom::$app : null;
        $this->previousConfig = self::configStore()->getValue();
        self::configStore()->setValue(null, ['app' => ['name' => 'Sklep', 'locale' => 'pl', 'uri' => 'https://sklep.example', 'debug' => true]]);
        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->data = new DataRegistry();
        Atom::$app = $app;
    }

    protected function tearDown(): void
    {
        self::configStore()->setValue(null, $this->previousConfig);
        if ($this->previousApp !== null) {
            Atom::$app = $this->previousApp;
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function keys(): iterable
    {
        yield 'number' => ['{{products.0.available}}', '5 szt.'];
        yield 'spaces' => ['{{  products.0.available  }}', '5 szt.'];
        yield 'first' => ['{{products.first.available}}', '5 szt.'];
        yield 'last' => ['{{products.last.available}}', 'brak'];
        yield 'count' => ['{{products.count}}', '2'];
        yield 'choice, first name works' => ['{{products.(first|0).available}}', '5 szt.'];
        yield 'choice, second name works' => ['{{products.(main|1).available}}', 'brak'];
        yield 'choice goes back when the rest of the key is missing' => ['{{products.(0|1).note}}', 'na zamówienie'];
        yield 'choice of the first name' => ['{{(offers|products).0.available}}', '5 szt.'];
        yield 'own element called first' => ['{{named.first}}', 'własny'];
        yield 'list with own numbers' => ['{{byId.first.name}}-{{byId.15}}', 'Buty-Torba'];
        yield 'name with spaces and Polish letters' => ['{{godziny otwarcia.piątek}}', '8–16'];
        yield 'whole key as one name' => ['{{page.title}}', 'Sklep'];
        yield 'property' => ['{{product.name}}', 'Buty'];
        yield 'computed property' => ['{{product.label}}', 'Buty 42'];
        yield 'is method' => ['{{product.available}}', 'true'];
        yield 'get method' => ['{{product.unit_price}}', '19,99 zł'];
        yield 'collection' => ['{{collection.first}}{{collection.1}}', 'ab'];
        yield 'function in the middle of a key' => ['{{lazy.0.name}}', 'z bazy'];
        yield 'null' => ['[{{nothing}}]', '[]'];
        yield 'zero' => ['{{zero}}', '0'];
        yield 'list' => ['{!!list!!}', '["ą",1]'];
        yield 'enum' => ['{{status}}', 'dostępny'];
        yield 'date' => ['{{day}}', '2026-12-26 10:30'];
        yield 'escaped' => ['{{html}} {!! html !!}', '&lt;b&gt; <b>'];
        yield 'text for a missing value' => ['{{products.9.available ?? "niedostępny"}}{{x ?? \'\'}}', 'niedostępny'];
        yield 'text is not used when there is a value' => ['{{products.0.available ?? "niedostępny"}}', '5 szt.'];
        yield 'JavaScript' => ['@{{name}} {{{icon}}} @{!! x !!}', '{{name}} {{{icon}}} {!! x !!}'];
        yield 'address' => ['biuro@{{domain}}', 'biuro@sklep.example'];
        yield 'code that is not a placeholder' => ["{{\n a }} {{}} { {x} }", "{{\n a }} {{}} { {x} }"];
        yield 'value that looks like a placeholder' => ['{{trap}}', '{{html}}'];
        yield 'Atom' => ['{{atom.name}} {{atom.locale}}', 'Sklep pl'];
        yield 'setting' => ['{{config:app.name}} {{config:name}}', 'Sklep Sklep'];
    }

    #[DataProvider('keys')]
    public function testKeyIsReplacedWithText(string $text, string $expected): void
    {
        self::assertSame($expected, new Quick()->render($text, self::values()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'element' => ['{{products.3.available}}', '{{products.3.available}} cannot be filled in: "products" has no "3". It has: 0, 1.'];
        yield 'name' => ['{{products.0.price}}', '"products.0" has no "price". It has: available.'];
        yield 'empty list' => ['{{empty.first.name}}', '"empty" is empty, so it has no "first".'];
        yield 'choice' => ['{{products.(5|1).price}}', '"products.(5|1)" has no "price". It has: available, note.'];
        yield 'whole key' => ['{{poducts.0.name}}', 'no value was given under this key. Given: products, '];
        yield 'text is not a list' => ['{{products.0.available.x}}', '"products.0.available" is a text, so it has no "x".'];
        yield 'null is not a list' => ['{{nothing.name}}', '"nothing" is null, so it has no "name".'];
        yield 'protected property' => ['{{product.supplier}}', 'without a public "supplier"'];
        yield 'property without a value' => ['{{product.unset}}', '"unset" of "product" was not set yet.'];
        yield 'other method' => ['{{product.delete}}', 'without a public "delete"'];
        yield 'method that needs data' => ['{{product.discount}}', 'without a public "discount"'];
        yield 'object' => ['{{product}}', 'which cannot be shown as text. Choose one of its properties.'];
        yield 'not a key' => ['{{products..name}}', '"products..name" is not a correct key.'];
        yield 'method call' => ['{{product.getName()}}', 'is not a correct key.'];
        yield 'text without quotes' => ['{{x ?? brak}}', 'must be in quotes'];
        yield 'unknown data of Atom' => ['{{atom.password}}', 'Atom has no "password". It has: name, '];
        yield 'data of Atom that is not allowed' => ['{{atom.user.name ?? "Gość"}}', '"user.name" is not allowed. Add it to "atom" in config/quick.php'];
        yield 'setting that is not allowed' => ['{{config:app.debug ?? ""}}', 'the setting "app.debug" is not allowed. Add it to "config" in config/quick.php'];
        yield 'advice' => ['{{x}}', 'When the value is optional, write {{x ?? "text"}}. For JavaScript write @{{x}}.'];
    }

    #[DataProvider('mistakes')]
    public function testMistakeThrowsWithClearMessage(string $text, string $message): void
    {
        $this->expectException(QuickException::class);
        $this->expectExceptionMessage($message);
        new Quick()->render($text, self::values());
    }

    public function testFunctionRunsOnceAndOnlyWhenItIsUsed(): void
    {
        $runs = 0;
        $values = [
            'products' => static function () use (&$runs): array {
                ++$runs;
                return [['name' => 'A'], ['name' => 'B']];
            },
            'unused' => static fn(): never => self::fail('An unused function was run.'),
        ];

        self::assertSame('A B 2', new Quick()->render('{{products.0.name}} {{products.last.name}} {{products.count}}', $values));
        self::assertSame(1, $runs);
    }

    public function testValuesSetForTheWholeRequest(): void
    {
        $quick = new Quick();
        $quick->set('products', [12 => ['available' => 3]])->set(['shop.open' => true, 'lazy' => static fn(DataRegistry $data): string => 'Otwarte: ' . \count($data->get('products'))]);

        self::assertSame('3 true Otwarte: 1', $quick->render('{{products.12.available}} {{shop.open}} {{lazy}}'));
        self::assertSame('9', $quick->render('{{shop.open}}', ['shop' => ['open' => 9]]), 'Given values come first.');
    }

    public function testSettings(): void
    {
        self::configStore()->setValue(null, [
            'app' => ['name' => 'Sklep', 'debug' => true, 'head' => ['lang' => 'pl']],
            'quick' => ['atom' => 'core.*, name', 'config' => ['app.head.*'], 'trueText' => 'tak', 'falseText' => 'nie', 'escapeHtml' => false],
        ]);
        $quick = Quick::fromConfig();

        self::assertSame('tak nie <b> pl Sklep Timonix', $quick->render(
            '{{a}} {{b}} {{c}} {{config:app.head.lang}} {{atom.name}} {{atom.core.author}}',
            ['a' => true, 'b' => false, 'c' => '<b>'],
        ));

        $this->expectException(QuickException::class);
        $quick->render('{{config:app.name}}');
    }

    public function testNothingOfAtomIsShownWhenListsAreEmpty(): void
    {
        $quick = new Quick(new QuickAtomData([], []));

        foreach (['{{atom.name}}', '{{config:app.name}}'] as $text) {
            try {
                $quick->render($text);
                self::fail("{$text} was accepted.");
            } catch (QuickException $e) {
                self::assertSame($text, $e->placeholder);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function values(): array
    {
        return [
            'products' => [['available' => '5 szt.'], ['available' => 'brak', 'note' => 'na zamówienie']],
            'named' => ['first' => 'własny', 'second' => 'x'],
            'byId' => [12 => ['name' => 'Buty'], 15 => 'Torba'],
            'godziny otwarcia' => ['piątek' => '8–16'],
            'page.title' => 'Sklep',
            'product' => new QuickTestProduct(),
            'collection' => new ArrayObject(['a', 'b']),
            'lazy' => static fn(): array => [['name' => 'z bazy']],
            'nothing' => null,
            'zero' => 0,
            'empty' => [],
            'list' => ['ą', 1],
            'status' => QuickTestStatus::Available,
            'day' => new DateTimeImmutable('2026-12-26 10:30'),
            'html' => '<b>',
            'trap' => '{{html}}',
            'domain' => 'sklep.example',
        ];
    }

    private static function configStore(): ReflectionProperty
    {
        return new ReflectionProperty(Config::class, 'from');
    }
}
