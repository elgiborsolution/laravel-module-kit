<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;
use ElgiborSolution\ModuleKit\Generator\ReportCode;
use ElgiborSolution\ModuleKit\Spec\Formula;
use ElgiborSolution\ModuleKit\Spec\ReportSpec;
use Illuminate\Support\Str;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$k = new ReportCode($c);
$r = $k->r();
$b = $c->base();
$u = $c->userClass();
$ns = 'Tests\\Feature\\Modules';
$src = $k->sourceClass();
$S = ReportCode::short($src);
$key = $k->sourceKey();
$month = $r->period['type'] === 'month';
$self = $r->self;
$d = $r->detail;
$hasMany = fn (array $rel) => in_array($rel['type'], ['HasMany', 'HasOne'], true);
$uses = [$src, $c->userModel, $c->testCase, 'Illuminate\\Support\\Facades\\DB', 'Illuminate\\Testing\\TestResponse', 'Symfony\\Component\\HttpFoundation\\Response'];

// Attributes that put a factory row inside scope.where (top-level `=`/`in` on source columns, first such branch of an `any`).
$inScope = $s->tenant ? ['tenant_id' => "'1'"] : [];
$outOfScope = null;
foreach ($r->where as $w) {
    $conds = isset($w['any']) ? (array) $w['any'] : [$w];
    foreach ($conds as $cond) {
        if (($cond['relation'] ?? null) !== null || ! in_array($cond['op'], ['=', 'in'], true)) {
            continue;
        }
        $value = $cond['op'] === 'in' ? ((array) $cond['value'])[0] : $cond['value'];
        if (is_string($value) && preg_match(ElgiborSolution\ModuleKit\Spec\ReportSpecLoader::PERIOD_TOKEN, $value) === 1) {
            continue;
        }
        $inScope[(string) $cond['column']] = Php::val($value);
        if ($outOfScope === null && ! isset($w['any']) && $cond['op'] === '=') {
            $outOfScope = [(string) $cond['column'], match (true) {
                is_bool($value) => Php::val(! $value),
                is_int($value) => (string) ($value + 1),
                default => Php::str($value.'-out'),
            }];
        }
        break;
    }
}
$scopeArr = '['.implode(', ', array_map(fn ($col, $v) => Php::str($col).' => '.$v, array_keys($inScope), $inScope)).']';

// Related rows the tests create (hasMany/hasOne only; other relation types are not seeded).
$fk = fn (array $rel) => Php::str((string) $rel['foreign_key']).' => $row->getAttribute('.Php::str((string) $rel['local_key']).')';
$attrs = function (array $pairs): string {
    $out = [];
    foreach ($pairs as $col => $v) {
        $out[] = Php::str((string) $col).' => '.$v;
    }

    return implode(', ', $out);
};
$whereLits = fn (array $where) => array_map(fn ($v) => Php::val($v), $where);
$aggregates = [];
foreach ($r->columnsWhere(fn ($col) => $col['source'] === 'aggregate') as $col) {
    $rel = $c->relation((string) $col['aggregate']['relation']);
    if ($hasMany($rel) && in_array($col['aggregate']['fn'], ['sum', 'count'], true)) {
        $aggregates[] = [$col, $rel];
        $uses[] = $rel['model'];
    }
}
$latest = [];
foreach ($r->columnsWhere(fn ($col) => $col['source'] === 'latest' && in_array($col['type'], ['string', 'text', 'phone', 'email'], true)) as $col) {
    $rel = $c->relation((string) $col['latest']['relation']);
    if ($col['latest']['order_by'] === $c->table($rel['model'])['key']) {
        $latest[] = [$col, $rel];
        $uses[] = $rel['model'];
    }
}
$pivots = [];
foreach ($r->pivots as $p) {
    $rel = $c->relation($p['value']['relation']);
    $lookupClass = $c->reportClass($p['from']);
    $pivots[] = [$p, $rel, $lookupClass];
    $uses[] = $rel['model'];
    $uses[] = $lookupClass;
}
$requiredFilters = [];
foreach ($r->filters as $f) {
    $rel = $c->relation($f['relation']);
    if ($f['default'] === true && $hasMany($rel)) {
        $requiredFilters[] = [$f, $rel];
        $uses[] = $rel['model'];
    }
}
$existsFilter = null;
foreach ($r->filters as $f) {
    if ($hasMany($c->relation($f['relation']))) {
        $existsFilter = $f;
        $uses[] = $c->relation($f['relation'])['model'];
        break;
    }
}
$inDate = 'self::day()';
$outDate = 'self::outside()';
$relatedLine = function (array $rel, array $values, string $pad) use ($fk, $attrs): string {
    return $pad.ReportCode::short($rel['model']).'::factory()->create(['.$fk($rel).($values !== [] ? ', '.$attrs($values) : '').']);';
};
// Lines creating data for $row: one in-period related row per aggregate/pivot source, one outside the period.
$seedLines = function (string $pad, array $skip = []) use ($aggregates, $pivots, $relatedLine, $whereLits, $inDate): string {
    $lines = [];
    foreach ($aggregates as [$col, $rel]) {
        $a = $col['aggregate'];
        if (in_array($a['relation'], $skip, true)) {
            continue;
        }
        $values = $whereLits($a['where']);
        if ($a['period_column'] !== null) {
            $values[$a['period_column']] = $inDate;
        }
        if ($a['column'] !== null) {
            $values[$a['column']] = '100';
        }
        $lines[] = $relatedLine($rel, $values, $pad);
    }
    foreach ($pivots as $i => [$p, $rel, $lookupClass]) {
        $v = $p['value'];
        if (in_array($v['relation'], $skip, true)) {
            continue;
        }
        $values = $whereLits($v['where']);
        $values[$v['match']] = '$lookups['.$i.']->getKey()';
        if ($v['period_column'] !== null) {
            $values[$v['period_column']] = $inDate;
        }
        if ($v['column'] !== null) {
            $values[$v['column']] = '100';
        }
        $lines[] = $relatedLine($rel, $values, $pad);
    }

    return implode("\n", $lines);
};
$listedFormulas = $r->columnsWhere(fn ($col) => $col['source'] === 'formula' && $col['list']);
$zeroFormulas = array_values(array_filter($listedFormulas, fn ($col) => ! str_contains(json_encode($col['formula']) ?: '', '"num"')));
$aggTotals = $r->columnsWhere(fn ($col) => $col['total'] && $col['source'] === 'aggregate' && $col['list']);
$totals = $r->columnsWhere(fn ($col) => $col['total']);
$searchCol = $r->columnsWhere(fn ($col) => $col['search'] && $col['source'] === 'column' && $col['type'] === 'string')[0] ?? null;
$sortCol = $r->columnsWhere(fn ($col) => $col['sort'] && $col['source'] === 'column' && $col['type'] === 'string')[0] ?? null;
$plainText = $r->columnsWhere(fn ($col) => $col['list'] && $col['source'] === 'column' && $col['type'] === 'string')[0] ?? null;
$lookupFilter = $r->columnsWhere(fn ($col) => $col['filter'] && $col['type'] === 'lookup')[0] ?? null;
$lookupCols = $r->columnsWhere(fn ($col) => $col['type'] === 'lookup');
if ($lookupFilter !== null) {
    $uses[] = $c->reportClass((string) $lookupFilter['lookup']['model']);
}
foreach ($lookupCols as $col) {
    $uses[] = $c->reportClass((string) $col['lookup']['model']);
}
if ($d !== null) {
    $dr = $c->relation($d['relation']);
    $uses[] = $dr['model'];
    if ($d['children'] !== null) {
        $cr = $c->relation($d['relation'].'.'.$d['children']['relation']);
        $uses[] = $cr['model'];
    }
}
$viewer = $self !== null ? "['view', ".Php::str(Str::snake($self['permission']))."]" : "['view']";
$intKey = (bool) ($c->report['source']['int'] ?? false);
$lookupFilterInt = $lookupFilter !== null && $k->lookupInt($lookupFilter);
// Period-bound related rows: inside on the first and last day (23:59:59 too for datetime columns), outside the day before and the day after.
$isDatetime = fn (array $rel, string $column) => $c->isDatetime((string) $rel['table'], $column);
$insideDays = fn (bool $dt) => '[self::firstDay(), self::lastDay()'.($dt ? ", self::lastDay().' 23:59:59'" : '').']';
$outsideDays = fn (bool $dt) => '['.($dt ? "self::dayBefore().' 23:59:59', self::nextDay().' 00:00:00'" : 'self::dayBefore(), self::nextDay()').']';

