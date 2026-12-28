<?php

declare(strict_types=1);

namespace Atom\Modules\Audit;

use Atom\Atom;
use Atom\Config\LoadEnvironmentVariables;
use Atom\Config\Settings;
use Atom\DataBase\Database;
use Closure;
use Throwable;

/**
 * What the checks look at: the directory of the project, its configuration as the files give it now (not the cached one),
 * the database, and the running application when there is one.
 */
final class AuditContext
{
    /** @var array<string, array<string, mixed>|Throwable|string|null> */
    private array $files = [];

    private bool $isEnvironmentLoaded = false;

    /**
     * @param (Closure(): ?Database)|null $database Connects on first use; null means that the database is not checked
     */
    public function __construct(
        public readonly string $root,
        private readonly ?Closure $database = null,
        public readonly ?Atom $app = null,
    ) {
    }

    public function path(string $relative): string
    {
        return $this->root . '/' . $relative;
    }

    /**
     * Whole `config/<name>.php`; empty when it cannot be used, which the area `config` reports.
     */
    public function config(string $name): Settings
    {
        $values = $this->configFile($name);

        return Settings::of(\is_array($values) ? $values : []);
    }

    /**
     * Settings of the choice named in `default`.
     */
    public function chosen(string $name): Settings
    {
        $config = $this->config($name);

        return $config->section('choices')->section($config->string('default'));
    }

    /**
     * @return array<string, mixed>|Throwable|string|null Values, the reason why PHP stopped, the type of a wrong answer, or null
     *     when there is no such file
     */
    public function configFile(string $name): array|Throwable|string|null
    {
        if (\array_key_exists($name, $this->files)) {
            return $this->files[$name];
        }
        if (!$this->isEnvironmentLoaded) {
            $this->isEnvironmentLoaded = true;
            try {
                LoadEnvironmentVariables::loadProjectFile($this->root);
            } catch (Throwable) {
                // The area `env` shows the wrong line.
            }
        }
        $file = $this->path("config/{$name}.php");
        if (!\is_file($file)) {
            return $this->files[$name] = null;
        }
        try {
            // Its variables and `$this` stay away from this object.
            $values = (static fn(): mixed => require $file)();
        } catch (Throwable $e) {
            return $this->files[$name] = $e;
        }

        return $this->files[$name] = \is_array($values) ? Settings::of($values)->all() : \get_debug_type($values);
    }

    public function isProduction(): bool
    {
        return \in_array(\strtolower($this->config('app')->string('env', 'production')), ['production', 'prod', ''], true);
    }

    /**
     * Modules from `config/modul.php` with the information whether they are on.
     *
     * @return array<string, bool>
     */
    public function modules(): array
    {
        $config = $this->config('modul')->all();
        $enabled = \is_array($config['enabled'] ?? null) ? $config['enabled'] : \array_diff_key($config, ['required' => 1, 'options' => 1, 'enabled' => 1]);
        $modules = [];
        foreach ($enabled as $name => $value) {
            if (\is_int($name)) {
                $modules[Settings::text(\is_scalar($value) ? $value : '')] = true;
            } else {
                $modules[$name] = \is_array($value) ? (bool) ($value['on'] ?? $value['enabled'] ?? true) : (bool) $value;
            }
        }

        return $modules;
    }

    public function isModuleOn(string $name): bool
    {
        return $this->modules()[$name] ?? false;
    }

    public function usesDatabase(): bool
    {
        $app = $this->config('app')->all();

        return !Atom::resolveMicroserviceMode($app)
            && !Atom::resolveFlag($app['noDB'] ?? false)
            && !Atom::resolveFlag($this->config('database')->all()['noDB'] ?? false);
    }

    /**
     * @throws Throwable When it does not answer
     */
    public function database(): ?Database
    {
        return $this->database !== null && $this->usesDatabase() ? ($this->database)() : null;
    }

    /**
     * PHP files written for the project, by their path from its directory.
     *
     * @return iterable<string, string> Path from the directory of the project => full path
     */
    public function projectFiles(): iterable
    {
        foreach (\glob($this->root . '/*.php') ?: [] as $file) {
            yield \basename($file) => $file;
        }
        foreach (['app', 'config', 'migrations', 'public', 'resources', 'routes'] as $directory) {
            yield from $this->filesIn($directory);
        }
    }

    /**
     * @return iterable<string, string>
     */
    private function filesIn(string $directory): iterable
    {
        foreach (\is_dir($this->path($directory)) ? \scandir($this->path($directory)) ?: [] : [] as $name) {
            $relative = "{$directory}/{$name}";
            if (\in_array($name, ['.', '..', 'node_modules', 'vendor'], true) || \is_link($this->path($relative))) {
                continue;
            }
            if (\is_dir($this->path($relative))) {
                yield from $this->filesIn($relative);
            } elseif (\str_ends_with($name, '.php')) {
                yield $relative => $this->path($relative);
            }
        }
    }
}
