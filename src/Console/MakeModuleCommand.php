<?php

namespace ElgiborSolution\ModuleKit\Console;

use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\GeneratedFile;
use ElgiborSolution\ModuleKit\Generator\ModuleGenerator;
use ElgiborSolution\ModuleKit\Generator\Renderer;
use ElgiborSolution\ModuleKit\Generator\ReportInspector;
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
        if ($missing === [] && $spec->provisionUser !== null) {
            $userModel = (string) (config('module-kit.user_model') ?? config('auth.providers.users.model') ?? 'App\\Models\\User');
            $user = new $userModel;
            $missing = $user instanceof Model ? self::provisionProblems($spec, $user) : ["on_approved.provision_user: {$userModel} is not an Eloquent model"];
        }
        if ($missing !== []) {
            $this->components->error("The spec {$specArg} does not fit this app (packages, users table); nothing was written.");
            foreach ($missing as $problem) {
                $this->line("  - {$problem}");
            }

            return self::FAILURE;
        }

        $report = [];
        if ($spec->isReport()) {
            $userModel = (string) (config('module-kit.user_model') ?? config('auth.providers.users.model') ?? 'App\\Models\\User');
            $userTable = class_exists($userModel) && is_subclass_of($userModel, Model::class) ? (new $userModel)->getTable() : null;
            $inspector = new ReportInspector($spec, trim((string) config('module-kit.namespace', 'App'), '\\'), $userTable);
            $facts = $inspector->inspect();
            foreach ($inspector->warnings as $warning) {
                $this->components->warn($warning);
            }
            if ($facts === null) {
                $this->components->error("The report spec {$specArg} does not fit this app's models/tables; nothing was written.");
                foreach ($inspector->errors as $problem) {
                    $this->line("  - {$problem}");
                }

                return self::FAILURE;
            }
            $report = $facts;
        }

        $context = $this->buildContext($spec, basename($specPath), $report);
        /** @var array{app: string, database: string, routes: string, config: string, tests: string, docs: string} $paths */
        $paths = array_merge(['app' => 'app', 'database' => 'database', 'routes' => 'routes', 'config' => 'config', 'tests' => 'tests/Feature/Modules', 'docs' => 'docs/openapi'], (array) config('module-kit.paths', []));
        $migrationsDir = base_path($paths['database'].'/migrations');
        $existing = is_dir($migrationsDir) ? array_values(array_filter((array) scandir($migrationsDir), fn ($f) => is_string($f) && str_ends_with($f, '.php'))) : [];
        /** @var list<string> $existing */
        $files = (new ModuleGenerator(Renderer::default(), $paths))->generate($context, date('Y_m_d_His'), $existing);

        $plan = [];
        $conflicts = [];
        $foreign = [];
        foreach ($files as $file) {
            $target = base_path($file->path);
            $current = is_file($target) ? (string) file_get_contents($target) : null;
            $status = $current === null ? 'create' : ($current === $file->contents ? 'unchanged' : 'overwrite');
            $plan[] = [$file, $status];
            if ($status === 'overwrite') {
                $conflicts[] = $file->path;
                if (! str_contains((string) $current, Context::MARKER)) {
                    $foreign[] = $file->path;
                }
            }
        }
        $provider = $context->namespace.'\\Providers\\'.$context->provider();
        $providersFile = base_path('bootstrap/providers.php');
        $registered = is_file($providersFile) && str_contains((string) file_get_contents($providersFile), $provider.'::class');

        $this->table(['Action', 'File', 'Lines'], array_merge(
            array_map(fn (array $p) => [$p[1], $p[0]->path, $p[0]->lines()], $plan),
            [[$registered ? 'unchanged' : 'register', "bootstrap/providers.php ({$provider})", '']],
        ));

        if ($foreign !== []) {
            $this->components->error('These files exist and were not generated by esol:make-module; nothing was written (not even with --force). Rename the module (model/table) or move the files:');
            foreach ($foreign as $path) {
                $this->line("  - {$path}");
            }

            return self::FAILURE;
        }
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
        if (! $registered && is_file($providersFile)) {
            ServiceProvider::addProviderToBootstrapFile($provider, $providersFile);
        }

        $ms = (int) ((hrtime(true) - $started) / 1_000_000);
        $this->components->info("{$spec->plural} module generated in {$ms} ms.");
        $seed = $spec->workflow !== null ? ' && php artisan db:seed --class='.$context->seeder() : '';
        $migrate = $spec->isReport() ? '' : 'php artisan migrate && ';
        $this->line('Next: '.$migrate.'php artisan authentication:sync-permissions && php artisan authentication:sync-menu'.$seed.' && php artisan test --filter='.$context->base().'Test');
        if ($spec->workflow !== null) {
            $this->line('Approval events reach the generated listener through the outbox: run `php artisan approval:process-outbox` on a schedule or set approval-flow.events.sync = true.');
            if (in_array('requester_superior', array_column($spec->workflow['stages'], 'approvers'), true)) {
                $this->line('A stage uses requester_superior: register ApprovalFlow::resolveSuperiorUsing(fn (string $requesterId) => ...) in AppServiceProvider::boot().');
            }
        }

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $report  ReportInspector facts (kind: report) */
    private function buildContext(ModuleSpec $spec, string $specName, array $report = []): Context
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
            report: $report,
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

    /**
     * provision_user against the users table: every mapped column exists, and every NOT NULL column without a
     * default (other than those UserProvisioner fills itself) comes from a required field.
     *
     * @return list<string>
     */
    public static function provisionProblems(ModuleSpec $spec, Model $user): array
    {
        if ($spec->provisionUser === null) {
            return [];
        }
        $schema = $user->getConnection()->getSchemaBuilder();
        $table = $user->getTable();
        if (! $schema->hasTable($table)) {
            return ["on_approved.provision_user: table {$table} not found; run php artisan migrate before generating"];
        }
        $columns = [];
        foreach ($schema->getColumns($table) as $column) {
            $columns[$column['name']] = $column;
        }
        $map = $spec->provisionUser['columns'];
        $problems = [];
        foreach (array_keys($map) as $name) {
            if (! isset($columns[$name])) {
                $problems[] = "on_approved.provision_user.{$name}: the {$table} table has no column '{$name}'";
            }
        }
        $filledByProvisioner = [$user->getKeyName(), 'uuid', 'password', 'roles_id', (string) config('elgibor.tenancy.user_attribute', 'tenant_id'), 'created_at', 'updated_at'];
        foreach ($columns as $name => $column) {
            if ($column['nullable'] || $column['default'] !== null || $column['auto_increment'] || ($column['generation'] ?? null) !== null || in_array($name, $filledByProvisioner, true)) {
                continue;
            }
            if (! isset($map[$name])) {
                $problems[] = "on_approved.provision_user: {$table}.{$name} is NOT NULL without a default; map it from a required field";
            } elseif (! ($spec->field($map[$name])?->required() ?? false)) {
                $problems[] = "on_approved.provision_user.{$name}: {$table}.{$name} is NOT NULL without a default, but field '{$map[$name]}' is optional; make it required";
            }
        }

        return $problems;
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
