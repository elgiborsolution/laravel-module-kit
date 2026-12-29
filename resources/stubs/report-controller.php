<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;
use ElgiborSolution\ModuleKit\Generator\ReportCode;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$k = new ReportCode($c);
$r = $k->r();
$b = $c->base();
$ns = $c->namespace.'\\Http\\Controllers';
$rq = $c->namespace.'\\Http\\Requests\\'.$b;
$src = $k->sourceClass();
$S = ReportCode::short($src);
$table = $k->sourceTable();
$key = $k->sourceKey();
$h = $k->helpers();
$listed = $k->listed();
[$sources, $pivotSource] = $k->pivotSources();
$lookups = $r->columnsWhere(fn ($col) => $col['type'] === 'lookup');
$searchable = $r->columnsWhere(fn ($col) => $col['search']);
$totals = $r->columnsWhere(fn ($col) => $col['total']);
$latest = $r->columnsWhere(fn ($col) => $col['source'] === 'latest');
$d = $r->detail;
$ability = $s->key().'.';
$uses = [$src, "{$rq}\\Index{$b}Request", $c->userModel, 'ElgiborSolution\\Support\\Http\\ApiResponse', 'Illuminate\\Database\\Eloquent\\Builder',
    'Illuminate\\Http\\JsonResponse', 'Illuminate\\Http\\Request', 'Carbon\\CarbonImmutable'];
if ($searchable !== [] || $lookups !== []) {
    $uses[] = 'Illuminate\\Support\\Facades\\DB';
}
foreach ($latest as $col) {
    $uses[] = $c->relation((string) $col['latest']['relation'])['model'];
}
foreach ($lookups as $col) {
    $uses[] = $c->reportClass((string) $col['lookup']['model']);
}
foreach ($r->pivots as $p) {
    $uses[] = $c->reportClass($p['from']);
}
if ($d !== null) {
    $uses[] = "{$rq}\\Detail{$b}Request";
    $uses[] = 'Illuminate\\Database\\Eloquent\\Model';
    if ($d['children'] !== null) {
        $uses[] = 'Illuminate\\Database\\Eloquent\\Collection';
    }
}
if ($s->exportCsv) {
    $uses[] = 'Symfony\\Component\\HttpFoundation\\StreamedResponse';
}
if ($lookups !== []) {
    $uses[] = 'Illuminate\\Database\\Query\\Builder as QueryBuilder';
    $uses[] = 'Illuminate\\Validation\\ValidationException';
}
if ($latest !== [] || $sources !== [] || $d !== null) {
    $uses[] = 'Illuminate\\Database\\Eloquent\\Relations\\Relation';
}
if ($s->tenant) {
    $uses[] = 'ElgiborSolution\\Support\\Tenancy\\TenantResolver';
    $uses[] = 'Illuminate\\Auth\\Access\\AuthorizationException';
}
$periodType = 'array{start: CarbonImmutable, end: CarbonImmutable}';
$pivotColType = 'list<array{group: string, group_key: string, key: string, label: string, type: string, source: int, lookup: string}>';
// Plain source columns read by the list (lookup ids too: filters and labels).
$plain = array_column($r->columnsWhere(fn ($col) => $col['source'] === 'column'), 'name');
$select = array_map(fn (string $n) => $table.'.'.$n, array_values(array_unique(array_merge([$key], $plain))));
// Detail: eager loads (children + dotted relations).
$with = [];
if ($d !== null) {
    foreach ($d['columns'] as $col) {
        if (str_contains($col, '.')) {
            $with[] = explode('.', $col)[0];
        }
    }
    if ($d['children'] !== null) {
        $with[] = $d['children']['relation'];
        foreach ($d['children']['columns'] as $col) {
            if (str_contains($col, '.')) {
                $with[] = $d['children']['relation'].'.'.explode('.', $col)[0];
            }
        }
    }
    $with = array_values(array_unique($with));
}
$withItems = array_map(fn (string $w) => Php::str($w), $with);
if ($d !== null && $d['children'] !== null) {
    $cr = $c->relation($d['relation'].'.'.$d['children']['relation']);
    $withItems[array_search($d['children']['relation'], $with, true)] = Php::str($d['children']['relation']).' => fn ($q) => $q->orderBy('.Php::str($d['children']['order_by'] ?? $c->table($cr['model'])['key']).')';
}
$withExpr = '['.implode(', ', $withItems).']';
$detailRow = function (array $columns, array $types, string $var, int $indent) {
    $pad = str_repeat(' ', $indent);
    $out = $pad."'id' => {$var}->getKey(),\n";
    foreach ($columns as $col) {
        $raw = "self::raw({$var}, ".Php::str($col).')';
        $value = match ($types[$col] ?? null) {
            null => $raw,
            'number', 'money', 'percent' => "self::number({$raw})",
            'date' => "self::date({$raw})",
            'datetime' => "self::datetime({$raw})",
            default => "self::text({$raw})",
        };
        $out .= $pad.Php::str(ElgiborSolution\ModuleKit\Spec\ReportSpec::detailKey($col))." => {$value},\n";
    }

    return $out;
};
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses($uses, $ns) ?>


