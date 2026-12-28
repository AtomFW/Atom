<?php

declare(strict_types=1);

namespace Atom\Modules\Audit\Check;

use Atom\Modules\Audit\AuditCheckInterface;
use Atom\Modules\Audit\AuditContext;
use Atom\Modules\Audit\Finding;
use Atom\Runner\Runner;
use Atom\Terminal\ViewCheck;
use Atom\Terminal\ViewFiles;
use Override;

/**
 * Templates with mistakes, as in `view:check`, and PHP views hidden by a template of the same name.
 */
final readonly class ViewsCheck implements AuditCheckInterface
{
    #[Override]
    public function area(): string
    {
        return 'views';
    }

    #[Override]
    public function check(AuditContext $context): iterable
    {
        $files = new ViewFiles($context->root);
        $check = new ViewCheck($context->root);
        $runner = $context->app->runner ?? new Runner();
        foreach ($files->all(onlyTemplates: true) as $name) {
            foreach ($check->mistakes($name, $runner) as $mistake) {
                yield Finding::error(\str_replace($context->root . '/', '', $mistake), 'Correct the template, then run: php atom.php view:check', ViewFiles::label($name));
            }
            if (\is_file($files->path($name, isTemplate: false))) {
                yield Finding::warning('This file is not used, because a template of the same name exists.', 'Delete it.', ViewFiles::label($name, isTemplate: false));
            }
        }
    }
}
