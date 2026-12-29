<?php

namespace ElgiborSolution\ModuleKit\Spec;

/**
 * The `kind: report` part of a validated spec (read-only report over an existing model).
 *
 * @phpstan-type Condition array{relation: string|null, column: string, op: string, value: mixed}
 * @phpstan-type Scope array{any?: list<Condition>, relation?: string|null, column?: string, op?: string, value?: mixed}
 * @phpstan-type WhereMap array<string, string|int|bool>
 * @phpstan-type Latest array{relation: string, column: string, order_by: string}
 * @phpstan-type Aggregate array{fn: string, relation: string, column: string|null, period_column: string|null, where: WhereMap}
 * @phpstan-type ColumnLookup array{model: string, label: string, key: string|null, tenant: bool}
 * @phpstan-type Column array{name: string, label: string, type: string, source: string, latest: Latest|null, aggregate: Aggregate|null, formula: array<mixed>|null, lookup: ColumnLookup|null, search: bool, sort: bool, filter: bool, list: bool, total: bool}
 * @phpstan-type Filter array{name: string, label: string, relation: string, period_column: string|null, where: WhereMap, default: bool|null}
 * @phpstan-type PivotValue array{fn: string, relation: string, column: string|null, match: string, period_column: string|null, where: WhereMap}
 * @phpstan-type Pivot array{key: string, group: string, from: string, where: WhereMap, label: string, lookup_key: string|null, order_by: string|null, tenant: bool, sum_as: string|null, type: string, value: PivotValue}
 * @phpstan-type DetailChildren array{relation: string, columns: list<string>, labels: array<string, string>, types: array<string, string>, order_by: string|null}
 * @phpstan-type Detail array{relation: string, period_column: string|null, columns: list<string>, labels: array<string, string>, types: array<string, string>, order_by: string|null, children: DetailChildren|null}
 * @phpstan-type Period array{type: string, required: bool, default: string, max_days: int}
 * @phpstan-type SelfScope array{user_attribute: string, column: string, permission: string}
 */
final class ReportSpec
{
    /**
     * @param  Period  $period
     * @param  list<array<string, mixed>>  $where  Condition or ['any' => list<Condition>]
     * @param  SelfScope|null  $self
     * @param  list<Column>  $columns  declared columns, then one `sum_as` column per pivot group that has one
     * @param  list<Filter>  $filters
     * @param  list<Pivot>  $pivots
     * @param  Detail|null  $detail
     */
    public function __construct(
        public readonly string $base,
        public readonly array $period,
        public readonly array $where,
        public readonly ?array $self,
        public readonly array $columns,
        public readonly array $filters,
        public readonly array $pivots,
        public readonly ?array $detail,
        public readonly string $version = '1.1',
    ) {}

    /** 1.2 additions: typed detail columns, filter[id]. */
    public function v12(): bool
    {
        return $this->version === '1.2';
    }

    /**
     * @param  callable(array<string, mixed>): bool  $predicate
     * @return list<Column>
     */
    public function columnsWhere(callable $predicate): array
    {
        return array_values(array_filter($this->columns, $predicate));
    }

    /** @return Column|null */
    public function column(string $name): ?array
    {
        foreach ($this->columns as $column) {
            if ($column['name'] === $name) {
                return $column;
            }
        }

        return null;
    }

    /** Output key of a detail column: productGroup.name -> product_group_name. */
    public static function detailKey(string $column): string
    {
        return \Illuminate\Support\Str::snake(str_replace('.', '_', $column));
    }
}
