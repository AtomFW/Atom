<?php

declare(strict_types=1);

namespace Atom\Modules\Audit\Check;

use Atom\Config\Env\EnvCatalog;
use Atom\Config\Env\EnvFile;
use Atom\Config\Env\EnvIssue;
use Atom\Config\Env\EnvValidator;
use Atom\Modules\Audit\AuditCheckInterface;
use Atom\Modules\Audit\AuditContext;
use Atom\Modules\Audit\Finding;
use Atom\Modules\Audit\RenamedNames;
use Atom\Modules\Audit\Severity;
use Override;
use RuntimeException;

/**
 * The file `.env`: the same check as `env:validate`.
 */
final readonly class EnvironmentCheck implements AuditCheckInterface
{
    #[Override]
    public function area(): string
    {
        return 'env';
    }

    #[Override]
    public function check(AuditContext $context): iterable
    {
        try {
            $file = EnvFile::load($context->path('.env'));
        } catch (RuntimeException $e) {
            yield Finding::error($e->getMessage(), 'Copy .env.example to .env and fill it in.', '.env');

            return;
        }

        foreach (new EnvValidator(new EnvCatalog($context->root))->check($file) as $issue) {
            // The area `outdated` tells what to write instead.
            if (isset(RenamedNames::VARIABLES[$issue->key])) {
                continue;
            }
            yield new Finding(
                match ($issue->severity) {
                    EnvIssue::ERROR => Severity::Error,
                    EnvIssue::WARNING => Severity::Warning,
                    default => Severity::Info,
                },
                $issue->key !== '' ? "{$issue->key} {$issue->message}" : $issue->message,
                place: '.env' . ($issue->line !== null ? ":{$issue->line}" : ''),
            );
        }
    }
}
