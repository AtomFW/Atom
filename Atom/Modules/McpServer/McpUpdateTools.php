<?php

declare(strict_types=1);

namespace Atom\Modules\McpServer;

use Atom\Config\Settings;
use Atom\Modules\Updater\Package\PackageDeniedException;
use Atom\Modules\Updater\Package\PackageException;
use Atom\Modules\Updater\Package\PackageUpdates;
use Closure;
use InvalidArgumentException;
use stdClass;

/**
 * MCP tools with which an agent sends an update of the application as a ZIP or RAR archive, in parts that fit in one request.
 *
 * Starting, installing and taking back need `UPDATER_PACKAGE_TOKEN`, which the agent gets from a person.
 */
final readonly class McpUpdateTools
{
    /**
     * @param Closure(): PackageUpdates $updates
     * @param Closure(): int $partBytes Most bytes of the archive in one call, before Base64
     * @param Closure(): string $sender Who calls the tool, for the log
     */
    public function __construct(
        private Closure $updates,
        private Closure $partBytes,
        private Closure $sender,
    ) {
    }

    public function register(McpServer $server): void
    {
        $token = ['type' => 'string', 'description' => 'Value of UPDATER_PACKAGE_TOKEN from .env of the application, given by a person'];
        $upload = ['type' => 'string', 'description' => 'uploadId returned by atom.update.begin'];

        $server->registerTool(
            name: 'atom.update.history',
            description: 'Show whether updates from packages are allowed, which archives the server can unpack, and the latest updates.',
            inputSchema: self::schema([]),
            handler: $this->explained(static fn(PackageUpdates $updates): array => $updates->history()),
        );
        $server->registerTool(
            name: 'atom.update.begin',
            description: 'Begin sending an update of the application as a .zip or .rar archive. Its files will go to the main folder of the '
                . 'application (app/..., config/..., public/...). Then send parts with atom.update.chunk and finish with atom.update.install.',
            inputSchema: self::schema([
                'token' => $token,
                'name' => ['type' => 'string', 'description' => 'Name of the archive, for example shop-1.2.zip'],
                'size' => ['type' => 'integer', 'description' => 'Size of the archive in bytes'],
                'sha256' => ['type' => 'string', 'description' => 'SHA-256 of the archive, 64 hexadecimal digits'],
            ], ['token', 'name', 'size', 'sha256']),
            handler: $this->explained(fn(PackageUpdates $updates, Settings $args): array => [
                'uploadId' => $updates->begin(
                    $args->string('token'),
                    $args->string('name'),
                    $args->int('size'),
                    $args->string('sha256'),
                    ($this->sender)(),
                ),
                'partBytes' => ($this->partBytes)(),
            ]),
            requiresWrite: true,
        );
        $server->registerTool(
            name: 'atom.update.chunk',
            description: 'Send the next part of the archive, at most partBytes bytes before Base64. When accepted is false, go on from received.',
            inputSchema: self::schema([
                'uploadId' => $upload,
                'offset' => ['type' => 'integer', 'description' => 'Position of the part in the archive, 0 for the first one'],
                'data' => ['type' => 'string', 'description' => 'The part in Base64'],
            ], ['uploadId', 'offset', 'data']),
            handler: $this->explained(static function (PackageUpdates $updates, Settings $args): array {
                $part = \base64_decode($args->string('data'), true);
                if ($part === false || $part === '') {
                    throw new InvalidArgumentException("Parameter 'data' must be a part of the archive in Base64.");
                }

                return $updates->append($args->string('uploadId'), $args->int('offset', -1), $part);
            }),
            requiresWrite: true,
        );
        $server->registerTool(
            name: 'atom.update.install',
            description: 'Unpack the sent archive in the main folder of the application. Use dryRun first: it only shows new and changed files. '
                . 'Replaced files are kept, so atom.update.undo can bring them back. .env, .htaccess, .git and runtime are never replaced, and no '
                . 'file is deleted. Migrations are not run.',
            inputSchema: self::schema([
                'token' => $token,
                'uploadId' => $upload,
                'dryRun' => ['type' => 'boolean', 'description' => 'Only check the archive and show what would change'],
            ], ['token', 'uploadId']),
            handler: $this->explained(fn(PackageUpdates $updates, Settings $args): array => $updates->install(
                $args->string('token'),
                $args->string('uploadId'),
                self::isTrial($args),
                ($this->sender)(),
            )),
            requiresWrite: true,
        );
        $server->registerTool(
            name: 'atom.update.cancel',
            description: 'Remove an archive that was sent, or is being sent, and will not be installed.',
            inputSchema: self::schema(['uploadId' => $upload], ['uploadId']),
            handler: $this->explained(static function (PackageUpdates $updates, Settings $args): array {
                $updates->cancel($args->string('uploadId'));

                return ['cancelled' => true];
            }),
            requiresWrite: true,
        );
        $server->registerTool(
            name: 'atom.update.undo',
            description: 'Take back an installed update: put back the replaced files and remove the added ones.',
            inputSchema: self::schema([
                'token' => $token,
                'updateId' => ['type' => 'string', 'description' => 'updateId from atom.update.install or atom.update.history'],
            ], ['token', 'updateId']),
            handler: $this->explained(fn(PackageUpdates $updates, Settings $args): array => $updates->undo(
                $args->string('token'),
                $args->string('updateId'),
                ($this->sender)(),
            )),
            requiresWrite: true,
        );
    }

    /**
     * An unclear `dryRun` must not install anything.
     */
    private static function isTrial(Settings $args): bool
    {
        $value = $args->all()['dryRun'] ?? false;

        return \is_bool($value) ? $value : throw new InvalidArgumentException("Parameter 'dryRun' must be true or false.");
    }

    /**
     * @param Closure(PackageUpdates, Settings): array<string, mixed> $tool
     * @return Closure(array<string, mixed>): array<string, mixed>
     */
    private function explained(Closure $tool): Closure
    {
        return function (array $args) use ($tool): array {
            try {
                return $tool(($this->updates)(), Settings::of($args));
            } catch (PackageDeniedException $e) {
                throw new PermissionDeniedMcpException($e->getMessage());
            } catch (PackageException $e) {
                throw new InvalidArgumentException($e->getMessage(), previous: $e);
            }
        };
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
