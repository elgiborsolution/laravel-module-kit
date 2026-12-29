<?php

namespace ElgiborSolution\ModuleKit\Tests\Unit;

use ElgiborSolution\ModuleKit\Spec\Formula;
use ElgiborSolution\ModuleKit\Spec\SpecException;
use ElgiborSolution\ModuleKit\Spec\SpecLoader;
use ElgiborSolution\ModuleKit\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

/** kind: report spec validation (schema + cross-field rules) and the formula grammar. */
class ReportSpecTest extends TestCase
{
    public function test_the_fixture_report_loads_with_defaults_applied(): void
    {
        $spec = (new SpecLoader(checkClasses: false))->load(self::spec('summary-bk.yaml'));
        $r = $spec->report;

        $this->assertNotNull($r);
        $this->assertSame(['summary_bk_salesmen', 'summary-bk-salesmen', 'summary-bk-salesmen'], [$spec->table, $spec->key(), $spec->slug()]);
        $this->assertSame(['type' => 'month', 'required' => true, 'default' => 'current', 'max_days' => 366], $r->period);
        $this->assertSame(['user_attribute' => 'sales_id', 'column' => 'id', 'permission' => 'ViewAll'], $r->self);
        $this->assertSame(['view' => 'Sales.SummaryBkSalesmen.View', 'view_all' => 'Sales.SummaryBkSalesmen.ViewAll', 'export' => 'Sales.SummaryBkSalesmen.Export'], $spec->permissions());
        $this->assertSame('integer', $r->column('spd_count')['type'] ?? null);
        $this->assertSame('lookup', $r->column('divisi_biaya_id')['type'] ?? null);
        $this->assertSame('sum_as', $r->column('bk_type1')['source'] ?? null);
        $this->assertSame([], $spec->fields);
    }