/**
 * <?= Php::comment($s->plural) ?> report (read-only) over <?= $S ?>. Every route is authorized by its `can:` middleware
 * (<?= $c->policy() ?>, permissions in config('<?= $s->key() ?>.permissions')); query parameters are allow-listed by the
 * FormRequest (anything else is a 422) and every value is bound. Aggregates are subqueries bound to the period and
 * pivot values one grouped query per value source, so the list costs the same number of queries for any page size.
<?php if ($r->self !== null): ?>
 * Users without <?= $s->permission($r->self['permission']) ?> only see rows whose <?= $r->self['column'] ?> is their <?= $r->self['user_attribute'] ?> (list, detail, export).
<?php endif; ?>
 * <?= $c->header() ?>

 */
class <?= $c->controller() ?> extends Controller
{
    /** Row keys in the response (list: true), in order => CSV header. */
    private const LISTED = <?= Php::arr($listed) ?>;
<?php if ($s->exportCsv): ?>

    /** CSV columns (lookup labels instead of ids), then one per pivot column. */
    private const CSV = <?= Php::arr($k->csvColumns()) ?>;
<?php endif; ?>

    public function index(Index<?= $b ?>Request $request): JsonResponse
    {
        $period = $request->period();
        $query = $this->query($request, $period);
<?php if ($totals !== []): ?>
        $totals = $this->totals($query);
<?php endif; ?>
        $page = $query->toBase()->paginate($request->perPage());
        $columns = $this->pivotColumns();
        $pivot = $this->pivotValues(array_column($page->items(), 'id'), $period);

        return $this->withMeta(ApiResponse::paginated($page->through(fn (object $row): array => $this->row((array) $row, $columns, $pivot))), [
            'period' => ['start' => $period['start']->toDateString(), 'end' => $period['end']->toDateString()],
            'pivot' => array_map(fn (array $col): array => ['group' => $col['group'], 'key' => $col['key'], 'label' => $col['label'], 'type' => $col['type']], $columns),
<?php if ($totals !== []): ?>
            'totals' => $totals,
<?php endif; ?>
        ]);
    }
<?php if ($d !== null): ?>
<?php $dr = $c->relation($d['relation']); ?>

