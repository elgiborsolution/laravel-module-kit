<?php

namespace ElgiborSolution\ModuleKit\Spec;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Cross-field rules and building of `kind: report` specs (after the JSON Schema passed). Facts that need the app
 * (relations, tables, columns, classes) are checked by Generator\ReportInspector when generating.
 */
final class ReportSpecLoader
{
    /** Names a report column cannot take (response keys and query params the kit owns). */
    public const RESERVED = ['id', 'pivot', 'children', 'period', 'from', 'to', 'page', 'per_page', 'search', 'sort', 'filter', 'format'];

    public const NUMERIC = ['integer', 'decimal', 'money', 'percent'];

    private const SEARCHABLE = ['string', 'text', 'email', 'phone'];

    private const FILTERABLE = ['string', 'email', 'phone', 'integer', 'boolean', 'date', 'lookup'];

    /** period_start / period_end, optional offset in days or months. */
    public const PERIOD_TOKEN = '/^(period_start|period_end)(?:([+-])(\d{1,3})([dm]))?$/';

    /**
     * @param  array<string, mixed>  $d  schema-valid
     * @return list<string>
     */
    public static function errors(array $d): array
    {
        $e = [];
        $key = str_replace('_', '-', Str::snake((string) $d['resource']));
        if (in_array($key, SpecLoader::RESERVED_CONFIG, true)) {
            $e[] = "resource: '{$d['resource']}' would use the reserved config/routes file name {$key}.php";
        }

        /** @var list<array<string, mixed>> $columns */
        $columns = $d['columns'];
        $names = [];
        // pivot sum_as columns are computed before every formula (no totals)
        $formulaAllowed = array_fill_keys(array_map('strval', array_column((array) ($d['pivot'] ?? []), 'sum_as')), false);
        foreach ($columns as $i => $c) {
            $p = "columns[{$i}]";
            $name = (string) $c['name'];
            if (isset($names[$name])) {
                $e[] = "{$p}.name: duplicate column '{$name}' (also {$names[$name]})";
            }
            $names[$name] = $p;
            if (in_array($name, self::RESERVED, true)) {
                $e[] = "{$p}.name: '{$name}' is reserved (response key or query parameter)";
            }
            $sources = array_values(array_intersect(['latest', 'aggregate', 'formula'], array_keys($c)));
            if (count($sources) > 1) {
                $e[] = "{$p}: use only one of latest, aggregate, formula (found ".implode(', ', $sources).')';
            }
            $source = $sources[0] ?? 'column';
            $type = self::type($c);
            if (isset($c['lookup']) && $type !== 'lookup') {
                $e[] = "{$p}.lookup: only for type lookup";
            }
            if ($type === 'lookup') {
                if (! isset($c['lookup'])) {
                    $e[] = "{$p}.lookup: required for type lookup";
                }
                if ($source !== 'column') {
                    $e[] = "{$p}.type: lookup columns are source-model columns (no latest/aggregate/formula)";
                }
                if (! str_ends_with($name, '_id')) {
                    $e[] = "{$p}.name: lookup columns end with _id (the label is <name without _id>_label)";
                } elseif (($c['list'] ?? true) === true) {
                    $names[Str::beforeLast($name, '_id').'_label'] = "{$p} (label)";
                }
                if (($c['lookup']['tenant'] ?? false) === true && ($d['tenant'] ?? true) === false) {
                    $e[] = "{$p}.lookup.tenant: a tenant-scoped lookup needs tenant: true on the report";
                }
            }
            if (in_array($source, ['aggregate', 'formula'], true) && ! in_array($type, self::NUMERIC, true)) {
                $e[] = "{$p}.type: {$source} columns are numeric (".implode('/', self::NUMERIC).')';
            }
            if ($source === 'aggregate') {
                $fn = (string) $c['aggregate']['fn'];
                if ($fn !== 'count' && ! isset($c['aggregate']['column'])) {
                    $e[] = "{$p}.aggregate.column: required for {$fn}";
                }
                if ($fn === 'count' && isset($c['aggregate']['column'])) {
                    $e[] = "{$p}.aggregate.column: count counts rows; remove column";
                }
            }
            if (($c['search'] ?? false) && (! in_array($source, ['column', 'latest'], true) || ! in_array($type, self::SEARCHABLE, true))) {
                $e[] = "{$p}.search: only for source or latest columns of type ".implode('/', self::SEARCHABLE);
            }
            if (($c['sort'] ?? false) && ($source === 'formula' || in_array($type, ['text', 'lookup'], true))) {
                $e[] = "{$p}.sort: not supported for formula, text or lookup columns";
            }
            if (($c['filter'] ?? false) && ($source !== 'column' || ! in_array($type, self::FILTERABLE, true))) {
                $e[] = "{$p}.filter: only for source columns of type ".implode('/', self::FILTERABLE);
            }
            if ($source === 'formula') {
                try {
                    $ast = Formula::parse((string) $c['formula']);
                    foreach (Formula::refs($ast) as $ref) {
                        if (! isset($formulaAllowed[$ref])) {
                            $e[] = "{$p}.formula: unknown column '{$ref}' (numeric columns, pivot sum_as columns or formulas declared above)";
                        } elseif (($c['total'] ?? false) && ! $formulaAllowed[$ref]) {
                            $e[] = "{$p}.total: '{$ref}' has no total";
                        }
                    }
                } catch (InvalidArgumentException $ex) {
                    $e[] = "{$p}.formula: ".$ex->getMessage();
                }
            } elseif (($c['total'] ?? false) && $source !== 'aggregate') {
                $e[] = "{$p}.total: only for aggregate or formula columns";
            } elseif (($c['total'] ?? false) && ! in_array($c['aggregate']['fn'], ['sum', 'count'], true)) {
                $e[] = "{$p}.total: only sum/count aggregates add up across rows (not {$c['aggregate']['fn']})";
            }
            if (in_array($type, self::NUMERIC, true) && ($source !== 'formula')) {
                $formulaAllowed[$name] = (bool) ($c['total'] ?? false);
            }
            if ($source === 'formula') {
                // a later formula may read this one
                $formulaAllowed[$name] = (bool) ($c['total'] ?? false);
            }
        }

        $pivotKeys = [];
        foreach ((array) ($d['pivot'] ?? []) as $i => $pv) {
            $p = "pivot[{$i}]";
            if (isset($pivotKeys[$pv['key']])) {
                $e[] = "{$p}.key: duplicate pivot key '{$pv['key']}'";
            }
            $pivotKeys[$pv['key']] = true;
            if ($pv['value']['fn'] === 'sum' && ! isset($pv['value']['column'])) {
                $e[] = "{$p}.value.column: required for sum";
            }
            if (($pv['tenant'] ?? false) === true && ($d['tenant'] ?? true) === false) {
                $e[] = "{$p}.tenant: a tenant-scoped lookup needs tenant: true on the report";
            }
            if (isset($pv['sum_as'])) {
                $sum = (string) $pv['sum_as'];
                if (isset($names[$sum]) || in_array($sum, self::RESERVED, true)) {
                    $e[] = "{$p}.sum_as: '{$sum}' is already a column or reserved";
                }
                $names[$sum] = "{$p}.sum_as";
            }
        }
        $filterNames = [];
        foreach ($columns as $c) {
            if ($c['filter'] ?? false) {
                $filterNames[(string) $c['name']] = true;
            }
        }
        foreach ((array) ($d['filters'] ?? []) as $i => $f) {
            if (isset($filterNames[$f['name']])) {
                $e[] = "filters[{$i}].name: duplicate filter '{$f['name']}' (also a column filter)";
            }
            $filterNames[$f['name']] = true;
        }

        foreach ((array) ($d['scope']['where'] ?? []) as $i => $w) {
            foreach (isset($w['any']) ? array_map(null, array_keys($w['any']), $w['any']) : [[null, $w]] as [$j, $cond]) {
                $e = array_merge($e, self::conditionErrors((array) $cond, "scope.where[{$i}]".($j === null ? '' : ".any[{$j}]")));
            }
        }
        $self = $d['scope']['self'] ?? null;
        if (is_array($self) && in_array($self['unless_permission'] ?? 'ViewAll', ['View', 'Export'], true)) {
            $e[] = 'scope.self.unless_permission: View/Export are the report\'s own actions; use another (default ViewAll)';
        }
        $v12 = (string) $d['version'] === '1.2';
        $detail = $d['detail'] ?? null;
        foreach (is_array($detail) ? ['detail.columns' => (array) $detail['columns'], 'detail.children.columns' => (array) ($detail['children']['columns'] ?? [])] : [] as $path => $items) {
            $seen = [];
            foreach (array_values($items) as $j => $item) {
                if (is_array($item) && ! $v12) {
                    $e[] = "{$path}[{$j}]: {name, label, type} items need version: 1.2";
                }
                $name = (string) (is_array($item) ? $item['name'] : $item);
                if (isset($seen[$name])) {
                    $e[] = "{$path}[{$j}]: duplicate column '{$name}'";
                }
                $seen[$name] = true;
            }
        }
        foreach ((array) ($d['filters'] ?? []) as $i => $f) {
            if ($v12 && $f['name'] === 'id') {
                $e[] = "filters[{$i}].name: 'id' is reserved (filter[id] locks the report to one row)";
            }
        }
        if (($d['period']['type'] ?? '') === 'month' && isset($d['period']['max_days'])) {
            $e[] = 'period.max_days: only for date_range';
        }

        return $e;
    }

