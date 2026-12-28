<?php

namespace ElgiborSolution\ModuleKit\Spec;

use RuntimeException;

/** The spec is unreadable or invalid. errors(): "path: message" lines, path like fields[2].lookup.model. */
final class SpecException extends RuntimeException
{
    /** @param  list<string>  $errors */
    public function __construct(string $file, private readonly array $errors)
    {
        parent::__construct("Invalid module spec {$file}:\n  - ".implode("\n  - ", $errors));
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
