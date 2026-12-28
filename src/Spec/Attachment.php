<?php

namespace ElgiborSolution\ModuleKit\Spec;

/** One attachment type: a single-file laravel-attachments collection "<table>.<name>". */
final class Attachment
{
    /** Extension => sniffed MIME type accepted by laravel-attachments. */
    public const MIME = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'pdf' => 'application/pdf',
    ];

    /** @param  list<string>  $mimes  extensions */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly bool $required,
        public readonly array $mimes,
        public readonly int $maxKb,
    ) {}

    /** @return list<string> */
    public function mimeTypes(): array
    {
        return array_values(array_unique(array_map(fn (string $e) => self::MIME[$e], $this->mimes)));
    }
}
