<?php

declare(strict_types=1);

namespace Atom\Modules\Audit;

/**
 * Names removed from Atom and what to use instead. Add a line here with every such change, so that the audit of a project
 * can point at the places to correct.
 */
final class RenamedNames
{
    /** @var array<string, string> Variable of `.env` => what to do */
    public const array VARIABLES = [
        'APP_DOM' => 'Write MODULE_DOM instead.',
        'APP_SERVERS_TABLE' => 'Write CLUSTER_SERVERS_TABLE instead.',
        'APP_SERVERS_AUTO_REGISTER' => 'Write CLUSTER_SERVERS_AUTO_REGISTER instead.',
        'APP_SERVER_ID' => 'Remove it, or write APP_SERVER_UUID when runtime/state is not kept between deployments.',
        'APP_TEMPLATE_DATA_ON' => 'Write QUICK_ON instead; other settings are in config/quick.php.',
    ];

    /** @var array<string, array<string, string>> File in `config/` => section => what to do */
    public const array SECTIONS = [
        'app' => [
            'servers' => 'Move it to the section "servers" of config/cluster.php.',
            'dom' => 'Remove it; the module Dom is switched in config/modul.php.',
            'templateData' => 'Move it to config/quick.php.',
        ],
    ];

    /** @var array<string, string> Property or method of the application (with brackets) => what to use */
    public const array APPLICATION = [
        'dom' => 'atom_module(Dom::class)->html($html)',
        'browserDetector' => 'atom_module(VisitorStats::class)->browser()',
        'connectionInformation' => 'atom_module(VisitorStats::class)->connection()',
        'connectionIpId' => 'atom_module(VisitorStats::class)->connectionId()',
        'botDetector' => 'atom_module(VisitorStats::class)->bot()',
        'logEvent' => 'atom_module(VisitorStats::class)->events()',
        'shrink' => 'atom_module(Shrink::class)->minifier()',
        'webManifest' => 'atom_module(WebManifest::class)->manifest()',
        'updater()' => 'atom_module(Updater::class)->manager()',
        'serverDataVariable' => 'atom_module(AtomCluster::class)->servers()',
        'currentServerData' => '$app->server->uuid',
    ];

    /** @var array<string, string> Function => what to use */
    public const array FUNCTIONS = [
        'atom_exchange' => 'atom_module(AtomExchange::class)',
        'atom_access_guard' => 'atom_module(AccessGuard::class)',
    ];

    /** @var array<string, string> Class, or namespace ending with `\` => its new name; the first one that fits is used */
    public const array CLASSES = [
        'Atom\Component\Mail\\' => 'Atom\Modules\Mail\\',
        'Atom\Component\Task\\' => 'Atom\Modules\Queue\\',
        'Atom\Component\WebPush\\' => 'Atom\Modules\WebPush\\',
        'Atom\Component\Scheme\\' => 'Atom\Modules\SchemaOrg\\',
        'Atom\Component\Cleaning\\' => 'Atom\Modules\HtmlCleaner\\',
        'Atom\Images\\' => 'Atom\Modules\Images\\',
        'Atom\Cron\Cron' => 'Atom\Modules\Cron\CronJobs',
        'Atom\Cron\\' => 'Atom\Modules\Cron\\',
        'Atom\Updater\\' => 'Atom\Modules\Updater\\',
        'Atom\Dom\Dom' => 'Atom\Modules\Dom\HtmlDocument',
        'Atom\Shrink\Shrink' => 'Atom\Modules\Shrink\AssetMinifier',
        'Atom\Generate\Manifest\WebAppManifest' => 'Atom\Modules\WebManifest\WebAppManifest',
        'Atom\FileSystem\BrowserUploadManager' => 'Atom\Modules\Upload\BrowserUploadManager',
        'Atom\FileSystem\UploadFolderManager' => 'Atom\Modules\Upload\UploadFolderManager',
        'Atom\Security\FileSafetyScanner' => 'Atom\Modules\Upload\FileSafetyScanner',
        'Atom\Detect\BotDetector' => 'Atom\Modules\VisitorStats\BotDetector',
        'Atom\HttpFoundation\BrowserDetector' => 'Atom\Modules\VisitorStats\BrowserDetector',
        'Atom\HttpFoundation\ConnectionInformation' => 'Atom\Modules\VisitorStats\ConnectionInformation',
        'Atom\Log\LogEvent' => 'Atom\Modules\VisitorStats\LogEvent',
        'Atom\Security\ConnectionSaving' => 'Atom\Modules\VisitorStats\ConnectionSaving',
        'Atom\Security\ServerDataVariable' => 'Atom\Modules\AtomCluster\ServerRegistry',
        'Atom\Security\BannedEntity' => 'Atom\Modules\AccessGuard\BannedEntity',
        'Atom\Modules\UserAuth\UserModel' => 'Atom\User\UserModel',
        'Atom\Modules\UserAuth\Account' => 'Atom\User\Account',
        'Atom\Modules\UserAuth\LoginThrottle' => 'Atom\User\LoginThrottle',
        'Atom\Modules\UserAuth\PasswordConfirmation' => 'Atom\User\PasswordConfirmation',
        'Atom\Modules\Translation\FrameworkText' => 'Atom\Language\FrameworkText',
        'Atom\Modules\Translation\LocaleFormat' => 'Atom\Language\LocaleFormat',
    ];

    /** @var list<string> Directories that an update leaves behind; nothing uses them */
    public const array DIRECTORIES = [
        'Atom/Lib',
        'Atom/Report',
        'Atom/Images',
        'Atom/Cron',
        'Atom/Updater',
        'Atom/Dom',
        'Atom/Shrink',
        'Atom/Detect',
        'Atom/Component/Mail',
        'Atom/Component/Task',
        'Atom/Component/WebPush',
        'Atom/Component/Scheme',
        'Atom/Component/Cleaning',
        'Atom/Modules/String',
        'Atom/Modules/AtomWebDAV',
    ];

    public static function newClass(string $name): ?string
    {
        foreach (self::CLASSES as $old => $new) {
            if ($name === $old) {
                return $new;
            }
            if (\str_ends_with($old, '\\') && \str_starts_with($name . '\\', $old)) {
                return \rtrim($new . \substr($name, \strlen($old)), '\\');
            }
        }

        return null;
    }
}