    /** Detail of one row: its <?= $d['relation'] ?> <?= $d['period_column'] !== null ? 'in the period ' : '' ?>(paginated)<?= $d['children'] !== null ? ' with their '.$d['children']['relation'] : '' ?>. Out of scope = 404. */
    public function detail(Detail<?= $b ?>Request $request, string $id): JsonResponse
    {
<?php if ((bool) ($c->report['source']['int'] ?? false)): ?>
        if (preg_match('/^[0-9]{1,18}$/', $id) !== 1) {
            abort(404); // integer key: never reaches the database as a string (PostgreSQL would fail)
        }
<?php endif; ?>
        $period = $request->period();
        $owner = $this->scoped($request, $period)->whereKey($id)->value(<?= $k->q((string) $dr['local_key']) ?>);
        if ($owner === null) {
            abort(404);
        }
        $page = <?= $d['period_column'] !== null ? 'self::inPeriod('.$k->related($d['relation']).', '.Php::str($d['period_column']).', $period)' : $k->related($d['relation']) ?>

            ->where(<?= Php::str($dr['table'].'.'.$dr['foreign_key']) ?>, $owner)
<?php if ($with !== []): ?>
            ->with(<?= $withExpr ?>)
<?php endif; ?>
<?php if ($d['order_by'] !== null): ?>
            ->orderBy(<?= Php::str($d['order_by']) ?>)
<?php endif; ?>
            ->orderBy(<?= Php::str($c->table($dr['model'])['key']) ?>)
            ->paginate($request->perPage());

        return $this->withMeta(ApiResponse::paginated($page->through(fn (Model $row): array => [
<?= $detailRow($d['columns'], $d['types'], '$row', 12) ?>
<?php if ($d['children'] !== null): ?>
            'children' => array_map(fn (Model $child): array => [
<?= $detailRow($d['children']['columns'], $d['children']['types'], '$child', 16) ?>
            ], self::children($row, <?= Php::str($d['children']['relation']) ?>)),
<?php endif; ?>
        ])), ['period' => ['start' => $period['start']->toDateString(), 'end' => $period['end']->toDateString()]]);
    }
<?php endif; ?>
<?php if ($s->exportCsv): ?>

    /** Streamed CSV of the filtered rows (same scope, filters and sort as the list; chunks of 500, constant memory). */
    public function export(Index<?= $b ?>Request $request): StreamedResponse
    {
        $period = $request->period();
        $query = $this->query($request, $period)->toBase(); // sort + key tie-break: stable pages for chunk()
        $columns = $this->pivotColumns();

        return response()->streamDownload(function () use ($query, $columns, $period) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, array_map(self::cell(...), array_merge(array_values(self::CSV), array_map(fn (array $col): string => $col['group'].': '.$col['label'], $columns))), ',', '"', '');
            $query->chunk(500, function ($rows) use ($out, $columns, $period) {
                $items = $rows->all();
                $pivot = $this->pivotValues(array_column($items, 'id'), $period);
                foreach ($items as $item) {
                    $row = $this->row((array) $item, $columns, $pivot);
                    $cells = array_map(fn (string $key) => $row[$key] ?? null, array_keys(self::CSV));
<?php if ($r->pivots !== []): ?>
                    $cells = array_merge($cells, array_values((array) $row['pivot']));
<?php endif; ?>
                    fputcsv($out, array_map(self::cell(...), $cells), ',', '"', '');
                }
            });
            fclose($out);
        }, <?= Php::str($s->slug().'-') ?>.$request->periodName().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Spreadsheet formula injection guard: text starting with tab or CR, or with = + - @ after leading whitespace,
     * is prefixed with a quote. Numbers are written as they are (-500.50 stays a number).
     */
    private static function cell(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return is_float($value) ? number_format($value, 2, '.', '') : (string) $value;
        }
        $value = match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_scalar($value) => (string) $value,
            default => '',
        };

        return preg_match('/^(?:[\t\r]|\s*[=+\-@])/', $value) === 1 ? "'".$value : $value;
    }
<?php endif; ?>
<?php if ($lookups !== []): ?>

    /** Options for a lookup column (max 50<?= $s->tenant ? ', tenant-scoped' : '' ?>). */
    public function lookup(Request $request, string $field): JsonResponse
    {
        $unknown = array_diff(array_keys($request->query()), ['search']);
        if ($unknown !== []) {
            throw ValidationException::withMessages(array_fill_keys(array_map('strval', $unknown), 'Unknown parameter.'));
        }
        $input = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $search = isset($input['search']) && is_string($input['search']) ? $input['search'] : null;

        return ApiResponse::success(match ($field) {
<?php foreach ($lookups as $col): ?>
<?php $lc = $c->reportClass((string) $col['lookup']['model']); $lt = $c->table($lc); ?>
            <?= Php::str($col['name']) ?> => $this->options(<?= ReportCode::short($lc) ?>::query()<?= $col['lookup']['tenant'] ? "->where('tenant_id', self::tenant())" : '' ?>->toBase(), <?= Php::str($col['lookup']['key'] ?? $lt['key']) ?>, <?= Php::str((string) $col['lookup']['label']) ?>, $search),
<?php endforeach; ?>
            default => abort(404),
        });
    }

    /** @return list<array{value: mixed, label: mixed}> */
    private function options(QueryBuilder $query, string $key, string $label, ?string $search): array
    {
        if ($search !== null) {
            $query->whereRaw('lower('.DB::getQueryGrammar()->wrap($label).') like ? escape ?', ['%'.addcslashes(mb_strtolower($search), '\\%_').'%', '\\']);
        }

        return array_values($query->orderBy($label)->limit(50)->get([$key.' as value', $label.' as label'])
            ->map(fn (object $row) => ['value' => $row->value ?? null, 'label' => $row->label ?? null])->all());
    }
