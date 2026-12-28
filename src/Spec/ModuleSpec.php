<?php

namespace ElgiborSolution\ModuleKit\Spec;

use Illuminate\Support\Str;

/**
 * A validated module spec (see resources/module-spec.schema.json).
 *
 * @phpstan-type NumberSpec array{field: string, format: string, on: string}
 * @phpstan-type Stage array{key: string, label: string, permission: string, approvers: string, checklist: list<string>, reason_required_on_reject: bool, reason_required_on_return: bool, allow_return: bool}
 * @phpstan-type WorkflowSpec array{type: string, submit_on_create: bool, max_resubmits: int|null, stages: list<Stage>}
 * @phpstan-type Transition array{action: string, from: list<string>, to: string, reason_required: bool}
 * @phpstan-type LifecycleSpec array{field: string, initial: string, states: list<string>, transitions: list<Transition>}
 * @phpstan-type ProvisionSpec array{columns: array<string, string>, roles: list<string>, activation_channels: list<string>, match: string|null, force_link: bool}
 * @phpstan-type NotificationSpec array{to: string, channels: list<string>, template: string}
 * @phpstan-type MenuSpec array{key: string, parent: string|null, label: string, icon: string|null, order: int|null}
 */
final class ModuleSpec
{
    /** CRUD actions every module has (Export only with `export`). */
    public const CRUD = ['View', 'Create', 'Edit', 'Delete', 'Export'];

    /**
     * @param  list<Field>  $fields
     * @param  list<Attachment>  $attachments
     * @param  NumberSpec|null  $number
     * @param  WorkflowSpec|null  $workflow
     * @param  LifecycleSpec|null  $lifecycle
     * @param  ProvisionSpec|null  $provisionUser
     * @param  array<string, NotificationSpec>  $notifications  event => spec
     * @param  MenuSpec|null  $menu
     */
    public function __construct(
        public readonly string $module,
        public readonly string $resource,
        public readonly string $model,
        public readonly string $table,
        public readonly string $singular,
        public readonly string $plural,
        public readonly bool $tenant,
        public readonly ?array $number,
        public readonly array $fields,
        public readonly array $attachments,
        public readonly ?array $workflow,
        public readonly ?array $lifecycle,
        public readonly ?array $provisionUser,
        public readonly array $notifications,
        public readonly bool $exportCsv,
        public readonly ?array $menu,
        public readonly ?ReportSpec $report = null,
    ) {}

    /** kind: report (read-only report over an existing model). */
    public function isReport(): bool
    {
        return $this->report !== null;
    }

    public function permission(string $action): string
    {
        return "{$this->module}.{$this->resource}.{$action}";
    }

    /**
     * Config `permissions` map: snake action => Module.Resource.Action.
     *
     * @return array<string, string>
     */
    public function permissions(): array
    {
        $actions = $this->report !== null ? ['View'] : ['View', 'Create', 'Edit', 'Delete'];
        if ($this->report?->self !== null) {
            $actions[] = $this->report->self['permission'];
        }
        if ($this->exportCsv) {
            $actions[] = 'Export';
        }
        foreach ($this->workflow['stages'] ?? [] as $stage) {
            $actions[] = $stage['permission'];
        }
        foreach ($this->lifecycle['transitions'] ?? [] as $t) {
            $actions[] = $t['action'];
        }
        $map = [];
        foreach (array_unique($actions) as $action) {
            $map[Str::snake($action)] = $this->permission($action);
        }

        return $map;
    }

    /** Config file / config key / route name prefix: salesmen, sales_areas -> sales-areas. */
    public function key(): string
    {
        return str_replace('_', '-', $this->table);
    }

    /** URL segment: Salesmen -> salesmen, SalesAreas -> sales-areas. */
    public function slug(): string
    {
        return Str::kebab($this->resource);
    }

    /** approval-flow approvable alias: Salesman -> salesman. */
    /** approvable_types key: workflow.type, default the kebab-case model name. */
    public function alias(): string
    {
        return $this->workflow['type'] ?? Str::kebab($this->model);
    }

    /** Route parameter / variable: Salesman -> salesman, SalesArea -> salesArea. */
    public function variable(): string
    {
        return Str::camel($this->model);
    }

    public function field(string $name): ?Field
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        return null;
    }

    /** @return list<Field> */
    public function fieldsWhere(callable $predicate): array
    {
        return array_values(array_filter($this->fields, $predicate));
    }

    /** @return list<Field> */
    public function lookups(): array
    {
        return $this->fieldsWhere(fn (Field $f) => $f->type === 'lookup');
    }

    public function numberOnCreate(): bool
    {
        return $this->number !== null && $this->number['on'] === 'create';
    }
}
