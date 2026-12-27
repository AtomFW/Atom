<?php

declare(strict_types=1);

namespace Atom\Modules\Queue;

use Atom\Atom;
use Atom\Modules\Contract\Module;
use Atom\Modules\Mail\MailerFactory;
use Atom\Modules\Queue\Handlers\EmailHandler;
use Atom\Modules\Queue\Handlers\ImageResizeHandler;
use Atom\Modules\Queue\Tasks\EmailTask;
use Atom\Modules\Queue\Tasks\ImageResizeTask;
use Closure;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Throwable;

/**
 * Tasks done later by a worker, kept in Redis or in the database.
 *
 *     $queue = atom_module(Queue::class)->manager(['drivers' => ['main' => ['dsn' => 'redis://127.0.0.1:6379/tasks']]]);
 *
 * Emails need the module `Mail`; without it they are only written in `runtime/log/email.log`.
 */
final class Queue extends Module
{
    /**
     * @param QueueConfig|array<string, mixed> $config
     * @param array<string, array<int, callable>|callable> $handlers By the class of the task; they replace the ones of the module
     * @param (callable(Throwable): void)|null $onFailure By default failures go to the log
     */
    public function manager(#[SensitiveParameter] QueueConfig|array $config, array $handlers = [], ?callable $onFailure = null): QueueManager
    {
        return new QueueManager($config, [...self::handlers(), ...$handlers], $onFailure ?? self::writeInLog());
    }

    /**
     * @return array<class-string, callable>
     */
    private static function handlers(): array
    {
        $logger = isset(Atom::$app) && isset(Atom::$app->log) ? Atom::$app->log : new NullLogger();

        return [
            EmailTask::class => static function (EmailTask $task) use ($logger): void {
                $mailer = \class_exists(MailerFactory::class) ? new MailerFactory(logger: $logger) : null;
                new EmailHandler($mailer, logger: $logger)($task);
            },
            ImageResizeTask::class => new ImageResizeHandler(),
        ];
    }

    private static function writeInLog(): Closure
    {
        return static function (Throwable $e): void {
            if (isset(Atom::$app) && isset(Atom::$app->log)) {
                Atom::$app->log->captureThrowable($e, 'queue');
            }
        };
    }
}
