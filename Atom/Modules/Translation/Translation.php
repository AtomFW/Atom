<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use Atom\Atom;
use Atom\Config\Config;
use Atom\Config\Settings;
use Atom\DataBase\Database;
use Atom\Exception\NotFoundException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\Contract\AtomModuleInterface;
use Atom\Permission\PublicRoute;
use Atom\Terminal\Terminal;
use LogicException;
use Override;

/**
 * Texts of the application in many languages: from files, changed in the database when needed, and also in JavaScript.
 * The settings are in `config/translation.php`.
 */
final class Translation implements AtomModuleInterface
{
    public const string VERSION = '1.0.0';

    private ?Translator $translator = null;

    #[Override]
    public function getName(): string
    {
        return 'Translation';
    }

    #[Override]
    public function getVersion(): string
    {
        return self::VERSION;
    }

    #[Override]
    public function dependencies(): array
    {
        return [];
    }

    #[Override]
    public function boot(Atom $app): void
    {
        $settings = self::settings(Atom::$ROOT_DIR);
        if ($settings->usesDatabase && $app->db === null) {
            throw new LogicException('Texts changed in the application need a database. Set TRANSLATION_DATABASE=false to work without one.');
        }

        $store = $settings->usesDatabase
            ? new TranslationStore($app->db, isset($app->ramCache) ? $app->ramCache : null, $settings->cacheSeconds)
            : null;
        $this->translator = new Translator($settings, self::catalog($settings), $store, $app);
        $app->translator = $this->translator;
        if ($settings->usesPath()) {
            $translator = $this->translator;
            $app->on(Atom::EVENT_BEFORE_REQUEST, static fn() => $translator->openPath($app));
        }

        if ($settings->scriptGroups !== []) {
            $app->router->get($settings->scriptPath . '/{locale:[A-Za-z0-9-]+}', $this->sendToScript(...));
        }
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return new TranslationCommands($this)->register($terminal);
    }

    public function translator(): Translator
    {
        return $this->translator ?? throw new LogicException('The module Translation has not started yet.');
    }

    /**
     * Translator for the terminal, which works without the running application.
     */
    public function forTerminal(string $root, ?Database $database = null): Translator
    {
        $settings = self::settings($root);

        return new Translator(
            $settings,
            self::catalog($settings),
            $database === null ? null : new TranslationStore($database),
        );
    }

    /**
     * Texts for `AtomTranslate.load()`. Only groups from `scriptGroups` are given.
     */
    #[PublicRoute]
    private function sendToScript(Request $request, Response $response): string
    {
        $translator = $this->translator();
        $locale = Locale::tryNormalize(Settings::text($request->getRouteParam('locale')));
        $allowed = $translator->settings->scriptGroups;
        $wanted = $request->query('groups');
        $groups = \is_string($wanted) && $wanted !== '' ? \array_values(\array_unique(\explode(',', $wanted))) : $allowed;
        if ($locale === null || !\in_array($locale, $translator->locales(), true) || \array_diff($groups, $allowed) !== []) {
            throw new NotFoundException();
        }

        $content = $response->json($translator->forScript($groups, $locale));
        $response->setHeader('Cache-Control', 'public, no-cache');
        $response->withETag(\hash('xxh128', $content));

        return $response->isNotModified($request) ? '' : $content;
    }

    /**
     * Texts of the application, and the ones of the framework (`atom.*`) where the application has no own.
     */
    private static function catalog(TranslationSettings $settings): TranslationCatalog
    {
        return new TranslationCatalog([$settings->directory, __DIR__ . '/lang']);
    }

    private static function settings(string $root): TranslationSettings
    {
        $read = static fn(string $name): array => Config::isLoaded($name) ? Config::get($name) : [];

        return TranslationSettings::fromConfig($read('translation'), $read('app'), $root);
    }
}