<?php endif; ?>

    /**
     * Rows the user may see in the period: <?= $s->tenant ? 'the tenant, ' : '' ?>scope.where<?= $r->self !== null ? ', self scope' : '' ?> (no list filters).
     *
     * @param  <?= $periodType ?>  $period
     * @return Builder<<?= $S ?>>
     */
    private function scoped(Request $request, array $period): Builder
    {
        $query = <?= $S ?>::query()<?= $s->tenant ? '->where('.$k->q('tenant_id').', self::tenant())' : '' ?>;
<?php foreach ($r->where as $w): ?>
<?php if (isset($w['any'])): ?>
        $query->where(function (Builder $q) use ($period) {
<?php foreach (array_values((array) $w['any']) as $j => $cond): ?>
            <?= $k->condition((array) $cond, '$q', $j > 0, true) ?>;
<?php endforeach; ?>
        });
<?php else: ?>
        <?= $k->condition($w, '$query', false, true) ?>;
<?php endif; ?>
<?php endforeach; ?>
<?php if ($r->self !== null): ?>
        $user = $request->user();
        if (! $user instanceof <?= $c->userClass() ?> || ! $user->can(<?= Php::str($ability.'viewAll') ?>)) {
            $own = $user instanceof <?= $c->userClass() ?> ? $user->getAttribute(<?= Php::str($r->self['user_attribute']) ?>) : null;
            if (! is_scalar($own) || $own === '') {
                $query->whereRaw('1 = 0'); // no own row
            } else {
                $query->where(<?= $k->q($r->self['column']) ?>, $own);
            }
        }
<?php endif; ?>

        return $query;
    }

    /**
     * List / export query: scoped rows + filters + search + sort, with every column as a select or subquery.
     *
     * @param  <?= $periodType ?>  $period
     * @return Builder<<?= $S ?>>
     */
    private function query(Index<?= $b ?>Request $request, array $period): Builder
    {
        $query = $this->scoped($request, $period)->select(<?= Php::arr($select) ?>);
<?php foreach ($latest as $col): ?>
        $query->addSelect([<?= Php::str($col['name']) ?> => $this-><?= 'latest'.Illuminate\Support\Str::studly($col['name']) ?>()]);
<?php endforeach; ?>
<?php foreach ($lookups as $col): ?>
<?php if ($col['list']): ?>
<?php $lc = $c->reportClass((string) $col['lookup']['model']); $lt = $c->table($lc); ?>
        $query->addSelect([<?= Php::str(ReportCode::labelKey($col['name'])) ?> => <?= ReportCode::short($lc) ?>::query()->select(<?= Php::str((string) $col['lookup']['label']) ?>)->whereColumn(<?= Php::str($lt['table'].'.'.($col['lookup']['key'] ?? $lt['key'])) ?>, <?= $k->q($col['name']) ?>)->limit(1)]);
<?php endif; ?>
<?php endforeach; ?>
<?php foreach ($r->columnsWhere(fn ($col) => $col['source'] === 'aggregate') as $col): ?>
<?php $a = $col['aggregate']; $fn = 'with'.ucfirst((string) $a['fn']); $inner = '$q'.ReportCode::whereMap($a['where']); ?>
        $query-><?= $fn ?>([<?= Php::str($a['relation'].' as '.$col['name']) ?> => fn (Builder $q) => <?= $a['period_column'] !== null ? 'self::inPeriod('.$inner.', '.Php::str($a['period_column']).', $period)' : $inner ?>]<?= $a['column'] !== null ? ', '.Php::str($a['column']) : '' ?>);
<?php endforeach; ?>
<?php if ($r->v12()): ?>
        if (($id = $request->filter('id')) !== null) {
            $query->where(<?= $k->q($key) ?>, <?= (bool) ($c->report['source']['int'] ?? false) ? '(int) $id' : '(string) $id' ?>); // one row, inside every scope above
        }
<?php endif; ?>
<?php foreach ($r->columnsWhere(fn ($col) => $col['filter']) as $col): ?>
        if (($value = $request->filter(<?= Php::str($col['name']) ?>)) !== null) {
            $query->where(<?= $k->q($col['name']) ?>, <?= match ($col['type']) { 'integer' => '(int) $value', 'boolean' => 'filter_var($value, FILTER_VALIDATE_BOOLEAN)', 'lookup' => $k->lookupInt($col) ? '(int) $value' : '(string) $value', default => '(string) $value' } ?>);
        }
<?php endforeach; ?>
<?php foreach ($r->filters as $f): ?>
<?php $inner = '$q'.ReportCode::whereMap($f['where']); ?>
<?php $guarded = $f['default'] === null || $r->v12(); // 1.2: ?filter[name]=all skips a defaulted filter ?>
<?php $fv = '$'.Illuminate\Support\Str::camel($f['name']); $apply = ($guarded ? '    ' : '').'        '.$fv.' ? $query->whereHas('.Php::str($f['relation']).', $constraint) : $query->whereDoesntHave('.Php::str($f['relation']).', $constraint);'; $constraint = ($guarded ? '    ' : '').'        $constraint = fn (Builder $q) => '.($f['period_column'] !== null ? 'self::inPeriod('.$inner.', '.Php::str($f['period_column']).', $period)' : $inner).';'; ?>
<?php $flag = '$request->flag('.Php::str($f['name']).')'.($f['default'] !== null ? ' ?? '.($f['default'] ? 'true' : 'false') : ''); ?>
<?php $absent = $f['default'] === null ? 'no filter' : ($f['default'] ? 'only rows with one' : 'only rows without'); ?>
<?php if ($r->v12()): ?>
        <?= $fv ?> = $request->filter(<?= Php::str($f['name']) ?>) === 'all' ? null : <?= $f['default'] !== null ? '('.$flag.')' : $flag ?>; // all: no filter; absent: <?= $absent ?>

<?php else: ?>
        <?= $fv ?> = <?= $flag ?>; // absent: <?= $absent ?>

<?php endif; ?>
<?php if ($guarded): ?>
        if (<?= $fv ?> !== null) {
<?= $constraint ?>

<?= $apply ?>

        }
<?php else: ?>
<?= $constraint ?>

<?= $apply ?>

<?php endif; ?>
<?php endforeach; ?>
<?php if ($searchable !== []): ?>
        if (($search = $request->search()) !== null) {
            $query->where(function (Builder $q) use ($search) {
<?php foreach ($searchable as $i => $col): ?>
                self::contains($q, <?= $col['source'] === 'latest' ? '$this->latest'.Illuminate\Support\Str::studly($col['name']).'()' : $k->q($col['name']) ?>, $search<?= $i === 0 ? '' : ", 'or'" ?>);
<?php endforeach; ?>
            });
        }
<?php endif; ?>
        [$sort, $direction] = $request->sort();

        return $query->orderBy($sort, $direction)->orderBy(<?= $k->q($key) ?>, $direction);
    }