// Scope conditions relative to the period (period_end+15d ...): one row just inside the bound, one just outside.
// Inside an `any` group the other branches are made false (plain `=` branches negated); skipped when that isn't possible.
$negate = fn (mixed $value) => match (true) {
    is_bool($value) => Php::val(! $value),
    is_int($value) => (string) ($value + 1),
    default => Php::str($value.'-out'),
};
$requiredRelations = array_map(fn ($f) => $f[0]['relation'], $requiredFilters);
$bounds = [];
foreach ($r->where as $w) {
    $group = isset($w['any']) ? array_values((array) $w['any']) : [$w];
    foreach ($group as $j => $cond) {
        $value = $cond['value'] ?? null;
        if (! is_string($value) || preg_match(ElgiborSolution\ModuleKit\Spec\ReportSpecLoader::PERIOD_TOKEN, $value, $m) !== 1 || ! in_array($cond['op'], ['>=', '>', '<=', '<'], true)) {
            continue;
        }
        $rel = ($cond['relation'] ?? null) !== null ? $c->relation((string) $cond['relation']) : null;
        if ($rel !== null && (! $hasMany($rel) || in_array($cond['relation'], $requiredRelations, true))) {
            continue;
        }
        $override = [];
        foreach ($group as $i => $other) {
            if ($i === $j) {
                continue;
            }
            if (($other['relation'] ?? null) !== null && $other['relation'] !== ($cond['relation'] ?? null) && ! in_array($other['relation'], $requiredRelations, true)) {
                continue; // no related row is created for it: false
            }
            if (($other['relation'] ?? null) === null && ($other['op'] ?? '=') === '=' && ! is_array($other['value'] ?? null)) {
                $override[(string) $other['column']] = $negate($other['value']);

                continue;
            }
            continue 2;
        }
        $bound = ($m[1] === 'period_start' ? 'now()->startOfMonth()' : 'now()->endOfMonth()->startOfDay()');
        if (($m[3] ?? '') !== '') {
            $bound .= '->'.(($m[4] ?? 'd') === 'd' ? ($m[2] === '+' ? 'addDays' : 'subDays') : ($m[2] === '+' ? 'addMonthsNoOverflow' : 'subMonthsNoOverflow')).'('.(int) $m[3].')';
        }
        [$in, $out] = match ($cond['op']) {
            '>=' => ['$bound', '$bound->copy()->subDay()'],
            '>' => ['$bound->copy()->addDay()', '$bound'],
            '<=' => ['$bound', '$bound->copy()->addDay()'],
            default => ['$bound->copy()->subDay()', '$bound'],
        };
        $bounds[] = ['cond' => $cond, 'rel' => $rel, 'override' => $override, 'bound' => $bound, 'in' => $in.'->toDateString()', 'out' => $out.'->toDateString()'];
        if ($rel !== null) {
            $uses[] = $rel['model'];
        }
    }
}

// Exact formula values: rows seeded with every prefix/suffix of the value sources, so inputs are zero, non-zero and
// mixed (safe divide, mean_nonzero); expected values are computed here from the row's own listed inputs.
$units = [];
foreach ($aggregates as [$col, $rel]) {
    $units[] = ['rel' => $rel, 'relation' => $col['aggregate']['relation'], 'where' => $col['aggregate']['where'], 'period' => $col['aggregate']['period_column'], 'column' => $col['aggregate']['column'], 'match' => null];
}
foreach ($pivots as $i => [$p, $rel, $lookupClass]) {
    $units[] = ['rel' => $rel, 'relation' => $p['value']['relation'], 'where' => $p['value']['where'], 'period' => $p['value']['period_column'], 'column' => $p['value']['column'], 'match' => [$p['value']['match'], $i]];
}
$relColumns = [];
foreach ($units as $unit) {
    if ($unit['column'] !== null) {
        $relColumns[$unit['relation']][$unit['column']] = true;
    }
}
$unitLine = function (array $unit, int $i, string $pad) use ($relatedLine, $whereLits, $relColumns, $inDate): string {
    $values = $whereLits($unit['where']);
    foreach (array_keys($relColumns[$unit['relation']] ?? []) as $column) {
        $values[$column] = '0'; // other value columns of the relation stay out of the other sums
    }
    if ($unit['column'] !== null) {
        $values[$unit['column']] = (string) (100 * ($i + 1) + 37);
    }
    if ($unit['period'] !== null) {
        $values[$unit['period']] = $inDate;
    }
    if ($unit['match'] !== null) {
        $values[$unit['match'][0]] = '$lookups['.$unit['match'][1].']->getKey()';
    }

    return $relatedLine($unit['rel'], $values, $pad);
};
$listedNames = array_column($r->columnsWhere(fn ($col) => $col['list']), 'name');
$exactFormulas = array_values(array_filter($listedFormulas, fn ($col) => array_diff(Formula::refs((array) $col['formula']), $listedNames) === []));
$totalNames = array_column($totals, 'name');
$totalFormulas = array_values(array_filter($r->columnsWhere(fn ($col) => $col['total'] && $col['source'] === 'formula'), fn ($col) => array_diff(Formula::refs((array) $col['formula']), $totalNames) === []));
$testFns = [];
foreach (array_merge($exactFormulas, $totalFormulas) as $col) {
    $testFns = array_merge($testFns, Formula::functions((array) $col['formula']));
}
$testHelpers = ['num' => $exactFormulas !== [] || $totalFormulas !== [], 'ratio' => array_intersect(['ratio', 'percent'], $testFns) !== [], 'meanNonzero' => in_array('mean_nonzero', $testFns, true)];
$subsets = [];
for ($n = 1; $n <= count($units); $n++) {
    $subsets[] = range(0, $n - 1);
}
for ($n = 1; $n < count($units); $n++) {
    $subsets[] = range($n, count($units) - 1);
}

// CSV: a negative decimal sum stays a number (no quote).
$negative = null;
foreach ($aggregates as [$col, $rel]) {
    if ($col['aggregate']['fn'] === 'sum' && in_array($col['type'], ['decimal', 'money'], true) && $col['list'] && ! in_array($col['aggregate']['relation'], $requiredRelations, true)) {
        $negative = [$col, $rel];
        break;
    }
}
$lookupSearch = fn (array $col) => $c->reportClass((string) $col['lookup']['model']);
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses($uses, $ns) ?>


