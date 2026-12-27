<?php

declare(strict_types=1);

namespace Tests\Atom\Kernel;

use Atom\AllowedValue\AllowedValues;
use Atom\Atom;
use Atom\Atpi\Atpi;
use Atom\Config\Config;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\FileSystem\FileSystem;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Log\T4LOG;
use Atom\Modules\Modul;
use Atom\Permission\Permissions;
use Atom\Quick\Quick;
use Atom\Router;
use Atom\Security\SafetyDataStructureVariable;
use Atom\Session\Session;
use Atom\Session\Store\FileSessionStore;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use ReflectionClass;
use ReflectionProperty;

/**
 * A small application for tests, without reading `.env`. The previous one and the configuration come back after a test.
 */
trait TestApplication
{
    private ?Atom $appBefore = null;

    /** @var array<string, mixed> */
    private array $configBefore = [];

    private string $appDirectory = '';

    #[Before]
    protected function rememberApplication(): void
    {
        $this->appBefore = isset(Atom::$app) ? Atom::$app : null;
        $this->configBefore = (array) new ReflectionProperty(Config::class, 'from')->getValue();
        // Another test may have left an application without a database.
        /** @var Atom $app */
        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        Atom::$app = $app;
    }

    #[After]
    protected function restoreApplication(): void
    {
        new ReflectionProperty(Config::class, 'from')->setValue(null, $this->configBefore);
        if ($this->appBefore !== null) {
            Atom::$app = $this->appBefore;
        }
        if ($this->appDirectory !== '') {
            self::removeDirectory($this->appDirectory);
        }
    }

    /**
     * @param array<string, mixed> $config Parts of the configuration, by the name of the file
     * @param list<string> $modules Modules to start, in this order
     */
    private function startApplication(?Database $database, array $config = [], array $modules = []): Atom
    {
        $loaded = new ReflectionProperty(Config::class, 'from');
        $loaded->setValue(null, [
            ...(array) $loaded->getValue(),
            'app' => ['debug' => false],
            'auth' => ['hashing' => ['driver' => 'bcrypt', 'bcryptCost' => 4]],
            ...$config,
        ]);
        DateTime::setMacro();
        if ($this->appDirectory === '') {
            $this->appDirectory = \dirname(__DIR__, 3) . '/runtime/temp/app_' . \bin2hex(\random_bytes(5));
            \mkdir($this->appDirectory, recursive: true);
        }

        /** @var Atom $app */
        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->log = new T4LOG(['logRootDir' => $this->appDirectory . '/log/']);
        $app->config = new ReflectionClass(Config::class)->newInstanceWithoutConstructor();
        $app->datetime = new DateTime();
        $app->request = Request::create();
        $app->response = Response::createIsolated();
        $app->router = new Router($app->request, $app->response);
        $app->atpi = new Atpi($app->router, null, null, null, ['on' => true, 'prefix' => 'atpi']);
        $app->quick = Quick::fromConfig();
        $app->db = $database;
        if ($database !== null) {
            $app->safetyDataStructureVariable = new SafetyDataStructureVariable($database, cacheTtl: 60);
            $app->allowedValues = AllowedValues::forApplication($app, $app->safetyDataStructureVariable, $config['database']['allowedValues'] ?? []);
            $app->allowedValues->forget();
        }
        $app->permissions = Permissions::forApplication($app, $config['permission'] ?? []);
        $app->modul = new Modul(
            ['enabled' => \array_fill_keys($modules, ['on' => true])],
            new FileSystem(),
            $app->log,
        );
        Atom::$app = CompleteApplication::of($app);
        foreach ($modules as $module) {
            $app->modul->get($module)?->boot($app);
        }

        return $app;
    }

    /**
     * Gives the application a session kept in a file.
     */
    private function startSession(Atom $app, string $id = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6'): Session
    {
        return $app->session = Session::forRequest(
            ['sessionName' => 'ATOM_SESSION'],
            new FileSessionStore($this->appDirectory . '/sessions'),
            Request::create(cookies: ['ATOM_SESSION' => $id]),
            Response::createIsolated(),
        );
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{int, mixed, Response} Status, `data` (or the whole answer when it is not ATPI) and the response
     */
    private function send(string $method, string $address, array $body = [], array $headers = []): array
    {
        $response = Response::createIsolated();
        [$path, $query] = [...\explode('?', $address, 2), ''];
        \parse_str($query, $values);
        $content = Atom::$app->handle(Request::fromRequest($method, $path, query: $values, post: $body, headers: $headers), $response);
        $answer = \json_decode($content, true);

        return [$response->getStatusCode(), \is_array($answer) && \array_key_exists('data', $answer) ? $answer['data'] : $answer ?? $content, $response];
    }

    private static function removeDirectory(string $directory): void
    {
        foreach (\is_dir($directory) ? \scandir($directory) ?: [] : [] as $name) {
            if ($name !== '.' && $name !== '..') {
                \is_dir("{$directory}/{$name}") ? self::removeDirectory("{$directory}/{$name}") : \unlink("{$directory}/{$name}");
            }
        }
        if (\is_dir($directory)) {
            \rmdir($directory);
        }
    }
}