<?php foreach ($latest as $col): ?>
<?php $lr = $c->relation((string) $col['latest']['relation']); $L = ReportCode::short($lr['model']); ?>

    /**
     * <?= $col['name'] ?>: <?= $col['latest']['column'] ?> of the newest <?= $col['latest']['relation'] ?> row (by <?= $col['latest']['order_by'] ?>), as a correlated subquery.
     *
     * @return Builder<<?= $L ?>>
     */
    private function latest<?= Illuminate\Support\Str::studly($col['name']) ?>(): Builder
    {
        return <?= $k->related((string) $col['latest']['relation']) ?>->select(<?= Php::str($lr['table'].'.'.$col['latest']['column']) ?>)
            ->whereColumn(<?= Php::str($lr['table'].'.'.$lr['foreign_key']) ?>, <?= $k->q((string) $lr['local_key']) ?>)
            ->orderByDesc(<?= Php::str($lr['table'].'.'.$col['latest']['order_by']) ?>)->limit(1);
    }
<?php endforeach; ?>
<?php if ($totals !== []): ?>

    /**
     * meta.totals over the whole filtered set (one query).
     *
     * @param  Builder<<?= $S ?>>  $query
     * @return array<string, int|float>
     */
    private function totals(Builder $query): array
    {
        $base = (clone $query)->toBase()->reorder();
        $grammar = $base->getGrammar();
        $sums = [];
        foreach (<?= Php::arr(array_column($r->columnsWhere(fn ($col) => $col['total'] && $col['source'] === 'aggregate'), 'name')) ?> as $column) {
            $sums[] = 'sum('.$grammar->wrap('t.'.$column).') as '.$grammar->wrap($column);
        }
        $row = (array) $base->newQuery()->fromSub($base, 't')->selectRaw(implode(', ', $sums))->first();
        $totals = [
<?php foreach ($r->columnsWhere(fn ($col) => $col['total'] && $col['source'] === 'aggregate') as $col): ?>
            <?= Php::str($col['name']) ?> => <?= ReportCode::normalise($col['type'], '$row['.Php::str($col['name']).'] ?? null', true) ?>,
<?php endforeach; ?>
        ];
<?php foreach ($r->columnsWhere(fn ($col) => $col['total'] && $col['source'] === 'formula') as $col): ?>
        $totals[<?= Php::str($col['name']) ?>] = <?= ReportCode::formula((array) $col['formula'], '$totals') ?>;
<?php endforeach; ?>

        return $totals;
    }
