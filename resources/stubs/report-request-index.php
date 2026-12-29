<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;
use ElgiborSolution\ModuleKit\Generator\ReportCode;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$k = new ReportCode($c);
$r = $k->r();
$b = $c->base();
$ns = $c->namespace.'\\Http\\Requests\\'.$b;
$p = $r->period;
$month = $p['type'] === 'month';
$req = $p['required'] ? "'required'" : "'nullable'";
$params = $month ? ['period'] : ['from', 'to'];
array_push($params, 'page', 'per_page', 'search', 'sort', 'filter');
if ($s->exportCsv) {
    $params[] = 'format';
}
$filterRule = fn (array $col): string => match ($col['type']) {
    'integer' => "'nullable', 'integer'",
    'boolean' => "'nullable', 'boolean'",
    'date' => "'nullable', 'date_format:Y-m-d'",
    'lookup' => $k->lookupInt($col) ? "'nullable', 'integer'" : "'nullable', 'string', 'max:64'",
    default => "'nullable', 'string', 'max:191'",
};
$defaultStart = $p['default'] === 'previous' ? 'CarbonImmutable::now()->subMonthNoOverflow()->startOfMonth()' : 'CarbonImmutable::now()->startOfMonth()';
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses(['Carbon\\CarbonImmutable', 'Illuminate\\Foundation\\Http\\FormRequest', 'Illuminate\\Validation\\Rule', 'Illuminate\\Validation\\Validator'], $ns) ?>


/**
 * <?= Php::comment($s->plural) ?> list<?= $s->exportCsv ? ' / export' : '' ?>: only these query parameters are accepted (anything else is a 422).
 * Period: <?= $month ? '?period=YYYY-MM' : '?from=YYYY-MM-DD&to=YYYY-MM-DD (max '.$p['max_days'].' days)' ?><?= $p['required'] ? ', required' : ', default the '.$p['default'].' month' ?>.
 * <?= $c->header() ?>

 */
class Index<?= $b ?>Request extends FormRequest
{
    /** Accepted query parameters. */
    protected const PARAMS = <?= Php::arr($params) ?>;

    /** ?sort= value (prefix - for descending) => order-by column. */
    public const SORTS = <?= Php::arr($k->sorts()) ?>;

    /** ?filter[...] keys. */
    public const FILTERS = <?= Php::arr($k->filterNames()) ?>;

    public function authorize(): bool
    {
        return true; // the route middleware already ran the policy
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
<?php if ($month): ?>
            'period' => [<?= $req ?>, 'date_format:Y-m'],
<?php else: ?>
            'from' => [<?= $p['required'] ? "'required'" : "'nullable', 'required_with:to'" ?>, 'date_format:Y-m-d'],
            'to' => [<?= $p['required'] ? "'required'" : "'nullable', 'required_with:from'" ?>, 'date_format:Y-m-d', 'after_or_equal:from'],
<?php endif; ?>
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(array_merge(array_keys(self::SORTS), array_map(fn (string $s): string => '-'.$s, array_keys(self::SORTS))))],
<?php if ($s->exportCsv): ?>
            'format' => ['nullable', Rule::in(['csv'])],
<?php endif; ?>
            'filter' => ['nullable', 'array:'.implode(',', self::FILTERS)],
<?php foreach ($r->columnsWhere(fn ($col) => $col['filter']) as $col): ?>
            <?= Php::str('filter.'.$col['name']) ?> => [<?= $filterRule($col) ?>],
<?php endforeach; ?>
<?php foreach ($r->filters as $f): ?>
            <?= Php::str('filter.'.$f['name']) ?> => <?= $r->v12() ? "['nullable', Rule::in(['1', '0', 'all'])]" : "['nullable', 'boolean']" ?>,
<?php endforeach; ?>
<?php if ($r->v12()): ?>
            'filter.id' => <?= (bool) ($c->report['source']['int'] ?? false) ? "['nullable', 'string', 'regex:/^[0-9]{1,18}$/']" : "['nullable', 'string', 'max:64']" ?>,
<?php endif; ?>
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->query->all()), static::PARAMS) as $name) {
                $validator->errors()->add((string) $name, 'Unknown parameter.');
            }
<?php if (! $month): ?>
            $from = $this->query('from');
            $to = $this->query('to');
            if (is_string($from) && is_string($to) && ! $validator->errors()->hasAny(['from', 'to'])
                && CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to), true) + 1 > <?= $p['max_days'] ?>) {
                $validator->errors()->add('to', 'The period is longer than <?= $p['max_days'] ?> days.');
            }
<?php endif; ?>
        }];
    }

    /**
     * First and last day of the requested period.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable}
     */
    public function period(): array
    {
<?php if ($month): ?>
        $period = $this->validated('period');
        $start = is_string($period) ? CarbonImmutable::parse($period.'-01')->startOfMonth() : <?= $defaultStart ?>;

        return ['start' => $start, 'end' => $start->endOfMonth()->startOfDay()];
<?php else: ?>
        $from = $this->validated('from');
        $to = $this->validated('to');
        if (is_string($from) && is_string($to)) {
            return ['start' => CarbonImmutable::parse($from)->startOfDay(), 'end' => CarbonImmutable::parse($to)->startOfDay()];
        }
        $start = <?= $defaultStart ?>;

        return ['start' => $start, 'end' => $start->endOfMonth()->startOfDay()];
<?php endif; ?>
    }

    /** Period in file names: <?= $month ? '2026-12' : '2026-12-01_2026-12-31' ?>. */
    public function periodName(): string
    {
        $period = $this->period();

        return <?= $month ? "\$period['start']->format('Y-m')" : "\$period['start']->toDateString().'_'.\$period['end']->toDateString()" ?>;
    }

    public function perPage(): int
    {
        $perPage = $this->validated('per_page');

        return is_numeric($perPage) ? (int) $perPage : 15;
    }

    public function search(): ?string
    {
        $search = $this->validated('search');

        return is_string($search) && trim($search) !== '' ? trim($search) : null;
    }

    /** @return array{0: string, 1: 'asc'|'desc'} order-by column and direction (default: id ascending) */
    public function sort(): array
    {
        $sort = $this->validated('sort');
        if (! is_string($sort)) {
            return [self::SORTS['id'], 'asc'];
        }

        return [self::SORTS[ltrim($sort, '-')] ?? self::SORTS['id'], str_starts_with($sort, '-') ? 'desc' : 'asc'];
    }

    /** Validated ?filter[...] value, or null when absent. */
    public function filter(string $name): mixed
    {
        $filters = $this->validated('filter');

        return is_array($filters) ? ($filters[$name] ?? null) : null;
    }

    /** Boolean ?filter[...] (<?= $r->v12() ? '1/0' : '1/0/true/false' ?>), or null when absent. */
    public function flag(string $name): ?bool
    {
        $value = $this->filter($name);

        return $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
