<?php

declare(strict_types=1);

namespace Atom\HttpFoundation;

use Atom\Async\Async;
use Atom\Controller;
use Atom\Session\Session;
use Atom\Support\DataRegistry;
use Atom\User\UserModel;
use Atom\View;
use Closure;

/**
 * Everything the kernel keeps about one visitor and one request.
 *
 * On a persistent server (Swoole / OpenSwoole / FrankenPHP worker) one kernel serves many visitors, also at the same
 * time, so these values must not live in the kernel itself.
 */
final class RequestScope
{
    private const string CONTEXT_KEY = 'atom.request_scope';
    private const int MAX_PARENT_COROUTINES = 64;

    public ?Request $request = null;
    public ?Response $response = null;
    public ?Session $session = null;
    public ?Controller $controller = null;
    public ?UserModel $user = null;
    public ?DataRegistry $data = null;
    public ?View $view = null;
    public string $layout = 'main';
    public string $headTag = '';
    public string $scheme = '';

    /** Language of the visitor, recognized by the module Translation on first use. */
    public ?string $locale = null;

    /** @var list<string>|null What the key or the token of the request may be used for; null after signing in */
    public ?array $permissionLimit = null;

    /** Number of the request, the same in every entry of the log and in the `X-Request-ID` header of ATPI. */
    public string $requestId = '';

    /** Finds the signed-in user on first use. */
    public ?Closure $userResolver = null;

    /** @var array<string, mixed> Values of modules made for this visitor */
    private array $values = [];

    /**
     * @template T
     * @param Closure(): T $create
     * @return T
     */
    public function remember(string $name, Closure $create): mixed
    {
        if (!\array_key_exists($name, $this->values)) {
            $this->values[$name] = $create();
        }

        return $this->values[$name];
    }

    public function hasValue(string $name): bool
    {
        return \array_key_exists($name, $this->values);
    }

    public function forgetValues(): void
    {
        $this->values = [];
    }

    /**
     * Creates the scope of a new visitor. Settings made while the application started are kept,
     * but the changes one visitor makes to them are not visible to the next one.
     */
    public function forVisitor(Request $request, Response $response, ?Session $session): self
    {
        $scope = new self();
        $scope->request = $request;
        $scope->response = $response;
        $scope->session = $session;
        $scope->layout = $this->layout;
        $scope->headTag = $this->headTag;
        $scope->scheme = $this->scheme;
        $scope->data = $this->data !== null ? clone $this->data : null;
        $scope->view = $this->view !== null ? clone $this->view : null;

        return $scope;
    }

    /**
     * Binds the scope to the current coroutine. Returns `false` outside coroutines, where requests run one after another.
     */
    public function bindToCoroutine(): bool
    {
        $coroutine = Async::resolveSwooleCoroutineClass();
        $id = $coroutine !== null ? self::number($coroutine::getCid()) : 0;

        return $coroutine !== null && $id > 0 && self::store($coroutine, $id, $this);
    }

    /**
     * Returns the scope of the current coroutine or of the coroutine that started it.
     */
    public static function ofCoroutine(): ?self
    {
        $coroutine = Async::resolveSwooleCoroutineClass();
        if ($coroutine === null) {
            return null;
        }

        $currentId = self::number($coroutine::getCid());
        $id = $currentId;
        for ($level = 0; $id > 0 && $level < self::MAX_PARENT_COROUTINES; $level++) {
            $context = $coroutine::getContext($id);
            if ($context instanceof \ArrayAccess && isset($context[self::CONTEXT_KEY])) {
                $scope = $context[self::CONTEXT_KEY];
                if ($scope instanceof self) {
                    if ($id !== $currentId) {
                        self::store($coroutine, $currentId, $scope);
                    }

                    return $scope;
                }
            }

            $id = self::number($coroutine::getPcid($id));
        }

        return null;
    }

    /**
     * @param mixed $id Answer of the extension, which is false when there is no such coroutine
     */
    private static function number(mixed $id): int
    {
        return \is_int($id) ? $id : 0;
    }

    private static function store(string $coroutine, int $id, self $scope): bool
    {
        $context = $coroutine::getContext($id);
        if (!$context instanceof \ArrayAccess) {
            return false;
        }

        $context[self::CONTEXT_KEY] = $scope;

        return true;
    }
}
