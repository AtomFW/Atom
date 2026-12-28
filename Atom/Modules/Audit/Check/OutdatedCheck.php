<?php

declare(strict_types=1);

namespace Atom\Modules\Audit\Check;

use Atom\Config\Env\EnvFile;
use Atom\Modules\Audit\AuditCheckInterface;
use Atom\Modules\Audit\AuditContext;
use Atom\Modules\Audit\Finding;
use Atom\Modules\Audit\ProjectCode;
use Atom\Modules\Audit\RenamedNames;
use FilesystemIterator;
use Override;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Names and files of older versions of Atom that the project still uses.
 */
final readonly class OutdatedCheck implements AuditCheckInterface
{
    #[Override]
    public function area(): string
    {
        return 'outdated';
    }

    #[Override]
    public function check(AuditContext $context): iterable
    {
        yield from $this->variables($context);
        yield from $this->sections($context);
        yield from $this->directories($context);

        $code = new ProjectCode($context->root);
        foreach ($context->projectFiles() as $relative => $file) {
            yield from $code->findings($relative, (string) \file_get_contents($file));
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function variables(AuditContext $context): iterable
    {
        try {
            $file = EnvFile::load($context->path('.env'));
        } catch (RuntimeException) {
            return;
        }
        foreach (RenamedNames::VARIABLES as $name => $advice) {
            $entry = $file->find($name);
            if ($entry !== null) {
                yield Finding::error("{$name} is no longer read, so this setting does nothing.", $advice, ".env:{$entry->line}");
            }
        }
        $cluster = $file->find('MODULE_ATOM_CLUSTER');
        if ($cluster !== null && \strtolower(\trim($cluster->value)) === 'false' && $context->config('cluster')->bool('on')) {
            yield Finding::error('MODULE_ATOM_CLUSTER=false switches off the cluster that CLUSTER_ON switches on.', 'Remove this line.', ".env:{$cluster->line}");
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function sections(AuditContext $context): iterable
    {
        foreach (RenamedNames::SECTIONS as $name => $sections) {
            foreach (\array_intersect_key($sections, $context->config($name)->all()) as $section => $advice) {
                yield Finding::warning("The section \"{$section}\" is no longer read.", $advice, "config/{$name}.php");
            }
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function directories(AuditContext $context): iterable
    {
        foreach (RenamedNames::DIRECTORIES as $directory) {
            if (\is_dir($context->path($directory)) && self::hasPhpFile($context->path($directory))) {
                yield Finding::warning('This directory was left by an older version of Atom and nothing uses it.', 'Delete it.', $directory);
            }
        }
    }

    private static function hasPhpFile(string $directory): bool
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                return true;
            }
        }

        return false;
    }
}
