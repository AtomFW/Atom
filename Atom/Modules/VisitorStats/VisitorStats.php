<?php

declare(strict_types=1);

namespace Atom\Modules\VisitorStats;

use Atom\Atom;
use Atom\Config\Settings;
use Atom\Modules\Contract\Module;
use Override;
use RuntimeException;
use Throwable;

/**
 * What the browser and the network say about a visitor, the table `connections` and the log of events `system_events`.
 *
 *     $stats = atom_module(VisitorStats::class);
 *     $stats->browser()->isMobile();
 *     $stats->bot()->isBot();
 *     $stats->events()?->add('server', 'server_reload', 'info', 'admin', 'Reloaded by hand');
 *
 * Nothing is computed before it is needed. A connection is saved after the request, when possible after the page was sent.
 * Settings are in `config/app.php`: `browserDetector`, `connectionInformation`, `botDetection`, `connectionSaving` and
 * `actionEventSaving`.
 */
final class VisitorStats extends Module
{
    private const string CONNECTION = 'VisitorStats.connection_id';
    private const int TOO_MANY_REQUESTS = 429;

    private ?ConnectionSaving $saving = null;

    #[Override]
    public function boot(Atom $app): void
    {
        $savesConnections = self::isOn($app, 'connectionSaving');
        if (self::isOn($app, 'actionEventSaving') && !$savesConnections && $app->isDatabaseEnabled()) {
            $app->log->critical('connectionSaving must be enabled when actionEventSaving is active.');
            throw new RuntimeException('connectionSaving must be on');
        }
        if (!$savesConnections) {
            return;
        }

        $app->on(Atom::EVENT_AFTER_REQUEST, function () use ($app): void {
            // A flood of refused requests must not fill the table.
            if ($app->response?->getStatusCode() === self::TOO_MANY_REQUESTS) {
                return;
            }

            if ($app->runtime->canReturnResponseAndContinue()) {
                $app->afterResponse(fn() => $this->saveConnection($app), name: 'visitor_stats.save_connection');
            } else {
                $this->saveConnection($app);
            }
        });
    }

    /**
     * Name, version and system of the browser.
     */
    public function browser(): BrowserDetector
    {
        $app = Atom::$app;

        return $app->rememberForVisitor(
            'VisitorStats.browser',
            static fn(): BrowserDetector => new BrowserDetector($app->currentRequest()->getUserAgent()),
        );
    }

    /**
     * More exact data about the browser and the device, from the package `whichbrowser/parser`.
     */
    public function connection(): ConnectionInformation
    {
        $app = Atom::$app;

        return $app->rememberForVisitor('VisitorStats.connection', static fn(): ConnectionInformation => new ConnectionInformation(
            cache: $app->getCache(),
            logger: $app->log,
            userAgent: $app->currentRequest()->getUserAgent(),
            extends: Atom::resolveFlag(self::settings($app, 'connectionInformation')['extension'] ?? false),
        ));
    }

    public function bot(): BotDetector
    {
        $app = Atom::$app;

        return $app->rememberForVisitor('VisitorStats.bot', static function () use ($app): BotDetector {
            $settings = self::settings($app, 'botDetection');
            $file = $settings['isBotFile'] ?? null;

            return new BotDetector(
                logger: $app->log,
                userAgent: $app->currentRequest()->getUserAgent(),
                extends: Atom::resolveFlag($settings['extension'] ?? false),
                isBotFile: \is_string($file) && $file !== '' ? $file : BotDetector::DEFAULT_IS_BOT_FILE,
            );
        });
    }

    /**
     * Id of the row of this visitor in the table `connections`, added on first use. Zero without a database.
     */
    public function connectionId(): int
    {
        $app = Atom::$app;

        return $app->rememberForVisitor(self::CONNECTION, fn(): int => $this->saving($app)->add(
            $app->currentRequest(),
            self::isOn($app, 'browserDetector') && !$app->isAtpiMode() && !$app->isLiveDataMode() && !$app->isMicroserviceMode()
                ? $this->browser()->toArray()
                : [],
            self::isOn($app, 'connectionInformation') ? $this->connection()->toArray() : [],
            self::isOn($app, 'botDetection') ? $this->bot()->toArray() : [],
        ));
    }

    /**
     * Log of important events, signed with the person who is signed in now. Null when `actionEventSaving` is off.
     */
    public function events(): ?LogEvent
    {
        $app = Atom::$app;
        if (!self::isOn($app, 'actionEventSaving')) {
            return null;
        }

        $events = $app->rememberForVisitor('VisitorStats.events', fn(): LogEvent => new LogEvent(
            database: $app->isDatabaseEnabled() ? $app->db : null,
            log: $app->log,
            datetime: $app->datetime,
            cache: $app->safetyDataStructureVariable,
            connectionIpId: $app->isDatabaseEnabled() ? $this->connectionId() : 0,
            server: $app->server,
            noDb: $app->isNoDbMode(),
        ));

        $user = $app->session?->peek('user');

        return $events->forUser(\is_int($user) || \is_string($user) ? $user : null);
    }

    /**
     * The statistics must not break a page that is ready, so an error goes only to the log.
     */
    private function saveConnection(Atom $app): void
    {
        try {
            $this->connectionId();
        } catch (Throwable $e) {
            $app->log->error(
                'The connection of the visitor was not saved. If the table is missing, create it with: php atom.php migrate',
                ['exception' => $e],
            );
        }
    }

    private function saving(Atom $app): ConnectionSaving
    {
        return $this->saving ??= new ConnectionSaving(
            $app->isDatabaseEnabled() ? $app->db : null,
            $app->datetime,
            $app->log,
            $app->server,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function settings(Atom $app, string $name): array
    {
        $settings = $app->config->get('app')[$name] ?? [];

        return \is_array($settings) ? Settings::of($settings)->all() : ['on' => $settings];
    }

    private static function isOn(Atom $app, string $name): bool
    {
        return Atom::resolveFlag(self::settings($app, $name)['on'] ?? false);
    }
}
