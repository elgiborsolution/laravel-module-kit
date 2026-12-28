<?php

namespace ElgiborSolution\ModuleKit\Console;

use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\GeneratedFile;
use ElgiborSolution\ModuleKit\Generator\ModuleGenerator;
use ElgiborSolution\ModuleKit\Generator\Renderer;
use ElgiborSolution\ModuleKit\Spec\ModuleSpec;
use ElgiborSolution\ModuleKit\Spec\SpecException;
use ElgiborSolution\ModuleKit\Spec\SpecLoader;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

/**
 * esol:make-module {spec}: validate the whole spec, compute every file, refuse to overwrite changed files
 * without --force, then write. Nothing is written when the spec or a conflict check fails.
 */
class MakeModuleCommand extends Command
{
    protected $signature = 'esol:make-module
        {spec : Path to the module spec (YAML or JSON), relative to the app base path or absolute}
        {--dry-run : List the files that would be written, write nothing}
        {--force : Overwrite existing files that differ}';

    protected $description = 'Generate a production-grade module (migration, model, API, policy, tests, ...) from a module spec';

    public function handle(): int
    {
        $started = hrtime(true);
        $specArg = $this->argument('spec');
        $specArg = is_string($specArg) ? $specArg : '';
        $specPath = str_starts_with($specArg, '/') ? $specArg : base_path($specArg);

        try {
            $spec = (new SpecLoader(checkClasses: true))->load($specPath);
        } catch (SpecException $e) {
            $this->components->error("Invalid module spec {$specArg}");
            foreach ($e->errors() as $error) {
                $this->line("  - {$error}");
            }

            return self::FAILURE;
        }

        $missing = self::missingPackages($spec, self::features());
        if ($missing !== []) {
            $this->components->error("The spec {$specArg} needs packages the app does not have; nothing was written.");
            foreach ($missing as $problem) {
                $this->line("  - {$problem}");
            }

            return self::FAILURE;
        }

        $context = $this->buildContext($spec, basename($specPath));
        /** @var array{app: string, database: string, routes: string, config: string, tests: string, docs: string} $paths */
        $paths = array_merge(['app' => 'app', 'database' => 'database', 'routes' => 'routes', 'config' => 'config', 'tests' => 'tests/Feature/Modules', 'docs' => 'docs/openapi'], (array) config('module-kit.paths', []));
        $migrationsDir = base_path($paths['database'].'/migrations');
        $existing = is_dir($migrationsDir) ? array_values(array_filter((array) scandir($migrationsDir), fn ($f) => is_string($f) && str_ends_with($f, '.php'))) : [];
        /** @var list<string> $existing */
        $files = (new ModuleGenerator(Renderer::default(), $paths))->generate($context, date('Y_m_d_His'), $existing);

        $plan = [];
        $conflicts = [];
        foreach ($files as $file) {
            $target = base_path($file->path);
            $status = ! is_file($target) ? 'create' : ((string) file_get_contents($target) === $file->contents ? 'unchanged' : 'overwrite');
            $plan[] = [$file, $status];
            if ($status === 'overwrite') {
                $conflicts[] = $file->path;
            }
        }
        $providersFile = base_path('bootstrap/providers.php');
        $providersCode = is_file($providersFile) ? (string) file_get_contents($providersFile) : '';
        $providers = [];
        foreach ($context->providers() as $provider) {
            $providers[$provider] = str_contains($providersCode, $provider.'::class');
        }

        $this->table(['Action', 'File', 'Lines'], array_merge(
            array_map(fn (array $p) => [$p[1], $p[0]->path, $p[0]->lines()], $plan),
            array_map(fn (string $provider, bool $registered) => [$registered ? 'unchanged' : 'register', "bootstrap/providers.php ({$provider})", ''], array_keys($providers), array_values($providers)),
        ));

        if ($conflicts !== [] && ! $this->option('force')) {
            $this->components->error(count($conflicts).' existing file(s) differ; nothing was written. Re-run with --force to overwrite (review the diff in git).');

            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            $this->components->info('Dry run: nothing written.');

            return self::SUCCESS;
        }

        foreach ($plan as [$file, $status]) {
            if ($status !== 'unchanged') {
                $this->write($file);
            }
        }
        foreach ($providers as $provider => $registered) {
            if (! $registered && is_file($providersFile)) {
                ServiceProvider::addProviderToBootstrapFile($provider, $providersFile);
            }
        }

        $ms = (int) ((hrtime(true) - $started) / 1_000_000);
        $this->components->info("{$spec->plural} module generated in {$ms} ms.");
        $seed = $spec->workflow !== null ? ' && php artisan db:seed --class='.$context->seeder() : '';
        $this->line('Next: php artisan migrate && php artisan authentication:sync-permissions && php artisan authentication:sync-menu'.$seed.' && php artisan test --filter='.$spec->model.'Test');
        if ($spec->workflow !== null) {
            $this->line('Approval events reach the generated listener through the outbox: run `php artisan approval:process-outbox` on a schedule or set approval-flow.events.sync = true.');
            if (in_array('requester_superior', array_column($spec->workflow['stages'], 'approvers'), true)) {
                $this->line('A stage uses requester_superior: register ApprovalFlow::resolveSuperiorUsing(fn (string $requesterId) => ...) in AppServiceProvider::boot().');
            }
        }

        return self::SUCCESS;
    }

