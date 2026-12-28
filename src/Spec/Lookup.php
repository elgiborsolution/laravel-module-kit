<?php

namespace ElgiborSolution\ModuleKit\Spec;

/** A lookup (belongsTo) target. table/key/keyIsInt are read from the model class when generating. */
final class Lookup
{
    /** @param  class-string|string  $model */
    public function __construct(
        public readonly string $model,
        public readonly string $label,
        public readonly ?string $key,
        public readonly ?string $dependsOn,
        public readonly ?string $parentColumn,
        public readonly bool $tenant,
    ) {}

    public function shortModel(): string
    {
        $parts = explode('\\', $this->model);

        return end($parts);
    }
}
