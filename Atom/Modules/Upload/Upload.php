<?php

declare(strict_types=1);

namespace Atom\Modules\Upload;

use Atom\Atom;
use Atom\Modules\Contract\Module;

/**
 * Receives files from browsers, also in parts, and checks their content. Defaults are in `config/filesystem.php` (`upload`).
 *
 * @phpstan-import-type ScannerOptions from FileSafetyScanner
 */
final class Upload extends Module
{
    /**
     * @param array<string, mixed> $options Settings of `BrowserUploadManager`, such as `allowed_extensions`
     */
    public function receiver(array $options = []): BrowserUploadManager
    {
        return new BrowserUploadManager([
            'upload_dir' => Atom::$ROOT_DIR . 'runtime/tempUpload',
            'temp_dir' => Atom::$ROOT_DIR . 'runtime/temp',
            ...$options,
        ]);
    }

    /**
     * Folders for the files of one thing, such as an order.
     *
     * @param array<int, string>|string $schema
     * @param array<string, mixed> $options
     */
    public function folders(string $baseDirectory, array|string $schema, array $options = []): UploadFolderManager
    {
        return new UploadFolderManager($baseDirectory, $schema, $options);
    }

    /**
     * Looks for scripts and other dangerous content in a file.
     *
     * @param ScannerOptions $options
     */
    public function scanner(array $options = []): FileSafetyScanner
    {
        return new FileSafetyScanner($options, isset(Atom::$app) && isset(Atom::$app->log) ? Atom::$app->log : null);
    }
}
