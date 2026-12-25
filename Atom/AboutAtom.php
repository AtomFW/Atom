<?php

declare(strict_types=1);

return (static fn(array $about): array => [
    ...$about,
    'versionFloat' => (float) $about['version'],
])([
    'name' => 'Atom',
    'description' => 'Atom high-performance stateless PHP 8.6+ framework',
    /**
     * Single source of truth for the Atom core version: change only this value to release a new one.
     * The CLI, `atom.core.version`, MCP server, updater, and backups read it; `versionFloat` is derived.
     */
    'version' => '4.0.0',
    'php' => '8.6.0',
    'author' => 'Timonix',
]);