<?php endif; ?>

    /**
     * One column per lookup row of each pivot group (one query per group).
     *
     * @return <?= $pivotColType ?>

     */
    private function pivotColumns(): array
    {
        $columns = [];
<?php foreach ($r->pivots as $i => $p): ?>
<?php $pc = $c->reportClass($p['from']); $pt = $c->table($pc); $lk = $p['lookup_key'] ?? $pt['key']; ?>
        foreach (<?= ReportCode::short($pc) ?>::query()<?= $p['tenant'] ? "->where('tenant_id', self::tenant())" : '' ?><?= ReportCode::whereMap($p['where']) ?><?= $p['order_by'] !== null && $p['order_by'] !== $lk ? '->orderBy('.Php::str($p['order_by']).')' : '' ?>->orderBy(<?= Php::str($lk) ?>)->toBase()->get([<?= Php::str($lk.' as lookup_id') ?>, <?= Php::str($p['label'].' as lookup_label') ?>]) as $lookup) {
            $id = is_scalar($lookup->lookup_id) ? (string) $lookup->lookup_id : '';
            $columns[] = ['group' => <?= Php::str($p['group']) ?>, 'group_key' => <?= Php::str($p['key']) ?>, 'key' => <?= Php::str($p['key'].'_') ?>.$id, 'label' => is_scalar($lookup->lookup_label) ? (string) $lookup->lookup_label : '', 'type' => <?= Php::str($p['type']) ?>, 'source' => <?= $pivotSource[$i] ?>, 'lookup' => $id];
        }
<?php endforeach; ?>

        return $columns;
    }

    /**
     * Pivot values of a page of rows: one grouped query per value source -> [source][row id][lookup id] => value.
     *
     * @param  array<array-key, mixed>  $ids
     * @param  <?= $periodType ?>  $period
     * @return array<int, array<string, array<string, int|float>>>
     */
    private function pivotValues(array $ids, array $period): array
    {
        $values = [];
<?php if ($sources !== []): ?>
        if ($ids === []) {
            return $values;
        }
<?php endif; ?>
<?php foreach ($sources as $i => $v): ?>
<?php $vr = $c->relation((string) $v['relation']); $inner = $k->related((string) $v['relation']).ReportCode::whereMap((array) $v['where']); ?>
        $query = <?= $v['period_column'] !== null ? 'self::inPeriod('.$inner.', '.Php::str((string) $v['period_column']).', $period)' : $inner ?>->whereIn(<?= Php::str($vr['table'].'.'.$vr['foreign_key']) ?>, $ids)->toBase();
        $value = <?= $v['fn'] === 'count' ? "'count(*)'" : "'sum('.\$query->getGrammar()->wrap(".Php::str((string) $v['column']).").')'" ?>;
        foreach ($query->select([<?= Php::str($vr['foreign_key'].' as row_id') ?>, <?= Php::str($v['match'].' as lookup_id') ?>])->selectRaw($value.' as pivot_value')->groupBy(<?= Php::str((string) $vr['foreign_key']) ?>, <?= Php::str((string) $v['match']) ?>)->get() as $cell) {
            if (is_scalar($cell->row_id) && is_scalar($cell->lookup_id)) {
                $values[<?= $i ?>][(string) $cell->row_id][(string) $cell->lookup_id] = self::number($cell->pivot_value) ?? 0;
            }
        }
<?php endforeach; ?>

        return $values;
    }

    /**
     * One response row from the raw select (source columns, subqueries), pivot cells and formulas.
     *
     * @param  array<string, mixed>  $raw
     * @param  <?= $pivotColType ?>  $columns
     * @param  array<int, array<string, array<string, int|float>>>  $pivot
     * @return array<string, mixed>
     */
    private function row(array $raw, array $columns, array $pivot): array
    {
        $row = [
            'id' => $raw['id'] ?? null,
<?php foreach ($r->columns as $col): ?>
<?php if (in_array($col['source'], ['column', 'latest', 'aggregate'], true)): ?>
            <?= Php::str($col['name']) ?> => <?= ReportCode::normalise($col['type'], '$raw['.Php::str($col['name']).'] ?? null', $col['source'] === 'aggregate') ?>,
<?php if ($col['type'] === 'lookup' && $col['list']): ?>
            <?= Php::str(ReportCode::labelKey($col['name'])) ?> => self::text($raw[<?= Php::str(ReportCode::labelKey($col['name'])) ?>] ?? null),
<?php endif; ?>
<?php endif; ?>
<?php endforeach; ?>
        ];
        $id = is_scalar($row['id']) ? (string) $row['id'] : '';
        $cells = [];
        foreach ($columns as $col) {
            $cells[$col['key']] = $pivot[$col['source']][$id][$col['lookup']] ?? 0;
        }
<?php foreach ($r->pivots as $p): ?>
<?php if ($p['sum_as'] !== null): ?>
        $row[<?= Php::str($p['sum_as']) ?>] = self::number(array_sum(array_map(fn (array $col) => $cells[$col['key']], array_filter($columns, fn (array $col) => $col['group_key'] === <?= Php::str($p['key']) ?>)))) ?? 0;
<?php endif; ?>
<?php endforeach; ?>
<?php foreach ($r->columnsWhere(fn ($col) => $col['source'] === 'formula') as $col): ?>
        $row[<?= Php::str($col['name']) ?>] = <?= ReportCode::formula((array) $col['formula'], '$row') ?>;
<?php endforeach; ?>

        return ['id' => $row['id']] + array_intersect_key(array_replace(self::LISTED, $row), self::LISTED)<?= $r->pivots !== [] ? " + ['pivot' => \$cells]" : '' ?>;
    }

    /**
     * Adds report keys to the page's meta (envelope on or off).
     *
     * @param  array<string, mixed>  $meta
     */
    private function withMeta(JsonResponse $response, array $meta): JsonResponse
    {
        $body = (array) $response->getData(true);
        $body['meta'] = array_merge((array) ($body['meta'] ?? []), $meta);

        return $response->setData($body);
    }

    /**
     * Rows of a date/datetime column inside the period (end day included).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  <?= $periodType ?>  $period
     * @return Builder<TModel>
     */
    private static function inPeriod(Builder $query, string $column, array $period): Builder
    {
        return $query->where($column, '>=', $period['start']->toDateString())->where($column, '<', $period['end']->addDay()->toDateString());
    }