/**
 * <?= Php::comment($s->plural) ?> report API: authorization, parameter allow-list, period, <?= $self !== null ? 'self scope, ' : '' ?>aggregates,
 * pivot<?= $totals !== [] ? ', totals' : '' ?>, search/filter/sort, constant query count<?= $s->exportCsv ? ', CSV export' : '' ?><?= $d !== null ? ', detail' : '' ?>.
 * Rows come from the app's factories (<?= $S ?> and its related models); the <?= $S ?> factory's defaults must satisfy the
 * scope conditions the kit cannot derive (relations, ranges). Uses Tests\TestCase::userWith() / bearer().
 * <?= $c->header() ?>

 */
class <?= $b ?>Test extends TestCase
{
    private const URI = <?= Php::str('/api/'.$s->slug()) ?>;

    public function test_guests_get_401(): void
    {
        $this->getJson($this->uri())->assertUnauthorized();
<?php if ($s->exportCsv): ?>
        $this->getJson($this->uri([], '/export'))->assertUnauthorized();
<?php endif; ?>
<?php if ($d !== null): ?>
        $this->getJson($this->uri([], '/1/detail'))->assertUnauthorized();
<?php endif; ?>
    }

    public function test_every_route_needs_its_permission(): void
    {
        $row = $this->row();
        $nobody = $this->actor([]);
        $this->send($nobody, $this->uri())->assertForbidden();
<?php if ($s->exportCsv): ?>
        $this->send($nobody, $this->uri([], '/export'))->assertForbidden();
        $this->send($this->actor(<?= $viewer ?>), $this->uri([], '/export'))->assertForbidden();
<?php endif; ?>
<?php if ($d !== null): ?>
        $this->send($nobody, $this->uri([], '/'.$row->getKey().'/detail'))->assertForbidden();
<?php endif; ?>
<?php foreach ($lookupCols as $col): ?>
        $this->send($nobody, self::URI.<?= Php::str('/lookups/'.$col['name']) ?>)->assertForbidden();
<?php break; endforeach; ?>
        $this->send($this->actor(<?= $viewer ?>), $this->uri())->assertOk();
    }

    public function test_parameters_are_allow_listed_and_validated(): void
    {
        $user = $this->actor(<?= $viewer ?>);
<?php if ($r->period['required']): ?>
        $this->send($user, self::URI)->assertUnprocessable(); // period is required
<?php endif; ?>
<?php if ($month): ?>
        $this->send($user, self::URI.'?period=2026-13')->assertUnprocessable();
        $this->send($user, self::URI.'?period=2026-1')->assertUnprocessable();
<?php else: ?>
        $this->send($user, self::URI.'?from=2026-02-10&to=2026-02-01')->assertUnprocessable();
        $this->send($user, self::URI.'?from=2020-01-01&to=2026-01-01')->assertUnprocessable(); // longer than max_days
<?php endif; ?>
        $this->send($user, $this->uri(['unknown' => '1']))->assertUnprocessable();
        $this->send($user, $this->uri(['per_page' => 1000]))->assertUnprocessable();
        $this->send($user, $this->uri(['sort' => 'password']))->assertUnprocessable();
        $this->send($user, $this->uri(['filter' => ['password' => 'x']]))->assertUnprocessable();
        $this->send($user, $this->uri(['sort' => '-id', 'per_page' => 5]))->assertOk();
<?php if ($lookupFilterInt): ?>
        $this->send($user, $this->uri(['filter' => [<?= Php::str($lookupFilter['name']) ?> => 'abc']]))->assertUnprocessable(); // integer key
<?php endif; ?>
<?php foreach ($lookupCols as $col): ?>
        $this->send($user, self::URI.<?= Php::str('/lookups/'.$col['name'].'?unknown=1') ?>)->assertUnprocessable();
<?php break; endforeach; ?>
<?php if ($d !== null): ?>
        $this->send($user, $this->uri(['search' => 'x'], '/'.$this->row()->getKey().'/detail'))->assertUnprocessable(); // detail takes period and page only
<?php if ($intKey): ?>
        $this->send($user, $this->uri([], '/abc/detail'))->assertNotFound(); // integer key: not a database error
        $this->send($user, $this->uri([], '/99999999999999999999/detail'))->assertNotFound();
<?php endif; ?>
<?php endif; ?>
    }
<?php if ($self !== null): ?>

    public function test_users_without_<?= Str::snake($self['permission']) ?>_only_see_their_own_row(): void
    {
        $mine = $this->row();
        $other = $this->row();
        $own = $this->actor(['view'<?= $s->exportCsv ? ", 'export'" : '' ?>], [<?= Php::str($self['user_attribute']) ?> => $mine->getAttribute(<?= Php::str($self['column']) ?>)]);

        $this->assertSame([$mine->getKey()], $this->ids($this->send($own, $this->uri())->assertOk()));
<?php if ($d !== null): ?>
        $this->send($own, $this->uri([], '/'.$mine->getKey().'/detail'))->assertOk();
        $this->send($own, $this->uri([], '/'.$other->getKey().'/detail'))->assertNotFound();
<?php endif; ?>
<?php if ($s->exportCsv): ?>
        $this->assertCount(2, $this->csv($this->send($own, $this->uri([], '/export'))->assertOk())); // header + own row
<?php endif; ?>
        $this->assertSame([], $this->ids($this->send($this->actor(['view']), $this->uri())->assertOk())); // no <?= $self['user_attribute'] ?>: nothing

        $all = $this->ids($this->send($this->actor(<?= $viewer ?>), $this->uri())->assertOk());
        $this->assertEqualsCanonicalizing([$mine->getKey(), $other->getKey()], $all);
    }
<?php endif; ?>
<?php if ($outOfScope !== null || $s->tenant): ?>

    public function test_rows_outside_the_scope_are_never_listed(): void
    {
        $in = $this->row();
<?php if ($outOfScope !== null): ?>
        $out = $this->row([<?= Php::str($outOfScope[0]) ?> => <?= $outOfScope[1] ?>]);
<?php endif; ?>
<?php if ($s->tenant): ?>
        $foreign = $this->row(['tenant_id' => '2']);
<?php endif; ?>
        $user = $this->actor(<?= $viewer ?>);

        $this->assertSame([$in->getKey()], $this->ids($this->send($user, $this->uri())->assertOk()));
<?php if ($d !== null): ?>
<?php if ($outOfScope !== null): ?>
        $this->send($user, $this->uri([], '/'.$out->getKey().'/detail'))->assertNotFound();
<?php endif; ?>
<?php if ($s->tenant): ?>
        $this->send($user, $this->uri([], '/'.$foreign->getKey().'/detail'))->assertNotFound();
<?php endif; ?>
        $this->send($user, $this->uri([], '/999999999/detail'))->assertNotFound();
<?php endif; ?>
    }
<?php endif; ?>
<?php if ($r->v12()): ?>

