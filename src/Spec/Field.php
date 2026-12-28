<?php

namespace ElgiborSolution\ModuleKit\Spec;

use Illuminate\Support\Str;

/** One validated field of the spec. */
final class Field
{
    /**
     * @param  list<string>  $rules  extra Laravel rules from the spec
     * @param  array<string, string>  $options  enum key => label
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly string $label,
        public readonly ?int $length,
        public readonly int $precision,
        public readonly int $scale,
        public readonly array $rules,
        public readonly bool $unique,
        public readonly bool $list,
        public readonly bool $search,
        public readonly bool $sort,
        public readonly bool $filter,
        public readonly array $options,
        public readonly ?Lookup $lookup,
        public readonly ?string $level,
        public readonly ?string $within = null,
    ) {}

    public function required(): bool
    {
        return in_array('required', $this->rules, true);
    }

    /**
     * Extra rules without `required` (the generator places required/nullable itself).
     *
     * @return list<string>
     */
    public function extraRules(): array
    {
        return array_values(array_filter($this->rules, fn (string $r) => $r !== 'required'));
    }

    /** Relation method of a lookup: company_id -> company, sales_area_id -> salesArea. */
    public function relation(): string
    {
        return Str::camel(Str::beforeLast($this->name, '_id'));
    }

    /** Relation key in JSON: company_id -> company, sales_area_id -> sales_area. */
    public function relationKey(): string
    {
        return Str::beforeLast($this->name, '_id');
    }

    public function isStringLike(): bool
    {
        return in_array($this->type, ['string', 'text', 'email', 'phone', 'region', 'enum'], true);
    }

    public function maxLength(): int
    {
        return match ($this->type) {
            'string' => $this->length ?? 255,
            'email' => 255,
            'phone' => 20,
            'region' => 13,
            'enum' => max(1, ...array_map(fn ($k) => strlen((string) $k), array_keys($this->options))),
            default => 65535,
        };
    }
}