    /** @return iterable<string, array{0: callable(array<string, mixed>): array<string, mixed>, 1: string}> */
    public static function invalidSpecs(): iterable
    {
        yield 'crud key in a report' => [fn ($d) => $d + ['table' => 'sales'], "(root): Property 'table' is not allowed"];
        yield 'missing period' => [fn ($d) => self::unset($d, 'period'), '(root): The required properties (period) are missing'];
        yield 'bad period type' => [fn ($d) => self::set($d, 'period.type', 'week'), 'period.type'];
        yield 'bad pivot type' => [fn ($d) => self::set($d, 'pivot.0.type', 'currency'), 'pivot[0].type'];
        yield 'unknown column key' => [fn ($d) => self::set($d, 'columns.0.colour', 'red'), 'columns[0]'];
        yield 'formula unknown column' => [fn ($d) => self::set($d, 'columns.12.formula', 'percent(achievement_nominal, target_amount)'), "columns[12].formula: unknown column 'target_amount'"];
        yield 'formula reads a later formula' => [fn ($d) => self::set($d, 'columns.12.formula', 'sum(achievement_pct)'), "columns[12].formula: unknown column 'achievement_pct'"];
        yield 'formula syntax' => [fn ($d) => self::set($d, 'columns.12.formula', 'percent(achievement_nominal target_nominal)'), "columns[12].formula: expected ')'"];
        yield 'formula unknown function' => [fn ($d) => self::set($d, 'columns.12.formula', 'avg(achievement_nominal, target_nominal)'), 'columns[12].formula: unknown function avg()'];
        yield 'formula arity' => [fn ($d) => self::set($d, 'columns.12.formula', 'ratio(achievement_nominal)'), 'columns[12].formula: ratio() takes 2 argument(s), got 1'];
        yield 'formula characters' => [fn ($d) => self::set($d, 'columns.12.formula', 'system("id")'), 'columns[12].formula'];
        yield 'formula total over untotalled column' => [fn ($d) => self::set($d, 'columns.13.total', true), "columns[13].total: 'achievement_qty' has no total"];
        yield 'total on an avg aggregate' => [fn ($d) => self::set(self::set($d, 'columns.7.aggregate.fn', 'avg'), 'columns.7.total', true), 'columns[7].total: only sum/count aggregates add up across rows (not avg)'];
        yield 'report needs version 1.1' => [fn ($d) => self::set($d, 'version', 1), 'version: The data should match one item from enum'];
        yield 'typed detail column needs 1.2' => [fn ($d) => self::set($d, 'version', 1.1), 'detail.columns[0]: {name, label, type} items need version: 1.2'];
        yield 'bad detail column type' => [fn ($d) => self::set($d, 'detail.columns.0.type', 'currency'), 'detail.columns[0].type: The data should match one item from enum'];
        yield 'duplicate detail column' => [fn ($d) => self::set($d, 'detail.columns.1', 'period_start'), "detail.columns[1]: duplicate column 'period_start'"];
        yield 'filter named id in 1.2' => [fn ($d) => self::set($d, 'filters.0.name', 'id'), "filters[0].name: 'id' is reserved"];
        yield 'total on a source column' => [fn ($d) => self::set($d, 'columns.0.total', true), 'columns[0].total: only for aggregate or formula columns'];
        yield 'two sources' => [fn ($d) => self::set($d, 'columns.7.formula', 'sum(spd_count)'), 'columns[7]: use only one of latest, aggregate, formula'];
        yield 'duplicate column' => [fn ($d) => self::set($d, 'columns.1.name', 'name'), "columns[1].name: duplicate column 'name'"];
        yield 'reserved column' => [fn ($d) => self::set($d, 'columns.3.name', 'pivot'), "columns[3].name: 'pivot' is reserved"];
        yield 'sum_as collides' => [fn ($d) => self::set($d, 'pivot.0.sum_as', 'name'), "pivot[0].sum_as: 'name' is already a column"];
        yield 'lookup name' => [fn ($d) => self::set($d, 'columns.5.name', 'divisi'), 'columns[5].name: lookup columns end with _id'];
        yield 'sum without column' => [fn ($d) => self::unset($d, 'columns.7.aggregate.column'), 'columns[7].aggregate.column: required for sum'];
        yield 'count with column' => [fn ($d) => self::set($d, 'columns.6.aggregate.column', 'id'), 'columns[6].aggregate.column: count counts rows'];
        yield 'aggregate type' => [fn ($d) => self::set($d, 'columns.7.type', 'string'), 'columns[7].type: aggregate columns are numeric'];
        yield 'search on aggregate' => [fn ($d) => self::set($d, 'columns.7.search', true), 'columns[7].search'];
        yield 'filter on latest' => [fn ($d) => self::set($d, 'columns.1.filter', true), 'columns[1].filter'];
        yield 'in needs a list' => [fn ($d) => self::set($d, 'scope.where.0.op', 'in'), 'scope.where[0].value: in needs a non-empty list'];
        yield 'null takes no value' => [fn ($d) => self::set($d, 'scope.where.1.any.0.op', 'null'), 'scope.where[1].any[0].value: null takes no value'];
        yield 'bad op' => [fn ($d) => self::set($d, 'scope.where.0.op', 'like'), 'scope.where[0].op'];
        yield 'self permission' => [fn ($d) => self::set($d, 'scope.self.unless_permission', 'View'), 'scope.self.unless_permission'];
        yield 'duplicate filter' => [fn ($d) => self::set($d, 'filters.0.name', 'divisi_biaya_id'), "filters[0].name: duplicate filter 'divisi_biaya_id'"];
        yield 'duplicate pivot key' => [fn ($d) => self::set($d, 'pivot.1.key', 'bk_type1'), "pivot[1].key: duplicate pivot key 'bk_type1'"];
        yield 'max_days on month' => [fn ($d) => self::set($d, 'period.max_days', 31), 'period.max_days: only for date_range'];
        yield 'detail column' => [fn ($d) => self::set($d, 'detail.columns.0', 'period-start'), 'detail.columns[0]'];
        yield 'reserved resource' => [fn ($d) => self::set($d, 'resource', 'Cache'), 'resource:'];
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $mutate */
    #[DataProvider('invalidSpecs')]
    public function test_invalid_report_specs_report_the_path(callable $mutate, string $expected): void
    {
        $data = $mutate(Yaml::parseFile(self::spec('summary-bk.yaml')));
        try {
            (new SpecLoader(checkClasses: false))->parse(Yaml::dump($data, 8));
            $this->fail('spec accepted');
        } catch (SpecException $e) {
            $this->assertNotEmpty(array_filter($e->errors(), fn (string $m) => str_starts_with($m, $expected)), implode("\n", $e->errors()));
        }
    }

    public function test_report_keys_are_not_allowed_in_crud_specs(): void
    {
        $data = Yaml::parseFile(self::spec('product.yaml'));
        $data['period'] = ['type' => 'month'];
        $this->expectException(SpecException::class);
        $this->expectExceptionMessage('period');
        (new SpecLoader(checkClasses: false))->parse(Yaml::dump($data, 8));
    }

    /** @return iterable<string, array{string, float}> */
    public static function formulas(): iterable
    {
        yield 'ratio' => ['ratio(a, b)', 0.25];
        yield 'safe divide' => ['ratio(a, zero)', 0.0];
        yield 'divide by null' => ['percent(a, missing)', 0.0];
        yield 'percent' => ['percent(a, b)', 25.0];
        yield 'sum' => ['sum(a, b, 1.5)', 51.5];
        yield 'diff' => ['diff(b, a)', 30.0];
        yield 'min max' => ['max(min(a, b), 3)', 10.0];
        yield 'mean_nonzero' => ['mean_nonzero(a, zero, b, missing)', 25.0];
        yield 'mean of zeros' => ['mean_nonzero(zero, missing)', 0.0];
        yield 'nested' => ['percent(sum(a, b), mean_nonzero(b, b))', 125.0];
    }

    /** The compiled PHP runs as plain code (written to a file and included here; generated controllers inline it). */
    #[DataProvider('formulas')]
    public function test_formulas_compile_to_php(string $formula, float $expected): void
    {
        $php = Formula::php(Formula::parse($formula));
        $class = 'FormulaProbe'.bin2hex(random_bytes(4));
        $file = sys_get_temp_dir().'/'.$class.'.php';
        file_put_contents($file, "<?php\nfinal class {$class} {\n"
            ."    public static function run(array \$row): float { return {$php}; }\n"
            ."    private static function num(mixed \$v): float { return is_numeric(\$v) ? (float) \$v : 0.0; }\n"
            ."    private static function ratio(float \$a, float \$b): float { return \$b == 0.0 ? 0.0 : \$a / \$b; }\n"
            ."    private static function meanNonzero(array \$v): float { \$n = array_filter(\$v, fn (float \$x) => \$x != 0.0); return \$n === [] ? 0.0 : array_sum(\$n) / count(\$n); }\n}\n");
        require $file;
        unlink($file);

        $this->assertEqualsWithDelta($expected, $class::run(['a' => '10', 'b' => 40, 'zero' => 0, 'missing' => null]), 0.0001);
    }

    public function test_formula_refs_and_rejections(): void
    {
        $this->assertSame(['a', 'b'], Formula::refs(Formula::parse('percent(sum(a, b), a)')));
        foreach (['', 'a b', 'ratio(a, b', 'ratio(a,)', 'exec(a)', 'a + b', '1e5'] as $bad) {
            try {
                Formula::parse($bad);
                $this->fail("accepted: {$bad}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function set(array $data, string $path, mixed $value): array
    {
        data_set($data, $path, $value);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function unset(array $data, string $path): array
    {
        $keys = explode('.', $path);
        $last = array_pop($keys);
        $ref = &$data;
        foreach ($keys as $key) {
            $ref = &$ref[$key];
        }
        unset($ref[$last]);

        return $data;
    }
}