    public function test_filter_id_locks_the_report_to_one_row_inside_every_scope(): void
    {
        $row = $this->row();
        $other = $this->row();
        $user = $this->actor(<?= $viewer ?>);
        $one = fn (mixed $id): array => ['filter' => ['id' => $id], 'per_page' => 100];

        $this->assertSame([$row->getKey()], $this->ids($this->send($user, $this->uri($one($row->getKey())))->assertOk()));
<?php if ($outOfScope !== null): ?>
        $out = $this->row([<?= Php::str($outOfScope[0]) ?> => <?= $outOfScope[1] ?>]);
        $this->assertSame([], $this->ids($this->send($user, $this->uri($one($out->getKey())))->assertOk())); // out of scope: empty, not 403/404
<?php endif; ?>
<?php if ($s->tenant): ?>
        $foreign = $this->row(['tenant_id' => '2']);
        $this->assertSame([], $this->ids($this->send($user, $this->uri($one($foreign->getKey())))->assertOk()));
<?php endif; ?>
<?php if ($self !== null): ?>
        $own = $this->actor(['view'<?= $s->exportCsv ? ", 'export'" : '' ?>], [<?= Php::str($self['user_attribute']) ?> => $row->getAttribute(<?= Php::str($self['column']) ?>)]);
        $this->assertSame([$row->getKey()], $this->ids($this->send($own, $this->uri($one($row->getKey())))->assertOk()));
        $res = $this->send($own, $this->uri($one($other->getKey())))->assertOk(); // another salesman's row: nothing leaks
        $this->assertSame([], $this->ids($res));
<?php foreach ($totals as $col): ?>
        $this->assertEquals(0, $res->json(<?= Php::str('meta.totals.'.$col['name']) ?>));
<?php endforeach; ?>
<?php if ($s->exportCsv): ?>
        $this->assertCount(1, $this->csv($this->send($own, $this->uri($one($other->getKey()), '/export'))->assertOk())); // header only
<?php endif; ?>
<?php elseif ($totals !== []): ?>
        $res = $this->send($user, $this->uri($one($other->getKey())))->assertOk();
        $this->assertSame([$other->getKey()], $this->ids($res));
<?php endif; ?>
<?php foreach ($requiredFilters as [$f, $rel]): ?>
        $bare = $this->row([], false); // no <?= $f['relation'] ?> row: hidden by the <?= $f['name'] ?> default
        $this->assertSame([], $this->ids($this->send($user, $this->uri($one($bare->getKey())))->assertOk()));
        $this->assertSame([$bare->getKey()], $this->ids($this->send($user, $this->uri(['filter' => ['id' => $bare->getKey(), <?= Php::str($f['name']) ?> => 'all']]))->assertOk())); // all: filter not applied
        $all = $this->ids($this->send($user, $this->uri(['filter' => [<?= Php::str($f['name']) ?> => 'all'], 'per_page' => 100]))->assertOk());
        $this->assertContains($row->getKey(), $all); // with a <?= $f['relation'] ?> row too: not "0"
        $this->assertContains($bare->getKey(), $all);
        $this->send($user, $this->uri(['filter' => [<?= Php::str($f['name']) ?> => 'yes']]))->assertUnprocessable();
<?php endforeach; ?>
<?php if ($intKey): ?>
        $this->send($user, $this->uri($one('abc')))->assertUnprocessable(); // integer key: digits only
        $this->send($user, $this->uri($one('1.5')))->assertUnprocessable();
<?php endif; ?>
    }
<?php endif; ?>
<?php if ($bounds !== []): ?>

    public function test_period_relative_scope_conditions_are_exact(): void
    {
        $user = $this->actor(<?= $viewer ?>);
<?php foreach ($bounds as $bi => $bd): ?>

        // <?= ($bd['cond']['relation'] ?? null) !== null ? $bd['cond']['relation'].'.' : '' ?><?= $bd['cond']['column'] ?> <?= $bd['cond']['op'] ?> <?= $bd['cond']['value'] ?>

        $bound = <?= $bd['bound'] ?>;
<?php foreach (['in', 'out'] as $side): ?>
<?php if ($bd['rel'] !== null): ?>
        $<?= $side ?> = $this->row([<?= $attrs($bd['override']) ?>]);
        <?= ReportCode::short($bd['rel']['model']) ?>::factory()->create([<?= Php::str((string) $bd['rel']['foreign_key']) ?> => $<?= $side ?>->getAttribute(<?= Php::str((string) $bd['rel']['local_key']) ?>), <?= Php::str((string) $bd['cond']['column']) ?> => <?= $bd[$side] ?>]);
<?php else: ?>
        $<?= $side ?> = $this->row([<?= $attrs($bd['override'] + [(string) $bd['cond']['column'] => $bd[$side]]) ?>]);
<?php endif; ?>
<?php endforeach; ?>
        $ids = $this->ids($this->send($user, $this->uri(['per_page' => 100]))->assertOk());
        $this->assertContains($in->getKey(), $ids);
        $this->assertNotContains($out->getKey(), $ids);
<?php endforeach; ?>
    }
<?php endif; ?>

    public function test_columns_aggregate_inside_the_period(): void
    {
        $row = $this->row();
        $user = $this->actor(<?= $viewer ?>);
<?php foreach ($aggregates as [$col, $rel]): ?>
<?php $a = $col['aggregate']; $vals = $whereLits($a['where']); if ($a['column'] !== null) { $vals[$a['column']] = '100'; } $out = $vals; if ($a['column'] !== null) { $out[$a['column']] = '999'; } ?>
<?php $dt = $a['period_column'] !== null && $isDatetime($rel, $a['period_column']); ?>

        // <?= $col['name'] ?>: <?= $a['fn'] ?> of <?= $a['relation'] ?><?= $a['column'] !== null ? '.'.$a['column'] : '' ?><?= $a['period_column'] !== null ? ' in the period (first and last day included)' : '' ?>

        $before = $this->value($user, $row, <?= Php::str($col['name']) ?>);
<?php if ($a['period_column'] !== null): ?>
        foreach (<?= $insideDays($dt) ?> as $day) {
<?= $relatedLine($rel, $vals + [$a['period_column'] => '$day'], '            ') ?>

        }
        foreach (<?= $outsideDays($dt) ?> as $day) {
<?= $relatedLine($rel, $out + [$a['period_column'] => '$day'], '            ') ?>

        }
        $this->assertEqualsWithDelta(<?= ($a['fn'] === 'count' ? 1 : 100) * ($dt ? 3 : 2) ?>, $this->value($user, $row, <?= Php::str($col['name']) ?>) - $before, 0.001);
<?php else: ?>
<?= $relatedLine($rel, $vals, '        ') ?>

        $this->assertEqualsWithDelta(<?= $a['fn'] === 'count' ? 1 : 100 ?>, $this->value($user, $row, <?= Php::str($col['name']) ?>) - $before, 0.001);
<?php endif; ?>
<?php endforeach; ?>
<?php foreach ($latest as [$col, $rel]): ?>

        // <?= $col['name'] ?>: newest <?= $col['latest']['relation'] ?> row
<?= $relatedLine($rel, [$col['latest']['column'] => "'OLD1'"], '        ') ?>

<?= $relatedLine($rel, [$col['latest']['column'] => "'NEW2'"], '        ') ?>

        $this->assertSame('NEW2', $this->rowOf($this->send($user, $this->uri())->assertOk(), $row)[<?= Php::str($col['name']) ?>]);
<?php endforeach; ?>
<?php if ($listedFormulas !== []): ?>

        $values = $this->rowOf($this->send($user, $this->uri())->assertOk(), $row);
<?php foreach ($listedFormulas as $col): ?>
        $this->assertIsNumeric($values[<?= Php::str($col['name']) ?>]);
<?php endforeach; ?>
<?php endif; ?>
<?php if ($zeroFormulas !== []): ?>

        // Safe divide: a row without data has 0, not an error.
        $blank = $this->row();
        $empty = $this->rowOf($this->send($user, $this->uri(['per_page' => 100]))->assertOk(), $blank);
<?php foreach ($zeroFormulas as $col): ?>
        $this->assertEquals(0, $empty[<?= Php::str($col['name']) ?>]);
<?php endforeach; ?>
<?php endif; ?>
    }
<?php if ($exactFormulas !== []): ?>

