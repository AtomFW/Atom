<?php

declare(strict_types=1);

namespace Atom\Modules\McpServer;

use Atom\Atom;
use Atom\Config\Settings;
use Atom\DataBase\Database;
use Atom\Generate\CodeMaker;
use Atom\Generate\GeneratedFile;
use Atom\Modules\Audit\Audit;
use Atom\Modules\Audit\AuditContext;
use Atom\Modules\Audit\Severity;
use Atom\Quick\Quick;
use Atom\Quick\QuickException;
use Atom\Runner\RunnerCompiler;
use Atom\Runner\RunnerExamples;
use Atom\Runner\RunnerException;
use Atom\Runner\RunnerSafety;
use Atom\Runner\RunnerSource;
use Atom\Terminal\Terminal;
use Atom\Terminal\ViewConvert;
use Atom\Terminal\ViewFiles;
use Atom\Terminal\ViewMake;
use Atom\Terminal\ViewShow;
use Closure;
use InvalidArgumentException;
use stdClass;

/**
 * MCP tools that audit the application, explain its parts and create views, controllers, models, migrations, modules and routes.
 *
 * An agent never writes PHP code: a template may only show values (`RunnerSafety`), and every other file is made by `CodeMaker`
 * from checked names. A migration waits until a person runs it, and a module until a person adds it to `config/modul.php`.
 */