<?php if ($s->tenant): ?>

    /** Tenant of the request (TenantResolver); 403 without one. */
    private static function tenant(): string
    {
        $tenant = app(TenantResolver::class)->current();
        if ($tenant === null || $tenant === '') {
            throw new AuthorizationException('No tenant.');
        }

        return $tenant;
    }
<?php endif; ?>
<?php if ($searchable !== []): ?>

    /**
     * Case-insensitive "contains" on a column or a correlated subquery, % and _ taken literally.
     *
     * @param  Builder<<?= $S ?>>  $query
     * @param  string|Builder<covariant \Illuminate\Database\Eloquent\Model>  $column
     */
    private static function contains(Builder $query, string|Builder $column, string $search, string $boolean = 'and'): void
    {
        $sql = is_string($column) ? DB::getQueryGrammar()->wrap($column) : '('.$column->toSql().')';
        $bindings = is_string($column) ? [] : $column->getBindings();
        $query->whereRaw('lower('.$sql.') like ? escape ?', [...$bindings, '%'.addcslashes(mb_strtolower($search), '\\%_').'%', '\\'], $boolean);
    }
<?php endif; ?>
<?php if ($d !== null): ?>

    /** Raw value of a column or relation.column (relations are eager-loaded). */
    private static function raw(Model $model, string $path): mixed
    {
        $segments = explode('.', $path);
        $column = (string) array_pop($segments);
        foreach ($segments as $relation) {
            $model = $model->getRelationValue($relation);
            if (! $model instanceof Model) {
                return null;
            }
        }

        return $model->getRawOriginal($column);
    }