    public function test_formulas_have_exact_values(): void
    {
        $user = $this->actor(<?= $viewer ?>);
<?php if ($pivots !== []): ?>
        $lookups = [
<?php foreach ($pivots as [$p, $rel, $lookupClass]): ?>
            <?= ReportCode::short($lookupClass) ?>::factory()->create(<?= $p['where'] !== [] ? '['.$attrs($whereLits($p['where'])).']' : '' ?>),
<?php endforeach; ?>
        ];
<?php endif; ?>
        $rows = [$this->row()]; // no data: every division is by 0
<?php foreach ($subsets as $subset): ?>
        $rows[] = $row = $this->row();
<?php foreach ($subset as $ui): ?>
<?= $unitLine($units[$ui], $ui, '        ') ?>

<?php endforeach; ?>
<?php endforeach; ?>

        $res = $this->send($user, $this->uri(['per_page' => 100]))->assertOk();
        foreach ($rows as $row) {
            $v = $this->rowOf($res, $row);
<?php foreach ($exactFormulas as $col): ?>
            $this->assertEqualsWithDelta(round(<?= Formula::php((array) $col['formula'], '$v') ?>, 2), $v[<?= Php::str($col['name']) ?>], 0.006, <?= Php::str($col['name']) ?>);
<?php endforeach; ?>
        }
    }
<?php endif; ?>
<?php if ($pivots !== []): ?>

    public function test_pivot_has_one_column_per_lookup_row(): void
    {
        $row = $this->row();
        $user = $this->actor(<?= $viewer ?>);
        $lookups = [
<?php foreach ($pivots as [$p, $rel, $lookupClass]): ?>
            <?= ReportCode::short($lookupClass) ?>::factory()->create(<?= $p['where'] !== [] ? '['.$attrs($whereLits($p['where'])).']' : '' ?>),
<?php endforeach; ?>
        ];
        $empty = [
<?php foreach ($pivots as [$p, $rel, $lookupClass]): ?>
            <?= ReportCode::short($lookupClass) ?>::factory()->create(<?= $p['where'] !== [] ? '['.$attrs($whereLits($p['where'])).']' : '' ?>),
<?php endforeach; ?>
        ];
<?php foreach ($pivots as $i => [$p, $rel, $lookupClass]): ?>
<?php $v = $p['value']; $vals = $whereLits($v['where']); $vals[$v['match']] = '$lookups['.$i.']->getKey()'; if ($v['column'] !== null) { $vals[$v['column']] = '100'; } ?>
<?= $relatedLine($rel, $v['period_column'] !== null ? $vals + [$v['period_column'] => $inDate] : $vals, '        ') ?>

<?php if ($v['period_column'] !== null): ?>
<?php if ($v['column'] !== null) { $vals[$v['column']] = '999'; } ?>
<?= $relatedLine($rel, $vals + [$v['period_column'] => $outDate], '        ') ?>

<?php endif; ?>
<?php endforeach; ?>

        $res = $this->send($user, $this->uri())->assertOk();
        $meta = (array) $res->json('meta.pivot');
        $values = $this->rowOf($res, $row);
<?php foreach ($pivots as $i => [$p, $rel, $lookupClass]): ?>
        $key = <?= Php::str($p['key'].'_') ?>.$lookups[<?= $i ?>]->getKey();
        $this->assertContains(['group' => <?= Php::str($p['group']) ?>, 'key' => $key, 'label' => (string) $lookups[<?= $i ?>]->getAttribute(<?= Php::str($p['label']) ?>), 'type' => <?= Php::str($p['type']) ?>], $meta);
        $this->assertEqualsWithDelta(<?= $p['value']['fn'] === 'count' ? 1 : 100 ?>, $values['pivot'][$key], 0.001); // inside the period only
        $this->assertEquals(0, $values['pivot'][<?= Php::str($p['key'].'_') ?>.$empty[<?= $i ?>]->getKey()]);
<?php if ($p['sum_as'] !== null): ?>
        $this->assertEqualsWithDelta(array_sum(array_intersect_key($values['pivot'], array_flip(array_column(array_filter($meta, fn ($m) => is_array($m) && str_starts_with((string) $m['key'], <?= Php::str($p['key'].'_') ?>)), 'key')))), $values[<?= Php::str($p['sum_as']) ?>], 0.001);
<?php endif; ?>
<?php endforeach; ?>
        $this->assertSame(array_column($meta, 'key'), array_keys($values['pivot'])); // every row has every pivot key, in meta order
    }
<?php endif; ?>
<?php if ($totals !== []): ?>

    public function test_totals_cover_the_filtered_rows(): void
    {
<?php if ($pivots !== []): ?>
        $lookups = [
<?php foreach ($pivots as [$p, $rel, $lookupClass]): ?>
            <?= ReportCode::short($lookupClass) ?>::factory()->create(<?= $p['where'] !== [] ? '['.$attrs($whereLits($p['where'])).']' : '' ?>),
<?php endforeach; ?>
        ];
<?php endif; ?>
        $listed = [$this->row(), $this->row()];
        $hidden = [<?= implode(', ', array_filter([
            $outOfScope !== null ? '$this->row(['.Php::str($outOfScope[0]).' => '.$outOfScope[1].'])' : null,
            $s->tenant ? "\$this->row(['tenant_id' => '2'])" : null,
        ])) ?>]; // out of scope / other tenant: never in the totals
        foreach (array_merge($listed, $hidden) as $row) {
<?= $seedLines('            ') ?>

        }
<?php if ($requiredFilters !== []): ?>
        $row = $this->row([], false); // filtered out by the default filter
<?= $seedLines('        ', $requiredRelations) ?>

<?php endif; ?>
        $res = $this->send($this->actor(<?= $viewer ?>), $this->uri(['per_page' => 100]))->assertOk();
        $rows = (array) $res->json('data');
        $this->assertEqualsCanonicalizing(array_map(fn (<?= $S ?> $row) => $row->getKey(), $listed), array_column($rows, 'id'));
<?php foreach ($totals as $col): ?>
        $this->assertIsNumeric($res->json(<?= Php::str('meta.totals.'.$col['name']) ?>));
<?php endforeach; ?>
<?php foreach ($aggTotals as $col): ?>
        $this->assertEqualsWithDelta(array_sum(array_column($rows, <?= Php::str($col['name']) ?>)), $res->json(<?= Php::str('meta.totals.'.$col['name']) ?>), 0.01);
<?php endforeach; ?>
<?php if ($totalFormulas !== []): ?>
        $v = (array) $res->json('meta.totals');
<?php foreach ($totalFormulas as $col): ?>
        $this->assertEqualsWithDelta(round(<?= Formula::php((array) $col['formula'], '$v') ?>, 2), $v[<?= Php::str($col['name']) ?>], 0.006); // from the totals, not summed
<?php endforeach; ?>
<?php endif; ?>
<?php if ($searchCol !== null && $aggTotals !== []): ?>
        $one = $this->send($this->actor(<?= $viewer ?>), $this->uri(['per_page' => 100, 'search' => (string) $listed[0]->getAttribute(<?= Php::str($searchCol['name']) ?>)]))->assertOk();
        $this->rowOf($one, $listed[0]);
<?php foreach ($aggTotals as $col): ?>
        $this->assertEqualsWithDelta(array_sum(array_column((array) $one->json('data'), <?= Php::str($col['name']) ?>)), $one->json(<?= Php::str('meta.totals.'.$col['name']) ?>), 0.01); // search applies
<?php endforeach; ?>
<?php endif; ?>
    }
<?php endif; ?>