    private function buildContext(ModuleSpec $spec, string $specName): Context
    {
        $lookups = [];
        foreach ($spec->lookups() as $field) {
            $class = (string) $field->lookup?->model;
            /** @var Model $model */
            $model = new $class;
            $key = $field->lookup->key ?? $model->getKeyName();
            $lookups[$field->name] = [
                'table' => $model->getTable(),
                'key' => $key,
                'int' => $key === $model->getKeyName() && in_array($model->getKeyType(), ['int', 'integer'], true),
            ];
            if (! method_exists($class, 'factory')) {
                $this->components->warn("{$class} has no factory (HasFactory): the generated factory and tests need one.");
            }
        }

        $userModel = config('module-kit.user_model') ?? config('auth.providers.users.model') ?? 'App\\Models\\User';

        return new Context(
            spec: $spec,
            specName: $specName,
            namespace: trim((string) config('module-kit.namespace', 'App'), '\\'),
            userModel: ltrim((string) $userModel, '\\'),
            testCase: ltrim((string) config('module-kit.test_case', 'Tests\\TestCase'), '\\'),
            lookups: $lookups,
            features: self::features(),
        );
    }

    /**
     * Optional package APIs installed in the app.
     *
     * @return array{region_rule: bool, lifecycle: bool, approval: bool, provisioning: bool}
     */
    public static function features(): array
    {
        return [
            'region_rule' => class_exists('ElgiborSolution\\Support\\Validation\\IndonesianRegionCode'),
            'lifecycle' => trait_exists('ElgiborSolution\\Support\\Lifecycle\\HasLifecycle'),
            // 2.1 = registration workflows (return/resubmit, step options, action events)
            'approval' => self::hasMethod('ESolution\\ApprovalFlow\\Services\\WorkflowEngine', 'returnForRevision'),
            'provisioning' => self::hasMethod('ElgiborSolution\\Authentication\\Provisioning\\UserProvisioner', 'provisionFor'),
        ];
    }

    /**
     * @param  array{region_rule: bool, lifecycle: bool, approval: bool, provisioning: bool}  $features
     * @return list<string>
     */
    public static function missingPackages(ModuleSpec $spec, array $features): array
    {
        $missing = [];
        if ($spec->lifecycle !== null && ! $features['lifecycle']) {
            $missing[] = 'lifecycle: needs elgibor-solution/laravel-support ^1.3 (HasLifecycle)';
        }
        if ($spec->workflow !== null && ! $features['approval']) {
            $missing[] = 'workflow: needs e-solution/laravel-approval-flow ^2.1';
        }
        if ($spec->provisionUser !== null && ! $features['provisioning']) {
            $missing[] = 'on_approved.provision_user: needs elgibor-solution/laravel-authentication ^3.2 (UserProvisioner)';
        }

        // EloquentStateDriver writes one app-wide column; generated modules use approval_status.
        $statusField = config('approval-flow.default_status_field', 'status_txt');
        if ($spec->workflow !== null && $features['approval'] && $statusField !== 'approval_status') {
            $missing[] = "workflow: set approval-flow.default_status_field to 'approval_status' in config/approval-flow.php (it is '".(is_string($statusField) ? $statusField : '?')."')";
        }

        return $missing;
    }

    private static function hasMethod(string $class, string $method): bool
    {
        return class_exists($class) && method_exists($class, $method);
    }

    private function write(GeneratedFile $file): void
    {
        $target = base_path($file->path);
        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0755, true);
        }
        file_put_contents($target, $file->contents);
    }
}