<?php if ($d['children'] !== null): ?>

    /** @return list<Model> */
    private static function children(Model $model, string $relation): array
    {
        $children = $model->getRelationValue($relation);

        return $children instanceof Collection ? array_values($children->all()) : [];
    }
<?php endif; ?>
<?php endif; ?>
<?php if ($h['integer']): ?>

    private static function integer(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
<?php endif; ?>
<?php if ($h['number']): ?>

    /** Numbers in the response: SQL decimals rounded to 2 places (JSON numbers, exact up to 2^53). */
    private static function number(mixed $value): int|float|null
    {
        if (! is_numeric($value)) {
            return null;
        }
        $number = round((float) $value, 2);

        return floor($number) === $number && abs($number) < PHP_INT_MAX ? (int) $number : $number;
    }
<?php endif; ?>
<?php if ($h['date']): ?>

    /** Detail date: YYYY-MM-DD; null for empty, zero (0000-00-00) or unparseable values (one bad row must not fail the page). */
    private static function date(mixed $value): ?string
    {
        return self::moment($value)?->toDateString();
    }
<?php endif; ?>
<?php if ($h['datetime']): ?>

    /** Detail datetime: YYYY-MM-DD HH:MM:SS as stored (no time zone conversion; fractions and offsets dropped); null like date(). */
    private static function datetime(mixed $value): ?string
    {
        return self::moment($value)?->format('Y-m-d H:i:s');
    }
<?php endif; ?>
<?php if ($h['date'] || $h['datetime']): ?>

    /** Y-m-d, optionally with a T/space time (fractions and offset dropped), when it is a real calendar date; else null. */
    private static function moment(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)?$/', $value, $m) !== 1) {
            return null;
        }
        $text = $m[1].' '.($m[2] ?? '00:00:00');
        try {
            $moment = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $text);
        } catch (\Throwable) {
            return null;
        }

        return $moment instanceof CarbonImmutable && $moment->format('Y-m-d H:i:s') === $text ? $moment : null; // 2026-02-30, 0000-00-00: null
    }
<?php endif; ?>
<?php if ($h['boolean']): ?>

    private static function boolean(mixed $value): ?bool
    {
        return $value === null ? null : (bool) $value;
    }
<?php endif; ?>
<?php if ($h['text']): ?>

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
<?php endif; ?>
<?php if ($h['num']): ?>

    /** Formula operand: null and non-numbers count as 0. */
    private static function num(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }
<?php endif; ?>
<?php if ($h['ratio']): ?>

    /** Safe divide: 0 when the divisor is 0. */
    private static function ratio(float $a, float $b): float
    {
        return $b == 0.0 ? 0.0 : $a / $b;
    }
<?php endif; ?>
<?php if ($h['meanNonzero']): ?>

    /** @param  list<float>  $values  mean of the non-zero values, 0 when all are 0 */
    private static function meanNonzero(array $values): float
    {
        $nonzero = array_filter($values, fn (float $v) => $v != 0.0);

        return $nonzero === [] ? 0.0 : array_sum($nonzero) / count($nonzero);
    }
<?php endif; ?>
}
