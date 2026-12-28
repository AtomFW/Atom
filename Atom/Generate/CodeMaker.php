<?php

declare(strict_types=1);

namespace Atom\Generate;

use Atom\Controller;
use Atom\DataBase\DbModel;
use Atom\View;
use InvalidArgumentException;
use ParseError;
use PhpToken;
use RuntimeException;

/**
 * Makes the first version of a controller, model, migration, module or file with routes. Used by the terminal and by agents.
 *
 * Only names, types and addresses are taken from outside, each of them checked, so nobody can put own PHP code in a file here.
 */
final readonly class CodeMaker
{
    /** @var array<string, array{type: string, value: string, column: string, rule: string}> Kind of a field => PHP type, first value, column and rule */
    private const array FIELDS = [
        'string' => ['type' => 'string', 'value' => "''", 'column' => "string('%s')", 'rule' => ''],
        'email' => ['type' => 'string', 'value' => "''", 'column' => "string('%s')", 'rule' => 'self::RULE_EMAIL'],
        'text' => ['type' => 'string', 'value' => "''", 'column' => "text('%s')", 'rule' => ''],
        'int' => ['type' => 'int', 'value' => '0', 'column' => "integer('%s')", 'rule' => 'self::RULE_INT'],
        'float' => ['type' => 'float', 'value' => '0.0', 'column' => "double('%s')", 'rule' => 'self::RULE_FLOAT'],
        'money' => ['type' => 'float', 'value' => '0.0', 'column' => "decimal('%s', 12, 2)", 'rule' => 'self::RULE_FLOAT'],
        'bool' => ['type' => 'bool', 'value' => 'false', 'column' => "flag('%s')", 'rule' => ''],
    ];

    /** Letters, digits and parts such as `{id}` and `{id:\d+}` */
    private const string ADDRESS = '~^/(?:[A-Za-z0-9_\-./]|\{[A-Za-z_]\w*(?::(?:\\\\[dw]|\[[\w\-]+\])[+*]?)?\})*$~D';

    public function __construct(private string $projectRoot)
    {
    }

    /**
     * @param list<string> $actions Names of methods; each shows a view of the same name
     */
    public function controller(string $name, array $actions = ['index']): GeneratedFile
    {
        $class = self::className((string) \preg_replace('/Controller$/', '', $name)) . 'Controller';
        $folder = self::kebab(\substr($class, 0, -\strlen('Controller')));
        $methods = $next = [];
        foreach (\array_unique($actions) as $action) {
            if (\preg_match('/^[a-z][A-Za-z0-9]*$/D', $action) !== 1 || \method_exists(Controller::class, $action)) {
                throw new InvalidArgumentException("\"{$action}\" cannot be the name of an action. Write for example index or showCart.");
            }
            $view = "{$folder}/" . self::kebab($action);
            $methods[] = "    public function {$action}(): string\n    {\n        return \$this->render('{$view}');\n    }\n";
            if (!\is_file("{$this->projectRoot}/resources/Views/{$view}" . View::RUNNER_EXTENSION) && !\is_file("{$this->projectRoot}/resources/Views/{$view}.php")) {
                $next[] = "Create the view: view:make {$view}";
            }
        }
        if ($methods === []) {
            throw new InvalidArgumentException('A controller needs at least one action, for example index.');
        }
        $next[] = "Add a route: \$router->get('/{$folder}', [{$class}::class, '{$actions[0]}'], ['public' => true]);";

        return $this->file("app/Controllers/{$class}.php", <<<PHP
            namespace App\\Controllers;

            use Atom\\Controller;

            final class {$class} extends Controller
            {
            %s}
            PHP, \implode("\n", $methods), $next);
    }

    /**
     * @param list<string> $fields Written as `name:string`, or `note:?text` when the value may be missing
     */
    public function model(string $name, string $table, array $fields): GeneratedFile
    {
        $class = self::className($name);
        $table = self::tableName($table);
        $properties = $attributes = $rules = '';
        foreach (self::fields($fields) as $field => ['kind' => $kind, 'isOptional' => $isOptional]) {
            ['type' => $type, 'value' => $value, 'rule' => $rule] = self::FIELDS[$kind];
            $property = \lcfirst(\str_replace('_', '', \ucwords($field, '_')));
            if (\property_exists(DbModel::class, $property)) {
                throw new InvalidArgumentException("The name \"{$field}\" is used by every model. Choose another one.");
            }
            $properties .= $isOptional ? "    public ?{$type} \${$property} = null;\n" : "    public {$type} \${$property} = {$value};\n";
            $attributes .= ", '{$property}'";
            $needed = \array_filter([$isOptional || $kind === 'bool' ? '' : 'self::RULE_REQUIRED', $rule]);
            $rules .= "            '{$property}' => [" . \implode(', ', $needed) . "],\n";
        }

        return $this->file("app/Models/{$class}.php", <<<PHP
            namespace App\\Models;

            use Atom\\DataBase\\DbModel;
            use Override;

            final class {$class} extends DbModel
            {
                public ?int \$id = null;
            %s
                #[Override]
                public static function tableName(): string
                {
                    return '{$table}';
                }

                /**
                 * @return list<string>
                 */
                #[Override]
                public static function attributes(): array
                {
                    return ['id'{$attributes}];
                }

                /**
                 * A visitor may set only the fields named here.
                 */
                #[Override]
                public function rules(): array
                {
                    return [
            {$rules}        ];
                }
            }
            PHP, $properties, ["Create the table: migration:make {$table} --fields=" . \implode(',', $fields)]);
    }

    /**
     * @param list<string> $fields The same as in `model()`
     */
    public function migration(string $table, array $fields): GeneratedFile
    {
        $table = self::tableName($table);
        $columns = '';
        foreach (self::fields($fields) as $field => ['kind' => $kind, 'isOptional' => $isOptional]) {
            $columns .= '            $table->' . \sprintf(self::FIELDS[$kind]['column'], $field) . ($isOptional ? '->nullable()' : '') . ";\n";
        }
        $last = 0;
        foreach (\glob($this->projectRoot . '/migrations/*') ?: [] as $file) {
            $last = \max($last, \preg_match('/^m(\d{4})_/', \basename($file), $found) === 1 ? (int) $found[1] : 0);
        }
        if ((\glob($this->projectRoot . "/migrations/m[0-9][0-9][0-9][0-9]_add_{$table}.schema.php") ?: []) !== []) {
            throw new InvalidArgumentException("There is already a migration that adds the table {$table}.");
        }

        return $this->file(\sprintf('migrations/m%04d_add_%s.schema.php', $last + 1, $table), <<<PHP
            use Atom\\DataBase\\Schema\\SchemaBuilder;
            use Atom\\DataBase\\Schema\\SchemaMigration;
            use Atom\\DataBase\\Schema\\TableDefinition;

            return new class implements SchemaMigration {
                public function up(SchemaBuilder \$schema): void
                {
                    \$schema->createTable('{$table}', static function (TableDefinition \$table): void {
                        \$table->id();
            %s            \$table->dateTime('created_at')->useCurrent();
                    });
                }

                public function down(SchemaBuilder \$schema): void
                {
                    \$schema->dropTable('{$table}');
                }
            };
            PHP, $columns, ['Make a copy of the database, then run: php atom.php migrate']);
    }

    public function module(string $name): GeneratedFile
    {
        $class = self::className($name);
        if (\is_dir("{$this->projectRoot}/Atom/Modules/{$class}")) {
            throw new InvalidArgumentException("There is already a module {$class}.");
        }
        $variable = 'MODULE_' . \strtoupper(\str_replace('-', '_', self::kebab($class)));

        return $this->file("Atom/Modules/{$class}/{$class}.php", <<<PHP
            namespace Atom\\Modules\\{$class};

            use Atom\\Atom;
            use Atom\\Modules\\Contract\\Module;
            use Atom\\Terminal\\Terminal;
            use Override;

            /**
             * Take it with `atom_module({$class}::class)`.
             */
            final class {$class} extends Module
            {
                /**
                 * Called at the start of every request, so it should only register routes and services.
                 */
                #[Override]
                public function boot(Atom \$app): void
                {
                }

                #[Override]
                public function registerCommands(Terminal \$terminal): Terminal
                {
                    return \$terminal;
                }
            %s}
            PHP, '', ["Add to 'enabled' in config/modul.php: '{$class}' => ['on' => (bool) env('{$variable}', false)],", "Switch it on in .env: {$variable}=true"]);
    }

    /**
     * File read by `$router->files('app/route')`.
     *
     * @param list<array<string, mixed>> $routes Each has `address`, one of `view`, `redirect` or `controller` with `action`, and
     *     `permission` or `public`; `method` is GET when it is not given
     */
    public function routes(string $name, array $routes): GeneratedFile
    {
        if (\preg_match('/^[a-z][a-z0-9\-]*$/D', $name) !== 1) {
            throw new InvalidArgumentException("\"{$name}\" cannot be the name of a file with routes. Write for example shop.");
        }
        $lines = $uses = [];
        foreach ($routes as $route) {
            $lines[] = '    ' . $this->route($route, $uses) . "\n";
        }
        if ($lines === []) {
            throw new InvalidArgumentException('Give at least one route.');
        }
        $uses['Atom\Router'] = true;
        \ksort($uses);
        $imports = \implode("\n", \array_map(static fn(string $class): string => "use {$class};", \array_keys($uses)));

        return $this->file("app/route/{$name}.php", <<<PHP
            {$imports}

            return static function (Router \$router): void {
            %s};
            PHP, \implode('', $lines));
    }

    public function exists(GeneratedFile $file): bool
    {
        return \is_file("{$this->projectRoot}/{$file->path}");
    }

    /**
     * @throws InvalidArgumentException When the file exists and may not be replaced
     */
    public function write(GeneratedFile $file, bool $isReplacing = false): void
    {
        if (!$isReplacing && $this->exists($file)) {
            throw new InvalidArgumentException("{$file->path} already exists.");
        }
        $path = "{$this->projectRoot}/{$file->path}";
        $directory = \dirname($path);
        if (!\is_dir($directory) && !@\mkdir($directory, 0775, true) && !\is_dir($directory)) {
            throw new RuntimeException("The directory of {$file->path} cannot be created.");
        }
        $temporary = $path . '.' . \bin2hex(\random_bytes(4)) . '.tmp';
        if (@\file_put_contents($temporary, $file->text) !== \strlen($file->text) || !@\rename($temporary, $path)) {
            @\unlink($temporary);
            throw new RuntimeException("The file {$file->path} cannot be written.");
        }
    }

    /**
     * @param array<string, mixed> $route
     * @param array<string, true> $uses
     */
    private function route(array $route, array &$uses): string
    {
        $text = static fn(string $key): string => \is_string($route[$key] ?? null) ? $route[$key] : '';
        $address = self::address($text('address'));
        $targets = \array_values(\array_filter(['view', 'redirect', 'controller'], static fn(string $key): bool => $text($key) !== ''));
        if (\count($targets) !== 1) {
            throw new InvalidArgumentException("The route {$address} needs exactly one of: view, redirect, controller.");
        }
        $method = \strtolower($text('method') ?: 'get');
        if (!\in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true) || ($method !== 'get' && $targets[0] !== 'controller')) {
            throw new InvalidArgumentException("The route {$address} has a wrong method. A view and a redirect use GET.");
        }
        if ($targets[0] === 'redirect') {
            return "\$router->redirect('{$address}', '" . self::address($text('redirect')) . "');";
        }

        $permission = $text('permission');
        $isPublic = ($route['public'] ?? false) === true;
        if ($isPublic === ($permission !== '') || ($permission !== '' && \preg_match('/^[\w.\-]+$/D', $permission) !== 1)) {
            throw new InvalidArgumentException("The route {$address} needs either \"permission\", or \"public\": true.");
        }
        $options = $isPublic ? "['public' => true]" : "['permission' => '{$permission}']";

        if ($targets[0] === 'view') {
            $view = $text('view');
            if (\preg_match('~^[\w\-]+(?:/[\w\-]+)*$~D', $view) !== 1) {
                throw new InvalidArgumentException("\"{$view}\" is not a correct name of a view. Write it as shop/cart.");
            }

            return "\$router->view('{$address}', '{$view}', options: {$options});";
        }

        $class = self::className($text('controller'));
        $action = $text('action') ?: 'index';
        $source = "{$this->projectRoot}/app/Controllers/{$class}.php";
        if (
            \preg_match('/^[a-z][A-Za-z0-9]*$/D', $action) !== 1 || !\is_file($source)
            || \preg_match('/\bpublic\s+function\s+' . $action . '\s*\(/', (string) \file_get_contents($source)) !== 1
        ) {
            throw new InvalidArgumentException("app/Controllers/{$class}.php has no public action {$action}.");
        }
        $uses["App\\Controllers\\{$class}"] = true;

        return "\$router->{$method}('{$address}', [{$class}::class, '{$action}'], {$options});";
    }

    /**
     * @param string $code With one `%s` for the part given separately
     * @param list<string> $next
     */
    private function file(string $path, string $code, string $part, array $next = []): GeneratedFile
    {
        $text = "<?php\n\ndeclare(strict_types=1);\n\n" . \implode($part, \explode('%s', $code, 2)) . "\n";
        try {
            PhpToken::tokenize($text, \TOKEN_PARSE);
        } catch (ParseError) {
            throw new InvalidArgumentException("PHP does not allow one of these names in {$path}. Choose other names.");
        }

        return new GeneratedFile($path, $text, $next);
    }

    /**
     * @param list<string> $written
     * @return array<string, array{kind: string, isOptional: bool}>
     */
    private static function fields(array $written): array
    {
        $fields = [];
        foreach ($written as $one) {
            if (\preg_match('/^([a-z][a-z0-9_]{0,50})(?::(\?)?([a-z]+))?$/D', $one, $found) !== 1 || !isset(self::FIELDS[$found[3] ?? 'string'])) {
                throw new InvalidArgumentException(
                    "\"{$one}\" is not a correct field. Write for example unit_price:money or note:?text. Types: " . \implode(', ', \array_keys(self::FIELDS)) . '.',
                );
            }
            if (\in_array($found[1], ['id', 'created_at'], true) || isset($fields[$found[1]])) {
                throw new InvalidArgumentException("The field \"{$found[1]}\" is already there.");
            }
            $fields[$found[1]] = ['kind' => $found[3] ?? 'string', 'isOptional' => ($found[2] ?? '') !== ''];
        }

        return $fields !== [] ? $fields : throw new InvalidArgumentException('Give at least one field, for example name:string.');
    }

    private static function className(string $name): string
    {
        return \preg_match('/^[A-Z][A-Za-z0-9]{0,60}$/D', $name) === 1
            ? $name
            : throw new InvalidArgumentException("\"{$name}\" is not a correct name of a class. Write for example ShopOrder.");
    }

    private static function tableName(string $table): string
    {
        return \preg_match('/^[a-z][a-z0-9_]{0,50}$/D', $table) === 1
            ? $table
            : throw new InvalidArgumentException("\"{$table}\" is not a correct name of a table. Write for example shop_orders.");
    }

    private static function address(string $address): string
    {
        return \preg_match(self::ADDRESS, $address) === 1 && !\str_contains($address, '//')
            ? $address
            : throw new InvalidArgumentException("\"{$address}\" is not a correct address. Write for example /shop/{id:\\d+}.");
    }

    private static function kebab(string $name): string
    {
        return \strtolower((string) \preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', $name));
    }
}
