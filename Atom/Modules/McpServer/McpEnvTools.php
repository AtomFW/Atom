<?php

declare(strict_types=1);

namespace Atom\Modules\McpServer;

use Atom\Config\Env\EnvAccessDeniedException;
use Atom\Config\Env\EnvManager;
use Atom\Config\Settings;
use Closure;
use InvalidArgumentException;
use stdClass;

/**
 * MCP tools working with single `.env` variables. PHP reads and writes the file; its content is never sent to the agent.
 */
final readonly class McpEnvTools
{
    /**
     * @param Closure(): EnvManager $env Resolved on every call, so the server configuration is always current
     */
    public function __construct(
        private Closure $env,
    ) {
    }

    public function register(McpServer $server): void
    {
        $key = ['type' => 'string', 'description' => 'Exact variable name, for example APP_LOCALE'];

        $server->registerTool(
            name: 'atom.env.list',
            description: 'List names of .env variables with their access level (denied, read-only, writable). Values are never returned.',
            inputSchema: self::schema(['all' => ['type' => 'boolean', 'description' => 'Also list variables that use their defaults']]),
            handler: $this->guarded(static fn(EnvManager $env, array $args): array => [
                'variables' => $env->list(($args['all'] ?? false) === true),
            ]),
        );

        $server->registerTool(
            name: 'atom.env.get',
            description: 'Read one ordinary .env variable. Passwords, tokens, keys, user names and the database identity are refused.',
            inputSchema: self::schema(['key' => $key], ['key']),
            handler: $this->guarded(static fn(EnvManager $env, array $args): array => $env->get(self::key($args))),
        );

        $server->registerTool(
            name: 'atom.env.set',
            description: 'Change one ordinary .env variable known to this Atom version. '
                . 'Secrets, addresses, security and MCP settings are refused.',
            inputSchema: self::schema(['key' => $key, 'value' => ['type' => ['string', 'number', 'boolean']]], ['key', 'value']),
            handler: $this->guarded(static function (EnvManager $env, array $args): array {
                $value = $args['value'] ?? null;
                if (!\is_scalar($value)) {
                    throw new InvalidArgumentException("Parameter 'value' must be a text, a number or true/false.");
                }

                return $env->set(self::key($args), $value);
            }),
            requiresWrite: true,
        );

        $server->registerTool(
            name: 'atom.env.validate',
            description: 'Check the .env file against the installed Atom version, or tell whether one variable exists in the PHP code. '
                . 'Values are never returned.',
            inputSchema: self::schema(['key' => $key]),
            handler: $this->guarded(static function (EnvManager $env, array $args): array {
                $env->assertEnabled();

                return isset($args['key']) ? $env->inspect(self::key($args)) : $env->validate();
            }),
        );
    }

    /**
     * @param Closure(EnvManager, array<string, mixed>): array<string, mixed> $tool
     * @return Closure(array<string, mixed>): array<string, mixed>
     */
    private function guarded(Closure $tool): Closure
    {
        return function (array $args) use ($tool): array {
            try {
                return $tool(($this->env)(), Settings::of($args)->all());
            } catch (EnvAccessDeniedException $e) {
                throw new PermissionDeniedMcpException($e->getMessage());
            }
        };
    }

    /**
     * @param array<string, mixed> $args
     */
    private static function key(array $args): string
    {
        $key = $args['key'] ?? null;
        if (!\is_string($key)) {
            throw new InvalidArgumentException("Parameter 'key' must be the name of one variable.");
        }

        return $key;
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function schema(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties !== [] ? $properties : new stdClass(),
            ...($required !== [] ? ['required' => $required] : []),
            'additionalProperties' => false,
        ];
    }
}
