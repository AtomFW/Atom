<?php

declare(strict_types=1);

namespace Atom\Modules\Updater\Package;

/**
 * What an unpacked package would change in the application. Paths are relative to its main folder.
 */
final readonly class PackagePlan
{
    /**
     * @param string $source Folder with the unpacked files
     * @param list<string> $new
     * @param list<string> $changed
     * @param array<string, int> $protected Number of files left out, by the rule that protects them
     * @param string $outerFolder Only folder of the archive, which was skipped, or an empty text
     */
    public function __construct(
        public string $source,
        public array $new,
        public array $changed,
        public int $same,
        public array $protected,
        public string $outerFolder,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->new === [] && $this->changed === [];
    }

    public function summary(): string
    {
        $text = \count($this->new) . ' new, ' . \count($this->changed) . " changed, {$this->same} the same";
        $leftOut = \array_sum($this->protected);

        return $leftOut === 0 ? $text : "{$text}, {$leftOut} protected and left out (" . \implode(', ', \array_keys($this->protected)) . ')';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'summary' => $this->summary(),
            'new' => $this->new,
            'changed' => $this->changed,
            'same' => $this->same,
            'protected' => (object) $this->protected,
            'outerFolder' => $this->outerFolder,
        ];
    }
}