final readonly class McpBuildTools
{
    private const int LONGEST_TEXT = 262_144;

    /** Copies of templates replaced by agents */
    private const string OLD_FILES = 'runtime/state/mcp-files';

    /**
     * @param Closure(): bool $mayBuild Asked on every call, so the configuration is always current
     * @param Closure(): string $root
     * @param Closure(): ?Atom $app Null when the server works in a terminal
     * @param Closure(mixed): void $assertNoConfiguration Refuses placeholders that insert configuration values
     */
    public function __construct(
        private Closure $mayBuild,
        private Closure $root,
        private Closure $app,
        private Closure $assertNoConfiguration,
    ) {
    }

    public function register(McpServer $server): void
    {
        $view = ['type' => 'string', 'description' => 'Name from resources/Views without extension, for example shop/cart'];
        $replace = ['type' => 'boolean', 'description' => 'Replace an existing file; a copy of a replaced template is kept'];
        $dryRun = ['type' => 'boolean', 'description' => 'Only check and return the text, write nothing'];
        $list = static fn(string $about): array => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => $about];

        $this->registerReading($server, $list);

        $server->registerTool(
            name: 'atom.view.read',
            description: 'Read the source of one view.',
            inputSchema: self::schema(['view' => $view], ['view']),
            handler: $this->building($this->readView(...)),
        );
        $server->registerTool(
            name: 'atom.view.write',
            description: 'Create or replace a Runner template (view, Layouts/..., Components/...). It may only show values: no PHP blocks, '
                . 'no calls of methods, no classes. Read atom.guide with the topic "directives" first.',
            inputSchema: self::schema(['view' => $view, 'text' => ['type' => 'string'], 'replace' => $replace, 'dryRun' => $dryRun], ['view', 'text']),
            handler: $this->building($this->writeView(...)),
            requiresWrite: true,
        );
        $server->registerTool(
            name: 'atom.view.make',
            description: 'Create a Runner template from a ready example: page, layout, component, form, list, table, details, error, email, blank.',
            inputSchema: self::schema([
                'view' => $view,
                'type' => ['type' => 'string', 'description' => 'Name of the example, page when not given'],
                'title' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'extends' => ['type' => 'string', 'description' => 'Layout, for example main'],
                'fields' => $list('Fields for form, list, table and details'),
                'replace' => $replace,
            ], ['view']),
            handler: $this->building($this->makeView(...)),
            requiresWrite: true,
        );
        $server->registerTool(
            name: 'atom.view.convert',
            description: 'Convert a plain PHP view of the project into a Runner template. The PHP file stays, but is no longer used.',
            inputSchema: self::schema([
                'view' => $view,
                'escape' => ['type' => 'boolean', 'description' => 'Escape also values printed without escaping'],
                'replace' => $replace,
                'dryRun' => $dryRun,
            ], ['view']),
            handler: $this->building($this->convertView(...)),
            requiresWrite: true,
        );
        $server->registerTool(
            name: 'atom.code.make',
            description: 'Create the first version of a controller, model, migration or module. A person fills in the code, runs the migration '
                . 'and switches the module on.',
            inputSchema: self::schema([
                'kind' => ['type' => 'string', 'enum' => ['controller', 'model', 'migration', 'module']],
                'name' => ['type' => 'string', 'description' => 'Class, for example ShopOrder; not used by a migration'],
                'table' => ['type' => 'string', 'description' => 'Table of a model or migration, for example shop_orders'],
                'fields' => $list('Fields of a model or migration: name:string, price:money, note:?text. Types: string, email, text, int, float, money, bool'),
                'actions' => $list('Methods of a controller, for example index'),
                'dryRun' => $dryRun,
            ], ['kind']),
            handler: $this->building($this->makeCode(...)),
            requiresWrite: true,
        );
        $server->registerTool(
            name: 'atom.route.write',
            description: 'Create a file with routes in app/route. Every route shows a view, redirects, or runs an existing action of a controller. '
                . 'Routes written by hand in public/index.php win over these.',
            inputSchema: self::schema([
                'file' => ['type' => 'string', 'description' => 'Name of the file without extension, for example shop'],
                'routes' => ['type' => 'array', 'items' => self::schema([
                    'address' => ['type' => 'string', 'description' => 'For example /shop/{id:\d+}'],
                    'method' => ['type' => 'string', 'enum' => ['get', 'post', 'put', 'patch', 'delete']],
                    'view' => $view,
                    'redirect' => ['type' => 'string', 'description' => 'New address on this site'],
                    'controller' => ['type' => 'string', 'description' => 'For example ShopController'],
                    'action' => ['type' => 'string'],
                    'permission' => ['type' => 'string', 'description' => 'Permission needed by the visitor'],
                    'public' => ['type' => 'boolean', 'description' => 'True when everybody may open a view; not for controllers'],
                ], ['address'])],
                'replace' => $replace,
                'dryRun' => $dryRun,
            ], ['file', 'routes']),
            handler: $this->building($this->writeRoutes(...)),
            requiresWrite: true,
        );
        $server->registerPrompt(
            name: 'atom.build',
            description: 'How to add a page to this application.',
            arguments: [['name' => 'what', 'description' => 'What the page should show', 'required' => true]],
            builder: static fn(array $args): array => [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Add this to the Atom application: '
                . Settings::of($args)->string('what', 'a page') . "\n1. Read atom.guide (topics: directives, Routes, Runner: Templates) and atom.view.list."
                . "\n2. Create the view with atom.view.make or atom.view.write; try dryRun first.\n3. Create a controller, model or migration with atom.code.make when the page needs data."
                . "\n4. Add the route with atom.route.write.\n5. Run atom.audit with the areas views and outdated, then tell the person what is left: code of the controller, migration, module entry."]]],
        );
    }

    /**
     * Tools that change nothing and show no source.
     *
     * @param Closure(string): array<string, mixed> $list
     */
    private function registerReading(McpServer $server, Closure $list): void
    {
        $server->registerTool(
            name: 'atom.audit',
            description: 'Look through the application for mistakes in settings, outdated names, open doors, missing migrations and wrong templates.',
            inputSchema: self::schema([
                'areas' => $list('env, config, outdated, security, modules, server, files, services, views, routes; all when empty'),
                'level' => ['type' => 'string', 'enum' => ['error', 'warning', 'info']],
            ]),
            handler: $this->explained($this->audit(...)),
        );
        $server->registerTool(
            name: 'atom.guide',
            description: 'Documentation of Atom. Without a topic it lists the topics; "directives" describes everything a Runner template can use.',
            inputSchema: self::schema(['topic' => ['type' => 'string']]),
            handler: $this->explained($this->guide(...)),
        );
        $server->registerTool(
            name: 'atom.view.list',
            description: 'List views, layouts and components with their kind of file.',
            inputSchema: self::schema([]),
            handler: $this->explained($this->listViews(...)),
        );
        $server->registerTool(
            name: 'atom.route.list',
            description: 'List routes with the permissions they need. Works only over HTTP, when the application runs.',
            inputSchema: self::schema([]),
            handler: $this->explained($this->listRoutes(...)),
        );
        $server->registerTool(
            name: 'atom.quick.preview',
            description: 'Fill a text with {{key}} placeholders (Quick) with the given values and show the result.',
            inputSchema: self::schema(['text' => ['type' => 'string'], 'values' => ['type' => 'object']], ['text']),
            handler: $this->explained($this->previewQuick(...)),
        );
    }

    // ---- Reading -----------------------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function audit(Settings $args): array
    {
        $app = ($this->app)();
        $level = Severity::tryFrom($args->string('level', Severity::Info->value)) ?? throw new InvalidArgumentException('level must be error, warning or info.');
        $context = $app !== null
            ? Audit::contextOf($app)
            : new AuditContext(($this->root)(), fn(): Database => $this->terminal()->database());

        return ($app?->modul->find(Audit::class) ?? new Audit())->run($context, self::texts($args, 'areas'))->atLeast($level)->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    private function guide(Settings $args): array
    {
        $topic = \trim($args->string('topic'));
        if (\strcasecmp($topic, 'directives') === 0) {
            return ['topic' => 'directives', 'directives' => ViewShow::DIRECTIVES, 'examples' => 'Use atom.view.make to start from an example.'];
        }
        $text = (string) @\file_get_contents(($this->root)() . '/README.md');
        // A # inside a block of code is a comment.
        $outline = (string) \preg_replace_callback('/^```.*?^```/ms', static fn(array $code): string => (string) \preg_replace('/[^\n]/', ' ', $code[0]), $text);
        \preg_match_all('/^(#{2,3}) (.+)$/m', $outline, $all, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);
        $topics = ['directives'];
        foreach ($all as $at => $found) {
            $title = \trim(\str_replace('`', '', $found[2][0]));
            $topics[] = $title;
            if ($topic === '' || \strcasecmp($title, $topic) !== 0) {
                continue;
            }
            $next = \array_find(\array_slice($all, $at + 1), static fn(array $other): bool => \strlen($other[1][0]) <= \strlen($found[1][0]));
            $end = $next[0][1] ?? \strlen($text);

            return ['topic' => $title, 'text' => \trim(\substr($text, $found[0][1], $end - $found[0][1]))];
        }

        return $topic === '' ? ['topics' => $topics] : throw new InvalidArgumentException("There is no topic \"{$topic}\". Topics: " . \implode(', ', $topics) . '.');
    }

    /**
     * @return array<string, mixed>
     */
    private function listViews(): array
    {
        $files = new ViewFiles(($this->root)());

        return ['views' => \array_map(static fn(string $name): array => [
            'view' => $name,
            'file' => ViewFiles::label($name, $files->isTemplate($name)),
            'kind' => $files->isTemplate($name) ? 'Runner template' : 'plain PHP',
        ], $files->all())];
    }

    /**
     * @return array<string, mixed>
     */
    private function listRoutes(): array
    {
        $app = ($this->app)() ?? throw new InvalidArgumentException('Routes are known only over HTTP. In a terminal run: php atom.php route:review --all');

        return ['routes' => \array_map(static fn(array $route): array => [
            'method' => $route['method'],
            'address' => $route['address'],
            'runs' => $route['runs'],
            'permissions' => $route['access']->permissions,
            'public' => $route['access']->isPublic,
        ], $app->router->review())];
    }

    /**
     * @return array<string, mixed>
     */
    private function previewQuick(Settings $args): array
    {
        ($this->assertNoConfiguration)($args->all());

        return ['result' => Quick::fromConfig()->render(self::longText($args, 'text'), $args->section('values')->all())];
    }

    /**
     * @return array<string, mixed>
     */
    private function readView(Settings $args): array
    {
        $files = new ViewFiles(($this->root)());
        $name = ViewFiles::name($args->string('view'));
        if (!$files->exists($name)) {
            throw new InvalidArgumentException("There is no view \"{$name}\". See atom.view.list.");
        }
        $isTemplate = $files->isTemplate($name);

        return ['view' => $name, 'file' => ViewFiles::label($name, $isTemplate), 'text' => (string) \file_get_contents($files->path($name, $isTemplate))];
    }

    // ---- Creating ----------------------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function writeView(Settings $args): array
    {
        $name = ViewFiles::name($args->string('view'));
        $text = self::longText($args, 'text');
        ($this->assertNoConfiguration)($text);
        RunnerSafety::check($text, ViewFiles::label($name));

        return $this->saveView($name, $text, $args);
    }

    /**
     * @return array<string, mixed>
     */
    private function makeView(Settings $args): array
    {
        ($this->assertNoConfiguration)($args->all());
        $words = [$args->string('view')];
        foreach (['type', 'title', 'description', 'extends'] as $option) {
            if ($args->string($option) !== '') {
                // A title such as `$product->name` becomes code of the template.
                RunnerSafety::check('{{ ' . RunnerSource::code($args->string($option)) . ' }}', $option);
                $words[] = "--{$option}=" . $args->string($option);
            }
        }
        $fields = self::texts($args, 'fields');
        if ($fields !== []) {
            $words[] = '--fields=' . \implode(',', $fields);
        }
        if ($args->bool('replace')) {
            $words[] = '--force';
            $folder = RunnerExamples::folder($args->string('type', 'page'));
            $name = ViewFiles::name($args->string('view'));
            $this->keepOld(\str_starts_with($name, $folder) ? $name : $folder . $name);
        }
        $terminal = $this->terminal();
        new ViewMake(($this->root)())->run($terminal, $words);
        $this->log('view:make ' . $args->string('view'));

        return ['created' => true, 'message' => \trim($terminal->getOutputBuffer())];
    }

    /**
     * @return array<string, mixed>
     */
    private function convertView(Settings $args): array
    {
        $name = ViewFiles::name($args->string('view'));
        $conversion = new ViewConvert(($this->root)())->convert($name, $args->bool('escape'));
        // The PHP file of the same name is what is being converted.
        $files = new ViewFiles(($this->root)());
        if (!$args->bool('dryRun') && !$args->bool('replace') && $files->isTemplate($name)) {
            throw new InvalidArgumentException(ViewFiles::label($name) . ' already exists. Set replace to true to replace all its text.');
        }

        return [...$this->saveView($name, $conversion->text, $args, isChecked: true), 'text' => $conversion->text, 'lookAt' => $conversion->notes];
    }

    /**
     * @return array<string, mixed>
     */
    private function saveView(string $name, string $text, Settings $args, bool $isChecked = false): array
    {
        $files = new ViewFiles(($this->root)());
        $label = ViewFiles::label($name);
        $code = RunnerCompiler::compile($text, $label);
        $missing = [];
        foreach (new RunnerSource($text)->parts() as $part) {
            if (!$files->exists(\str_replace('.', '/', $part['name']))) {
                $missing[] = "{$part['kind']} needs the view \"{$part['name']}\", which does not exist yet.";
            }
        }
        $answer = ['file' => $label, 'needsValues' => \array_keys(RunnerSource::values($code)), 'missing' => $missing];
        if ($args->bool('dryRun')) {
            return ['created' => false, ...$answer];
        }
        if (!$isChecked && !$args->bool('replace') && $files->exists($name)) {
            throw new InvalidArgumentException(ViewFiles::label($name, $files->isTemplate($name))
                . ' already exists' . ($files->isTemplate($name) ? '' : ' and would no longer be shown') . '. Set replace to true if you want that.');
        }
        $old = $this->keepOld($name);
        $files->write($name, $text);
        $this->log("view {$name}");

        return ['created' => true, ...$answer, ...($old !== null ? ['oldText' => $old] : [])];
    }

    /**
     * @return array<string, mixed>
     */
    private function makeCode(Settings $args): array
    {
        $maker = new CodeMaker(($this->root)());
        $fields = self::texts($args, 'fields');

        return $this->saveCode($maker, match ($args->string('kind')) {
            'controller' => $maker->controller($args->string('name'), self::texts($args, 'actions') ?: ['index']),
            'model' => $maker->model($args->string('name'), $args->string('table'), $fields),
            'migration' => $maker->migration($args->string('table'), $fields),
            'module' => $maker->module($args->string('name')),
            default => throw new InvalidArgumentException('kind must be controller, model, migration or module.'),
        }, $args->bool('dryRun'), isReplacing: false);
    }

    /**
     * @return array<string, mixed>
     */
    private function writeRoutes(Settings $args): array
    {
        $routes = [];
        foreach ($args->section('routes')->all() as $route) {
            $one = Settings::of($route);
            // An agent does not know what the code of an action protects, so opening it to everybody is left to a person.
            if ($one->string('controller') !== '' && $one->bool('public')) {
                throw new PermissionDeniedMcpException('A route to a controller needs a permission. Only a person may make it public, in app/route.');
            }
            if (\str_starts_with($one->string('address'), '/_atom')) {
                throw new PermissionDeniedMcpException('Addresses beginning with /_atom belong to Atom.');
            }
            $this->assertOwnAction($one);
            $routes[] = $one->all();
        }
        $maker = new CodeMaker(($this->root)());
        $file = $maker->routes($args->string('file'), $routes);
        $answer = $this->saveCode($maker, $file, $args->bool('dryRun'), $args->bool('replace'));
        if (!\str_contains((string) @\file_get_contents(($this->root)() . '/public/index.php'), '/app/route')) {
            $answer['next'] = ["Add to public/index.php before the other routes: \$app->router->files(dirname(__DIR__) . '/app/route');"];
        }

        return $answer;
    }

    /**
     * A second route must not lead around the permission of the first one.
     */
    private function assertOwnAction(Settings $route): void
    {
        $app = ($this->app)();
        $controller = $route->string('controller');
        if ($app === null || $controller === '') {
            return;
        }
        $action = "App\\Controllers\\{$controller}::" . $route->string('action', 'index');
        foreach ($app->router->review() as $known) {
            if (\strcasecmp(\rtrim($known['runs'], '()'), $action) === 0 && $known['access']->permissions !== [$route->string('permission')]) {
                throw new PermissionDeniedMcpException("{$action} already has the route {$known['address']} with other permissions. Only a person may add another one.");
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function saveCode(CodeMaker $maker, GeneratedFile $file, bool $isDryRun, bool $isReplacing): array
    {
        if (!$isDryRun) {
            $maker->write($file, $isReplacing);
            $this->log($file->path);
        }

        return ['created' => !$isDryRun, 'file' => $file->path, 'text' => $file->text, 'next' => $file->next];
    }

    /**
     * @return string|null Path of the copy
     */
    private function keepOld(string $name): ?string
    {
        $files = new ViewFiles(($this->root)());
        if (!$files->isTemplate($name)) {
            return null;
        }
        $copy = self::OLD_FILES . '/' . \date('Ymd-His') . '-' . \bin2hex(\random_bytes(2)) . '-' . \str_replace('/', '.', $name) . '.runner.txt';
        $path = ($this->root)() . '/' . $copy;
        if ((!\is_dir(\dirname($path)) && !@\mkdir(\dirname($path), 0775, true)) || !@\copy($files->path($name), $path)) {
            throw new InvalidArgumentException("The old text of {$name} cannot be kept, so it was not replaced. Check whether PHP can write in runtime/state.");
        }

        return $copy;
    }

    private function terminal(): Terminal
    {
        return new Terminal(projectRoot: ($this->root)(), colorsEnabled: false);
    }

    private function log(string $what): void
    {
        $this->terminal()->logger()->notice("MCP agent created: {$what}");
    }

    // ---- Calls -------------------------------------------------------------------------------------------------------

    /**
     * @param Closure(Settings): array<string, mixed> $tool
     * @return Closure(array<string, mixed>): array<string, mixed>
     */
    private function building(Closure $tool): Closure
    {
        return $this->explained(fn(Settings $args): array => ($this->mayBuild)()
            ? $tool($args)
            : throw new PermissionDeniedMcpException('Creating files by MCP agents is off. A person can allow it with MCP_ALLOW_BUILD=true.'));
    }

    /**
     * A mistake in a template is a mistake of the agent, so it gets the reason and not an error of the server.
     *
     * @param Closure(Settings): array<string, mixed> $tool
     * @return Closure(array<string, mixed>): array<string, mixed>
     */
    private function explained(Closure $tool): Closure
    {
        return function (array $args) use ($tool): array {
            try {
                return $tool(Settings::of($args));
            } catch (RunnerException | QuickException $e) {
                throw new InvalidArgumentException($e->getMessage(), previous: $e);
            }
        };
    }

    private static function longText(Settings $args, string $name): string
    {
        $text = $args->string($name);

        return \strlen($text) <= self::LONGEST_TEXT && \mb_check_encoding($text, 'UTF-8')
            ? $text
            : throw new InvalidArgumentException("\"{$name}\" must be UTF-8 text not longer than " . self::LONGEST_TEXT . ' bytes.');
    }

    /**
     * @return list<string>
     */
    private static function texts(Settings $args, string $name): array
    {
        return \array_values(\array_filter(Settings::texts($args->section($name)->all()), static fn(string $text): bool => $text !== ''));
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function schema(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties !== [] ? $properties : new stdClass(),
            ...($required !== [] ? ['required' => $required] : []),
            'additionalProperties' => false,
        ];
    }
}
