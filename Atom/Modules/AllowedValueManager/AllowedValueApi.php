<?php

declare(strict_types=1);

namespace Atom\Modules\AllowedValueManager;

use Atom\Atpi\Atpi;
use Atom\Atpi\AtpiEnvelope;
use Atom\Atpi\RequestFields;
use Atom\HttpFoundation\HttpStatus;
use Atom\HttpFoundation\Request;
use Closure;

/**
 * Addresses for managing allowed values over HTTP, under `/atpi/v1/values`. `AllowedValueAdmin` checks what the
 * signed-in person may do.
 */
final readonly class AllowedValueApi
{
    public function __construct(private AllowedValueManager $manager)
    {
    }

    public function register(Atpi $atpi): void
    {
        // Every route is checked by `AllowedValueAdmin`.
        $atpi->versionGroup('v1', function (Atpi $atpi): void {
            $atpi->group('/values', $this->addRoutes(...));
        }, isPublic: true);
    }

    private function addRoutes(Atpi $atpi): void
    {
        $list = '/{list:\w+\.\w+}';
        $value = $list . '/{key}';

        $atpi->get('', $this->answer(static fn(AllowedValueAdmin $admin): object => (object) $admin->lists()));
        $atpi->get('/history', $this->answer(static fn(AllowedValueAdmin $admin, RequestFields $fields): array => $admin->history(
            $fields->text('list'),
            $fields->number('limit') ?? 50,
            $fields->number('offset') ?? 0,
        )));
        $atpi->get($list, $this->answer(
            static fn(AllowedValueAdmin $admin, RequestFields $fields): array => $admin->values($fields->fromRoute('list')),
        ));
        $atpi->post($list, $this->answer(static fn(AllowedValueAdmin $admin, RequestFields $fields): array => ['id' => $admin->add(
            $fields->fromRoute('list'),
            $fields->text('key'),
            $fields->text('label'),
            $fields->text('description'),
            $fields->number('sort_order') ?? 100,
        )], HttpStatus::Created));
        $atpi->patch($value, $this->answer(static fn(AllowedValueAdmin $admin, RequestFields $fields) => $admin->change(
            $fields->fromRoute('list'),
            $fields->fromRoute('key'),
            $fields->optionalText('label'),
            $fields->optionalText('description'),
            $fields->number('sort_order'),
        )));
        $atpi->put("{$value}/active", $this->answer(static function (AllowedValueAdmin $admin, RequestFields $fields): void {
            $chosen = [$fields->fromRoute('list'), $fields->fromRoute('key')];
            $fields->flag('active') ? $admin->switchOn(...$chosen) : $admin->switchOff(...$chosen);
        }));
        $atpi->delete($value, $this->answer(
            static fn(AllowedValueAdmin $admin, RequestFields $fields) => $admin->delete($fields->fromRoute('list'), $fields->fromRoute('key')),
        ));
    }

    /**
     * @param Closure(AllowedValueAdmin, RequestFields): mixed $work
     * @return Closure(Request): AtpiEnvelope
     */
    private function answer(Closure $work, HttpStatus $status = HttpStatus::Ok): Closure
    {
        return fn(Request $request): AtpiEnvelope => AtpiEnvelope::success(
            $work($this->manager->admin(), new RequestFields($request)),
            status: $status,
        );
    }
}
