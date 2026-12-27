<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use Atom\Terminal\CommandInput;
use Atom\Terminal\Terminal;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Commands `permission:*`. The terminal is trusted, so it also gives the first person a role without limits.
 */
final readonly class PermissionCommands
{
    private const array SECONDS = ['m' => 60, 'h' => 3600, 'd' => 86_400, 'w' => 604_800];

    public function __construct(private PermissionManager $manager)
    {
    }

    public function register(Terminal $terminal): Terminal
    {
        $place = ['in', 'until', 'for', 'note'];
        $commands = [
            'permission:roles' => ['', [], $this->showRoles(...), 'Roles and what they may do'],
            'permission:user' => ['<user>', ['in'], $this->showUser(...), 'Roles and permissions of a person'],
            'permission:explain' => ['<user> <permission>', ['in'], $this->explain(...), 'Whether a person has a permission and why'],
            ...self::changing([
                'permission:main-role' => ['<user> <role>', [], static fn(PermissionAdmin $admin, CommandInput $input, int $user) => $admin->setMainRole(
                    $user,
                    $input->argument('role'),
                ), 'Set the role from users.role_id'],
                'permission:assign' => ['<user> <role>', $place, static fn(PermissionAdmin $admin, CommandInput $input, int $user) => $admin->assignRole(
                    $user,
                    $input->argument('role'),
                    $input->option('in') ?? '',
                    self::end($input),
                    $input->option('note') ?? '',
                ), 'Give a person another role'],
                'permission:unassign' => ['<user> <role>', ['in'], static fn(PermissionAdmin $admin, CommandInput $input, int $user) => $admin->removeRole(
                    $user,
                    $input->argument('role'),
                    $input->option('in') ?? '',
                ), 'Take back a role'],
                'permission:allow' => ['<user> <permission>', $place, static fn(PermissionAdmin $admin, CommandInput $input, int $user) => $admin->allow(
                    $user,
                    $input->argument('permission'),
                    $input->option('in') ?? '',
                    self::end($input),
                    $input->option('note') ?? '',
                ), 'Give a person one permission'],
                'permission:deny' => ['<user> <permission>', $place, static fn(PermissionAdmin $admin, CommandInput $input, int $user) => $admin->deny(
                    $user,
                    $input->argument('permission'),
                    $input->option('in') ?? '',
                    self::end($input),
                    $input->option('note') ?? '',
                ), 'Refuse a person a permission'],
                'permission:clear' => ['<user> <permission>', ['in'], static fn(PermissionAdmin $admin, CommandInput $input, int $user) => $admin->clear(
                    $user,
                    $input->argument('permission'),
                    $input->option('in') ?? '',
                ), 'Remove what allow or deny set for a person'],
                'permission:role-create' => ['<role>', ['label', 'description', 'inherits'], static fn(PermissionAdmin $admin, CommandInput $input) => $admin->createRole(
                    $input->argument('role'),
                    $input->option('label') ?? '',
                    $input->option('description') ?? '',
                    $input->names('inherits'),
                ), 'Create a role in the database'],
                'permission:role-delete' => ['<role>', [], static fn(PermissionAdmin $admin, CommandInput $input) => $admin->deleteRole(
                    $input->argument('role'),
                ), 'Delete a role from the database'],
                'permission:role-off' => ['<role>', [], static fn(PermissionAdmin $admin, CommandInput $input) => $admin->switchOffRole(
                    $input->argument('role'),
                ), 'Make a role give nothing, without taking it back'],
                'permission:role-on' => ['<role>', [], static fn(PermissionAdmin $admin, CommandInput $input) => $admin->switchOnRole(
                    $input->argument('role'),
                ), 'Make a switched off role work again'],
                'permission:role-allow' => ['<role> <permission>', [], static fn(PermissionAdmin $admin, CommandInput $input) => $admin->allowRole(
                    $input->argument('role'),
                    $input->argument('permission'),
                ), 'Add a permission to a role'],
                'permission:role-deny' => ['<role> <permission>', [], static fn(PermissionAdmin $admin, CommandInput $input) => $admin->denyRole(
                    $input->argument('role'),
                    $input->argument('permission'),
                ), 'Add a refusal to a role'],
                'permission:role-clear' => ['<role> <permission>', [], static fn(PermissionAdmin $admin, CommandInput $input) => $admin->clearRole(
                    $input->argument('role'),
                    $input->argument('permission'),
                ), 'Remove a rule of a role from the database'],
            ]),
            'permission:requests' => ['', [], $this->showRequests(...), 'Changes that wait for a second person'],
            'permission:approve' => ['<request>', ['preview?'], $this->approve(...), 'Agree to a waiting change'],
            'permission:reject' => ['<request>', ['note'], $this->reject(...), 'Refuse a waiting change'],
            'permission:keys' => ['<user>', [], $this->showKeys(...), 'Keys with which programs act for a person'],
            'permission:key-create' => ['<user> <name>', ['permissions', 'until', 'for'], $this->createKey(...), 'Make a key for a program'],
            'permission:key-delete' => ['<user> <key>', [], $this->deleteKey(...), 'Remove a key'],
            'permission:history' => ['', ['user', 'role', 'limit'], $this->showHistory(...), 'Latest changes of permissions'],
            'permission:verify' => ['', [], $this->verify(...), 'Find mistakes in stored permissions'],
            'permission:cleanup' => ['', [], $this->cleanUp(...), 'Remove rows that ended or belong to deleted people'],
        ];

        foreach ($commands as $name => [$arguments, $options, $run, $description]) {
            $terminal = $terminal->withCommand(
                $name,
                function (array $written, Terminal $terminal) use ($name, $arguments, $options, $run): int {
                    $tools = TerminalTools::of($this->manager->forTerminal($terminal->database()));

                    return $run($terminal, $tools, CommandInput::read($name, $written, $arguments, $options));
                },
                $description,
            );
        }

        return $terminal;
    }

    /**
     * Every command that changes something can also only show the effect, with `--preview`.
     *
     * @param array<string, array{string, list<string>, Closure(PermissionAdmin, CommandInput, int): mixed, string}> $commands
     * @return array<string, array{string, list<string>, Closure(Terminal, TerminalTools, CommandInput): int, string}>
     */
    private static function changing(array $commands): array
    {
        return \array_map(static fn(array $command): array => [
            $command[0],
            [...$command[1], 'preview?'],
            static function (Terminal $terminal, TerminalTools $tools, CommandInput $input) use ($command): int {
                $user = $input->hasArgument('user') ? self::findUser($tools->store, $input->argument('user')) : 0;
                $change = static fn(PermissionAdmin $admin) => $command[2]($admin, $input, $user);
                if ($input->has('preview')) {
                    self::showEffect($terminal, $tools->admin->preview($change));

                    return 0;
                }
                $change($tools->admin);
                $terminal->success('Done.');

                return 0;
            },
            $command[3],
        ], $commands);
    }

    private static function showEffect(Terminal $terminal, PermissionEffect $effect): void
    {
        $terminal->writeln('Gains: ' . self::listed($effect->gained));
        $terminal->writeln('Loses: ' . self::listed($effect->lost));
        if ($effect->rolesGained !== [] || $effect->rolesLost !== []) {
            $terminal->writeln('Roles gained: ' . self::listed($effect->rolesGained) . ', lost: ' . self::listed($effect->rolesLost));
        }
        $terminal->writeln("People concerned: {$effect->people}" . ($effect->isComplete ? '' : ', of which only the first ones are listed'));
        if ($effect->changes !== []) {
            $terminal->table(['Person', 'Where', 'Gains', 'Loses'], \array_map(static fn(array $change): array => [
                (string) $change['user_id'],
                $change['in'] === '' ? 'everywhere' : $change['in'],
                \implode(', ', $change['gained']),
                \implode(', ', $change['lost']),
            ], $effect->changes));
        }
        $terminal->writeln('Nothing was changed.');
    }

    /**
     * @param list<string> $names
     */
    private static function listed(array $names): string
    {
        return $names === [] ? 'nothing' : \implode(', ', $names);
    }

    private function showRequests(Terminal $terminal, TerminalTools $tools): int
    {
        $terminal->table(['Request', 'Who', 'Asked', 'Ends', 'Change', 'With'], \array_map(static fn(array $row): array => [
            (string) $row['id'],
            CommandInput::clean($row['requester_name']),
            \date('Y-m-d H:i', $row['created_at']),
            \date('Y-m-d H:i', $row['expires_at']),
            $row['change'],
            CommandInput::clean(\json_encode($row['arguments'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)),
        ], $tools->admin->requests()));

        return 0;
    }

    private function approve(Terminal $terminal, TerminalTools $tools, CommandInput $input): int
    {
        $id = self::number($input->argument('request'));
        if ($input->has('preview')) {
            self::showEffect($terminal, $tools->admin->previewRequest($id));

            return 0;
        }
        $tools->admin->approve($id);
        $terminal->success('Done.');

        return 0;
    }

    private function reject(Terminal $terminal, TerminalTools $tools, CommandInput $input): int
    {
        $tools->admin->reject(self::number($input->argument('request')), $input->option('note') ?? '');
        $terminal->success('Done.');

        return 0;
    }

    private function showKeys(Terminal $terminal, TerminalTools $tools, CommandInput $input): int
    {
        $time = static fn(?int $time): string => $time === null ? '' : \date('Y-m-d H:i', $time);
        $terminal->table(['Key', 'Name', 'Permissions', 'Made', 'Until', 'Last used'], \array_map(static fn(array $key): array => [
            (string) $key['id'],
            CommandInput::clean($key['name']),
            \implode(', ', $key['permissions']),
            $time($key['created_at']),
            $time($key['expires_at']),
            $time($key['last_used_at']),
        ], $tools->keys->of(self::findUser($tools->store, $input->argument('user')))));

        return 0;
    }

    private function createKey(Terminal $terminal, TerminalTools $tools, CommandInput $input): int
    {
        $made = $tools->keys->create(
            self::findUser($tools->store, $input->argument('user')),
            $input->argument('name'),
            $input->names('permissions'),
            self::end($input),
        );
        $terminal->success("The key {$made['id']} was made. Write it down now, because it will not be shown again:");
        $terminal->writeln($made['key']);

        return 0;
    }

    private function deleteKey(Terminal $terminal, TerminalTools $tools, CommandInput $input): int
    {
        $tools->keys->remove(self::findUser($tools->store, $input->argument('user')), self::number($input->argument('key')));
        $terminal->success('Done.');

        return 0;
    }

    private function showRoles(Terminal $terminal, TerminalTools $tools): int
    {
        $terminal->table(['Role', 'Inherits', 'Allowed', 'Refused', 'State', 'Kept in'], \array_map(static fn(array $role): array => [
            $role['name'],
            \implode(', ', $role['inherits']),
            $role['is_super'] ? 'everything, without limits' : \implode(', ', $role['allow']),
            \implode(', ', $role['deny']),
            $role['is_active'] ? 'on' : 'off',
            match (true) {
                $role['can_be_deleted'] => 'database',
                $role['is_configured'] => 'configuration',
                default => 'allowed_values',
            },
        ], $tools->admin->roles()));

        return 0;
    }

    private function showUser(Terminal $terminal, TerminalTools $tools, CommandInput $input): int
    {
        $access = $tools->admin->accessOf(self::findUser($tools->store, $input->argument('user')), $input->option('in') ?? '');
        $terminal->writeln("Person: {$access['user_id']}" . ($access['in'] === '' ? '' : ", place: {$access['in']}"));
        $terminal->writeln('Main role: ' . ($access['main_role'] ?? 'none'));
        $terminal->writeln('All roles: ' . \implode(', ', $access['roles']) . ($access['is_super'] ? ' (may do everything)' : ''));

        $rows = [];
        foreach (['allow' => 'yes', 'deny' => 'no'] as $list => $answer) {
            foreach ($access[$list] as $pattern => $from) {
                $rows[] = [$pattern, $answer, $from];
            }
        }
        $terminal->table(['Permission', 'Allowed', 'From'], $rows);

        $rows = \array_map(static fn(array $row): array => [
            isset($row['role']) ? $row['role'] : (($row['is_allowed'] ? '+ ' : '- ') . $row['permission']),
            $row['in'] === '' ? 'everywhere' : $row['in'],
            $row['until'] === null ? '' : \date('Y-m-d H:i', $row['until']),
            CommandInput::clean($row['granted_by']),
            CommandInput::clean($row['note']),
        ], [...$access['given_roles'], ...$access['given_rules']]);
        if ($rows !== []) {
            $terminal->table(['Given', 'Where', 'Until', 'By', 'Note'], $rows);
        }

        return 0;
    }

    private function explain(Terminal $terminal, TerminalTools $tools, CommandInput $input): int
    {
        $answer = $tools->admin->explain(
            self::findUser($tools->store, $input->argument('user')),
            $input->argument('permission'),
            $input->option('in') ?? '',
        );
        $terminal->writeln(($answer['is_allowed'] ? 'YES' : 'NO') . ", because {$answer['reason']}.");

        return 0;
    }

    private function showHistory(Terminal $terminal, TerminalTools $tools, CommandInput $input): int
    {
        $limit = $input->number('limit', 1, 200) ?? 50;
        $user = $input->has('user') ? self::findUser($tools->store, (string) $input->option('user')) : null;
        $terminal->table(['When', 'Who', 'What', 'Person', 'Role or permission', 'Where'], \array_map(static fn(array $row): array => [
            \date('Y-m-d H:i:s', $row['happened_at']),
            CommandInput::clean($row['actor_name']),
            $row['action'],
            (string) $row['user_id'],
            \trim($row['role'] . ' ' . $row['permission']),
            $row['scope'],
        ], $tools->admin->history($user, $input->option('role') ?? '', $limit)));

        return 0;
    }

    private function verify(Terminal $terminal, TerminalTools $tools): int
    {
        [$store, $source] = [$tools->store, $tools->source];
        $superRoles = $source->configuredBook()->superRoles;
        $known = $source->roleNames();
        $used = $store->usedNames();

        $problems = [];
        foreach (\array_diff($used['roles'], $known) as $role) {
            $problems[] = "The role \"{$role}\" is used in the database, but does not exist.";
        }
        foreach ($store->roles() as $name => $role) {
            foreach (\array_diff($role['inherits'], $known) as $parent) {
                $problems[] = "The role \"{$name}\" inherits \"{$parent}\", which does not exist.";
            }
        }
        foreach ($used['permissions'] as $pattern) {
            try {
                $source->configuredBook()->assertPermissionKnown($pattern);
            } catch (InvalidArgumentException $e) {
                $problems[] = $e->getMessage();
            }
        }
        if ($store->countHolders($superRoles) === 0) {
            $problems[] = 'Nobody has a role without limits (' . \implode(', ', $superRoles) . '). Give it with permission:main-role.';
        }

        foreach ($problems as $problem) {
            $terminal->warn($problem);
        }
        if ($problems === []) {
            $terminal->success('Stored permissions are correct.');
        }

        return $problems === [] ? 0 : 1;
    }

    private function cleanUp(Terminal $terminal, TerminalTools $tools): int
    {
        $terminal->success("Removed rows: {$tools->admin->removeUnused()}.");

        return 0;
    }

    /**
     * @param string $user Number or e-mail address
     */
    private static function findUser(AccessStore $store, string $user): int
    {
        $id = \ctype_digit($user) ? (int) $user : $store->findUserByEmail($user);

        return $id !== null && $store->userExists($id) ? $id : throw new InvalidArgumentException("There is no person \"{$user}\".");
    }

    private static function end(CommandInput $input): ?int
    {
        [$until, $for] = [$input->option('until'), $input->option('for')];
        if ($until !== null && $for !== null) {
            throw new InvalidArgumentException('Use --until or --for, not both.');
        }
        if ($for !== null) {
            if (\preg_match('/^([1-9]\d{0,4})([mhdw])$/D', $for, $parts) !== 1) {
                throw new InvalidArgumentException('--for must be a number with m, h, d or w, for example --for=7d.');
            }

            return \time() + (int) $parts[1] * self::SECONDS[$parts[2]];
        }
        if ($until === null) {
            return null;
        }

        $text = \strlen($until) === 10 ? $until . ' 00:00' : $until;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $text);
        if ($date === false || $date->format('Y-m-d H:i') !== $text) {
            throw new InvalidArgumentException('--until must be a date, for example --until=2027-01-31 or --until="2027-01-31 18:00".');
        }

        return $date->getTimestamp();
    }

    private static function number(string $number): int
    {
        return \ctype_digit($number) && \strlen($number) < 19
            ? (int) $number
            : throw new InvalidArgumentException("\"{$number}\" is not a number.");
    }
}
