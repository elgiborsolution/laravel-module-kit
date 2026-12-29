<?php

namespace ElgiborSolution\ModuleKit\Generator;

use ElgiborSolution\ModuleKit\Spec\Formula;
use ElgiborSolution\ModuleKit\Spec\ReportSpec;
use ElgiborSolution\ModuleKit\Spec\ReportSpecLoader;
use Illuminate\Support\Str;

/**
 * Code fragments of `kind: report` stubs. Spec values leave only through Php::* literals; column/relation names
 * are schema-validated identifiers ([a-z][a-z0-9_]* / camelCase), quoted with Php::str() anyway.
 */
final class ReportCode
{
    public function __construct(private readonly Context $c) {}

    public function r(): ReportSpec
    {
        /** @var ReportSpec */
        return $this->c->spec->report;
    }

    public function sourceTable(): string
    {
        /** @var array{table: string} $source */
        $source = $this->c->report['source'];

        return $source['table'];
    }

    public function sourceKey(): string
    {
        /** @var array{key: string} $source */
        $source = $this->c->report['source'];

        return $source['key'];
    }

    public function sourceClass(): string
    {
        /** @var array{model: string} $source */
        $source = $this->c->report['source'];

        return $source['model'];
    }

    public function q(string $column): string
    {
        return Php::str($this->sourceTable().'.'.$column);
    }

    public static function short(string $class): string
    {
        return class_basename($class);
    }

    /**
     * Whether a lookup column holds an integer key (the lookup model's own int primary key).
     *
     * @param  array<string, mixed>  $col
     */
    public function lookupInt(array $col): bool
    {
        /** @var array{model: string, key: string|null} $lookup */
        $lookup = $col['lookup'];
        $t = $this->c->table($this->c->reportClass($lookup['model']));

        return ($lookup['key'] ?? $t['key']) === $t['key'] && $t['int'];
    }

    /** Builder over a source-model relation with the relation method's own constraints, not bound to a parent. */
    public function related(string $relation): string
    {
        return 'Relation::noConstraints(fn () => (new '.self::short($this->sourceClass()).')->'.$relation.'())->getQuery()';
    }

    /** Lookup label key in the response: divisi_biaya_id -> divisi_biaya_label. */
    public static function labelKey(string $name): string
    {
        return Str::beforeLast($name, '_id').'_label';
    }

    /**
     * Response keys (list: true columns, lookup labels after their id) => CSV header.
     *
     * @return array<string, string>
     */
    public function listed(): array
    {
        $keys = [];
        foreach ($this->r()->columns as $col) {
            if (! $col['list']) {
                continue;
            }
            $keys[$col['name']] = $col['type'] === 'lookup' ? $col['label'].' (id)' : $col['label'];
            if ($col['type'] === 'lookup') {
                $keys[self::labelKey($col['name'])] = $col['label'];
            }
        }

        return $keys;
    }

    /** @return array<string, string> response key => CSV header (lookup ids dropped, labels kept) */
    public function csvColumns(): array
    {
        $lookupIds = array_column($this->r()->columnsWhere(fn ($col) => $col['type'] === 'lookup'), 'name');

        return array_diff_key($this->listed(), array_flip($lookupIds));
    }

    /**
     * sort value => order-by column (source columns qualified; latest/aggregate by their select alias).
     *
     * @return array<string, string>
     */
    public function sorts(): array
    {
        $sorts = ['id' => $this->sourceTable().'.'.$this->sourceKey()];
        foreach ($this->r()->columnsWhere(fn ($col) => $col['sort']) as $col) {
            $sorts[$col['name']] = $col['source'] === 'column' ? $this->sourceTable().'.'.$col['name'] : $col['name'];
        }

        return $sorts;
    }

    /** @return list<string> filter names: column filters, then exists filters (then id, 1.2) */
    public function filterNames(): array
    {
        return array_merge(array_column($this->r()->columnsWhere(fn ($col) => $col['filter']), 'name'), array_column($this->r()->filters, 'name'), $this->r()->v12() ? ['id'] : []);
    }

    /** Value of a scope condition: literal, or the request period with an offset. */
    public static function value(mixed $value): string
    {
        if (is_string($value) && preg_match(ReportSpecLoader::PERIOD_TOKEN, $value, $m) === 1) {
            $expr = $m[1] === 'period_start' ? "\$period['start']" : "\$period['end']";
            if (($m[3] ?? '') !== '') {
                $n = (int) $m[3];
                $method = match ($m[4] ?? 'd') {
                    'd' => $m[2] === '+' ? 'addDays' : 'subDays',
                    default => $m[2] === '+' ? 'addMonthsNoOverflow' : 'subMonthsNoOverflow',
                };
                $expr .= "->{$method}({$n})";
            }

            return $expr.'->toDateString()';
        }

        return Php::val($value);
    }

