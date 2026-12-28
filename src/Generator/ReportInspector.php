<?php

namespace ElgiborSolution\ModuleKit\Generator;

use ElgiborSolution\ModuleKit\Spec\ModuleSpec;
use ElgiborSolution\ModuleKit\Spec\ReportSpec;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * `kind: report` facts read from the app when generating (classes, relations, tables, keys), plus the checks
 * only the app can answer: unknown models/relations, columns missing on their table (when the table exists in
 * the database the generator runs against). Errors are "path: message" like spec errors.
 *
 * @phpstan-type RelationFacts array{model: class-string<Model>, table: string, type: string, many: bool, foreign_key: string|null, local_key: string|null}
 * @phpstan-type ReportFacts array{source: array{model: class-string<Model>, table: string, key: string, int: bool}, classes: array<string, class-string<Model>>, tables: array<string, array{table: string, key: string, int: bool, factory: bool}>, relations: array<string, RelationFacts>, types: array<string, array<string, string>>}
 */
final class ReportInspector
{
    /** @var list<string> */
    public array $errors = [];

    /** @var list<string> */
    public array $warnings = [];

    /** @var array<string, array<string, string>|null> table => column => type name (null: table not found / not checkable) */
    private array $columns = [];

    public function __construct(
        private readonly ModuleSpec $spec,
        private readonly string $namespace,
        private readonly ?string $userTable = null,
    ) {}