    public function test_search_filter_and_sort(): void
    {
        $user = $this->actor(<?= $viewer ?>);
<?php if ($searchCol !== null): ?>
        $a = $this->row([<?= Php::str($searchCol['name']) ?> => 'Zq Findme']);
        $b = $this->row([<?= Php::str($searchCol['name']) ?> => 'Other']);
        $this->assertSame([$a->getKey()], $this->ids($this->send($user, $this->uri(['search' => 'findme']))->assertOk()));
        $this->assertSame([], $this->ids($this->send($user, $this->uri(['search' => '%']))->assertOk())); // % is literal
<?php endif; ?>
<?php if ($sortCol !== null): ?>
        $lo = $this->row([<?= Php::str($sortCol['name']) ?> => 'aaa sort']);
        $hi = $this->row([<?= Php::str($sortCol['name']) ?> => 'zzz sort']);
        $asc = $this->ids($this->send($user, $this->uri(['sort' => <?= Php::str($sortCol['name']) ?>, 'search' => 'sort']))->assertOk());
        $desc = $this->ids($this->send($user, $this->uri(['sort' => <?= Php::str('-'.$sortCol['name']) ?>, 'search' => 'sort']))->assertOk());
<?php if ($searchCol !== null && $searchCol['name'] === $sortCol['name']): ?>
        $this->assertSame([$lo->getKey(), $hi->getKey()], $asc);
        $this->assertSame([$hi->getKey(), $lo->getKey()], $desc);
<?php if ($s->exportCsv && $sortCol['list'] && in_array($sortCol['label'], $k->csvColumns(), true)): ?>
        $csv = $this->csv($this->send($this->actor([<?= $self !== null ? Php::str(Str::snake($self['permission'])).', ' : '' ?>'export']), $this->uri(['sort' => <?= Php::str('-'.$sortCol['name']) ?>, 'search' => 'sort'], '/export'))->assertOk());
        $this->assertSame(['zzz sort', 'aaa sort'], array_column(array_slice($csv, 1), (int) array_search(<?= Php::str($sortCol['label']) ?>, $csv[0], true))); // export keeps the sort
<?php endif; ?>
<?php else: ?>
        $this->assertSame(array_reverse($asc), $desc);
<?php endif; ?>
<?php endif; ?>
<?php if ($lookupFilter !== null): ?>
<?php $LF = ReportCode::short($c->reportClass((string) $lookupFilter['lookup']['model'])); ?>
        $option = <?= $LF ?>::factory()->create();
        $tagged = $this->row([<?= Php::str($lookupFilter['name']) ?> => $option->getKey()]);
        $this->assertSame([$tagged->getKey()], $this->ids($this->send($user, $this->uri(['filter' => [<?= Php::str($lookupFilter['name']) ?> => $option->getKey()]]))->assertOk()));
<?php endif; ?>
<?php if ($existsFilter !== null): ?>
<?php $er = $c->relation($existsFilter['relation']); ?>
        $without = $this->row([], false);
        $with = $this->row([], false);
<?= str_replace('$row->', '$with->', $relatedLine($er, ($existsFilter['period_column'] !== null ? [$existsFilter['period_column'] => $inDate] : []) + $whereLits($existsFilter['where']), '        ')) ?>

        $this->assertNotContains($without->getKey(), $this->ids($this->send($user, $this->uri(['filter' => [<?= Php::str($existsFilter['name']) ?> => 1], 'per_page' => 100]))->assertOk()));
        $this->assertContains($with->getKey(), $this->ids($this->send($user, $this->uri(['filter' => [<?= Php::str($existsFilter['name']) ?> => 1], 'per_page' => 100]))->assertOk()));
        $withoutOnly = $this->ids($this->send($user, $this->uri(['filter' => [<?= Php::str($existsFilter['name']) ?> => 0], 'per_page' => 100]))->assertOk());
        $this->assertContains($without->getKey(), $withoutOnly);
        $this->assertNotContains($with->getKey(), $withoutOnly);
<?php if ($existsFilter['default'] !== null): ?>
        $this-><?= $existsFilter['default'] ? 'assertNotContains' : 'assertContains' ?>($without->getKey(), $this->ids($this->send($user, $this->uri(['per_page' => 100]))->assertOk())); // default <?= $existsFilter['default'] ? '1' : '0' ?>

<?php endif; ?>
<?php endif; ?>
<?php if ($searchCol === null && $sortCol === null && $lookupFilter === null && $existsFilter === null): ?>
        $this->send($user, $this->uri())->assertOk();
<?php endif; ?>
    }
<?php foreach ($lookupCols as $col): ?>
<?php $LC = ReportCode::short($lookupSearch($col)); ?>

    public function test_lookup_options_for_<?= $col['name'] ?>(): void
    {
        $option = <?= $LC ?>::factory()->create();
        $res = $this->send($this->actor(<?= $viewer ?>), self::URI.<?= Php::str('/lookups/'.$col['name']) ?>)->assertOk();
        $this->assertContains(['value' => $option->getKey(), 'label' => $option->getAttribute(<?= Php::str((string) $col['lookup']['label']) ?>)], (array) $res->json('data'));
        $this->send($this->actor(<?= $viewer ?>), self::URI.'/lookups/password')->assertNotFound();
    }
<?php break; endforeach; ?>

    public function test_list_query_count_does_not_grow_with_rows(): void
    {
        $user = $this->actor(<?= $viewer ?>);
<?php if ($pivots !== []): ?>
        $lookups = [
<?php foreach ($pivots as [$p, $rel, $lookupClass]): ?>
            <?= ReportCode::short($lookupClass) ?>::factory()->create(<?= $p['where'] !== [] ? '['.$attrs($whereLits($p['where'])).']' : '' ?>),
<?php endforeach; ?>
        ];
<?php endif; ?>
        $seed = function (int $count)<?= $pivots !== [] ? ' use ($lookups)' : '' ?>: void {
            for ($i = 0; $i < $count; $i++) {
                $row = $this->row();
<?= $seedLines('                ') ?>

            }
        };
        $seed(2);
        $this->send($user, $this->uri())->assertOk(); // warm caches (token, role permissions)

        $few = $this->countQueries(fn () => $this->send($user, $this->uri(['per_page' => 100]))->assertOk()->assertJsonCount(2, 'data'));
        $seed(13);
        $many = $this->countQueries(fn () => $this->send($user, $this->uri(['per_page' => 100]))->assertOk()->assertJsonCount(15, 'data'));

        $this->assertSame($few, $many, 'list queries grow with rows (N+1)');
    }
<?php if ($s->exportCsv): ?>