    /**
     * One condition as a builder call on $var ("where", or "orWhere" style when $or).
     *
     * @param  array<string, mixed>  $cond
     */
    public function condition(array $cond, string $var, bool $or, bool $qualify): string
    {
        $prefix = $or ? 'orWhere' : 'where';
        $relation = $cond['relation'] ?? null;
        if (is_string($relation)) {
            $inner = $this->condition(['relation' => null] + $cond, '$q', false, false);

            return $var.'->'.($or ? 'orWhereHas' : 'whereHas').'('.Php::str($relation).', fn (Builder $q) => '.$inner.')';
        }
        $column = $qualify ? $this->q((string) $cond['column']) : Php::str((string) $cond['column']);
        $op = (string) ($cond['op'] ?? '=');

        return $var.'->'.match ($op) {
            'null' => $prefix.'Null('.$column.')',
            'not_null' => $prefix.'NotNull('.$column.')',
            'in' => $prefix.'In('.$column.', '.Php::val($cond['value']).')',
            'not_in' => $prefix.'NotIn('.$column.', '.Php::val($cond['value']).')',
            '=' => $prefix.'('.$column.', '.self::value($cond['value']).')',
            default => $prefix.'('.$column.', '.Php::str($op).', '.self::value($cond['value']).')',
        };
    }

    /**
     * Chain of ->where('col', value) for a where map.
     *
     * @param  array<string, string|int|bool>  $where
     */
    public static function whereMap(array $where): string
    {
        $out = '';
        foreach ($where as $column => $value) {
            $out .= '->where('.Php::str((string) $column).', '.Php::val($value).')';
        }

        return $out;
    }

    /** Normaliser of a raw DB value for a column type (expression over $v). */
    public static function normalise(string $type, string $v, bool $aggregate): string
    {
        return match ($type) {
            'integer' => 'self::integer('.$v.')'.($aggregate ? ' ?? 0' : ''),
            'decimal', 'money', 'percent' => 'self::number('.$v.')'.($aggregate ? ' ?? 0' : ''),
            'boolean' => 'self::boolean('.$v.')',
            'lookup' => $v,
            default => 'self::text('.$v.')',
        };
    }

    /**
     * Distinct pivot value queries (groups with the same relation/value/period/where share one query).
     *
     * @return array{0: list<array<string, mixed>>, 1: array<int, int>} [signatures, pivot index => signature index]
     */
    public function pivotSources(): array
    {
        $sources = [];
        $map = [];
        foreach ($this->r()->pivots as $i => $p) {
            $sig = $p['value'];
            $at = array_search($sig, $sources, true);
            if ($at === false) {
                $sources[] = $sig;
                $at = count($sources) - 1;
            }
            $map[$i] = (int) $at;
        }

        return [$sources, $map];
    }

    /**
     * Helpers the controller needs (only these are emitted: PHPStan reports unused private methods).
     *
     * @return array<string, bool>
     */
    public function helpers(): array
    {
        $h = ['integer' => false, 'number' => false, 'boolean' => false, 'text' => false, 'num' => false, 'ratio' => false, 'meanNonzero' => false, 'date' => false, 'datetime' => false];
        $r = $this->r();
        $detailTypes = $r->detail === null ? [] : array_merge(array_values($r->detail['types']), array_values($r->detail['children']['types'] ?? []));
        foreach ($detailTypes as $type) {
            match ($type) {
                'number', 'money', 'percent' => $h['number'] = true,
                'date' => $h['date'] = true,
                'datetime' => $h['datetime'] = true,
                default => $h['text'] = true,
            };
        }
        foreach ($r->columns as $col) {
            if ($col['source'] === 'formula') {
                $h['num'] = true;
                $h['number'] = true;
                $fns = Formula::functions((array) $col['formula']);
                if (array_intersect(['ratio', 'percent'], $fns) !== []) {
                    $h['ratio'] = true;
                }
                if (in_array('mean_nonzero', $fns, true)) {
                    $h['meanNonzero'] = true;
                }

                continue;
            }
            if ($col['source'] === 'sum_as') {
                $h['number'] = true;

                continue;
            }
            match ($col['type']) {
                'integer' => $h['integer'] = true,
                'decimal', 'money', 'percent' => $h['number'] = true,
                'boolean' => $h['boolean'] = true,
                'lookup' => $h['text'] = $h['text'] || $col['list'],
                default => $h['text'] = true,
            };
        }
        if ($r->pivots !== []) {
            $h['number'] = true;
        }

        return $h;
    }

    /**
     * PHP of a formula over $var, rounded to 2 decimals (self::number).
     *
     * @param  array<mixed>  $ast
     */
    public static function formula(array $ast, string $var): string
    {
        return 'self::number('.Formula::php($ast, $var).') ?? 0';
    }
}
