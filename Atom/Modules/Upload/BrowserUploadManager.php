<?php

declare(strict_types=1);

namespace Atom\Modules\Upload;

use Atom\Atom;
use Atom\Config\Config;
use Atom\Config\Settings;

/**
 * Browser file upload manager (single, multi, and chunked resumable uploads).
 * Defaults all working/temporary upload directories to runtime/ and prevents path traversal.
 *
 * Limits that are not given in the constructor come from `config/filesystem.php` (`upload`). Files that a server could
 * run are refused unless their extension is listed in `allowed_extensions`.
 */
final class BrowserUploadManager
{
    /** Types that a web server or an operating system could run, or that change the settings of the server */
    private const array EXECUTABLE_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'inc', 'htaccess', 'htpasswd', 'ini',
        'cgi', 'fcgi', 'pl', 'py', 'pyc', 'rb', 'lua', 'sh', 'bash', 'zsh', 'ksh', 'csh', 'shtml', 'shtm', 'stm',
        'asp', 'aspx', 'ascx', 'ashx', 'asmx', 'cer', 'asa', 'cfm', 'jsp', 'jspx', 'jspf', 'war', 'jar',
        'html', 'htm', 'xhtml', 'xht', 'svg', 'svgz', 'js', 'mjs', 'hta', 'swf',
        'exe', 'com', 'bat', 'cmd', 'msi', 'scr', 'dll', 'so', 'ps1', 'psm1', 'vbs', 'vbe', 'wsf', 'lnk',
    ];

    /** Types whose content is recognized reliably, so a file of another type under this extension is refused */
    private const array MIME_OF_EXTENSION = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png', 'image/apng'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'bmp' => ['image/bmp', 'image/x-ms-bmp'],
        'ico' => ['image/vnd.microsoft.icon', 'image/x-icon'],
        'pdf' => ['application/pdf'],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
        'gz' => ['application/gzip', 'application/x-gzip'],
        '7z' => ['application/x-7z-compressed'],
        'rar' => ['application/x-rar', 'application/vnd.rar', 'application/x-rar-compressed'],
    ];

    private const array SCRIPT_MIME_TYPES = ['text/x-php', 'application/x-php', 'application/x-httpd-php', 'text/x-shellscript'];

    /** Text that never belongs to an image or a document. Shorter marks appear by chance in compressed files. */
    private const array SCRIPT_SIGNATURES = ['<?php', '<script language="php"', '__HALT_COMPILER'];

    private string $uploadDir;
    private string $tempDir;
    private int $maxFileSize;
    private int $maxTotalSize;

    /** @var list<string> */
    private array $allowedExtensions;

    /** @var list<string> */
    private array $allowedMimeTypes;

    private bool $allowMultiple;
    private int $maxFiles;
    private bool $allowChunked;
    private int $chunkSize;
    private bool $allowPauseResume;
    private bool $allowCancel;
    private bool $overwriteExisting;
    private bool $generateRandomNames;
    private bool $strictMimeCheck;
    private bool $safetyScan;
    private int $scanChunkBytes;
    private int $sessionTtl;
    private int $maxOpenSessions;

    private \finfo $finfo;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $runtimeRoot = \dirname(__DIR__, 3) . '/runtime';

        $settings = Settings::of($config);
        $this->uploadDir = \rtrim($settings->string('upload_dir', $runtimeRoot . '/tempUpload'), '/\\');
        $this->tempDir = \rtrim($settings->string('temp_dir', $runtimeRoot . '/temp'), '/\\');

        $defaults = self::configuredDefaults();
        $this->maxFileSize = \clamp($settings->int('max_file_size', $defaults->int('maxSizeBytes', 50 * 1024 * 1024)), 1, \PHP_INT_MAX);
        $this->maxTotalSize = \clamp($settings->int('max_total_size', 200 * 1024 * 1024), 1, \PHP_INT_MAX);

        $this->allowedExtensions = \array_map(\strtolower(...), Settings::texts($settings->section('allowed_extensions')->all()));
        $this->allowedMimeTypes = \array_map(\strtolower(...), Settings::texts($settings->section('allowed_mime_types')->all()));

        $this->allowMultiple = $settings->bool('allow_multiple', true);
        $this->maxFiles = \clamp($settings->int('max_files', 10), 1, 10_000);

        $this->allowChunked = $settings->bool('allow_chunked', true);
        $this->chunkSize = \clamp($settings->int('chunk_size', 100 * 1024), 1024, \PHP_INT_MAX);

        $this->allowPauseResume = $settings->bool('allow_pause_resume', true);
        $this->allowCancel = $settings->bool('allow_cancel', true);

        $this->overwriteExisting = $settings->bool('overwrite_existing');
        $this->generateRandomNames = $settings->bool('generate_random_names', true);

        $this->strictMimeCheck = $settings->bool('strict_mime_check', $defaults->bool('strictMimeCheck', true));
        $this->safetyScan = $settings->bool('safety_scan', $defaults->bool('safetyScan', true));
        $this->scanChunkBytes = \clamp($settings->int('scan_chunk_bytes', $defaults->int('streamChunkBytes', 65536)), 4096, 8 * 1024 * 1024);
        $this->sessionTtl = \clamp($settings->int('session_ttl', 86400), 60, 30 * 86400);
        $this->maxOpenSessions = \clamp($settings->int('max_open_sessions', 500), 1, 100_000);

        $this->ensureDirectory($this->uploadDir);
        $this->ensureDirectory($this->tempDir);

        $this->finfo = new \finfo(\FILEINFO_MIME_TYPE);
    }

    /**
     * Removes the paths of the server from a result, so it can be sent to the browser.
     *
     * @template T of array-key
     * @param array<T, mixed> $result
     * @return array<T, mixed>
     */
    public static function withoutServerPaths(array $result): array
    {
        unset($result['path'], $result['final_path']);
        foreach ($result as $key => $value) {
            if (\is_array($value)) {
                $result[$key] = self::withoutServerPaths($value);
            }
        }

        return $result;
    }

    private static function configuredDefaults(): Settings
    {
        if (!isset(Atom::$app) || !isset(Atom::$app->config) || !Config::isLoaded('filesystem')) {
            return Settings::of([]);
        }

        return Settings::of(Atom::$app->config->get('filesystem'))->section('upload');
    }

    /**
     * @param array<string, mixed> $files
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function uploadSingle(array $files, array $meta = []): array
    {
        $normalized = $this->normalizeFilesArray($files);
        if (\count($normalized) !== 1) {
            return $this->fail('Exactly one file expected.');
        }

        return $this->processStandardUpload($normalized, $meta, false);
    }

    /**
     * @param array<string, mixed> $files
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function uploadMultiple(array $files, array $meta = []): array
    {
        $normalized = $this->normalizeFilesArray($files);

        if (!$this->allowMultiple && \count($normalized) > 1) {
            return $this->fail('Multiple file uploads are disabled.');
        }

        if (\count($normalized) > $this->maxFiles) {
            return $this->fail('Maximum number of files exceeded.');
        }

        return $this->processStandardUpload($normalized, $meta, true);
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed>|null $filesBag Optional isolated PSR-7/Request files array
     * @return array<string, mixed>
     */
    public function uploadFromField(string $fieldName = 'file', array $meta = [], ?array $filesBag = null): array
    {
        $source = $filesBag ?? $_FILES;
        if (!isset($source[$fieldName]) || !\is_array($source[$fieldName])) {
            return $this->fail("No field \${$fieldName} in \$_FILES.");
        }

        return $this->uploadSingle(Settings::of($source[$fieldName])->all(), $meta);
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed>|null $filesBag Optional isolated PSR-7/Request files array
     * @return array<string, mixed>
     */
    public function uploadMultipleFromField(string $fieldName = 'files', array $meta = [], ?array $filesBag = null): array
    {
        $source = $filesBag ?? $_FILES;
        if (!isset($source[$fieldName]) || !\is_array($source[$fieldName])) {
            return $this->fail("No field \${$fieldName} in \$_FILES.");
        }

        return $this->uploadMultiple(Settings::of($source[$fieldName])->all(), $meta);
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function startChunkSession(
        string $originalName,
        int $totalSize,
        int $totalChunks,
        array $meta = [],
    ): array {
        if (!$this->allowChunked) {
            return $this->fail('Chunked upload is disabled.');
        }

        $originalName = $this->sanitizeFilename($originalName);
        if ($originalName === '') {
            return $this->fail('Invalid file name.');
        }

        if ($totalSize <= 0 || $totalChunks <= 0 || $totalChunks > $totalSize) {
            return $this->fail('Incorrect session parameters.');
        }

        if ($totalSize > $this->maxTotalSize) {
            return $this->fail('File exceeds maximum total size.');
        }

        if ($totalSize > $this->maxFileSize) {
            return $this->fail('The file exceeds the maximum size.');
        }

        if (\intdiv($totalSize - 1, $this->chunkSize) + 1 > $totalChunks) {
            return $this->fail('Too few chunks for this file size.');
        }

        $ext = \strtolower(\pathinfo($originalName, \PATHINFO_EXTENSION));
        if (!$this->isExtensionAllowed($ext)) {
            return $this->fail('Illegal extension.');
        }

        $this->removeAbandonedSessions();
        if (\count($this->sessionFiles()) >= $this->maxOpenSessions) {
            return $this->fail('Too many unfinished uploads. Try again later.');
        }

        $uploadId = $this->generateUploadId();
        $now = \time();
        $session = [
            'upload_id' => $uploadId,
            'original_name' => $originalName,
            'title' => $this->validateTitle(Settings::of($meta)->string('title', \pathinfo($originalName, \PATHINFO_FILENAME))),
            'ext' => $ext,
            'total_size' => $totalSize,
            'total_chunks' => $totalChunks,
            'chunk_size' => $this->chunkSize,
            'received_chunks' => [],
            'chunk_bytes' => [],
            'status' => 'uploading',
            'created_at' => $now,
            'updated_at' => $now,
            'meta' => $meta,
        ];

        $this->saveSession($uploadId, $session);
        return $this->ok(['upload_id' => $uploadId, 'status' => 'uploading']);
    }

    /**
     * @param array<string, mixed>|null $postBag
     * @param array<string, mixed>|null $filesBag
     * @return array<string, mixed>
     */
    public function saveChunkFromRequest(string $uploadId, ?array $postBag = null, ?array $filesBag = null): array
    {
        $post = $postBag ?? $_POST;
        $files = $filesBag ?? $_FILES;

        $chunkIndex = $post['chunk_index'] ?? null;
        if (!\is_scalar($chunkIndex)) {
            return $this->fail('No chunk_index.');
        }

        $tmpName = Settings::of($files['file'] ?? null)->all()['tmp_name'] ?? null;
        if (!\is_string($tmpName)) {
            return $this->fail('No chunk data to save.');
        }

        if (!\is_file($tmpName)) {
            return $this->fail('Failed to read chunk data.');
        }
        if (\filesize($tmpName) > $this->chunkSize) {
            return $this->fail('Chunk is larger than the allowed size.');
        }

        \set_error_handler(static fn(): bool => true);
        try {
            $raw = \file_get_contents($tmpName);
        } finally {
            \restore_error_handler();
        }
        if ($raw === false) {
            return $this->fail('Failed to read chunk data.');
        }

        return $this->saveChunk($uploadId, (int) $chunkIndex, $raw);
    }

    /**
     * @return array<string, mixed>
     */
    public function saveChunk(string $uploadId, int $chunkIndex, string $chunkData): array
    {
        $session = $this->loadSession($uploadId);
        if ($session === null) {
            return $this->fail('No upload session found.');
        }

        $status = Settings::of($session)->string('status');
        if ($status === 'cancelled') {
            return $this->fail('The upload was canceled.');
        }
        if ($status === 'paused') {
            return $this->fail('Upload is paused.');
        }
        if ($status === 'completed') {
            return $this->fail('The upload is now complete.');
        }

        $totalChunks = Settings::of($session)->int('total_chunks');
        if ($chunkIndex < 0 || $chunkIndex >= $totalChunks) {
            return $this->fail('Incorrect chunk number.');
        }

        if (\strlen($chunkData) > $this->chunkSize) {
            return $this->fail('Chunk is larger than the allowed size.');
        }

        $chunkBytes = \is_array($session['chunk_bytes'] ?? null) ? $session['chunk_bytes'] : [];
        $chunkBytes[$chunkIndex] = \strlen($chunkData);
        if (\array_sum($chunkBytes) > Settings::of($session)->int('total_size')) {
            return $this->fail('More data was sent than declared.');
        }

        $chunkDir = $this->chunkDir($uploadId);
        $this->ensureDirectory($chunkDir);

        $chunkPath = $this->chunkPath($uploadId, $chunkIndex);
        if (\file_put_contents($chunkPath, $chunkData, \LOCK_EX) === false) {
            return $this->fail('Could not save chunk.');
        }

        $received = \is_array($session['received_chunks'] ?? null) ? $session['received_chunks'] : [];
        if (!\in_array($chunkIndex, $received, true)) {
            $received[] = $chunkIndex;
            \sort($received);
        }

        $session['received_chunks'] = $received;
        $session['chunk_bytes'] = $chunkBytes;
        $session['updated_at'] = \time();
        $this->saveSession($uploadId, $session);

        return $this->ok([
            'upload_id' => $uploadId,
            'chunk_index' => $chunkIndex,
            'received_chunks' => $received,
            'progress' => $this->getProgressFromSession($session),
            'status' => $session['status'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function finalizeChunk(string $uploadId): array
    {
        $session = $this->loadSession($uploadId);
        if ($session === null) {
            return $this->fail('No upload session found.');
        }

        if (($session['status'] ?? '') === 'cancelled') {
            return $this->fail('The upload was canceled.');
        }

        $totalChunks = Settings::of($session)->int('total_chunks');
        $received = \is_array($session['received_chunks'] ?? null) ? $session['received_chunks'] : [];

        if (\count($received) !== $totalChunks) {
            return $this->fail('Not all chunks were sent.');
        }

        $mergedTemp = $this->tempDir . '/' . $uploadId . '.merged.tmp';
        $out = \fopen($mergedTemp, 'wb');
        if ($out === false) {
            return $this->fail('Failed to create output file.');
        }

        $mergeError = null;
        try {
            for ($i = 0; $i < $totalChunks; $i++) {
                $chunkPath = $this->chunkPath($uploadId, $i);
                if (!\is_file($chunkPath)) {
                    $mergeError = "Chunk is missing #{$i}.";
                    break;
                }

                $in = \fopen($chunkPath, 'rb');
                if ($in === false) {
                    $mergeError = "Could not read chunk #{$i}.";
                    break;
                }

                try {
                    \stream_copy_to_stream($in, $out);
                } finally {
                    \fclose($in);
                }
            }
        } finally {
            \fclose($out);
        }

        if ($mergeError !== null) {
            $this->safeUnlink($mergedTemp);
            return $this->fail($mergeError);
        }

        $finalSize = \filesize($mergedTemp);
        if ($finalSize === false || $finalSize <= 0) {
            $this->safeUnlink($mergedTemp);
            return $this->fail('The submitted file is empty.');
        }

        if ($finalSize > $this->maxFileSize) {
            $this->safeUnlink($mergedTemp);
            return $this->fail('The file exceeds the maximum size.');
        }

        if ($finalSize !== Settings::of($session)->int('total_size')) {
            $this->safeUnlink($mergedTemp);
            return $this->fail('The file has a different size than declared.');
        }

        $mime = $this->detectMime($mergedTemp);
        $ext = \strtolower(Settings::of($session)->string('ext'));

        $refusal = $this->refusalOf($mergedTemp, $ext, $mime);
        if ($refusal !== null) {
            $this->safeUnlink($mergedTemp);
            return $this->fail($refusal);
        }

        $originalName = Settings::of($session)->string('original_name');
        $target = $this->buildFinalPath($originalName);
        if (!$this->overwriteExisting && \file_exists($target)) {
            $target = $this->buildUniqueFinalPath($originalName);
        }

        if (!\rename($mergedTemp, $target)) {
            $this->safeUnlink($mergedTemp);
            return $this->fail('Failed to move file to destination directory.');
        }

        $session['status'] = 'completed';
        $session['updated_at'] = \time();
        $session['final_path'] = $target;
        $session['mime'] = $mime;
        $session['size'] = $finalSize;
        $this->saveSession($uploadId, $session);

        $this->deleteChunkFiles($uploadId);
        $this->safeUnlink($this->sessionPath($uploadId));

        return $this->ok([
            'upload_id' => $uploadId,
            'status' => 'completed',
            'path' => $target,
            'filename' => \basename($target),
            'mime' => $mime,
            'size' => $finalSize,
            'progress' => 100,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function pause(string $uploadId): array
    {
        if (!$this->allowPauseResume) {
            return $this->fail('Pause/resume is disabled.');
        }

        $session = $this->loadSession($uploadId);
        if ($session === null) {
            return $this->fail('No upload session found.');
        }

        if (($session['status'] ?? '') !== 'uploading') {
            return $this->fail('This upload cannot be paused.');
        }

        $session['status'] = 'paused';
        $session['updated_at'] = \time();
        $this->saveSession($uploadId, $session);

        return $this->ok(['upload_id' => $uploadId, 'status' => 'paused']);
    }

    /**
     * @return array<string, mixed>
     */
    public function resume(string $uploadId): array
    {
        if (!$this->allowPauseResume) {
            return $this->fail('Pause/resume is disabled.');
        }

        $session = $this->loadSession($uploadId);
        if ($session === null) {
            return $this->fail('No upload session found.');
        }

        if (($session['status'] ?? '') !== 'paused') {
            return $this->fail('Upload is not paused.');
        }

        $session['status'] = 'uploading';
        $session['updated_at'] = \time();
        $this->saveSession($uploadId, $session);

        return $this->ok([
            'upload_id' => $uploadId,
            'status' => 'uploading',
            'received_chunks' => $session['received_chunks'] ?? [],
            'progress' => $this->getProgressFromSession($session),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(string $uploadId, bool $deleteFiles = true): array
    {
        if (!$this->allowCancel) {
            return $this->fail('Cancellation is disabled.');
        }

        $session = $this->loadSession($uploadId);
        if ($session === null) {
            return $this->fail('No upload session found.');
        }

        $session['status'] = 'cancelled';
        $session['updated_at'] = \time();
        $this->saveSession($uploadId, $session);

        if ($deleteFiles) {
            $this->deleteChunkFiles($uploadId);
            $this->safeUnlink($this->sessionPath($uploadId));
        }

        return $this->ok(['upload_id' => $uploadId, 'status' => 'cancelled']);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(string $uploadId): array
    {
        $session = $this->loadSession($uploadId);
        if ($session === null) {
            return $this->fail('No upload session found.');
        }

        return $this->ok([
            'upload_id' => $uploadId,
            'status' => $session['status'],
            'progress' => $this->getProgressFromSession($session),
            'received_chunks' => $session['received_chunks'] ?? [],
            'total_chunks' => $session['total_chunks'] ?? 0,
            'total_size' => $session['total_size'] ?? 0,
            'updated_at' => $session['updated_at'] ?? null,
        ]);
    }

    public function detectMime(string $filePath): string
    {
        return \strtolower((string) ($this->finfo->file($filePath) ?: 'application/octet-stream'));
    }

    public function isImage(string $filePath): bool
    {
        return \str_starts_with($this->detectMime($filePath), 'image/');
    }

    public function humanBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $value = (float) \max(0, $bytes);

        while ($value >= 1024 && $i < \count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return \rtrim(\rtrim(\number_format($value, 2, '.', ''), '0'), '.') . ' ' . $units[$i];
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function processStandardUpload(array $files, array $meta, bool $multiple): array
    {
        $results = [];
        $totalSize = 0;

        foreach ($files as $file) {
            $check = $this->validateUploadedFile($file, $meta);
            if (!$check['ok']) {
                return $check;
            }
            $totalSize += Settings::of($file)->int('size');
        }

        if ($totalSize > $this->maxTotalSize) {
            return $this->fail('Maximum total file size exceeded.');
        }

        foreach ($files as $file) {
            $result = $this->moveUploadedFile($file, $meta);
            if (!$result['ok']) {
                return $result;
            }
            $results[] = $result['data'];
        }

        return $this->ok([
            'multiple' => $multiple,
            'files' => $results,
        ]);
    }

    /**
     * @param array<string, mixed> $file
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function moveUploadedFile(array $file, array $meta): array
    {
        if (($file['error'] ?? \UPLOAD_ERR_NO_FILE) !== \UPLOAD_ERR_OK) {
            return $this->fail($this->uploadErrorMessage(Settings::of($file)->int('error', \UPLOAD_ERR_NO_FILE)));
        }

        // Unqualified is_uploaded_file / move_uploaded_file so namespace test mocks resolve cleanly
        if (!isset($file['tmp_name']) || !\is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return $this->fail('Invalid upload file.');
        }

        $originalName = $this->sanitizeFilename(Settings::of($file)->string('name'));
        if ($originalName === '') {
            return $this->fail('Empty filename.');
        }

        $ext = \strtolower(\pathinfo($originalName, \PATHINFO_EXTENSION));
        $size = Settings::of($file)->int('size');
        $mime = $this->detectMime($file['tmp_name']);
        $title = $this->validateTitle(Settings::of($meta)->string('title', \pathinfo($originalName, \PATHINFO_FILENAME)));

        if ($size <= 0) {
            return $this->fail('The file is empty.');
        }

        if ($size > $this->maxFileSize) {
            return $this->fail('The file exceeds the maximum size.');
        }

        $refusal = $this->refusalOf($file['tmp_name'], $ext, $mime);
        if ($refusal !== null) {
            return $this->fail($refusal);
        }

        $target = $this->buildFinalPath($originalName);
        if (!$this->overwriteExisting && \file_exists($target)) {
            $target = $this->buildUniqueFinalPath($originalName);
        }

        if (!move_uploaded_file($file['tmp_name'], $target)) {
            return $this->fail('Failed to save file.');
        }

        return $this->ok([
            'original_name' => $originalName,
            'title' => $title,
            'path' => $target,
            'filename' => \basename($target),
            'extension' => $ext,
            'mime' => $mime,
            'size' => $size,
            'human_size' => $this->humanBytes($size),
        ]);
    }

    /**
     * @param array<string, mixed> $file
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function validateUploadedFile(array $file, array $meta = []): array
    {
        if (($file['error'] ?? \UPLOAD_ERR_NO_FILE) !== \UPLOAD_ERR_OK) {
            return $this->fail($this->uploadErrorMessage(Settings::of($file)->int('error', \UPLOAD_ERR_NO_FILE)));
        }

        if (!isset($file['tmp_name']) || !\is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return $this->fail('Invalid upload file.');
        }

        $originalName = $this->sanitizeFilename(Settings::of($file)->string('name'));
        if ($originalName === '') {
            return $this->fail('Invalid file name.');
        }

        $size = Settings::of($file)->int('size');
        if ($size <= 0) {
            return $this->fail('The file is empty.');
        }

        if ($size > $this->maxFileSize) {
            return $this->fail('The file exceeds the maximum size.');
        }

        $ext = \strtolower(\pathinfo($originalName, \PATHINFO_EXTENSION));
        $refusal = $this->refusalOf($file['tmp_name'], $ext, $this->detectMime($file['tmp_name']));
        if ($refusal !== null) {
            return $this->fail($refusal);
        }

        $this->validateTitle(Settings::of($meta)->string('title', \pathinfo($originalName, \PATHINFO_FILENAME)));

        return $this->ok([]);
    }

    private function isExtensionAllowed(string $extension): bool
    {
        return $this->allowedExtensions === []
            ? !\in_array($extension, self::EXECUTABLE_EXTENSIONS, true)
            : \in_array($extension, $this->allowedExtensions, true);
    }

    /**
     * Explains why the file must not be stored, or returns `null` when it is acceptable.
     */
    private function refusalOf(string $path, string $extension, string $mime): ?string
    {
        if (!$this->isExtensionAllowed($extension)) {
            return 'Illegal extension.';
        }

        if ($this->allowedMimeTypes !== [] && !\in_array($mime, $this->allowedMimeTypes, true)) {
            return 'Illegal MIME type.';
        }

        if (\in_array($extension, self::EXECUTABLE_EXTENSIONS, true)) {
            return null; // The application asked for this type by name.
        }

        $expected = self::MIME_OF_EXTENSION[$extension] ?? null;
        $isDisguised = \in_array($mime, self::SCRIPT_MIME_TYPES, true) || ($expected !== null && !\in_array($mime, $expected, true));
        if ($this->strictMimeCheck && $isDisguised) {
            return 'The content of the file does not match its extension.';
        }

        return $this->safetyScan && $this->containsScript($path) ? 'The file contains program code.' : null;
    }

    private function containsScript(string $path): bool
    {
        $scanner = new FileSafetyScanner(['signatures' => self::SCRIPT_SIGNATURES, 'chunkSize' => $this->scanChunkBytes]);
        $scanner->isFileSafe($path);

        return $scanner->getFindings() !== [];
    }

    private function validateTitle(string $title): string
    {
        $title = \trim($title);
        $title = \preg_replace('/\s+/u', ' ', $title) ?? '';

        if ($title === '') {
            throw new \RuntimeException('Title cannot be empty.');
        }

        if (\mb_strlen($title) > 255) {
            throw new \RuntimeException('The title is too long.');
        }

        return $title;
    }

    /**
     * @param array<string, mixed> $files
     * @return list<array<string, mixed>>
     */
    private function normalizeFilesArray(array $files): array
    {
        if (!isset($files['name'])) {
            return [];
        }

        if (!\is_array($files['name'])) {
            return [$files];
        }

        $normalized = [];
        $count = \count($files['name']);
        $column = static fn(string $name): array => \is_array($files[$name] ?? null) ? $files[$name] : [];
        $names = $files['name'];
        $types = $column('type');
        $paths = $column('tmp_name');
        $errors = $column('error');
        $sizes = $column('size');

        for ($i = 0; $i < $count; $i++) {
            $normalized[] = [
                'name' => $names[$i] ?? '',
                'type' => $types[$i] ?? '',
                'tmp_name' => $paths[$i] ?? '',
                'error' => $errors[$i] ?? \UPLOAD_ERR_NO_FILE,
                'size' => $sizes[$i] ?? 0,
            ];
        }

        return $normalized;
    }

    private function sanitizeFilename(string $name): string
    {
        $name = \basename(\trim($name));
        $name = \str_replace(["\0", "\r", "\n", "\t"], '', $name);
        $name = \preg_replace('/[^\pL\pN._ -]+/u', '_', $name) ?? '';
        $name = \preg_replace('/\s+/u', '_', $name) ?? '';
        $name = \preg_replace('/_+/', '_', $name) ?? '';

        return \trim($name, '._- ');
    }

    private function buildFinalPath(string $originalName): string
    {
        $safe = $this->sanitizeFilename($originalName);
        if ($safe === '') {
            $safe = 'file';
        }

        $ext = \pathinfo($safe, \PATHINFO_EXTENSION);
        $base = $this->withoutInnerExtensions(\pathinfo($safe, \PATHINFO_FILENAME));
        if ($this->generateRandomNames) {
            $base .= '_' . \bin2hex(\random_bytes(8));
        }

        return $this->uploadDir . '/' . $base . ($ext !== '' ? '.' . $ext : '');
    }

    private function buildUniqueFinalPath(string $originalName): string
    {
        $safe = $this->sanitizeFilename($originalName);
        if ($safe === '') {
            $safe = 'file';
        }

        $ext = \pathinfo($safe, \PATHINFO_EXTENSION);
        $base = $this->withoutInnerExtensions(\pathinfo($safe, \PATHINFO_FILENAME));
        $rand = \bin2hex(\random_bytes(6));

        return $this->uploadDir . '/' . $base . '_' . $rand . ($ext !== '' ? '.' . $ext : '');
    }

    /**
     * Some servers run `photo.php.jpg` as PHP, because they look at every extension of the name.
     */
    private function withoutInnerExtensions(string $baseName): string
    {
        $parts = \explode('.', $baseName);
        $safe = (string) \array_shift($parts);
        foreach ($parts as $part) {
            $safe .= (\in_array(\strtolower($part), self::EXECUTABLE_EXTENSIONS, true) ? '_' : '.') . $part;
        }

        return $safe;
    }

    /**
     * Deletes uploads that nobody finished within `session_ttl` seconds. Runs by itself before every new upload.
     */
    public function removeAbandonedSessions(): int
    {
        $removed = 0;
        $oldest = \time() - $this->sessionTtl;
        foreach ($this->sessionFiles() as $file) {
            $modified = \is_file($file) ? \filemtime($file) : false;
            if ($modified === false || $modified >= $oldest) {
                continue;
            }

            $uploadId = \basename($file, '.json');
            $this->deleteChunkFiles($uploadId);
            $this->safeUnlink($this->tempDir . '/' . $uploadId . '.merged.tmp');
            $this->safeUnlink($file);
            $removed++;
        }

        return $removed;
    }

    /**
     * @return list<string>
     */
    private function sessionFiles(): array
    {
        $files = \glob($this->tempDir . '/*.json') ?: [];

        return \array_values(\array_filter(
            $files,
            static fn(string $file): bool => \preg_match('/^[a-f0-9]{32}\.json$/', \basename($file)) === 1,
        ));
    }

    private function generateUploadId(): string
    {
        return \bin2hex(\random_bytes(16));
    }

    private function isValidUploadId(string $uploadId): bool
    {
        return \preg_match('/^[A-Za-z0-9_-]{1,64}$/', $uploadId) === 1;
    }

    private function sessionPath(string $uploadId): string
    {
        if (!$this->isValidUploadId($uploadId)) {
            throw new \InvalidArgumentException('Invalid upload session ID.');
        }

        return $this->tempDir . '/' . $uploadId . '.json';
    }

    private function chunkDir(string $uploadId): string
    {
        if (!$this->isValidUploadId($uploadId)) {
            throw new \InvalidArgumentException('Invalid upload session ID.');
        }

        return $this->tempDir . '/' . $uploadId;
    }

    private function chunkPath(string $uploadId, int $chunkIndex): string
    {
        return $this->chunkDir($uploadId) . '/' . $chunkIndex . '.part';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadSession(string $uploadId): ?array
    {
        if (!$this->isValidUploadId($uploadId)) {
            return null;
        }

        $path = $this->sessionPath($uploadId);
        if (!\is_file($path)) {
            return null;
        }

        $json = \file_get_contents($path);
        if ($json === false) {
            return null;
        }

        $data = \json_decode($json, true);
        return \is_array($data) ? Settings::of($data)->all() : null;
    }

    /**
     * @param array<string, mixed> $session
     */
    private function saveSession(string $uploadId, array $session): void
    {
        $this->ensureDirectory($this->tempDir);
        $path = $this->sessionPath($uploadId);
        $encoded = \json_encode($session, \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR);
        \file_put_contents($path, $encoded, \LOCK_EX);
    }

    private function deleteChunkFiles(string $uploadId): void
    {
        if (!$this->isValidUploadId($uploadId)) {
            return;
        }

        $dir = $this->chunkDir($uploadId);
        if (\is_dir($dir)) {
            foreach (\glob($dir . '/*.part') ?: [] as $file) {
                $this->safeUnlink($file);
            }
            \set_error_handler(static fn(): bool => true);
            try {
                \rmdir($dir);
            } finally {
                \restore_error_handler();
            }
        }
    }

    private function safeUnlink(string $path): void
    {
        if (!\is_file($path)) {
            return;
        }

        \set_error_handler(static fn(): bool => true);
        try {
            \unlink($path);
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * @param array<string, mixed> $session
     */
    private function getProgressFromSession(array $session): int
    {
        $total = Settings::of($session)->int('total_chunks');
        if ($total <= 0) {
            return 0;
        }

        $received = \count(\is_array($session['received_chunks'] ?? null) ? $session['received_chunks'] : []);
        return \clamp((int) \floor(($received / $total) * 100), 0, 100);
    }

    private function ensureDirectory(string $dir): void
    {
        if (!\is_dir($dir) && !\mkdir($dir, 0775, true) && !\is_dir($dir)) {
            throw new \RuntimeException("Failed to create directory: {$dir}");
        }
    }

    private function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            \UPLOAD_ERR_INI_SIZE => 'File exceeds upload_max_filesize.',
            \UPLOAD_ERR_FORM_SIZE => 'File exceeds MAX_FILE_SIZE from form.',
            \UPLOAD_ERR_PARTIAL => 'The file was partially sent.',
            \UPLOAD_ERR_NO_FILE => 'No file selected.',
            \UPLOAD_ERR_NO_TMP_DIR => 'No temporary directory.',
            \UPLOAD_ERR_CANT_WRITE => 'Failed to save file to disk.',
            \UPLOAD_ERR_EXTENSION => 'Upload was stopped by a PHP extension.',
            default => 'Unknown upload error.',
        };
    }

    /**
     * @param array<string, mixed> $data
     * @return array{ok: true, data: array<string, mixed>}
     */
    private function ok(array $data): array
    {
        return [
            'ok' => true,
            'data' => $data,
        ];
    }

    /**
     * @param array<string, mixed> $extra
     * @return array{ok: false, error: string, extra: array<string, mixed>}
     */
    private function fail(string $message, array $extra = []): array
    {
        return [
            'ok' => false,
            'error' => $message,
            'extra' => $extra,
        ];
    }
}