    public function test_export_streams_the_filtered_rows_as_csv(): void
    {
<?php if ($plainText !== null): ?>
        $injections = ['=HYPERLINK("x")', "\tTAB", "\rCR", '  =1+1', '@SUM(A1)', '-2+3'];
        foreach ($injections as $text) {
            $this->row([<?= Php::str($plainText['name']) ?> => $text]);
        }
<?php else: ?>
        $injections = [];
        $this->row();
<?php endif; ?>
        $row = $this->row(<?= $plainText !== null ? '['.Php::str($plainText['name']).' => \'Plain\']' : '' ?>);
<?php if ($negative !== null): ?>
<?php [$ncol, $nrel] = $negative; $na = $ncol['aggregate']; ?>
<?= $relatedLine($nrel, $whereLits($na['where']) + [(string) $na['column'] => "'-500.5'"] + ($na['period_column'] !== null ? [$na['period_column'] => $inDate] : []), '        ') ?>

<?php endif; ?>
        $user = $this->actor([<?= $self !== null ? Php::str(Str::snake($self['permission'])).', ' : '' ?>'export']);

        $res = $this->send($user, $this->uri(['format' => 'csv'], '/export'))->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString(<?= Php::str($s->slug().'-') ?>.<?= $month ? "now()->format('Y-m')" : "now()->startOfMonth()->toDateString()" ?>, (string) $res->headers->get('Content-Disposition'));
        $rows = $this->csv($res);
        $this->assertCount(count($injections) + 2, $rows); // header + rows
        $pivot = array_map(fn ($m) => is_array($m) ? $m['group'].': '.$m['label'] : '', (array) $this->send($this->actor(<?= $viewer ?>), $this->uri())->json('meta.pivot'));
        $this->assertSame(array_merge(<?= Php::arr(array_values($k->csvColumns())) ?>, $pivot), $rows[0]);
<?php if ($plainText !== null): ?>
        $column = array_search(<?= Php::str($plainText['label']) ?>, $rows[0], true);
        $this->assertIsInt($column);
        $cells = array_column(array_slice($rows, 1), $column);
        foreach ($injections as $text) {
            $this->assertContains("'".$text, $cells); // formula neutralised (tab, CR, leading spaces too)
        }
        $this->assertContains('Plain', $cells);
<?php if ($negative !== null): ?>
        $plain = array_values(array_filter(array_slice($rows, 1), fn ($cells) => $cells[$column] === 'Plain'))[0];
        $this->assertSame('-500.50', $plain[(int) array_search(<?= Php::str($negative[0]['label']) ?>, $rows[0], true)]); // numbers are not quoted
<?php endif; ?>
<?php endif; ?>
<?php if ($searchCol !== null): ?>
        $this->assertCount(1, $this->csv($this->send($user, $this->uri(['search' => 'no such row'], '/export'))->assertOk())); // same filters as the list
<?php endif; ?>
        $this->send($user, $this->uri(['format' => 'xlsx'], '/export'))->assertUnprocessable();
    }
<?php endif; ?>
<?php if ($d !== null): ?>
<?php $dk = $c->table($dr['model'])['key']; ?>
<?php
// 1.2 typed detail columns: numeric cells get a value that needs rounding (where the column can hold it), date
// cells unparseable and zero values (text columns everywhere, date columns on SQLite only).
$exact = function (array $types, string $table) use ($c): array {
    $out = [];
    foreach ($types as $col => $type) {
        if (in_array($type, ['number', 'money', 'percent'], true) && ! str_contains($col, '.') && preg_match('/decimal|numeric|real|double|float|char|text/', $c->columnType($table, $col)) === 1) {
            $out[$col] = "'1234.565'";
        }
    }

    return $out;
};
$dExact = $exact($d['types'], $dr['table']);
$cExact = $d['children'] !== null ? $exact($d['children']['types'], $cr['table']) : [];
$badDates = [];
foreach ($d['types'] as $col => $type) {
    if (in_array($type, ['date', 'datetime'], true) && ! str_contains($col, '.') && $col !== $d['period_column']) {
        $badDates[$col] = [$type, preg_match('/char|text|string/', $c->columnType($dr['table'], $col)) === 1];
    }
}
?>

    public function test_detail_is_paginated_and_scoped(): void
    {
        $row = $this->row();
        $user = $this->actor(<?= $viewer ?>);
        $detail = $this->uri(['per_page' => 2], '/'.$row->getKey().'/detail');
        $before = (int) $this->send($user, $detail)->assertOk()->json('meta.total'); // rows the default filters needed
        $details = [];
        for ($i = 0; $i < 3; $i++) {
            $details[] = <?= ReportCode::short($dr['model']) ?>::factory()->create([<?= $fk($dr) ?><?= $d['period_column'] !== null ? ', '.Php::str($d['period_column']).' => '.$inDate : '' ?><?= $dExact !== [] ? ', '.$attrs($dExact) : '' ?>]);
        }
<?php if ($d['period_column'] !== null): ?>
        <?= ReportCode::short($dr['model']) ?>::factory()->create([<?= $fk($dr) ?>, <?= Php::str($d['period_column']) ?> => <?= $outDate ?>]);
<?php endif; ?>
<?php if ($d['children'] !== null): ?>
<?php $C = ReportCode::short($cr['model']); ?>
        foreach ([1, 2] as $n) {
            <?= $C ?>::factory()->create([<?= Php::str((string) $cr['foreign_key']) ?> => $details[0]->getAttribute(<?= Php::str((string) $cr['local_key']) ?>)<?= $cExact !== [] ? ', '.$attrs($cExact) : '' ?>]);
        }
<?php endif; ?>

        $page = $this->send($user, $detail)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', $before + 3);
<?php if ($month): ?>
        $page->assertJsonPath('meta.period.start', now()->startOfMonth()->toDateString());
<?php endif; ?>
        $all = (array) $this->send($user, $this->uri(['per_page' => 100], '/'.$row->getKey().'/detail'))->assertOk()->json('data');
        $this->assertCount($before + 3, $all);
        foreach ($details as $model) {
            $this->assertContains($model->getKey(), array_column($all, 'id'));
        }
        $this->assertSame(<?= Php::arr(array_merge(['id'], array_map(fn ($col) => ReportSpec::detailKey($col), $d['columns']), $d['children'] !== null ? ['children'] : [])) ?>, array_keys((array) $all[0]));
<?php if ($d['children'] !== null): ?>
        $first = array_values(array_filter($all, fn ($r) => is_array($r) && $r['id'] === $details[0]->getKey()))[0];
        $this->assertCount(2, $first['children']);
        $this->assertSame(<?= Php::arr(array_merge(['id'], array_map(fn ($col) => ReportSpec::detailKey($col), $d['children']['columns']))) ?>, array_keys($first['children'][0]));
<?php endif; ?>
<?php foreach (array_merge([['$first', $d['types']]], $d['children'] !== null ? [["\$first['children'][0]", $d['children']['types']]] : []) as [$var, $types]): ?>
<?php if ($types !== [] && $var === '$first' && $d['children'] === null): ?>
        $first = $all[0];
<?php endif; ?>
<?php foreach ($types as $col => $type): ?>
<?php $at = $var.'['.Php::str(ReportSpec::detailKey($col)).']'; ?>
<?php if (isset(($var === '$first' ? $dExact : $cExact)[$col])): ?>
        $this->assertSame(1234.57, <?= $at ?>, <?= Php::str($col.': JSON number rounded to 2 places') ?>);
<?php elseif (in_array($type, ['number', 'money', 'percent'], true)): ?>
        $this->assertTrue(is_int(<?= $at ?>) || is_float(<?= $at ?>), <?= Php::str($col.': a JSON number') ?>);
<?php elseif ($type === 'date'): ?>
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) <?= $at ?>);
<?php elseif ($type === 'datetime'): ?>
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) <?= $at ?>);
<?php else: ?>
        $this->assertTrue(<?= $at ?> === null || is_string(<?= $at ?>));
