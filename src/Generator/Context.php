<?php

namespace ElgiborSolution\ModuleKit\Generator;

use ElgiborSolution\ModuleKit\Spec\Field;
use ElgiborSolution\ModuleKit\Spec\ModuleSpec;

/**
 * Everything a stub needs besides the spec: class names, namespaces and facts read from the target app
 * (lookup tables/keys, which package APIs are installed).
 */
final class Context
{
    /**
     * @param  array<string, array{table: string, key: string, int: bool}>  $lookups  field name => lookup table facts
     * @param  array{region_rule: bool, lifecycle: bool, approval: bool, provisioning: bool}  $features  optional package APIs found in the app
     * @param  array<string, mixed>  $report  kind: report facts (ReportInspector::inspect())
     */
    public function __construct(
        public readonly ModuleSpec $spec,
        public readonly string $specName,
        public readonly string $namespace,
        public readonly string $userModel,
        public readonly string $testCase,
        public readonly array $lookups,
        public readonly array $features,
        public readonly array $report = [],
    ) {}

    /** Class-name stem: the model (crud) or the resource (report, whose model is the app's existing one). */
    public function base(): string
    {
        return $this->spec->report !== null ? $this->spec->report->base : $this->spec->model;
    }

    /** kind: report: FQCN of a model named in the spec (short name or FQCN). */
    public function reportClass(string $name): string
    {
        /** @var array<string, string> $classes */
        $classes = $this->report['classes'] ?? [];

        return $classes[$name] ?? (str_contains($name, '\\') ? $name : $this->namespace.'\\Models\\'.$name);
    }

    /**
     * kind: report: facts of a relation ("metas", or "visitSchedules.categoryBk" from the detail model).
     *
     * @return array{model: string, table: string, type: string, many: bool, foreign_key: string|null, local_key: string|null}
     */
    public function relation(string $key): array
    {
        /** @var array<string, array{model: string, table: string, type: string, many: bool, foreign_key: string|null, local_key: string|null}> $relations */
        $relations = $this->report['relations'] ?? [];

        return $relations[$key] ?? throw new \LogicException("No facts for relation {$key}");
    }

    /** @return array{table: string, key: string, int: bool, factory: bool} */
    public function table(string $class): array
    {
        /** @var array<string, array{table: string, key: string, int: bool, factory: bool}> $tables */
        $tables = $this->report['tables'] ?? [];

        return $tables[$class] ?? throw new \LogicException("No facts for model {$class}");
    }

    /** kind: report: database type name of a column ('' when its table was not inspected). */
    public function columnType(string $table, string $column): string
    {
        /** @var array<string, array<string, string>> $types */
        $types = $this->report['types'] ?? [];

        return strtolower($types[$table][$column] ?? '');
    }

    /** kind: report: whether a column holds a time of day (datetime/timestamp), when its table was inspected. */
    public function isDatetime(string $table, string $column): bool
    {
        /** @var array<string, array<string, string>> $types */
        $types = $this->report['types'] ?? [];

        return preg_match('/datetime|timestamp/i', $types[$table][$column] ?? '') === 1;
    }

    public function model(): string
    {
        return $this->spec->model;
    }

    public function modelFqcn(): string
    {
        return "{$this->namespace}\\Models\\{$this->spec->model}";
    }

    public function controller(): string
    {
        return $this->base().'Controller';
    }

    public function requestNamespace(): string
    {
        return "{$this->namespace}\\Http\\Requests\\{$this->spec->model}";
    }

    public function resourceClass(): string
    {
        return "{$this->spec->model}Resource";
    }

    public function policy(): string
    {
        return $this->base().'Policy';
    }

    public function provider(): string
    {
        return $this->base().'ServiceProvider';
    }

    /** Approval listener class (workflow modules). */
    public function listener(): string
    {
        return $this->spec->model.'ApprovalListener';
    }

    /** Workflow seeder class (workflow modules). */
    public function seeder(): string
    {
        return $this->spec->model.'WorkflowSeeder';
    }

    /**
     * approval-flow events the module listens to: event class (ESolution\ApprovalFlow\Events\...) => listener method.
     *
     * @return array<string, string>
     */
    public function approvalEvents(): array
    {
        $s = $this->spec;
        if ($s->workflow === null) {
            return [];
        }
        $events = [];
        if (isset($s->notifications['submitted'])) {
            // New tasks: first stage, next stage, or the stage a returned request restarts at.
            $events += ['ApprovalSubmitted' => 'notifyApprovers', 'ApprovalStepAdvanced' => 'notifyApprovers', 'ApprovalResubmitted' => 'notifyApprovers'];
        }
        $events['ApprovalCompleted'] = 'completed'; // records approved_at, then the on-approval steps
        if (isset($s->notifications['rejected'])) {
            $events['ApprovalRejected'] = 'rejected';
        }
        if (isset($s->notifications['returned'])) {
            $events['ApprovalReturned'] = 'returned';
        }

        return $events;
    }

    public function factory(): string
    {
        return "{$this->spec->model}Factory";
    }

    /** Short class name of the configured user model. */
    public function userClass(): string
    {
        $parts = explode('\\', $this->userModel);

        return end($parts);
    }

    /** attachments collection of one attachment type: salesmen-ktp. */
    public function collection(string $attachment): string
    {
        return $this->spec->key().'-'.$attachment;
    }

    /** @return array{table: string, key: string, int: bool} */
    public function lookup(Field $field): array
    {
        return $this->lookups[$field->name];
    }

    /** "config('salesmen.permissions.view')" style key. */
    public function permissionConfig(string $action): string
    {
        return $this->spec->key().'.permissions.'.$action;
    }

    /** Header comment of every generated PHP file. */
    /** In every generated file; only files carrying it are ever reused or overwritten. */
    public const MARKER = 'Generated by esol:make-module';

    public function header(): string
    {
        $version = $this->spec->report !== null ? $this->spec->report->version : '1'; // crud output stays byte-identical to 1.0

        return Php::comment(self::MARKER." from {$this->specName} (module spec v{$version}). Edit freely; regenerating with --force overwrites.");
    }

    /**
     * Unique lookup model classes, for `use` lines.
     *
     * @return list<string>
     */
    public function lookupModels(): array
    {
        $models = [];
        foreach ($this->spec->lookups() as $field) {
            $models[] = (string) $field->lookup?->model;
        }
        $models = array_values(array_unique($models));
        sort($models);

        return $models;
    }

    /**
     * `use` statements, sorted and unique, skipping classes in $currentNamespace.
     *
     * @param  list<string>  $classes
     */
    public static function uses(array $classes, string $currentNamespace): string
    {
        $classes = array_values(array_unique(array_filter($classes, function (string $c) use ($currentNamespace) {
            $ns = substr($c, 0, (int) strrpos($c, '\\'));

            return $ns !== $currentNamespace;
        })));
        sort($classes);

        return implode("\n", array_map(fn (string $c) => "use {$c};", $classes));
    }
}
