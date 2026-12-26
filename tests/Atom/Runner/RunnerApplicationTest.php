<?php

declare(strict_types=1);

namespace Tests\Atom\Runner;

use App\Models\User;
use Atom\Atom;
use Atom\Runner\Runner;
use Atom\Security\CsrfGuard;
use Atom\Support\DataRegistry;
use Atom\View;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Database\TestDatabases;
use Tests\Atom\Kernel\TestApplication;

/**
 * Directives that use other parts of Atom: people, permissions, texts, sessions and allowed values.
 */
final class RunnerApplicationTest extends TestCase
{
    use TestApplication;
    use TestDatabases;

    private Atom $app;
    private ?string $rootBefore = null;

    protected function setUp(): void
    {
        $this->app = $this->startApplication(self::migratedDatabase('sqlite'), [
            'app' => ['debug' => false, 'locale' => 'pl'],
            'permission' => ['roles' => ['guest' => [], 'user' => ['allow' => ['articles.edit']]]],
            'translation' => ['locales' => ['pl', 'en']],
            'quick' => [],
        ], ['Translation']);
        $this->rootBefore = Atom::$ROOT_DIR ?? '';
        Atom::$ROOT_DIR = $this->appDirectory . '/';
        \mkdir($this->appDirectory . '/resources/Views', recursive: true);
        $this->app->data = new DataRegistry();
        $this->app->runner = new Runner();
        $this->app->view = new View(runner: $this->app->runner);
        $this->app->user = null;
    }

    #[After]
    protected function restoreRoot(): void
    {
        if ($this->rootBefore !== null) {
            Atom::$ROOT_DIR = $this->rootBefore;
        }
    }

    public function testPeopleAndPermissions(): void
    {
        $template = '@auth in @else out @endauth@can("articles.edit")edit@endcan@cannot("articles.edit")read@endcannot@canany(["x.y", "articles.edit"])any@endcanany';
        self::assertSame(' out read', $this->show($template));

        $user = new User();
        $user->username = 'ola';
        $user->email = 'ola@example.test';
        $user->roleId = \allowed('users.role_id')->id('user');
        $user->save();
        $this->app->user = $user;
        self::assertSame(' in editany', $this->show($template));
    }

    public function testAllowedValues(): void
    {
        $list = \allowed('users.account_type_id');
        $id = $list->id('private');
        $html = $this->show('<select>@allowed("users.account_type_id", $id)</select>', ['id' => $id]);

        self::assertStringContainsString("<option value=\"{$id}\" selected>", $html);
        self::assertSame(\count($list->options()), \substr_count($html, '<option '));
        self::assertStringNotContainsString('selected', $this->show('@allowed("users.account_type_id")'));
        self::assertStringContainsString('"key":"private"', $this->show('<script>x({{js: $app->allowedValues->forScript(["users.account_type_id"])}})</script>', ['app' => $this->app]));
    }

    public function testNumbersAndDates(): void
    {
        $format = $this->app->translator->format();

        self::assertSame(
            \implode('|', [$format->money(1234.5, 'PLN'), $format->number(1234.5), $format->percent(0.25), $format->date('2026-12-26')]),
            $this->show('@money(1234.5, "PLN")|@number(1234.5)|@percent(0.25)|@date("2026-12-26")'),
        );
        self::assertSame('Kontakt: ola @date.pl', $this->show('Kontakt: ola @date.pl'));
    }

    public function testFlashAndCsrf(): void
    {
        $this->app->csrf = CsrfGuard::fromConfig(['security' => ['csrf' => ['on' => true]]]);
        $session = $this->startSession($this->app);
        $session->setFlash('success', 'Saved <1>');

        self::assertSame('<p>Saved &lt;1&gt;</p>-', $this->show('@flash("success")<p>{{ $message }}</p>@endflash@flash("error"){{ $message }}@else-@endflash'));
        self::assertStringContainsString($this->app->csrf->token($session), $this->show('<form>@csrf</form>'));
    }

    public function testHeadGetsTheTitleOfThePageButNotTextsOfVisitors(): void
    {
        $this->app->headTag = '<title>{{headTitle}}</title>';
        $this->file('Layouts/x', '<head>@head</head>{{content}}');

        self::assertSame(
            '<head><title>Buty</title></head><p>{{headTitle}}</p>',
            $this->show('@extends("Layouts.x")<p>{{ $typed }}</p>', ['headTitle' => 'Buty', 'typed' => '{{headTitle}}']),
        );
    }

    public function testHeadOfThePage(): void
    {
        $this->app->headTag = '<title>{{headTitle}} | Shop</title><meta name="robots" content="index">';
        $page = '@extends("Layouts.x")@head(["title" => $typed, "robots" => "noindex", "canonical" => "/cart", "image" => null])<p>a</p>';
        $values = ['typed' => '{{headDescription}} <1>'];
        $this->file('Layouts/x', '@head(["title" => "Layout", "keywords" => "all"])<head>@head</head>{{content}}');
        $html = $this->show($page, $values);
        self::assertStringContainsString('<head><title>{{headDescription}} &lt;1&gt; | Shop</title><meta name="robots" content="noindex">', $html);
        self::assertMatchesRegularExpression('~<link rel="canonical" href="[^"]*/cart">~', $html);
        self::assertStringContainsString('<meta name="keywords" content="all">', $html);
        self::assertStringNotContainsString('Layout', $html);

        // A layout written in PHP gets them too, and the next page does not.
        $file = $this->appDirectory . '/resources/Views/Layouts/x';
        \unlink("{$file}.runner.php");
        \file_put_contents("{$file}.php", '<head><?= \Atom\Atom::$app->headTag ?><i><?= htmlspecialchars($this->title) ?></i></head>{{content}}');
        $html = $this->show($page, ['typed' => 'Buty']);
        self::assertStringContainsString('<title>Buty | Shop</title><meta name="robots" content="noindex">', $html);
        self::assertStringContainsString('<i>Buty</i>', $html);
        self::assertSame('<head><title>Shop</title><meta name="robots" content="index"><i></i></head>b', $this->show('@extends("Layouts.x")b'));

        $this->app->headTag = '';
        $this->file('Layouts/y', '@head{{content}}');
        self::assertMatchesRegularExpression('~^<meta charset="UTF-8">\s*<meta name="viewport"[^>]+>\s*<title>A</title>b$~', $this->show('@extends("Layouts.y")@head(["title" => "A"])b'));
    }

    public function testHeadRefusesWrongValues(): void
    {
        foreach (['["titel" => "A"]' => 'no "titel"', '["canonical" => "javascript:x()"]' => 'javascript:'] as $values => $message) {
            try {
                $this->show("@head({$values})<head>@head</head>");
                self::fail('Nothing was thrown.');
            } catch (\Exception $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    private function show(string $template, array $values = []): string
    {
        $this->file('page', $template);

        return $this->app->view->renderViewOnly('page', $values);
    }

    private function file(string $name, string $text): void
    {
        $file = $this->appDirectory . "/resources/Views/{$name}.runner.php";
        if (!\is_dir(\dirname($file))) {
            \mkdir(\dirname($file));
        }
        \file_put_contents($file, $text);
    }
}
