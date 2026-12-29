<?php

namespace ElgiborSolution\ModuleKit\Tests\Unit;

use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\ModuleGenerator;
use ElgiborSolution\ModuleKit\Generator\Renderer;
use ElgiborSolution\ModuleKit\Generator\ReportInspector;
use ElgiborSolution\ModuleKit\Spec\SpecLoader;
use ElgiborSolution\ModuleKit\Tests\TestCase;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Yaml\Yaml;

/** kind: report generation against the fixture's source tables (migrated into the testbench SQLite database). */
class ReportGenerationTest extends TestCase
{
    protected function defineDatabaseMigrations(): void
    {
        $this->loadLaravelMigrations();
        $this->loadMigrationsFrom(dirname(__DIR__, 2).'/fixture/database/migrations');
    }

    public function test_fixture_report_generates_lintable_files(): void
    {
        $files = $this->generate(self::spec('summary-bk.yaml'));

        $this->assertSame([
            'app/Http/Requests/SummaryBkSalesmen/IndexSummaryBkSalesmenRequest.php',
            'app/Http/Requests/SummaryBkSalesmen/DetailSummaryBkSalesmenRequest.php',
            'app/Http/Controllers/SummaryBkSalesmenController.php',
            'app/Policies/SummaryBkSalesmenPolicy.php',
            'app/Providers/SummaryBkSalesmenServiceProvider.php',
            'routes/summary-bk-salesmen.php',
            'config/summary-bk-salesmen.php',
            'tests/Feature/Modules/SummaryBkSalesmenTest.php',
            'docs/openapi/summary-bk-salesmen.json',
        ], array_keys($files));
        foreach ($files as $path => $code) {
            if (getenv('MODULE_KIT_DUMP') !== false) {
                @mkdir(dirname(getenv('MODULE_KIT_DUMP').'/'.$path), 0777, true);
                file_put_contents(getenv('MODULE_KIT_DUMP').'/'.$path, $code);
            }
            if (str_ends_with($path, '.php')) {
                $this->assertLints($path, $code);
            }
        }
        $config = $files['config/summary-bk-salesmen.php'];
        $this->assertStringContainsString("'view_all' => 'Sales.SummaryBkSalesmen.ViewAll'", $config);
        $this->assertStringNotContainsString('create', $config);
        $this->assertStringNotContainsString('Gate::policy', $files['app/Providers/SummaryBkSalesmenServiceProvider.php']);
    }

    /** @return iterable<string, array{string}> */
    public static function goldenReports(): iterable
    {
        yield 'summary-bk' => ['summary-bk'];
        yield 'sales-activity' => ['sales-activity'];
    }

