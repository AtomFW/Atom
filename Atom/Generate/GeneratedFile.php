<?php

declare(strict_types=1);

namespace Atom\Generate;

/**
 * File proposed by `CodeMaker`. Nothing is written until `CodeMaker::write()`.
 */
final readonly class GeneratedFile
{
    public function __construct(
        /** From the directory of the project */
        public string $path,
        public string $text,
        /** @var list<string> What has to be done yet, in the order of the steps */
        public array $next = [],
    ) {
    }
}
