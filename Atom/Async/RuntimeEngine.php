<?php

declare(strict_types=1);

namespace Atom\Async;

/**
 * Normalized PHP SAPI / asynchronous server engine identifier.
 */
enum RuntimeEngine: string
{
    case FpmFastCgi = 'fpm-fcgi';
    case FastCgi = 'cgi-fcgi';
    case Swoole = 'swoole';
    case OpenSwoole = 'openswoole';
    case FrankenPhp = 'frankenphp';
    case LiteSpeed = 'litespeed';
    case Cli = 'cli';
    case CliServer = 'cli-server';
    case HttpSapi = 'http-sapi';
}
