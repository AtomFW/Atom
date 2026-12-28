<?php

declare(strict_types=1);

namespace Atom\Exception;

use Exception;

/**
 * A redirect would lead outside the application (HTTP 400).
 *
 * When the application itself chose the address of another site, use `redirectExternal()` or add the host to
 * `APP_REDIRECT_HOSTS`. Never do it for an address that came with the request.
 */
final class UnsafeRedirectException extends Exception
{
    /** @var string */
    protected $message = 'The redirect was refused, because its address leads outside this site.';

    /** @var int */
    protected $code = 400;

    public function __construct(public readonly string $address = '')
    {
        parent::__construct($this->message, $this->code);
    }
}
