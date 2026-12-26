<?php

declare(strict_types=1);

namespace Tests\Atom\Support;

use Atom\Atom;
use Atom\Config\Config;
use Atom\Quick\Quick;
use Atom\Quick\QuickCompiler;
use Atom\Quick\QuickException;
use Atom\Support\DataRegistry;
use Atom\View;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionProperty;

/**
 * Text typed by a visitor may look like a placeholder. Only placeholders written in the view file may be replaced.
 */
final class ViewPlaceholderTest extends TestCase
{
    private const string PASSWORD = 'Zaq12wsx-Tajne';

    private static string $root;
    private string $previousRoot;
    private ?Atom $previousApp = null;
    private mixed $previousConfig;

    public static function setUpBeforeClass(): void
    {
        self::$root = \dirname(__DIR__, 3) . '/runtime/temp/view_test_' . \bin2hex(\random_bytes(6));
        \mkdir(self::$root . '/resources/Views/Layouts', 0777, true);
    }

    protected function setUp(): void
    {
        $this->previousRoot = Atom::$ROOT_DIR ?? '';
        $this->previousApp = isset(Atom::$app) ? Atom::$app : null;
        $this->previousConfig = self::configStore()->getValue();
        self::configStore()->setValue(null, [
            'app' => [
                'name' => 'Sklep',
                'contact' => 'kontakt@example.com',
                'locales' => ['pl', 'en'],
                'apiKey' => 'abc',
                'proxy' => 'http://jan:sekret@10.0.0.1',
                'mailbox' => ['host' => 'mail.example.com', 'username' => 'jan'],
            ],
            'quick' => ['config' => '*'],
            'database' => [
                'default' => 'mysql',
                'choices' => ['mysql' => ['driver' => 'mysql', 'host' => '10.10.0.5', 'user' => 'atom', 'password' => self::PASSWORD]],
            ],
        ]);

        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->layout = 'main';
        $app->controller = null;
        $app->data = new DataRegistry();
        $app->view = new View();
        Atom::$ROOT_DIR = self::$root . '/';
        Atom::$app = $app;

        $this->file('Layouts/main', '<html><title><?= $this->title ?></title><main>{{content}}</main></html>');
    }

    protected function tearDown(): void
    {
        self::configStore()->setValue(null, $this->previousConfig);
        Atom::$ROOT_DIR = $this->previousRoot;
        if ($this->previousApp !== null) {
            Atom::$app = $this->previousApp;
        }
    }

