<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

use Atom\Atom;
use Atom\Config\Config;
use Atom\Modules\Contract\Module;
use Atom\Terminal\Terminal;
use Override;

/**
 * Updates of the application with migrations, backups and a way back.
 *
 *     $report = atom_module(Updater::class)->manager()->upgrade();
 *
 * Settings are in `config/updater.php`. The HTTP endpoint is off until `UPDATER_ENDPOINT_ON=true`.
 */
final class Updater extends Module
{
    private ?UpdateManager $manager = null;

    #[Override]
    public function boot(Atom $app): void
    {
        $endpoint = self::settings()['endpoint'] ?? null;
        if (\is_array($endpoint) && !empty($endpoint['on'])) {
            $this->manager($app)->registerRoutes($app);
        }
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return new UpdaterCommands()->register($terminal);
    }

    public function manager(?Atom $app = null): UpdateManager
    {
        $app ??= Atom::$app;

        return $this->manager ??= new UpdateManager(
            projectRoot: Atom::$ROOT_DIR,
            config: self::settings(),
            pdo: $app->db,
            tablePrefix: $app->db->tablePrefix ?? '',
            noDbMode: $app->isNoDbMode(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function settings(): array
    {
        $settings = Config::isLoaded('updater') ? Config::get('updater') : [];

        return \is_array($settings) ? $settings : [];
    }
}
