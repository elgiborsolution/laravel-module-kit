<?php

namespace ElgiborSolution\ModuleKit\Tests\Unit;

use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\GeneratedFile;
use ElgiborSolution\ModuleKit\Generator\ModuleGenerator;
use ElgiborSolution\ModuleKit\Generator\Renderer;
use ElgiborSolution\ModuleKit\Spec\SpecLoader;
use ElgiborSolution\ModuleKit\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Workflow + provisioning generation, driven through the pure generator (approval-flow and laravel-authentication
 * 3.2 are not dev dependencies of the kit; the fixture app job runs the generated code against them).
 */
class WorkflowGenerationTest extends TestCase
{
    public function test_salesman_spec_generates_valid_workflow_files(): void
    {
        $files = $this->generate(self::spec('salesman.yaml'));

        $this->assertArrayHasKey('database/seeders/SalesmanWorkflowSeeder.php', $files);
        $listener = $files['app/Listeners/SalesmanApprovalListener.php'] ?? '';
        $this->assertStringContainsString("Lifecycle::asSystem(fn () => \$salesman->startLifecycle())", $listener);
        $this->assertStringContainsString('UserProvisioner::provisionFor($salesman, self::PROVISION_USER, $salesman->tenant_id)', $listener);
        $this->assertStringContainsString("->forTenant((string) \$event->tenantId)", $listener);
        $this->assertStringContainsString("'permission' => 'DataSales.Salesmen.ApproveHrd'", $files['database/seeders/SalesmanWorkflowSeeder.php']);
        $this->assertStringContainsString("Route::post('{salesman}/submit', 'submit')", $files['routes/salesmen.php']);
        $this->assertStringContainsString('$this->submitForApproval($salesman);', $files['app/Http/Controllers/SalesmanController.php']);
        $this->assertStringContainsString('use HasApprovalFlow', $files['app/Models/Salesman.php']);

        foreach ($files as $path => $code) {
            if (str_ends_with($path, '.php')) {
                $this->assertLints($path, $code);
            }
        }
    }

    public function test_number_on_approved_is_assigned_by_the_listener_not_on_create(): void
    {
        $data = Yaml::parseFile(self::spec('salesman.yaml'));
        $data['number']['on'] = 'approved';
        $files = $this->generate($this->write($data));

        $this->assertStringNotContainsString('Sequence::next', $files['app/Http/Controllers/SalesmanController.php']);
        $this->assertStringContainsString("Sequence::next('SLS/{YEAR}/{SEQ:5}', tenant: \$salesman->tenant_id)", $files['app/Listeners/SalesmanApprovalListener.php']);
    }

    public function test_workflow_type_is_the_approvable_types_key(): void
    {
        $this->assertStringContainsString("public const APPROVAL_TYPE = 'salesman';", $this->generate(self::spec('salesman.yaml'))['app/Models/Salesman.php']);

        $data = Yaml::parseFile(self::spec('salesman.yaml'));
        $data['workflow']['type'] = 'sales-agent';
        $files = $this->generate($this->write($data));
        $this->assertStringContainsString("public const APPROVAL_TYPE = 'sales-agent';", $files['app/Models/Salesman.php']);
        $this->assertStringContainsString("Salesman::APPROVAL_TYPE => ['model' => Salesman::class, 'tenant_column' => 'tenant_id']", $files['app/Providers/SalesmanServiceProvider.php']);
    }

    /** @return array<string, string> path => contents */
    private function generate(string $specPath): array
    {
        $spec = (new SpecLoader(checkClasses: false))->load($specPath);
        $lookups = [];
        foreach ($spec->lookups() as $field) {
            $lookups[$field->name] = ['table' => $field->name === 'company_id' ? 'companies' : 'branches', 'key' => 'id', 'int' => true];
        }
        $context = new Context($spec, basename($specPath), 'App', 'App\\Models\\User', 'Tests\\TestCase', $lookups,
            ['region_rule' => true, 'lifecycle' => true, 'approval' => true, 'provisioning' => true]);
        $paths = ['app' => 'app', 'database' => 'database', 'routes' => 'routes', 'config' => 'config', 'tests' => 'tests/Feature/Modules', 'docs' => 'docs/openapi'];

        $files = [];
        foreach ((new ModuleGenerator(Renderer::default(), $paths))->generate($context, '2026_01_01_000000', []) as $file) {
            /** @var GeneratedFile $file */
            $files[$file->path] = $file->contents;
        }

        return $files;
    }

    /** @param  array<string, mixed>  $data */
    private function write(array $data): string
    {
        $path = sys_get_temp_dir().'/module-kit-wf-'.bin2hex(random_bytes(4)).'.yaml';
        file_put_contents($path, Yaml::dump($data, 8));
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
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
