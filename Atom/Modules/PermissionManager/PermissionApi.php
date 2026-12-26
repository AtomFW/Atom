<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use Atom\Atom;
use Atom\Atpi\Atpi;
use Atom\Atpi\AtpiEnvelope;
use Atom\Atpi\RequestFields;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\HttpStatus;
use Atom\HttpFoundation\Request;
use Atom\Modules\UserAuth\PasswordConfirmation;
use Closure;
use InvalidArgumentException;

/**
 * Addresses for managing permissions over HTTP, under `/atpi/v1/permissions`. They only pass the values on:
 * `PermissionAdmin` checks what the signed-in person may do, also in the place they ask about.
 */
final readonly class PermissionApi
{
    private const int MAX_ASKED = 100;

    public function __construct(private PermissionManager $manager)
    {
    }

    public function register(Atpi $atpi): void
    {
        // Every route is checked by `PermissionAdmin`, also for the place it concerns.
        $atpi->versionGroup('v1', function (Atpi $atpi): void {
            $atpi->group('/permissions', $this->addRoutes(...));
        }, isPublic: true);
    }

    private function addRoutes(Atpi $atpi): void
    {
        $atpi->get('/me', self::me(...));

        $atpi->get('/list', fn(): object => (object) $this->manager->admin()->permissions());
        $atpi->get('/history', $this->read(static fn(PermissionAdmin $admin, RequestFields $fields): array => $admin->history(
            $fields->number('user'),
            $fields->text('role'),
            $fields->number('limit') ?? 50,
            $fields->number('offset') ?? 0,
        )));

        $atpi->get('/roles', fn(): array => $this->manager->admin()->roles());
        $atpi->post('/roles', $this->change(static fn(PermissionAdmin $admin, RequestFields $fields) => $admin->createRole(
            $fields->text('name'),
            $fields->text('label'),
            $fields->text('description'),
            $fields->names('inherits') ?? [],
        ), HttpStatus::Created));
        $atpi->patch('/roles/{role}', $this->change(static fn(PermissionAdmin $admin, RequestFields $fields) => $admin->updateRole(
            $fields->fromRoute('role'),
            $fields->optionalText('label'),
            $fields->optionalText('description'),
            $fields->names('inherits'),
        )));
        $atpi->delete('/roles/{role}', $this->change(
            static fn(PermissionAdmin $admin, RequestFields $fields) => $admin->deleteRole($fields->fromRoute('role')),
        ));
        $atpi->put('/roles/{role}/rules', $this->change(static function (PermissionAdmin $admin, RequestFields $fields): PermissionResult {
            $permission = $fields->text('permission');

            return self::isAllowed($fields)
                ? $admin->allowRole($fields->fromRoute('role'), $permission)
                : $admin->denyRole($fields->fromRoute('role'), $permission);
        }));
        $atpi->delete('/roles/{role}/rules', $this->change(
            static fn(PermissionAdmin $admin, RequestFields $fields) => $admin->clearRole($fields->fromRoute('role'), $fields->text('permission')),
        ));

        $atpi->put('/roles/{role}/active', $this->change(static fn(PermissionAdmin $admin, RequestFields $fields) => $fields->flag('active')
            ? $admin->switchOnRole($fields->fromRoute('role'))
            : $admin->switchOffRole($fields->fromRoute('role'))));

        $atpi->get('/requests', fn(): array => $this->manager->admin()->requests());
        $atpi->get('/requests/{id:\d+}/effect', $this->read(
            static fn(PermissionAdmin $admin, RequestFields $fields): array => $admin->previewRequest((int) $fields->fromRoute('id'))->toArray(),
        ));
        $atpi->post('/requests/{id:\d+}/approve', $this->decide(
            static fn(PermissionAdmin $admin, RequestFields $fields) => $admin->approve((int) $fields->fromRoute('id')),
        ));
        $atpi->post('/requests/{id:\d+}/reject', $this->decide(
            static fn(PermissionAdmin $admin, RequestFields $fields) => $admin->reject((int) $fields->fromRoute('id'), $fields->text('note')),
        ));

        if ($this->manager->parts()->apiKeys) {
            $this->addKeyRoutes($atpi);
        }

        $atpi->get('/users/{user:\d+}', $this->read(static function (PermissionAdmin $admin, RequestFields $fields): array {
            $access = $admin->accessOf((int) $fields->fromRoute('user'), $fields->text('in'));

            // An empty map must stay a map in JSON, not become a list.
            return [...$access, 'allow' => (object) $access['allow'], 'deny' => (object) $access['deny']];
        }));
        $atpi->put('/users/{user:\d+}/main-role', $this->change(
            static fn(PermissionAdmin $admin, RequestFields $fields) => $admin->setMainRole((int) $fields->fromRoute('user'), $fields->text('role')),
        ));
        $atpi->put('/users/{user:\d+}/roles', $this->change(static fn(PermissionAdmin $admin, RequestFields $fields) => $admin->assignRole(
            (int) $fields->fromRoute('user'),
            $fields->text('role'),
            $fields->text('in'),
            $fields->number('until'),
            $fields->text('note'),
        )));
        $atpi->delete('/users/{user:\d+}/roles', $this->change(static fn(PermissionAdmin $admin, RequestFields $fields) => $admin->removeRole(
            (int) $fields->fromRoute('user'),
            $fields->text('role'),
            $fields->text('in'),
        )));
        $atpi->put('/users/{user:\d+}/rules', $this->change(static function (PermissionAdmin $admin, RequestFields $fields): PermissionResult {
            $values = [
                (int) $fields->fromRoute('user'),
                $fields->text('permission'),
                $fields->text('in'),
                $fields->number('until'),
                $fields->text('note'),
            ];

            return self::isAllowed($fields) ? $admin->allow(...$values) : $admin->deny(...$values);
        }));
        $atpi->delete('/users/{user:\d+}/rules', $this->change(static fn(PermissionAdmin $admin, RequestFields $fields) => $admin->clear(
            (int) $fields->fromRoute('user'),
            $fields->text('permission'),
            $fields->text('in'),
        )));
    }

    /**
     * Keys of the signed-in person under `/keys`, and of others under `/users/{user}/keys`.
     */
    private function addKeyRoutes(Atpi $atpi): void
    {
        $me = static fn(): int => PermissionActor::idOf(Atom::$app->user ?? throw new ForbiddenException());
        $user = static fn(Request $request): int => (int) new RequestFields($request)->fromRoute('user');

        $atpi->post('/keys', function (Request $request) use ($me): AtpiEnvelope {
            $fields = new RequestFields($request);
            $this->assertPasswordTyped();

            return AtpiEnvelope::success($this->manager->apiKeys()->create(
                $me(),
                $fields->text('name'),
                $fields->names('permissions') ?? [],
                $fields->number('until'),
            ), status: HttpStatus::Created);
        });
        foreach (['' => $me, '/users/{user:\d+}' => $user] as $path => $owner) {
            $atpi->get("{$path}/keys", fn(Request $request): array => $this->manager->apiKeys()->of($owner($request)));
            $atpi->delete("{$path}/keys/{id:\\d+}", function (Request $request) use ($owner): AtpiEnvelope {
                $this->manager->apiKeys()->remove($owner($request), (int) new RequestFields($request)->fromRoute('id'));

                return AtpiEnvelope::success();
            });
        }
    }

    /**
     * Roles of the visitor and answers about the permissions in `ask`, for hiding buttons.
     *
     * @return array{roles: list<string>, can: object}
     */
    private static function me(Request $request): array
    {
        $fields = new RequestFields($request);
        $mine = Atom::$app->permissions->current();
        $in = $fields->text('in');
        $asked = $fields->names('ask') ?? [];
        if (\count($asked) > self::MAX_ASKED) {
            throw PermissionChangeException::invalid('Ask about up to ' . self::MAX_ASKED . ' permissions at once.');
        }

        try {
            return ['roles' => $mine->roles($in), 'can' => (object) $mine->answers($asked, $in)];
        } catch (InvalidArgumentException $e) {
            throw PermissionChangeException::invalid($e->getMessage());
        }
    }

    /**
     * @param Closure(PermissionAdmin, RequestFields): array<array-key, mixed> $read
     * @return Closure(Request): array<array-key, mixed>
     */
    private function read(Closure $read): Closure
    {
        return fn(Request $request): array => $read($this->manager->admin(), new RequestFields($request));
    }

    /**
     * With `preview=1` nothing changes and the answer tells what would. A change that needs a second person gives the
     * status 202 and the number of the request.
     *
     * @param Closure(PermissionAdmin, RequestFields): PermissionResult $change
     * @return Closure(Request): AtpiEnvelope
     */
    private function change(Closure $change, HttpStatus $status = HttpStatus::Ok): Closure
    {
        return function (Request $request) use ($change, $status): AtpiEnvelope {
            $fields = new RequestFields($request);
            $admin = $this->manager->admin();
            if ($fields->text('preview') !== '' && $fields->flag('preview')) {
                return AtpiEnvelope::success($admin->preview(static fn(PermissionAdmin $admin) => $change($admin, $fields))->toArray());
            }
            $this->assertPasswordTyped();
            $result = $change($admin, $fields);

            return $result->isDone()
                ? AtpiEnvelope::success(status: $status)
                : AtpiEnvelope::success(['request_id' => $result->requestId], status: HttpStatus::Accepted);
        };
    }

    /**
     * @param Closure(PermissionAdmin, RequestFields): void $decide
     * @return Closure(Request): AtpiEnvelope
     */
    private function decide(Closure $decide): Closure
    {
        return function (Request $request) use ($decide): AtpiEnvelope {
            $admin = $this->manager->admin();
            $this->assertPasswordTyped();
            $decide($admin, new RequestFields($request));

            return AtpiEnvelope::success();
        };
    }

    private function assertPasswordTyped(): void
    {
        if ($this->manager->parts()->confirmPassword) {
            PasswordConfirmation::forApplication(Atom::$app)->assertConfirmed();
        }
    }

    private static function isAllowed(RequestFields $fields): bool
    {
        return match ($fields->text('effect')) {
            'allow' => true,
            'deny' => false,
            default => throw RequestFields::wrong('effect', 'allow or deny'),
        };
    }
}