    /**
     * @param  array<string, mixed>  $c
     * @return list<string>
     */
    private static function conditionErrors(array $c, string $p): array
    {
        $op = (string) ($c['op'] ?? '=');
        $has = array_key_exists('value', $c);
        $value = $c['value'] ?? null;

        return match (true) {
            in_array($op, ['null', 'not_null'], true) => $has ? ["{$p}.value: {$op} takes no value"] : [],
            in_array($op, ['in', 'not_in'], true) => ! is_array($value) || $value === [] ? ["{$p}.value: {$op} needs a non-empty list"] : [],
            ! $has, is_array($value) => ["{$p}.value: {$op} needs one value"],
            default => [],
        };
    }

    /** @param  array<string, mixed>  $c */
    private static function type(array $c): string
    {
        if (isset($c['type'])) {
            return (string) $c['type'];
        }

        return match (true) {
            isset($c['lookup']) => 'lookup',
            isset($c['aggregate']) => $c['aggregate']['fn'] === 'count' ? 'integer' : 'decimal',
            isset($c['formula']) => 'decimal',
            default => 'string',
        };
    }

    /**
     * Detail column items (strings, or 1.2 {name, label, type}) -> names, plus labels/types of the object items.
     *
     * @param  array<mixed>  $items
     * @return array{columns: list<string>, labels: array<string, string>, types: array<string, string>}
     */
    private static function detailColumns(array $items): array
    {
        $out = ['columns' => [], 'labels' => [], 'types' => []];
        foreach ($items as $item) {
            $name = (string) (is_array($item) ? $item['name'] : $item);
            $out['columns'][] = $name;
            if (is_array($item) && isset($item['label'])) {
                $out['labels'][$name] = (string) $item['label'];
            }
            if (is_array($item)) {
                $out['types'][$name] = (string) ($item['type'] ?? 'string');
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $d  schema- and semantically valid */
    public static function build(array $d): ModuleSpec
    {
        $tenant = (bool) ($d['tenant'] ?? true);
        $map = fn (mixed $w): array => array_map(fn ($v) => is_bool($v) || is_int($v) ? $v : (string) $v, (array) ($w ?? []));
        $columns = [];
        foreach ((array) $d['columns'] as $c) {
            $source = isset($c['latest']) ? 'latest' : (isset($c['aggregate']) ? 'aggregate' : (isset($c['formula']) ? 'formula' : 'column'));
            $a = $c['aggregate'] ?? null;
            $columns[] = [
                'name' => (string) $c['name'],
                'label' => (string) ($c['label'] ?? Str::headline(Str::beforeLast((string) $c['name'], '_id'))),
                'type' => self::type($c),
                'source' => $source,
                'latest' => isset($c['latest']) ? ['relation' => (string) $c['latest']['relation'], 'column' => (string) $c['latest']['column'], 'order_by' => (string) ($c['latest']['order_by'] ?? 'id')] : null,
                'aggregate' => is_array($a) ? ['fn' => (string) $a['fn'], 'relation' => (string) $a['relation'], 'column' => isset($a['column']) ? (string) $a['column'] : null,
                    'period_column' => isset($a['period_column']) ? (string) $a['period_column'] : null, 'where' => $map($a['where'] ?? null)] : null,
                'formula' => isset($c['formula']) ? Formula::parse((string) $c['formula']) : null,
                'lookup' => isset($c['lookup']) ? ['model' => (string) $c['lookup']['model'], 'label' => (string) $c['lookup']['label'],
                    'key' => isset($c['lookup']['key']) ? (string) $c['lookup']['key'] : null, 'tenant' => (bool) ($c['lookup']['tenant'] ?? $tenant)] : null,
                'search' => (bool) ($c['search'] ?? false),
                'sort' => (bool) ($c['sort'] ?? false),
                'filter' => (bool) ($c['filter'] ?? false),
                'list' => (bool) ($c['list'] ?? true),
                'total' => (bool) ($c['total'] ?? false),
            ];
        }

        $pivots = [];
        foreach ((array) ($d['pivot'] ?? []) as $pv) {
            $v = $pv['value'];
            $pivots[] = [
                'key' => (string) $pv['key'],
                'group' => (string) $pv['group'],
                'from' => (string) $pv['from'],
                'where' => $map($pv['where'] ?? null),
                'label' => (string) $pv['label'],
                'lookup_key' => isset($pv['lookup_key']) ? (string) $pv['lookup_key'] : null,
                'order_by' => isset($pv['order_by']) ? (string) $pv['order_by'] : null,
                'tenant' => (bool) ($pv['tenant'] ?? $tenant),
                'sum_as' => isset($pv['sum_as']) ? (string) $pv['sum_as'] : null,
                'type' => (string) ($pv['type'] ?? 'number'),
                'value' => ['fn' => (string) $v['fn'], 'relation' => (string) $v['relation'], 'column' => isset($v['column']) ? (string) $v['column'] : null,
                    'match' => (string) $v['match'], 'period_column' => isset($v['period_column']) ? (string) $v['period_column'] : null, 'where' => $map($v['where'] ?? null)],
            ];
            if (isset($pv['sum_as'])) {
                $columns[] = ['name' => (string) $pv['sum_as'], 'label' => (string) $pv['group'], 'type' => match ($pv['type'] ?? 'number') { 'money' => 'money', 'percent' => 'percent', default => 'decimal' }, 'source' => 'sum_as', 'latest' => null, 'aggregate' => null,
                    'formula' => null, 'lookup' => null, 'search' => false, 'sort' => false, 'filter' => false, 'list' => true, 'total' => false];
            }
        }

        $filters = [];
        foreach ((array) ($d['filters'] ?? []) as $f) {
            $filters[] = [
                'name' => (string) $f['name'],
                'label' => (string) ($f['label'] ?? Str::headline((string) $f['name'])),
                'relation' => (string) $f['relation'],
                'period_column' => isset($f['period_column']) ? (string) $f['period_column'] : null,
                'where' => $map($f['where'] ?? null),
                'default' => isset($f['default']) ? (bool) $f['default'] : null,
            ];
        }

        $where = [];
        $cond = fn (array $w): array => ['relation' => isset($w['relation']) ? (string) $w['relation'] : null, 'column' => (string) $w['column'],
            'op' => (string) ($w['op'] ?? '='), 'value' => $w['value'] ?? null];
        foreach ((array) ($d['scope']['where'] ?? []) as $w) {
            $where[] = isset($w['any']) ? ['any' => array_values(array_map($cond, (array) $w['any']))] : $cond((array) $w);
        }

        $detail = null;
        if (isset($d['detail'])) {
            $dt = $d['detail'];
            $children = isset($dt['children']) ? ['relation' => (string) $dt['children']['relation'], 'order_by' => isset($dt['children']['order_by']) ? (string) $dt['children']['order_by'] : null]
                + self::detailColumns((array) $dt['children']['columns']) : null;
            $detail = ['relation' => (string) $dt['relation'], 'period_column' => isset($dt['period_column']) ? (string) $dt['period_column'] : null,
                'order_by' => isset($dt['order_by']) ? (string) $dt['order_by'] : null, 'children' => $children] + self::detailColumns((array) $dt['columns']);
        }

        $self = $d['scope']['self'] ?? null;
        $p = (array) $d['period'];
        $report = new ReportSpec(
            base: (string) $d['resource'],
            period: ['type' => (string) $p['type'], 'required' => (bool) ($p['required'] ?? true), 'default' => (string) ($p['default'] ?? 'current'), 'max_days' => (int) ($p['max_days'] ?? 366)],
            where: $where,
            self: is_array($self) ? ['user_attribute' => (string) $self['user_attribute'], 'column' => (string) $self['column'], 'permission' => (string) ($self['unless_permission'] ?? 'ViewAll')] : null,
            columns: $columns,
            filters: $filters,
            pivots: $pivots,
            detail: $detail,
            version: (string) $d['version'] === '1.2' ? '1.2' : '1.1',
        );

        $table = Str::snake((string) $d['resource']);
        $menu = null;
        if (isset($d['menu'])) {
            $m = $d['menu'];
            $parent = isset($m['parent']) ? SpecLoader::menuKey((string) $m['parent']) : null;
            $menu = ['key' => ($parent !== null ? $parent.'.' : '').str_replace('_', '-', $table), 'parent' => $parent, 'label' => (string) $m['label'],
                'icon' => isset($m['icon']) ? (string) $m['icon'] : null, 'order' => isset($m['order']) ? (int) $m['order'] : null];
        }

        return new ModuleSpec(
            module: (string) $d['module'],
            resource: (string) $d['resource'],
            model: (string) $d['model'],
            table: $table,
            singular: (string) $d['label']['singular'],
            plural: (string) $d['label']['plural'],
            tenant: $tenant,
            number: null,
            fields: [],
            attachments: [],
            workflow: null,
            lifecycle: null,
            provisionUser: null,
            notifications: [],
            exportCsv: in_array('csv', (array) ($d['export'] ?? []), true),
            menu: $menu,
            report: $report,
        );
    }
}
