<?php

declare(strict_types=1);

namespace Atom\HttpFoundation;

use Throwable;

/**
 * Module that shows an error to the programmer instead of the error page for visitors. It is asked only when `APP_DEBUG=true`.
 */
interface ErrorPageInterface
{
    public function renderThrowable(Throwable $throwable, ?Request $request = null): string;
}
