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
$seedLines = function (string $pad) use ($aggregates, $pivots, $relatedLine, $whereLits, $inDate): string {
    $lines = [];
    foreach ($aggregates as [$col, $rel]) {
        $a = $col['aggregate'];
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
<?php if ($d !== null): ?>
        $this->send($user, $this->uri(['search' => 'x'], '/'.$this->row()->getKey().'/detail'))->assertUnprocessable(); // detail takes period and page only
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

    public function test_columns_aggregate_inside_the_period(): void
    {
        $row = $this->row();
        $user = $this->actor(<?= $viewer ?>);
<?php foreach ($aggregates as [$col, $rel]): ?>
<?php $a = $col['aggregate']; $vals = $whereLits($a['where']); if ($a['column'] !== null) { $vals[$a['column']] = '100'; } $out = $vals; if ($a['column'] !== null) { $out[$a['column']] = '999'; } ?>

        // <?= $col['name'] ?>: <?= $a['fn'] ?> of <?= $a['relation'] ?><?= $a['column'] !== null ? '.'.$a['column'] : '' ?><?= $a['period_column'] !== null ? ' in the period' : '' ?>

        $before = $this->value($user, $row, <?= Php::str($col['name']) ?>);
<?= $relatedLine($rel, $a['period_column'] !== null ? $vals + [$a['period_column'] => $inDate] : $vals, '        ') ?>

<?php if ($a['period_column'] !== null): ?>
<?= $relatedLine($rel, $out + [$a['period_column'] => $outDate], '        ') ?>

<?php endif; ?>
        $this->assertEqualsWithDelta(<?= $a['fn'] === 'count' ? 1 : 100 ?>, $this->value($user, $row, <?= Php::str($col['name']) ?>) - $before, 0.001);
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
        $this->assertContains(['group' => <?= Php::str($p['group']) ?>, 'key' => $key, 'label' => (string) $lookups[<?= $i ?>]->getAttribute(<?= Php::str($p['label']) ?>)], $meta);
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
        foreach ([$this->row(), $this->row()] as $row) {
<?= $seedLines('            ') ?>

        }
        $res = $this->send($this->actor(<?= $viewer ?>), $this->uri(['per_page' => 100]))->assertOk();
        $rows = (array) $res->json('data');
<?php foreach ($totals as $col): ?>
        $this->assertIsNumeric($res->json(<?= Php::str('meta.totals.'.$col['name']) ?>));
<?php endforeach; ?>
<?php foreach ($aggTotals as $col): ?>
        $this->assertEqualsWithDelta(array_sum(array_column($rows, <?= Php::str($col['name']) ?>)), $res->json(<?= Php::str('meta.totals.'.$col['name']) ?>), 0.01);
<?php endforeach; ?>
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
        $row = $this->row(<?= $plainText !== null ? '['.Php::str($plainText['name']).' => \'=HYPERLINK("x")\']' : '' ?>);
        $this->row();
        $user = $this->actor([<?= $self !== null ? Php::str(Str::snake($self['permission'])).', ' : '' ?>'export']);

        $res = $this->send($user, $this->uri(['format' => 'csv'], '/export'))->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString(<?= Php::str($s->slug().'-') ?>.<?= $month ? "now()->format('Y-m')" : "now()->startOfMonth()->toDateString()" ?>, (string) $res->headers->get('Content-Disposition'));
        $rows = $this->csv($res);
        $this->assertCount(3, $rows); // header + 2 rows
        $pivot = array_map(fn ($m) => is_array($m) ? $m['group'].': '.$m['label'] : '', (array) $this->send($this->actor(<?= $viewer ?>), $this->uri())->json('meta.pivot'));
        $this->assertSame(array_merge(<?= Php::arr(array_values($k->csvColumns())) ?>, $pivot), $rows[0]);
<?php if ($plainText !== null): ?>
        $column = array_search(<?= Php::str($plainText['label']) ?>, $rows[0], true);
        $this->assertIsInt($column);
        $this->assertContains('\'=HYPERLINK("x")', array_column(array_slice($rows, 1), $column)); // formula neutralised
<?php endif; ?>
<?php if ($searchCol !== null): ?>
        $this->assertCount(1, $this->csv($this->send($user, $this->uri(['search' => 'no such row'], '/export'))->assertOk())); // same filters as the list
<?php endif; ?>
        $this->send($user, $this->uri(['format' => 'xlsx'], '/export'))->assertUnprocessable();
    }
<?php endif; ?>
<?php if ($d !== null): ?>
<?php $dk = $c->table($dr['model'])['key']; ?>

    public function test_detail_is_paginated_and_scoped(): void
    {
        $row = $this->row();
        $user = $this->actor(<?= $viewer ?>);
        $detail = $this->uri(['per_page' => 2], '/'.$row->getKey().'/detail');
        $before = (int) $this->send($user, $detail)->assertOk()->json('meta.total'); // rows the default filters needed
        $details = [];
        for ($i = 0; $i < 3; $i++) {
            $details[] = <?= ReportCode::short($dr['model']) ?>::factory()->create([<?= $fk($dr) ?><?= $d['period_column'] !== null ? ', '.Php::str($d['period_column']).' => '.$inDate : '' ?>]);
        }
<?php if ($d['period_column'] !== null): ?>
        <?= ReportCode::short($dr['model']) ?>::factory()->create([<?= $fk($dr) ?>, <?= Php::str($d['period_column']) ?> => <?= $outDate ?>]);
<?php endif; ?>
<?php if ($d['children'] !== null): ?>
<?php $C = ReportCode::short($cr['model']); ?>
        foreach ([1, 2] as $n) {
            <?= $C ?>::factory()->create([<?= Php::str((string) $cr['foreign_key']) ?> => $details[0]->getAttribute(<?= Php::str((string) $cr['local_key']) ?>)]);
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
