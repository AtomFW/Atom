<?php

declare(strict_types=1);

namespace Atom\Modules\WebManifest;

use Atom\Config\Settings;
use InvalidArgumentException;
use JsonSerializable;
use Override;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * Builder and atomic serializer for W3C Progressive Web App `manifest.json`.
 */
final class WebAppManifest implements JsonSerializable, Stringable
{
    private const array DEFAULT = [
        'name' => null,
        'short_name' => null,
        'start_url' => '/',
        'scope' => '/',
        'display' => 'standalone',
        'orientation' => null,
        'background_color' => null,
        'theme_color' => null,
        'description' => null,
        'categories' => [],
        'lang' => null,
        'dir' => null,
        'icons' => [],
        'shortcuts' => [],
        'related_applications' => [],
        'prefer_related_applications' => false,
        'screenshots' => [],
        'share_target' => null,
    ];

    private const array LIST_KEYS = [
        'icons',
        'shortcuts',
        'related_applications',
        'categories',
        'screenshots',
    ];

    /** @var array<string, mixed> */
    private array $data = [];

    /**
     * @param array<string, mixed> $initial
     */
    public function __construct(array $initial = [])
    {
        $this->data = self::DEFAULT;
        $this->merge($initial);
    }

    /**
     * @param array<string, mixed> $arr
     */
    public static function fromArray(array $arr): self
    {
        return new self($arr);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function merge(array $values): static
    {
        foreach ($values as $k => $v) {
            if (\is_array($v) && isset($this->data[$k]) && \is_array($this->data[$k]) && \in_array($k, self::LIST_KEYS, true)) {
                $this->data[$k] = \array_values([...$this->data[$k], ...$v]);
            } else {
                $this->data[$k] = $v;
            }
        }

        return $this;
    }

    public function setName(string $name): static
    {
        $this->data['name'] = $name;
        return $this;
    }

    public function getName(): ?string
    {
        return $this->text('name');
    }

    public function setShortName(string $short): static
    {
        $this->data['short_name'] = $short;
        return $this;
    }

    public function getShortName(): ?string
    {
        return $this->text('short_name');
    }

    public function setStartUrl(string $url): static
    {
        $this->data['start_url'] = $url;
        return $this;
    }

    public function getStartUrl(): string
    {
        return $this->text('start_url') ?? '/';
    }

    public function setScope(string $scope): static
    {
        $this->data['scope'] = $scope;
        return $this;
    }

    public function getScope(): ?string
    {
        return $this->text('scope');
    }

    public function setDisplay(string $display): static
    {
        $this->data['display'] = $display;
        return $this;
    }

    public function getDisplay(): ?string
    {
        return $this->text('display');
    }

    public function setThemeColor(string $color): static
    {
        $this->data['theme_color'] = $color;
        return $this;
    }

    public function getThemeColor(): ?string
    {
        return $this->text('theme_color');
    }

    public function setBackgroundColor(string $color): static
    {
        $this->data['background_color'] = $color;
        return $this;
    }

    public function getBackgroundColor(): ?string
    {
        return $this->text('background_color');
    }

    public function setDescription(string $description): static
    {
        $this->data['description'] = $description;
        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->text('description');
    }

    public function setLang(string $lang): static
    {
        $this->data['lang'] = $lang;
        return $this;
    }

    public function getLang(): ?string
    {
        return $this->text('lang');
    }

    public function setDir(string $dir): static
    {
        $this->data['dir'] = $dir;
        return $this;
    }

    public function getDir(): ?string
    {
        return $this->text('dir');
    }

    private function text(string $key): ?string
    {
        $value = $this->data[$key] ?? null;

        return \is_scalar($value) || $value instanceof Stringable ? (string) $value : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function entries(string $key): array
    {
        $entries = $this->data[$key] ?? null;

        return \is_array($entries) ? $entries : [];
    }

    /**
     * Entries that are arrays. `validate()` reports the wrong ones.
     *
     * @return list<array<string, mixed>>
     */
    private function parts(string $key): array
    {
        $parts = [];
        foreach ($this->entries($key) as $entry) {
            if (\is_array($entry)) {
                $parts[] = Settings::of($entry)->all();
            }
        }

        return $parts;
    }

    private function append(string $key, mixed $entry): static
    {
        $this->data[$key] = [...$this->entries($key), $entry];

        return $this;
    }

    /**
     * @param array<array-key, string|\Stringable> $categories
     */
    public function setCategories(array $categories): static
    {
        $this->data['categories'] = \array_values(\array_map(\strval(...), $categories));
        return $this;
    }

    public function addCategory(string $category): static
    {
        return \in_array($category, $this->entries('categories'), true) ? $this : $this->append('categories', $category);
    }

    /**
     * @return list<string>
     */
    public function getCategories(): array
    {
        return Settings::texts($this->entries('categories'));
    }

    /**
     * @param array<string, string> $attrs
     */
    public function addIcon(string $src, ?string $sizes = null, ?string $type = null, array $attrs = []): static
    {
        $icon = \array_filter(
            ['src' => $src, 'sizes' => $sizes, 'type' => $type],
            static fn(?string $v): bool => $v !== null && $v !== ''
        );

        foreach ($attrs as $k => $v) {
            if ($v !== '') {
                $icon[$k] = $v;
            }
        }

        $icons = $this->entries('icons');
        $merged = null;
        foreach ($icons as $index => $existing) {
            if (\is_array($existing) && ($existing['src'] ?? null) === $src) {
                $merged ??= [...$existing, ...$icon];
                $icons[$index] = $merged;
            }
        }
        if ($merged === null) {
            return $this->append('icons', $icon);
        }

        $this->data['icons'] = $icons;
        return $this;
    }

    public function removeIcon(string|callable|null $srcOrCallable = null): static
    {
        if ($srcOrCallable === null) {
            $this->data['icons'] = [];
            return $this;
        }

        if (\is_string($srcOrCallable)) {
            $this->data['icons'] = \array_values(\array_filter(
                $this->entries('icons'),
                static fn(mixed $i): bool => !\is_array($i) || ($i['src'] ?? null) !== $srcOrCallable
            ));
            return $this;
        }

        $this->data['icons'] = \array_values(\array_filter(
            $this->entries('icons'),
            static fn(mixed $i): bool => !\is_array($i) || !$srcOrCallable($i)
        ));
        return $this;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getIcons(): array
    {
        return $this->parts('icons');
    }

    /**
     * @param array<string, mixed> $shortcut
     */
    public function addShortcut(array $shortcut): static
    {
        return $this->append('shortcuts', $shortcut);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getShortcuts(): array
    {
        return $this->parts('shortcuts');
    }

    /**
     * @param array<string, mixed> $attrs
     */
    public function addRelatedApplication(string $platform, string $id, array $attrs = []): static
    {
        return $this->append('related_applications', ['platform' => $platform, 'id' => $id, ...$attrs]);
    }

    public function setPreferRelatedApplications(bool $flag): static
    {
        $this->data['prefer_related_applications'] = $flag;
        return $this;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRelatedApplications(): array
    {
        return $this->parts('related_applications');
    }

    public function addScreenshot(string $src, ?string $sizes = null, ?string $type = null): static
    {
        return $this->append('screenshots', \array_filter(
            ['src' => $src, 'sizes' => $sizes, 'type' => $type],
            static fn(?string $v): bool => $v !== null && $v !== ''
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getScreenshots(): array
    {
        return $this->parts('screenshots');
    }

    /**
     * @param array<string, mixed>|null $config
     */
    public function setShareTarget(?array $config): static
    {
        $this->data['share_target'] = $config;
        return $this;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getShareTarget(): ?array
    {
        $target = $this->data['share_target'] ?? null;

        return \is_array($target) ? Settings::of($target)->all() : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [];
        foreach ($this->data as $k => $v) {
            if ($v === null) {
                continue;
            }
            if (\is_array($v) && ($v === [] || $v === [''])) {
                continue;
            }
            $out[$k] = $v;
        }

        return $out;
    }

    public function toJson(bool $pretty = false): string
    {
        $flags = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | ($pretty ? \JSON_PRETTY_PRINT : 0);
        $json = \json_encode($this->toArray(), $flags);
        if ($json === false) {
            throw new RuntimeException('Failed to json_encode manifest: ' . \json_last_error_msg());
        }

        return $json;
    }

    public function saveToFile(string $path, bool $pretty = true): void
    {
        $json = $this->toJson($pretty);
        $dir = \dirname($path);
        if (!\is_dir($dir) && !\mkdir($dir, 0755, true) && !\is_dir($dir)) {
            throw new RuntimeException('Unable to create directory: ' . $dir);
        }

        $tmp = \tempnam($dir, 'manifest_');
        if ($tmp === false) {
            throw new RuntimeException('Unable to create temp file in: ' . $dir);
        }

        if (\file_put_contents($tmp, $json, \LOCK_EX) === false) {
            if (\is_file($tmp)) {
                \unlink($tmp);
            }
            throw new RuntimeException('Unable to write manifest to temp file: ' . $tmp);
        }

        if (!\rename($tmp, $path)) {
            if (\is_file($tmp)) {
                \unlink($tmp);
            }
            throw new RuntimeException('Unable to move temp manifest to destination: ' . $path);
        }
    }

    /**
     * @return list<string>
     */
    public function validate(): array
    {
        $errors = [];

        if (empty($this->data['name']) && empty($this->data['short_name'])) {
            $errors[] = 'Either "name" or "short_name" should be provided.';
        }

        if (empty($this->data['start_url'])) {
            $errors[] = '"start_url" is required.';
        }

        foreach ($this->entries('icons') as $i => $icon) {
            if (!\is_array($icon) || !isset($icon['src'])) {
                $errors[] = "Icon at index {$i} must contain 'src'.";
                continue;
            }
            $settings = Settings::of($icon);
            if (isset($icon['sizes']) && $icon['sizes'] !== 'any' && \preg_match('/^\d+x\d+$/', $settings->string('sizes')) !== 1) {
                $errors[] = "Icon sizes for {$settings->string('src')} must be 'WxH' or 'any'.";
            }
        }

        if (isset($this->data['display'])) {
            $allowed = ['fullscreen', 'standalone', 'minimal-ui', 'browser'];
            if (!\in_array($this->data['display'], $allowed, true)) {
                $errors[] = '"display" must be one of: ' . \implode(', ', $allowed) . '.';
            }
        }

        return $errors;
    }

    public function validateOrFail(): void
    {
        $errors = $this->validate();
        if ($errors !== []) {
            throw new InvalidArgumentException('Manifest validation failed: ' . \implode('; ', $errors));
        }
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerializable(): array
    {
        return $this->toArray();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function setCommon(array $data): static
    {
        foreach ($data as $k => $v) {
            $this->data[$k] = $v;
        }

        return $this;
    }

    /**
     * @param list<int> $sizes
     */
    public function generateIconsFromSource(
        string $sourcePath,
        string $destDir,
        array $sizes = [192, 512],
        string $format = 'png',
    ): static {
        if (!\extension_loaded('imagick')) {
            throw new RuntimeException('Imagick extension is required for icon generation.');
        }
        if (!\is_readable($sourcePath)) {
            throw new RuntimeException('Source image not readable: ' . $sourcePath);
        }
        if (!\is_dir($destDir) && !\mkdir($destDir, 0755, true) && !\is_dir($destDir)) {
            throw new RuntimeException('Unable to create destination directory: ' . $destDir);
        }

        $im = new \Imagick($sourcePath);
        try {
            foreach ($sizes as $size) {
                $safeSize = \clamp((int) $size, 16, 2048);
                $clone = clone $im;
                try {
                    $clone->setImageBackgroundColor('transparent');
                    $clone->thumbnailImage($safeSize, $safeSize, true, true);
                    $filename = \sprintf('icon-%dx%d.%s', $safeSize, $safeSize, $format);
                    $outPath = \rtrim($destDir, \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR . $filename;
                    $clone->setImageFormat($format);
                    if (!$clone->writeImage($outPath)) {
                        throw new RuntimeException('Failed to write icon: ' . $outPath);
                    }
                    $this->addIcon($outPath, "{$safeSize}x{$safeSize}", $this->mimeTypeForExtension($format));
                } finally {
                    $clone->clear();
                    $clone->destroy();
                }
            }
        } finally {
            $im->clear();
            $im->destroy();
        }

        return $this;
    }

    private function mimeTypeForExtension(string $ext): string
    {
        return match (\strtolower(\ltrim($ext, '.'))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            default => 'application/octet-stream',
        };
    }

    #[Override]
    public function __toString(): string
    {
        try {
            return $this->toJson(true);
        } catch (Throwable) {
            return '';
        }
    }
}
