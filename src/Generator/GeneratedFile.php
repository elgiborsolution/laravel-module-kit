<?php

namespace ElgiborSolution\ModuleKit\Generator;

/** One output file; $path is relative to the app's base path. */
final class GeneratedFile
{
    public function __construct(
        public readonly string $path,
        public readonly string $contents,
    ) {}

    public function lines(): int
    {
        return substr_count($this->contents, "\n");
    }
}