    /** @return array<string, mixed>|null ReportFacts; null when the spec does not fit the app (see $errors) */
    public function inspect(): ?array
    {
        /** @var ReportSpec $r */
        $r = $this->spec->report;
        $source = $this->model($this->spec->model, 'model');
        if ($source === null) {
            return null;
        }
        $sourceTable = $source->getTable();
        if ($source->getKeyName() !== 'id') {
            // shortcut: rows, pivots and exports key on `id`; alias the key as id if a legacy table needs it
            $this->errors[] = 'model: '.$source::class." has primary key '{$source->getKeyName()}'; kind: report needs an `id` primary key";
        }
        $facts = [
            'source' => ['model' => $source::class, 'table' => $sourceTable, 'key' => $source->getKeyName(), 'int' => self::intKey($source)],
            'classes' => [],
            'tables' => [$source::class => self::table($source)],
            'relations' => [],
            'types' => [],
        ];
        $relation = function (string $name, string $path, bool $hasMany = false) use ($source, &$facts): ?array {
            return $this->relation($source, $name, $name, $path, $hasMany, $facts);
        };

        if ($this->spec->tenant) {
            $this->column($sourceTable, 'tenant_id', 'tenant', 'tenant: true needs a tenant_id column on '.$sourceTable.' (or set tenant: false)');
        }
        foreach ($r->where as $i => $w) {
            $conds = isset($w['any']) ? (array) $w['any'] : [$w];
            foreach (array_values($conds) as $j => $cond) {
                /** @var array{relation: string|null, column: string} $cond */
                $p = "scope.where[{$i}]".(isset($w['any']) ? ".any[{$j}]" : '');
                if ($cond['relation'] !== null) {
                    $rel = $relation($cond['relation'], "{$p}.relation");
                    if ($rel !== null) {
                        $this->column($rel['table'], $cond['column'], "{$p}.column");
                    }
                } else {
                    $this->column($sourceTable, $cond['column'], "{$p}.column");
                }
            }
        }
        if ($r->self !== null) {
            $this->column($sourceTable, $r->self['column'], 'scope.self.column');
            if ($this->userTable !== null) {
                $this->column($this->userTable, $r->self['user_attribute'], 'scope.self.user_attribute');
            }
        }

        foreach ($r->columns as $i => $c) {
            $p = "columns[{$i}]";
            if ($c['source'] === 'column') {
                $this->column($sourceTable, $c['name'], "{$p}.name");
            }
            if ($c['latest'] !== null) {
                $rel = $relation($c['latest']['relation'], "{$p}.latest.relation", true);
                if ($rel !== null) {
                    $this->column($rel['table'], $c['latest']['column'], "{$p}.latest.column");
                    $this->column($rel['table'], $c['latest']['order_by'], "{$p}.latest.order_by");
                }
            }
            if ($c['aggregate'] !== null) {
                $a = $c['aggregate'];
                $rel = $relation($a['relation'], "{$p}.aggregate.relation");
                if ($rel !== null) {
                    foreach (['column' => $a['column'], 'period_column' => $a['period_column']] as $k => $col) {
                        if ($col !== null) {
                            $this->column($rel['table'], $col, "{$p}.aggregate.{$k}");
                        }
                    }
                    foreach (array_keys($a['where']) as $col) {
                        $this->column($rel['table'], $col, "{$p}.aggregate.where.{$col}");
                    }
                }
            }
            if ($c['lookup'] !== null) {
                $this->lookup($c['lookup']['model'], "{$p}.lookup.model", [$c['lookup']['label'], $c['lookup']['key'], $c['lookup']['tenant'] ? 'tenant_id' : null], $facts);
            }
        }

        foreach ($r->filters as $i => $f) {
            $rel = $relation($f['relation'], "filters[{$i}].relation");
            if ($rel !== null) {
                foreach (array_merge(array_filter([$f['period_column']]), array_keys($f['where'])) as $col) {
                    $this->column($rel['table'], (string) $col, "filters[{$i}]");
                }
            }
        }

        foreach ($r->pivots as $i => $pv) {
            $p = "pivot[{$i}]";
            $this->lookup($pv['from'], "{$p}.from", array_merge([$pv['label'], $pv['lookup_key'], $pv['order_by'], $pv['tenant'] ? 'tenant_id' : null], array_keys($pv['where'])), $facts);
            $v = $pv['value'];
            $rel = $relation($v['relation'], "{$p}.value.relation", true);
            if ($rel !== null) {
                foreach (array_merge(array_filter([$v['column'], $v['match'], $v['period_column']]), array_keys($v['where'])) as $col) {
                    $this->column($rel['table'], (string) $col, "{$p}.value");
                }
            }
        }

        $d = $r->detail;
        if ($d !== null) {
            $rel = $relation($d['relation'], 'detail.relation', true);
            if ($rel !== null) {
                $detailModel = new $rel['model'];
                foreach (array_filter([$d['period_column'], $d['order_by']]) as $col) {
                    $this->column($rel['table'], (string) $col, 'detail');
                }
                $this->detailColumns($detailModel, $d['relation'], $d['columns'], 'detail.columns', $facts);
                if ($d['children'] !== null) {
                    $ch = $this->relation($detailModel, $d['children']['relation'], $d['relation'].'.'.$d['children']['relation'], 'detail.children.relation', true, $facts);
                    if ($ch !== null) {
                        if ($d['children']['order_by'] !== null) {
                            $this->column($ch['table'], $d['children']['order_by'], 'detail.children.order_by');
                        }
                        $this->detailColumns(new $ch['model'], $d['relation'].'.'.$d['children']['relation'], $d['children']['columns'], 'detail.children.columns', $facts);
                    }
                }
            }
        }

        foreach ($facts['tables'] as $class => $t) {
            if (! $t['factory']) {
                $this->warnings[] = "{$class} has no factory (HasFactory): the generated report test needs one.";
            }
        }

        $facts['types'] = array_filter($this->columns);

        return $this->errors === [] ? $facts : null;
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $facts
     */
    private function detailColumns(Model $model, string $prefix, array $columns, string $path, array &$facts): void
    {
        foreach ($columns as $j => $col) {
            if (str_contains($col, '.')) {
                [$relName, $relCol] = explode('.', $col, 2);
                $rel = $this->relation($model, $relName, "{$prefix}.{$relName}", "{$path}[{$j}]", false, $facts);
                if ($rel !== null && $rel['many']) {
                    $this->errors[] = "{$path}[{$j}]: {$relName} is a to-many relation; use belongsTo/hasOne";
                } elseif ($rel !== null) {
                    $this->column($rel['table'], $relCol, "{$path}[{$j}]");
                }
            } else {
                $this->column($model->getTable(), $col, "{$path}[{$j}]");
            }
        }
    }

    /**
     * @param  list<string|null>  $columns  to check on its table
     * @param  array<string, mixed>  $facts
     */
    private function lookup(string $name, string $path, array $columns, array &$facts): void
    {
        $model = $this->model($name, $path);
        if ($model === null) {
            return;
        }
        $facts['classes'][$name] = $model::class;
        $facts['tables'][$model::class] = self::table($model);
        foreach (array_filter($columns) as $col) {
            $this->column($model->getTable(), (string) $col, $path);
        }
    }

    private function model(string $name, string $path): ?Model
    {
        $class = str_contains($name, '\\') ? $name : $this->namespace.'\\Models\\'.$name;
        if (! class_exists($class)) {
            $this->errors[] = "{$path}: class {$class} not found (kind: report reads an existing model)";

            return null;
        }
        if (! is_subclass_of($class, Model::class)) {
            $this->errors[] = "{$path}: {$class} is not an Eloquent model";

            return null;
        }

        return new $class;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return RelationFacts|null
     */
    private function relation(Model $model, string $name, string $key, string $path, bool $hasMany, array &$facts): ?array
    {
        if (isset($facts['relations'][$key])) {
            $rel = $facts['relations'][$key];
        } else {
            if (! method_exists($model, $name)) {
                $this->errors[] = "{$path}: ".$model::class." has no relation method {$name}()";

                return null;
            }
            try {
                $relation = $model->{$name}();
            } catch (\Throwable $e) {
                $this->errors[] = "{$path}: ".$model::class."::{$name}() failed: ".$e->getMessage();

                return null;
            }
            if (! $relation instanceof Relation) {
                $this->errors[] = "{$path}: ".$model::class."::{$name}() is not an Eloquent relation";

                return null;
            }
            $related = $relation->getRelated();
            $rel = [
                'model' => $related::class,
                'table' => $related->getTable(),
                'type' => class_basename($relation),
                'many' => ! $relation instanceof BelongsTo && ! $relation instanceof HasOne,
                'foreign_key' => $relation instanceof HasOneOrMany ? $relation->getForeignKeyName() : ($relation instanceof BelongsTo ? $relation->getForeignKeyName() : null),
                'local_key' => $relation instanceof HasOneOrMany ? $relation->getLocalKeyName() : ($relation instanceof BelongsTo ? $relation->getOwnerKeyName() : null),
            ];
            $facts['relations'][$key] = $rel;
            $facts['tables'][$related::class] ??= self::table($related);
        }
        if ($hasMany && ! in_array($rel['type'], ['HasMany', 'HasOne'], true)) {
            $this->errors[] = "{$path}: {$name}() must be a hasMany/hasOne relation (it is {$rel['type']})";

            return null;
        }

        return $rel;
    }

    private function column(string $table, string $column, string $path, ?string $message = null): void
    {
        if (! array_key_exists($table, $this->columns)) {
            try {
                $schema = (new class extends Model {})->getConnection()->getSchemaBuilder();
                $this->columns[$table] = $schema->hasTable($table) ? array_column($schema->getColumns($table), 'type_name', 'name') : null;
                if ($this->columns[$table] === null) {
                    $this->warnings[] = "table {$table} not found in the database: its columns were not checked (run migrations before generating).";
                }
            } catch (\Throwable) {
                $this->columns[$table] = null;
                $this->warnings[] = "no database connection: columns of {$table} were not checked.";
            }
        }
        $columns = $this->columns[$table];
        if ($columns !== null && ! isset($columns[$column])) {
            $this->errors[] = $message !== null ? "{$path}: {$message}" : "{$path}: column '{$column}' not found on table {$table}";
        }
    }

    /** @return array{table: string, key: string, int: bool, factory: bool} */
    private static function table(Model $model): array
    {
        return ['table' => $model->getTable(), 'key' => $model->getKeyName(), 'int' => self::intKey($model), 'factory' => method_exists($model, 'factory')];
    }

    private static function intKey(Model $model): bool
    {
        return in_array($model->getKeyType(), ['int', 'integer'], true);
    }
}