    /**
     * Backward compatibility: the 1.1 report fixtures (frozen copies in tests/Fixtures/golden/specs/) generate the
     * files kit 1.1.0 generated (tests/Fixtures/golden/<name>/). Never regenerate these to make a change pass.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('goldenReports')]
    public function test_1_1_report_specs_generate_byte_identical_output(string $name): void
    {
        $fixtures = dirname(__DIR__).'/Fixtures/golden';
        $files = $this->generate("{$fixtures}/specs/{$name}.yaml");
        $golden = "{$fixtures}/{$name}";
        if (getenv('MODULE_KIT_WRITE_GOLDEN') === '1') {
            foreach ($files as $path => $contents) {
                @mkdir(dirname("{$golden}/{$path}"), 0755, true);
                file_put_contents("{$golden}/{$path}", $contents);
            }
        }
        $expected = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($golden, \FilesystemIterator::SKIP_DOTS)) as $file) {
            /** @var \SplFileInfo $file */
            $expected[substr($file->getPathname(), strlen($golden) + 1)] = (string) file_get_contents($file->getPathname());
        }
        ksort($expected);
        ksort($files);

        $this->assertSame(array_keys($expected), array_keys($files));
        foreach ($expected as $path => $contents) {
            $this->assertSame($contents, $files[$path], "{$name}: {$path} differs from 1.1.0");
        }
    }

    /** @return iterable<string, array{0: callable(array<string, mixed>): array<string, mixed>, 1: string}> */
    public static function inspectorErrors(): iterable
    {
        yield 'non-id primary key' => [fn ($d) => self::set($d, 'model', 'LegacySales'), "model: App\Models\LegacySales has primary key 'code'; kind: report needs an `id` primary key"];
        yield 'unknown relation' => [fn ($d) => self::set($d, 'columns.7.aggregate.relation', 'nope'), 'columns[7].aggregate.relation: App\Models\Sales has no relation method nope()'];
        yield 'unknown source column' => [fn ($d) => self::set($d, 'columns.0.name', 'full_name'), "columns[0].name: column 'full_name' not found on table sales"];
        yield 'unknown aggregate column' => [fn ($d) => self::set($d, 'columns.7.aggregate.column', 'amount'), "columns[7].aggregate.column: column 'amount' not found on table achievement_absence_bk_monthlies"];
        yield 'missing pivot lookup model' => [fn ($d) => self::set($d, 'pivot.0.from', 'BkRule'), 'pivot[0].from: class App\Models\BkRule not found'];
        yield 'pivot needs hasMany' => [fn ($d) => self::set($d, 'pivot.0.value.relation', 'divisiBiaya'), 'pivot[0].value.relation: divisiBiaya() must be a hasMany/hasOne relation (it is BelongsTo)'];
        yield 'unknown scope column' => [fn ($d) => self::set($d, 'scope.where.0.column', 'kind'), "scope.where[0].column: column 'kind' not found on table sales"];
        yield 'unknown relation column in any' => [fn ($d) => self::set($d, 'scope.where.1.any.1.column', 'left_at'), "scope.where[1].any[1].column: column 'left_at' not found on table sales_exit_clearances"];
        yield 'self attribute missing on users' => [fn ($d) => self::set($d, 'scope.self.user_attribute', 'reff_id'), "scope.self.user_attribute: column 'reff_id' not found on table users"];
        yield 'detail child column' => [fn ($d) => self::set($d, 'detail.children.columns.0', 'ketentuanName.title'), "detail.children.columns[0]: column 'title' not found on table ketentuan_bk_names"];
        yield 'tenant column' => [fn ($d) => self::set(self::set($d, 'tenant', true), 'pivot.0.tenant', false), 'tenant: tenant: true needs a tenant_id column'];
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $mutate */
    #[\PHPUnit\Framework\Attributes\DataProvider('inspectorErrors')]
    public function test_the_inspector_reports_app_facts_with_paths(callable $mutate, string $expected): void
    {
        $data = $mutate(Yaml::parseFile(self::spec('summary-bk.yaml')));
        if ($expected === 'tenant: tenant: true needs a tenant_id column') {
            Schema::table('sales', fn ($t) => $t->dropColumn('tenant_id'));
            $data['pivot'][1]['tenant'] = false;
        }
        $spec = (new SpecLoader(checkClasses: false))->parse(Yaml::dump($data, 8));
        $inspector = new ReportInspector($spec, 'App', 'users');

        $this->assertNull($inspector->inspect());
        $this->assertNotEmpty(array_filter($inspector->errors, fn (string $e) => str_starts_with($e, $expected)), implode("\n", $inspector->errors));
    }

    /** @return array<string, string> */
    private function generate(string $specPath): array
    {
        $spec = (new SpecLoader(checkClasses: false))->load($specPath);
        $inspector = new ReportInspector($spec, 'App', 'users');
        $facts = $inspector->inspect();
        $this->assertNotNull($facts, implode("\n", $inspector->errors));
        $this->assertSame([], $inspector->warnings);
        $context = new Context($spec, basename($specPath), 'App', 'App\\Models\\User', 'Tests\\TestCase', [],
            ['region_rule' => true, 'lifecycle' => true, 'approval' => true, 'provisioning' => true], $facts);
        $paths = ['app' => 'app', 'database' => 'database', 'routes' => 'routes', 'config' => 'config', 'tests' => 'tests/Feature/Modules', 'docs' => 'docs/openapi'];
        $files = [];
        foreach ((new ModuleGenerator(Renderer::default(), $paths))->generate($context, '2026_01_01_000000', []) as $file) {
            $files[$file->path] = $file->contents;
        }

        return $files;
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

    private function assertLints(string $path, string $code): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mk-lint');
        file_put_contents((string) $tmp, $code);
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg((string) $tmp).' 2>&1', $out, $status);
        @unlink((string) $tmp);
        $this->assertSame(0, $status, $path.': '.implode("\n", $out));
    }
}