<?php endif; ?>
<?php endforeach; ?>
<?php endforeach; ?>
<?php foreach ($badDates as $col => [$type, $text]): ?>

        // <?= $col ?>: unparseable and zero <?= $type ?>s are null, and the page still renders
<?php if (! $text): ?>
        if (DB::getDriverName() === 'sqlite') { // a <?= $type ?> column elsewhere rejects these values
<?php endif; ?>
<?php $pad = $text ? '        ' : '            '; ?>
<?php $badValues = $type === 'date' ? ['31/12/2026', '0000-00-00', 'Friday', 'next week', '2026-02-30'] : ['31/12/2026', '0000-00-00 00:00:00', 'Friday 10:00', 'next week', '2026-02-30 10:00:00']; ?>
<?= $pad ?>$bad = [];
<?= $pad ?>foreach (<?= Php::arr($badValues) ?> as $value) {
<?= $pad ?>    $bad[] = <?= ReportCode::short($dr['model']) ?>::factory()->create([<?= $fk($dr) ?><?= $d['period_column'] !== null ? ', '.Php::str($d['period_column']).' => '.$inDate : '' ?>, <?= Php::str($col) ?> => $value]);
<?= $pad ?>}
<?= $pad ?>$rows = array_column((array) $this->send($user, $this->uri(['per_page' => 100], '/'.$row->getKey().'/detail'))->assertOk()->json('data'), null, 'id');
<?= $pad ?>foreach ($bad as $model) {
<?= $pad ?>    $this->assertNull($rows[$model->getKey()][<?= Php::str(ReportSpec::detailKey($col)) ?>], (string) $model->getAttribute(<?= Php::str($col) ?>));
<?= $pad ?>}
<?php if (! $text): ?>
        }
<?php endif; ?>
<?php endforeach; ?>
        $this->send($user, $this->uri([], '/999999999/detail'))->assertNotFound();
    }
<?php endif; ?>

    /**
     * A <?= $S ?> row inside the report scope<?= $requiredFilters !== [] ? ' (with the related rows the default filters need, unless $visible is false)' : '' ?>.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function row(array $attributes = [], bool $visible = true): <?= $S ?>

    {
        $row = <?= $S ?>::factory()->create(array_merge(<?= $scopeArr ?>, $attributes));
<?php if ($requiredFilters !== []): ?>
        if ($visible) {
<?php foreach ($requiredFilters as [$f, $rel]): ?>
<?= $relatedLine($rel, ($f['period_column'] !== null ? [$f['period_column'] => $inDate] : []) + $whereLits($f['where']), '            ') ?>

<?php endforeach; ?>
        }
<?php endif; ?>

        return $row;
    }

    /** A day inside the requested period. */
    private static function day(): string
    {
        return now()->startOfMonth()->addDay()->toDateString();
    }

    /** A day outside it. */
    private static function outside(): string
    {
        return now()->startOfMonth()->subMonthsNoOverflow(2)->toDateString();
    }
<?php if ($r->columnsWhere(fn ($col) => $col['source'] === 'aggregate' && $col['aggregate']['period_column'] !== null) !== []): ?>

    private static function firstDay(): string
    {
        return now()->startOfMonth()->toDateString();
    }

    private static function lastDay(): string
    {
        return now()->endOfMonth()->toDateString();
    }

    private static function dayBefore(): string
    {
        return now()->startOfMonth()->subDay()->toDateString();
    }

    private static function nextDay(): string
    {
        return now()->endOfMonth()->addDay()->toDateString();
    }
<?php endif; ?>

    /** @param  array<string, mixed>  $query */
    private function uri(array $query = [], string $path = ''): string
    {
        return self::URI.$path.'?'.http_build_query(array_merge(<?= $month ? "['period' => now()->format('Y-m')]" : "['from' => now()->startOfMonth()->toDateString(), 'to' => now()->endOfMonth()->toDateString()]" ?>, $query));
    }

    /**
     * @param  list<string>  $actions  keys of config('<?= $s->key() ?>.permissions')
     * @param  array<string, mixed>  $attributes
     */
    private function actor(array $actions, array $attributes = []): <?= $u ?>

    {
        return $this->userWith(array_map(fn (string $a): string => (string) config(<?= Php::str($s->key().'.permissions.') ?>.$a), $actions), $attributes + ['tenant_id' => '1']);
    }

    /** @return TestResponse<Response> */
    private function send(<?= $u ?> $user, string $uri): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson($uri, $this->bearer($user));
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<mixed>
     */
    private function ids(TestResponse $response): array
    {
        return array_column((array) $response->json('data'), 'id');
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function rowOf(TestResponse $response, <?= $S ?> $row): array
    {
        foreach ((array) $response->json('data') as $item) {
            if (is_array($item) && $item['id'] === $row->getKey()) {
                return $item;
            }
        }
        $this->fail('row '.$row->getKey().' is not in the list');
    }
<?php if ($aggregates !== []): ?>

    private function value(<?= $u ?> $user, <?= $S ?> $row, string $column): float
    {
        $value = $this->rowOf($this->send($user, $this->uri(['per_page' => 100]))->assertOk(), $row)[$column];
        $this->assertIsNumeric($value);

        return (float) $value;
    }
<?php endif; ?>
<?php if ($s->exportCsv): ?>

    /**
     * @param  TestResponse<Response>  $response
     * @return list<list<string|null>>
     */
    private function csv(TestResponse $response): array
    {
        $csv = fopen('php://memory', 'r+');
        $this->assertIsResource($csv);
        fwrite($csv, (string) $response->streamedContent());
        rewind($csv);
        $rows = [];
        while (($cells = fgetcsv($csv, null, ',', '"', '')) !== false) {
            $rows[] = $cells;
        }

        return $rows;
    }
<?php endif; ?>

<?php if ($testHelpers['num']): ?>
    /** Expected formula values, computed independently of the controller. */
    private static function num(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

<?php endif; ?>
<?php if ($testHelpers['ratio']): ?>
    private static function ratio(float $a, float $b): float
    {
        return $b == 0.0 ? 0.0 : $a / $b;
    }

<?php endif; ?>
<?php if ($testHelpers['meanNonzero']): ?>
    /** @param  list<float>  $values */
    private static function meanNonzero(array $values): float
    {
        $nonzero = array_values(array_filter($values, fn (float $v) => $v != 0.0));

        return $nonzero === [] ? 0.0 : array_sum($nonzero) / count($nonzero);
    }

<?php endif; ?>
    private function countQueries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
