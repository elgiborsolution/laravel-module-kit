<?php

namespace ElgiborSolution\ModuleKit\Tests\Feature;

use ElgiborSolution\ModuleKit\Tests\TestCase;
use Illuminate\Filesystem\Filesystem;

class MakeModuleCommandTest extends TestCase
{
    private string $base;

    private string $originalBase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalBase = $this->app->basePath();
        $this->base = sys_get_temp_dir().'/module-kit-'.bin2hex(random_bytes(6));
        mkdir($this->base.'/bootstrap', 0700, true);
        mkdir($this->base.'/database/migrations', 0700, true);
        file_put_contents($this->base.'/bootstrap/providers.php', "<?php\n\nreturn [\n    App\\Providers\\AppServiceProvider::class,\n];\n");
        $this->app->setBasePath($this->base);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBase);
        (new Filesystem)->deleteDirectory($this->base);
        parent::tearDown();
    }

    public function test_generates_every_file_and_registers_the_provider_once(): void
    {
        $this->artisan('esol:make-module', ['spec' => self::spec('product.yaml')])->assertSuccessful();

        foreach (['app/Models/Product.php', 'app/Http/Controllers/ProductController.php', 'app/Http/Requests/Product/StoreProductRequest.php',
            'app/Http/Requests/Product/UpdateProductRequest.php', 'app/Http/Requests/Product/IndexProductRequest.php',
            'app/Http/Resources/ProductResource.php', 'app/Policies/ProductPolicy.php', 'app/Providers/ProductServiceProvider.php',
            'database/factories/ProductFactory.php', 'routes/products.php', 'config/products.php',
            'tests/Feature/Modules/ProductTest.php', 'docs/openapi/products.json'] as $file) {
            $this->assertFileExists($this->base.'/'.$file);
            if (str_ends_with($file, '.php')) {
                exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($this->base.'/'.$file).' 2>&1', $out, $code);
                $this->assertSame(0, $code, implode("\n", $out));
            }
        }
        $this->assertCount(1, glob($this->base.'/database/migrations/*_create_products_table.php') ?: []);
        $this->assertJson((string) file_get_contents($this->base.'/docs/openapi/products.json'));

        $config = require $this->base.'/config/products.php';
        $this->assertSame('api/products', $config['routes']['prefix']);
        $this->assertSame(['view' => 'Master.Products.View', 'create' => 'Master.Products.Create', 'edit' => 'Master.Products.Edit',
            'delete' => 'Master.Products.Delete', 'export' => 'Master.Products.Export'], $config['permissions']);
        $this->assertSame('master-data.products', $config['menu'][0]['key']);

        // Second run: nothing to do, same files, provider still listed once.
        $this->artisan('esol:make-module', ['spec' => self::spec('product.yaml')])->assertSuccessful();
        $this->assertCount(1, glob($this->base.'/database/migrations/*_create_products_table.php') ?: []);
        $this->assertSame(1, substr_count((string) file_get_contents($this->base.'/bootstrap/providers.php'), 'ProductServiceProvider'));
    }

    public function test_report_specs_generate_no_migration_or_model(): void
    {
        $this->artisan('esol:make-module', ['spec' => self::spec('summary-bk.yaml')])
            ->expectsOutputToContain('table sales not found in the database')
            ->assertSuccessful();

        foreach (['app/Http/Controllers/SummaryBkSalesmenController.php', 'app/Http/Requests/SummaryBkSalesmen/IndexSummaryBkSalesmenRequest.php',
            'app/Http/Requests/SummaryBkSalesmen/DetailSummaryBkSalesmenRequest.php', 'app/Policies/SummaryBkSalesmenPolicy.php',
            'app/Providers/SummaryBkSalesmenServiceProvider.php', 'routes/summary-bk-salesmen.php', 'config/summary-bk-salesmen.php',
            'tests/Feature/Modules/SummaryBkSalesmenTest.php', 'docs/openapi/summary-bk-salesmen.json'] as $file) {
            $this->assertFileExists($this->base.'/'.$file);
        }
        $this->assertSame([], glob($this->base.'/database/migrations/*') ?: []);
        $this->assertDirectoryDoesNotExist($this->base.'/app/Models');
        $this->assertSame(1, substr_count((string) file_get_contents($this->base.'/bootstrap/providers.php'), 'SummaryBkSalesmenServiceProvider'));
    }

    public function test_report_specs_that_do_not_fit_the_app_fail_before_writing(): void
    {
        $spec = $this->base.'/report.yaml';
        file_put_contents($spec, str_replace('relation: absenceBk', 'relation: absences', (string) file_get_contents(self::spec('summary-bk.yaml'))));

        $this->artisan('esol:make-module', ['spec' => $spec])
            ->expectsOutputToContain('columns[7].aggregate.relation: App\\Models\\Sales has no relation method absences()')
            ->assertFailed();
        $this->assertDirectoryDoesNotExist($this->base.'/app');
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('esol:make-module', ['spec' => self::spec('product.yaml'), '--dry-run' => true])
            ->expectsOutputToContain('app/Models/Product.php')
            ->expectsOutputToContain('Dry run: nothing written.')
            ->assertSuccessful();

        $this->assertDirectoryDoesNotExist($this->base.'/app');
        $this->assertStringNotContainsString('ProductServiceProvider', (string) file_get_contents($this->base.'/bootstrap/providers.php'));
    }

    public function test_changed_files_are_not_overwritten_without_force(): void
    {
        $this->artisan('esol:make-module', ['spec' => self::spec('product.yaml')])->assertSuccessful();
        $model = $this->base.'/app/Models/Product.php';
        $policy = $this->base.'/app/Policies/ProductPolicy.php';
        $edited = file_get_contents($model)."// edited\n";
        file_put_contents($model, $edited);
        unlink($policy);

        $this->artisan('esol:make-module', ['spec' => self::spec('product.yaml')])
            ->expectsOutputToContain('nothing was written')
            ->assertFailed();
        $this->assertSame($edited, file_get_contents($model));
        $this->assertFileDoesNotExist($policy); // not even the missing file

        $this->artisan('esol:make-module', ['spec' => self::spec('product.yaml'), '--force' => true])->assertSuccessful();
        $this->assertStringContainsString('class Product extends Model', (string) file_get_contents($model));
        $this->assertFileExists($policy);
    }

    public function test_files_not_generated_by_the_kit_are_never_overwritten(): void
    {
        mkdir($this->base.'/app/Models', 0700, true);
        file_put_contents($this->base.'/app/Models/Product.php', "<?php // the app's own model\n");
        file_put_contents($this->base.'/database/migrations/2020_01_01_000000_create_products_table.php', "<?php // the app's own migration\n");

        $this->artisan('esol:make-module', ['spec' => self::spec('product.yaml'), '--force' => true])
            ->expectsOutputToContain('not generated by esol:make-module')
            ->assertFailed();
        $this->assertSame("<?php // the app's own model\n", file_get_contents($this->base.'/app/Models/Product.php'));
        $this->assertSame("<?php // the app's own migration\n", file_get_contents($this->base.'/database/migrations/2020_01_01_000000_create_products_table.php'));
        $this->assertFileDoesNotExist($this->base.'/app/Http/Controllers/ProductController.php');
    }

    public function test_spec_errors_fail_before_writing(): void
    {
        $spec = $this->base.'/broken.yaml';
        file_put_contents($spec, str_replace('type: decimal', 'type: money', (string) file_get_contents(self::spec('product.yaml'))));

        $this->artisan('esol:make-module', ['spec' => $spec])
            ->expectsOutputToContain('fields[3].type')
            ->assertFailed();
        $this->assertDirectoryDoesNotExist($this->base.'/app');
    }

    public function test_specs_needing_missing_packages_fail_before_writing(): void
    {
        // The package's dev install has no approval-flow 2.1 / auth 3.2.
        $this->artisan('esol:make-module', ['spec' => self::spec('salesman.yaml')])
            ->expectsOutputToContain('workflow: needs e-solution/laravel-approval-flow')
            ->assertFailed();
        $this->assertDirectoryDoesNotExist($this->base.'/app');
    }

    public function test_output_is_deterministic(): void
    {
        // salesman-basic without its lifecycle (the package's dev install has support 1.2)
        $data = \Symfony\Component\Yaml\Yaml::parseFile(self::spec('salesman-basic.yaml'));
        unset($data['lifecycle']);
        file_put_contents($this->base.'/salesman.yaml', \Symfony\Component\Yaml\Yaml::dump($data, 8));
        $this->artisan('esol:make-module', ['spec' => $this->base.'/salesman.yaml'])->assertSuccessful();
        $first = $this->snapshot();
        (new Filesystem)->deleteDirectory($this->base.'/app');
        (new Filesystem)->deleteDirectory($this->base.'/tests');

        $this->artisan('esol:make-module', ['spec' => $this->base.'/salesman.yaml'])->assertSuccessful();
        $this->assertSame($first, $this->snapshot());
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $files = [];
        foreach ((new Filesystem)->allFiles($this->base) as $file) {
            $files[$file->getRelativePathname()] = $file->getContents();
        }
        ksort($files);

        return $files;
    }
}