    public static function tearDownAfterClass(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::$root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir(self::$root);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textsTypedByVisitors(): iterable
    {
        yield 'database password' => ['{{config:database.choices.mysql.password}}'];
        yield 'active driver' => ['{{config:database.driver.password}}'];
        yield 'with spaces' => ['{{   config:database.choices.mysql.password   }}'];
        yield 'raw' => ['{!!config:database.choices.mysql.password!!}'];
        yield 'raw with spaces' => ['{!! config:database.choices.mysql.password !!}'];
        yield 'whole section' => ['{{config:database}}'];
        yield 'harmless setting' => ['{{config:app.name}}'];
        yield 'core version' => ['{{atom.core.version}}'];
        yield 'view parameter' => ['{{secretNote}}'];
        yield 'raw view parameter' => ['{!! secretNote !!}'];
        yield 'view registry' => ['{{member.email}}'];
        yield 'application registry' => ['{{shop.owner}}'];
        yield 'placeholder used by the view itself' => ['{{heading}}'];
        yield 'page content' => ['{{content}}'];
        yield 'escaped placeholder' => ['@{{heading}}'];
        yield 'guessed marker' => ['%00000000000000000000000000000000%{{heading}}'];
    }

    #[DataProvider('textsTypedByVisitors')]
    public function testTextTypedByVisitorsStaysAsTyped(string $typed): void
    {
        $this->file('page', '<h1>{{heading}}</h1><p><?= htmlspecialchars($comment) ?></p>');
        $this->file('Layouts/main', '<title><?= $this->title ?></title><b>{{heading}}</b><main>{{content}}</main>');
        $view = Atom::$app->view;
        $view->title = $typed;
        $view->assign('member.email', 'ola@example.com');
        Atom::$app->data->set('shop.owner', 'Ola');
        $params = ['heading' => 'Komentarze', 'comment' => $typed, 'secretNote' => 'tylko dla obsługi'];

        $page = "<h1>Komentarze</h1><p>{$typed}</p>";
        self::assertSame($page, $view->renderViewOnly('page', $params));
        self::assertSame("<title>{$typed}</title><b>Komentarze</b><main>{$page}</main>", $view->renderView('page', $params));
    }

    #[DataProvider('textsTypedByVisitors')]
    public function testTextIsSafeAlsoWhenTheFilesHaveNoDataPlaceholders(string $typed): void
    {
        $this->file('page', '<p><?= htmlspecialchars($comment) ?></p>');
        $view = Atom::$app->view;
        $view->title = $typed;

        self::assertSame(
            "<html><title>{$typed}</title><main><p>{$typed}</p></main></html>",
            $view->renderView('page', ['comment' => $typed, 'secretNote' => 'x', 'heading' => 'x']),
        );
    }

    #[DataProvider('textsTypedByVisitors')]
    public function testInsertedValuesAreNotSearchedForPlaceholders(string $typed): void
    {
        $this->file('page', '<p>{{comment}}</p><div>{!! comment !!}</div>');

        self::assertSame(
            "<html><title></title><main><p>{$typed}</p><div>{$typed}</div></main></html>",
            Atom::$app->view->renderView('page', ['comment' => $typed, 'secretNote' => 'x', 'heading' => 'x']),
        );
    }

    public function testEscapedCommentCannotComeBackAsRawHtml(): void
    {
        $this->file('page', '<p><?= htmlspecialchars($comment) ?></p><q><?= htmlspecialchars($signature) ?></q>');

        $html = Atom::$app->view->renderView('page', ['comment' => '<script>alert(1)</script>', 'signature' => '{!! comment !!}']);

        self::assertStringContainsString('<q>{!! comment !!}</q>', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    public function testMarkerNeverReachesThePage(): void
    {
        $this->file('page', '{{heading}} @{{ unknown.key }} @{!! unknown !!} {{{icon}}} {{ unknown ?? "brak" }} biuro@{{heading}}');
        $this->file('Layouts/main', '{{heading}}|{{content}}|{{ content }}');

        $html = Atom::$app->view->renderView('page', ['heading' => 'A']);

        $page = 'A {{ unknown.key }} {!! unknown !!} {{{icon}}} brak biuro@A';
        self::assertSame("A|{$page}|{$page}", $html);
        self::assertStringNotContainsString(QuickCompiler::marker(), $html);
    }

    public function testMissingValueNamesTheFileAndLine(): void
    {
        $view = $this->file('page', "<h1>Sklep</h1>\n<?php \$a = 1; ?>\n<p>{{products.3.available}}</p>");

        try {
            Atom::$app->view->renderView('page', ['products' => [['available' => 1], ['available' => 2]]]);
            self::fail('A missing value was not reported.');
        } catch (QuickException $e) {
            self::assertStringStartsWith(
                "{{products.3.available}} in {$view} on line 3 cannot be filled in: \"products\" has no \"3\". It has: 0, 1.",
                \str_replace('\\', '/', $e->getMessage()) === $e->getMessage() ? $e->getMessage() : \str_replace(\realpath($view) ?: '', $view, $e->getMessage()),
            );
            self::assertStringNotContainsString(QuickCompiler::marker(), $e->getMessage());
        }
    }

    public function testMissingValueOfTheLayoutNamesTheLayout(): void
    {
        $this->file('page', 'x');
        $this->file('Layouts/main', "<main>{{content}}</main>\n{{user_name}}");

        $this->expectException(QuickException::class);
        $this->expectExceptionMessageMatches('~^\{\{user_name\}\} in .+Layouts/main\.php on line 2 cannot~');
        Atom::$app->view->renderView('page');
    }

    public function testViewWritesValuesForAddressesAndScripts(): void
    {
        $this->file('page', '<a href="{{url:link}}" onclick="buy({{js:name}})" title="<?= 1 ?>">x</a><script>const n = {{js:name}};</script>');

        self::assertSame(
            '<a href="/p?a=1&amp;b=2" onclick="buy(&quot;Buty \u0022A\u0022&quot;)" title="1">x</a><script>const n = "Buty \u0022A\u0022";</script>',
            Atom::$app->view->renderViewOnly('page', ['link' => '/p?a=1&b=2', 'name' => 'Buty "A"']),
        );
    }

    public function testPageWithWronglyEncodedDataIsShown(): void
    {
        $this->file('page', '{{heading}}<?= $comment ?>');

        self::assertSame("A\xB1", Atom::$app->view->renderViewOnly('page', ['heading' => 'A', 'comment' => "\xB1"]));
    }

    public function testViewKeepsItsLocationLinesAndSyntax(): void
    {
        \file_put_contents(self::$root . '/resources/Views/part.php', 'część');
        $this->file('page', "<?php\ndeclare(strict_types=1);\nuse Atom\\Atom as Kernel;\n?>\n{{heading}}\n"
            . "<?php include __DIR__ . '/part.php' ?>|<?= basename(__FILE__) ?>|<?= __LINE__ ?>|<?= '{{heading}}' ?>|<?= Kernel::class ?>");

        self::assertSame("A\nczęść|page.php|6|{{heading}}|Atom\\Atom", Atom::$app->view->renderViewOnly('page', ['heading' => 'A']));
    }

    public function testPreparedViewIsReused(): void
    {
        $view = $this->file('page', 'reused {{heading}}');
        \touch($view, \time() - 60);
        $prepared = QuickCompiler::compile($view, self::$root . '/runtime/cache/views');
        \file_put_contents($prepared, 'from the prepared copy');

        self::assertSame('from the prepared copy', Atom::$app->view->renderViewOnly('page', ['heading' => 1]));
    }

    public function testChangeOfTheSameSizeAndSecondIsNoticed(): void
    {
        $view = $this->file('page', 'A {{heading}}');
        $modified = \time() + 5;
        \touch($view, $modified);
        self::assertSame('A 1', Atom::$app->view->renderViewOnly('page', ['heading' => 1]));

        $this->file('page', 'B {{heading}}');
        \touch($view, $modified);
        self::assertSame('B 1', Atom::$app->view->renderViewOnly('page', ['heading' => 1]));
    }

    public function testViewWithoutPlaceholdersIsUsedDirectly(): void
    {
        $view = $this->file('page', '<p><?= basename(__FILE__) ?></p>');

        self::assertSame($view, QuickCompiler::compile($view, self::$root . '/runtime/cache/views'));
        self::assertSame('<p>page.php</p>', Atom::$app->view->renderViewOnly('page'));
    }

    public function testPlainLayoutWorksWithoutWritableCache(): void
    {
        // A directory cannot be created inside a file, whatever the operating system and permissions are.
        $unusable = $this->file('page', '') . '/views';
        $layout = self::$root . '/resources/Views/Layouts/main.php';

        self::assertSame($layout, QuickCompiler::compile($layout, $unusable));
    }

    public function testGeneratedHeadTagsReceiveTitleOfThePage(): void
    {
        $this->file('Layouts/main', '<head><?= "<title>{{headTitle}} - Sklep</title><meta content=\"{{headDescription}}\">" ?></head>{{content}}');
        $this->file('page', 'x');

        self::assertSame(
            '<head><title>Buty &amp; torby {{config:app.name}} - Sklep</title><meta content="Opis"></head>x',
            Atom::$app->view->renderView('page', ['headTitle' => 'Buty & torby {{config:app.name}}', 'headDescription' => 'Opis']),
        );
    }

    public function testGeneratedHeadTagsWorkOnPageWithoutTitle(): void
    {
        $this->file('Layouts/main', '<head><?= "<title>{{headTitle}} - Sklep</title><meta content=\"{{headDescription}} | \">" ?></head><p><?= "{{headTitle}} - x" ?></p>{{content}}');
        $this->file('page', '<?= "{{headTitle}} - x" ?>');

        self::assertSame(
            '<head><title>Sklep</title><meta content=""></head><p>{{headTitle}} - x</p>{{headTitle}} - x',
            Atom::$app->view->renderView('page'),
        );
    }

    public function testDisabledQuickOnlyInsertsTheContent(): void
    {
        Atom::$app->view = new View(quick: new Quick(isOn: false));
        $this->file('page', '{{heading}}');

        self::assertSame('<html><title></title><main>{{heading}}</main></html>', Atom::$app->view->renderView('page', ['heading' => 'A']));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function configPlaceholders(): iterable
    {
        yield 'name' => ['config:app.name', 'Sklep'];
        yield 'shorthand' => ['config:name', 'Sklep'];
        yield 'contact address' => ['config:app.contact', 'kontakt@example.com'];
        yield 'list' => ['config:app.locales', '["pl","en"]'];
        yield 'host' => ['config:app.mailbox.host', 'mail.example.com'];
        yield 'password' => ['config:database.choices.mysql.password', null];
        yield 'password of the active driver' => ['config:database.driver.password', null];
        yield 'database host' => ['config:database.choices.mysql.host', null];
        yield 'database type' => ['config:database.default', null];
        yield 'database section' => ['config:database', null];
        yield 'secret name' => ['config:app.apiKey', null];
        yield 'password in an address' => ['config:app.proxy', null];
        yield 'user name' => ['config:app.mailbox.username', null];
        yield 'section with a user name' => ['config:app.mailbox', null];
        yield 'section with a secret' => ['config:app', null];
    }

    #[DataProvider('configPlaceholders')]
    public function testConfigPlaceholderNeverShowsSecrets(string $token, ?string $expected): void
    {
        $view = Atom::$app->view;

        if ($expected === null) {
            // Even a text for a missing value does not hide such a mistake.
            foreach (["{!!{$token}!!}", "{{ {$token} }}", "{{{$token} ?? 'x'}}"] as $text) {
                try {
                    $view->interpolateHtml($text);
                    self::fail("{$text} was accepted.");
                } catch (QuickException $e) {
                    self::assertStringContainsString('which are never shown', $e->getMessage());
                    self::assertStringNotContainsString(self::PASSWORD, $e->getMessage());
                }
            }

            return;
        }

        self::assertSame($expected, Quick::fromConfig()->render("{!!{$token}!!}"));
        self::assertSame(\htmlspecialchars($expected, \ENT_QUOTES), $view->interpolateHtml("{{ {$token} }}"));
    }

    private function file(string $name, string $source): string
    {
        $path = self::$root . "/resources/Views/{$name}.php";
        if (!\is_file($path) || \file_get_contents($path) !== $source) {
            \file_put_contents($path, $source);
        }

        return $path;
    }

    private static function configStore(): ReflectionProperty
    {
        return new ReflectionProperty(Config::class, 'from');
    }
}
