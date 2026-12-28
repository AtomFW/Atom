<?php

declare(strict_types=1);

namespace Atom\Security;

use Atom\Config\DotConfig;
use Atom\Config\Env\EnvEditor;
use Atom\Config\Env\EnvFile;
use Atom\Config\Settings;
use Atom\Terminal\Terminal;
use RuntimeException;
use SensitiveParameter;

/**
 * Terminal command `salt:save`: writes the salts drawn by this installation to `.env`, without changing their values.
 *
 * Only a person runs it: pages of the application should not need the right to write `.env`, and MCP agents are refused.
 */
final readonly class SaltTerminalCommand
{
    public const string NAME = 'salt:save';
    public const string DESCRIPTION = 'Write the drawn salts from runtime/state/salts.json to .env, with the same values';

    /** @var array<string, array{string, string, string}> Name of the drawn salt, configuration file and the place in it */
    private const array SETTINGS = [
        'LOG_AGENT_SALT' => [LocalSalt::AGENT_LOG, 'logger', 'agentLog.salt'],
        'SECURITY_FINGERPRINT_SALT' => [LocalSalt::FINGERPRINT, 'app', 'security.blocker.fingerprintSalt'],
    ];

    public function __construct(
        private string $projectRoot,
    ) {
    }

    /**
     * @throws RuntimeException When nothing was changed
     */
    public function run(Terminal $terminal): int
    {
        $drawn = [];
        $own = [];
        new EnvEditor($this->projectRoot)->change(function (EnvFile $file) use (&$drawn, &$own): array {
            foreach (self::SETTINGS as $variable => [$name, $config, $path]) {
                $value = $this->ownValue($file, $variable, $config, $path);
                if ($value !== '') {
                    $own[$variable] = $value;
                    continue;
                }
                $drawn[$variable] = LocalSalt::saved($name, $this->projectRoot)
                    ?? throw new RuntimeException('runtime/state/salts.json is damaged or cannot be written, so .env was not changed.');
            }

            return $drawn;
        }, self::NAME);

        foreach (\array_keys($drawn) as $variable) {
            $terminal->success("{$variable} was written to .env. The value is the same as before, so earlier bans and logs still match.");
        }

        return $this->reportOwnValues($terminal, $own);
    }

    /**
     * The value used instead of the drawn one: from the system, `.env` or the configuration file.
     */
    private function ownValue(EnvFile $file, string $variable, string $config, string $path): string
    {
        $system = \getenv($variable);
        if (\is_string($system) && $system !== '') {
            return $system;
        }
        $written = $file->find($variable)->value ?? '';
        if ($written !== '') {
            return $written;
        }

        $configFile = "{$this->projectRoot}/config/{$config}.php";
        $values = \is_file($configFile) ? (static fn(): mixed => require $configFile)() : [];

        return Settings::text(DotConfig::getFromArray(\is_array($values) ? $values : [], $path, ''));
    }

    /**
     * @param array<string, string> $own
     */
    private function reportOwnValues(Terminal $terminal, #[SensitiveParameter] array $own): int
    {
        $exitCode = 0;
        foreach ($own as $variable => $value) {
            if (!\in_array($value, LocalSalt::KNOWN, true)) {
                $terminal->info("{$variable} already has its own value, so it was not changed.");
                continue;
            }
            $exitCode = 1;
            $file = self::SETTINGS[$variable][1];
            $terminal->warn(
                "{$variable} was not changed: its value is known from the code of Atom. To use a drawn one, leave it empty in .env and in "
                    . "config/{$file}.php, then run this command again. Earlier bans of fingerprints and names in logs will no longer match.",
            );
        }

        return $exitCode;
    }
}
