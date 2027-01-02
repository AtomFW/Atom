<?php

declare(strict_types=1);

namespace Atom\Modules\Updater\Package;

use Atom\Config\Settings;

/**
 * One update made from a package, with checksums of the files it added and replaced.
 */
final readonly class PackageRecord
{
    public const string INSTALLING = 'installing';
    public const string INSTALLED = 'installed';
    public const string FAILED = 'failed';
    public const string TAKEN_BACK = 'taken back';

    /**
     * @param array<string, string> $new Path and SHA-256
     * @param array<string, array{old: string, new: string}> $changed
     * @param list<string> $folders Folders created by the update
     * @param array<string, mixed> $about Archive and sender
     */
    public function __construct(
        public string $id,
        public string $status,
        public string $time,
        public array $new,
        public array $changed,
        public array $folders,
        public array $about,
    ) {
    }

    public function withStatus(string $status): self
    {
        return clone($this, ['status' => $status]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'time' => $this->time,
            'about' => $this->about,
            'new' => $this->new,
            'changed' => $this->changed,
            'folders' => $this->folders,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $known = Settings::of($data);
        $new = $changed = [];
        foreach ($known->section('new')->all() as $path => $hash) {
            $new[$path] = Settings::text($hash);
        }
        foreach (\array_keys($known->section('changed')->all()) as $path) {
            $hashes = Settings::of((array) $known->section('changed')->all()[$path]);
            $changed[$path] = ['old' => $hashes->string('old'), 'new' => $hashes->string('new')];
        }

        return new self(
            $known->string('id'),
            $known->string('status'),
            $known->string('time'),
            $new,
            $changed,
            Settings::texts($known->section('folders')->all()),
            $known->section('about')->all(),
        );
    }
}
