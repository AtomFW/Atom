<?php

declare(strict_types=1);

namespace Atom\Modules\Audit\Check;

use Atom\Config\Settings;
use Atom\FileSystem\FileSystem;
use Atom\Log\T4LOG;
use Atom\Modules\Audit\AuditCheckInterface;
use Atom\Modules\Audit\AuditContext;
use Atom\Modules\Audit\Finding;
use Atom\Modules\Contract\AtomModuleInterface;
use Atom\Modules\Modul;
use Override;
use ReflectionClass;
use Throwable;

/**
 * `config/modul.php` compared with the modules that are installed.
 */
final readonly class ModulesCheck implements AuditCheckInterface
{
    private const string PLACE = 'config/modul.php';

    #[Override]
    public function area(): string
    {
        return 'modules';
    }

    #[Override]
    public function check(AuditContext $context): iterable
    {
        $configured = $context->modules();
        $installed = self::installed($context);

        foreach ($configured as $name => $isOn) {
            if (!\in_array($name, $installed, true)) {
                yield $isOn
                    ? Finding::error("The module {$name} is on, but it is not installed, so the application does not start.", 'Remove its entry.', self::PLACE)
                    : Finding::warning("There is no module {$name}.", 'Remove its entry.', self::PLACE);
            }
        }
        foreach (\array_diff($installed, \array_map(\strval(...), \array_keys($configured))) as $name) {
            yield Finding::warning("The module {$name} has no entry, so it is off.", 'Copy its entry from config/modul.php of this version of Atom.', self::PLACE);
        }
        foreach ($context->config('modul')->section('required')->all() as $name) {
            if (\is_string($name) && !($configured[$name] ?? false)) {
                yield Finding::error("The module {$name} is required, but it is off, so the application does not start.", 'Switch it on or remove it from "required".', self::PLACE);
            }
        }
        foreach (\array_keys($configured, true, true) as $name) {
            foreach (self::dependencies($name) as $needed) {
                if (!($configured[$needed] ?? false)) {
                    yield Finding::error("The module {$name} needs the module {$needed}, which is off, so the application does not start.", "Switch on {$needed}, or switch off {$name}.", self::PLACE);
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function installed(AuditContext $context): array
    {
        $log = new T4LOG(['logRootDir' => $context->path('runtime/log/')]);

        return new Modul([], new FileSystem(), $log, $context->path('Atom/Modules'))->discoverAvailableModules();
    }

    /**
     * @return list<string>
     */
    private static function dependencies(string $module): array
    {
        $class = "Atom\\Modules\\{$module}\\{$module}";
        try {
            if (!\is_subclass_of($class, AtomModuleInterface::class)) {
                return [];
            }

            return Settings::texts(new ReflectionClass($class)->newInstanceWithoutConstructor()->dependencies());
        } catch (Throwable) {
            return [];
        }
    }
}
