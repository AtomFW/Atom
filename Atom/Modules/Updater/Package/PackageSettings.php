<?php

declare(strict_types=1);

namespace Atom\Modules\Updater\Package;

use Atom\Config\Settings;
use SensitiveParameter;

/**
 * Section `package` of `config/updater.php`.
 */
final readonly class PackageSettings
{
    /** A shorter `UPDATER_PACKAGE_TOKEN` is refused, as if there was none. */
    public const int SHORTEST_TOKEN = 64;

    /** @var list<string> Never replaced, whatever the configuration says: history of the code and files of the running application. */
    private const array ALWAYS_PROTECTED = ['.git', 'runtime'];

    /** @var list<string> Never replaced in any folder: secrets, and rules of Apache that keep them from being downloaded. */
    private const array PROTECTED_NAMES = ['.env', '.env.*', '.htaccess'];

    /** Shows only names of variables, so a new version may bring a new one. */
    private const string EXAMPLE = '.env.example';

    /**
     * @param list<string> $protected
     */
    private function __construct(
        #[SensitiveParameter]
        private string $token,
        public int $maxArchiveBytes,
        public int $maxUnpackedBytes,
        public int $maxFiles,
        public int $keep,
        public array $protected,
        public string $bsdtar,
    ) {
    }

    /**
     * @param array<string, mixed> $config Section `package`
     */
    public static function from(#[SensitiveParameter] array $config, int $keep = 10): self
    {
        $settings = Settings::of($config);
        $protected = \is_array($config['protected'] ?? null) ? Settings::texts($config['protected']) : ['storage/private'];

        return new self(
            token: \trim($settings->string('token')),
            maxArchiveBytes: \clamp($settings->int('maxArchiveBytes', 134_217_728), 1024, 2_147_483_647),
            maxUnpackedBytes: \clamp($settings->int('maxUnpackedBytes', 1_073_741_824), 1024, 17_179_869_184),
            maxFiles: \clamp($settings->int('maxFiles', 50_000), 1, 500_000),
            keep: \clamp($keep, 1, 1000),
            protected: \array_values(\array_unique([...self::ALWAYS_PROTECTED, ...$protected])),
            bsdtar: \trim($settings->string('bsdtar')),
        );
    }

    /**
     * Why nobody can send a package, or null when it is possible.
     */
    public function obstacle(): ?string
    {
        return match (true) {
            $this->token === '' => 'Updates from packages are off. A person can allow them with UPDATER_PACKAGE_TOKEN in .env '
                . '(php atom.php updater:token-generate).',
            \strlen($this->token) < self::SHORTEST_TOKEN => 'Updates from packages are off, because UPDATER_PACKAGE_TOKEN has fewer than '
                . self::SHORTEST_TOKEN . ' characters. Draw a new one with: php atom.php updater:token-generate',
            default => null,
        };
    }

    public function accepts(#[SensitiveParameter] string $token): bool
    {
        return $this->obstacle() === null && \hash_equals($this->token, $token);
    }

    /**
     * Rule that protects the file from being replaced, or null.
     */
    public function protection(string $path): ?string
    {
        $path = \strtolower($path);
        $names = \array_filter(\explode('/', $path), static fn(string $name): bool => $name !== self::EXAMPLE);
        $byName = \array_find(
            self::PROTECTED_NAMES,
            static fn(string $rule): bool => \array_any($names, static fn(string $name): bool => \fnmatch($rule, $name)),
        );

        return $byName ?? \array_find($this->protected, static function (string $rule) use ($path): bool {
            $rule = \strtolower(\trim(\str_replace('\\', '/', $rule), '/'));

            return $rule !== '' && (\str_starts_with($path . '/', $rule . '/') || \fnmatch($rule, $path));
        });
    }
}
