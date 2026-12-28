<?php

namespace ElgiborSolution\ModuleKit\Generator;

use ElgiborSolution\ModuleKit\Spec\ModuleSpec;

/**
 * Spec + app facts -> the list of files of one module. Pure: reads nothing but $existingMigrations, writes
 * nothing. Same input = same output (the migration timestamp is passed in or reused from an existing file).
 */
final class ModuleGenerator
{
    /** @param  array{app: string, database: string, routes: string, config: string, tests: string, docs: string}  $paths  relative to the app base path */
    public function __construct(
        private readonly Renderer $renderer,
        private readonly array $paths,
    ) {}

    /**
     * @param  list<string>  $existingMigrations  file names in the migrations directory
     * @return list<GeneratedFile>
     */
    public function generate(Context $c, string $timestamp, array $existingMigrations): array
    {
        if ($c->spec->isReport()) {
            return $this->report($c);
        }
        $s = $c->spec;
        $m = $s->model;
        $app = $this->paths['app'];
        $vars = ['s' => $s, 'c' => $c];

        $migration = $this->migrationName("create_{$s->table}_table", $timestamp, $existingMigrations);
        $files = [
            new GeneratedFile("{$this->paths['database']}/migrations/{$migration}", $this->renderer->render('migration', $vars + $this->schema($c))),
            new GeneratedFile("{$app}/Models/{$m}.php", $this->renderer->render('model', $vars)),
            new GeneratedFile("{$this->paths['database']}/factories/{$m}Factory.php", $this->renderer->render('factory', $vars)),
            new GeneratedFile("{$app}/Http/Requests/{$m}/Index{$m}Request.php", $this->renderer->render('request-index', $vars)),
            new GeneratedFile("{$app}/Http/Requests/{$m}/Store{$m}Request.php", $this->renderer->render('request-store', $vars)),
            new GeneratedFile("{$app}/Http/Requests/{$m}/Update{$m}Request.php", $this->renderer->render('request-update', $vars)),
            new GeneratedFile("{$app}/Http/Resources/{$m}Resource.php", $this->renderer->render('resource', $vars)),
            new GeneratedFile("{$app}/Http/Controllers/{$m}Controller.php", $this->renderer->render('controller', $vars)),
            new GeneratedFile("{$app}/Policies/{$m}Policy.php", $this->renderer->render('policy', $vars)),
            new GeneratedFile("{$app}/Providers/{$m}ServiceProvider.php", $this->renderer->render('provider', $vars)),
            new GeneratedFile("{$this->paths['routes']}/{$s->key()}.php", $this->renderer->render('routes', $vars)),
            new GeneratedFile("{$this->paths['config']}/{$s->key()}.php", $this->renderer->render('config', $vars)),
        ];

        if ($s->lifecycle !== null) {
            $files[] = new GeneratedFile("{$app}/Http/Requests/{$m}/Transition{$m}Request.php", $this->renderer->render('request-transition', $vars));
        }
        foreach ($s->notifications as $event => $notification) {
            $class = $m.ucfirst($event);
            $files[] = new GeneratedFile("{$app}/Notifications/{$m}/{$class}.php",
                $this->renderer->render('notification', $vars + ['event' => $event, 'notification' => $notification, 'class' => $class]));
        }
        $usesDatabaseChannel = array_filter($s->notifications, fn (array $n) => in_array('database', $n['channels'], true)) !== [];
        if ($usesDatabaseChannel && preg_grep('/_create_notifications_table\.php$/', $existingMigrations) === []) {
            $files[] = new GeneratedFile("{$this->paths['database']}/migrations/".$this->migrationName('create_notifications_table', $timestamp, $existingMigrations, -1),
                $this->renderer->render('migration-notifications', $vars));
        }

        if ($s->workflow !== null) {
            $files[] = new GeneratedFile("{$this->paths['database']}/seeders/{$c->seeder()}.php", $this->renderer->render('seeder-workflow', $vars));
            if ($c->approvalEvents() !== []) {
                $files[] = new GeneratedFile("{$app}/Listeners/{$c->listener()}.php", $this->renderer->render('listener', $vars));
            }
        }

        $files[] = new GeneratedFile("{$this->paths['tests']}/{$m}Test.php", $this->renderer->render('test', $vars));
        $files[] = new GeneratedFile("{$this->paths['docs']}/{$s->key()}.json", OpenApi::fragment($c));

        return $files;
    }

    /**
     * kind: report: no migration, model, factory or resource (the source model is the app's own).
     *
     * @return list<GeneratedFile>
     */
    private function report(Context $c): array
    {
        $s = $c->spec;
        $b = $c->base();
        $app = $this->paths['app'];
        $vars = ['s' => $s, 'c' => $c];
        $files = [
            new GeneratedFile("{$app}/Http/Requests/{$b}/Index{$b}Request.php", $this->renderer->render('report-request-index', $vars)),
        ];
        if ($s->report?->detail !== null) {
            $files[] = new GeneratedFile("{$app}/Http/Requests/{$b}/Detail{$b}Request.php", $this->renderer->render('report-request-detail', $vars));
        }

        return array_merge($files, [
            new GeneratedFile("{$app}/Http/Controllers/{$c->controller()}.php", $this->renderer->render('report-controller', $vars)),
            new GeneratedFile("{$app}/Policies/{$c->policy()}.php", $this->renderer->render('report-policy', $vars)),
            new GeneratedFile("{$app}/Providers/{$c->provider()}.php", $this->renderer->render('report-provider', $vars)),
            new GeneratedFile("{$this->paths['routes']}/{$s->key()}.php", $this->renderer->render('report-routes', $vars)),
            new GeneratedFile("{$this->paths['config']}/{$s->key()}.php", $this->renderer->render('config', $vars)),
            new GeneratedFile("{$this->paths['tests']}/{$b}Test.php", $this->renderer->render('report-test', $vars)),
            new GeneratedFile("{$this->paths['docs']}/{$s->key()}.json", OpenApi::report($c)),
        ]);
    }

    /**
     * Reuse the name of an existing migration for the same table (regeneration must not add a second one).
     *
     * @param  list<string>  $existing
     */
    private function migrationName(string $name, string $timestamp, array $existing, int $offsetSeconds = 0): string
    {
        foreach ($existing as $file) {
            if (preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_'.preg_quote($name, '/').'\.php$/', $file) === 1) {
                return $file;
            }
        }
        if ($offsetSeconds !== 0) {
            $time = \DateTimeImmutable::createFromFormat('Y_m_d_His', $timestamp);
            $timestamp = $time === false ? $timestamp : $time->modify("{$offsetSeconds} seconds")->format('Y_m_d_His');
        }

        return "{$timestamp}_{$name}.php";
    }

    /**
     * Indexes (filter/sort/unique columns, tenant first) and foreign keys of the module table.
     *
     * @return array{indexes: list<array{0: string, 1: list<string>, 2: string}>, foreign: list<array{0: string, 1: string, 2: string, 3: string}>}
     */
    private function schema(Context $c): array
    {
        $s = $c->spec;
        $scope = $s->tenant ? ['tenant_id'] : [];
        /** @var list<array{0: string, 1: list<string>, 2: string}> $indexes */
        $indexes = [];
        if ($s->number !== null) {
            self::addIndex($indexes, $s->table, 'unique', [...$scope, $s->number['field']]);
        }
        foreach ($s->fields as $f) {
            if ($f->unique) {
                self::addIndex($indexes, $s->table, 'unique', [...$scope, $f->name]);
            }
        }
        if ($s->tenant) {
            self::addIndex($indexes, $s->table, 'index', ['tenant_id', 'id']);
        }
        self::addIndex($indexes, $s->table, 'index', [...$scope, 'created_at']);
        if ($s->workflow !== null) {
            self::addIndex($indexes, $s->table, 'index', [...$scope, 'approval_status']);
        }
        if ($s->lifecycle !== null) {
            self::addIndex($indexes, $s->table, 'index', [...$scope, $s->lifecycle['field']]);
        }
        foreach ($s->fields as $f) {
            if (($f->filter || $f->sort) && ! $f->unique) {
                self::addIndex($indexes, $s->table, 'index', [...$scope, $f->name]);
            }
        }
        $foreign = [];
        foreach ($s->lookups() as $f) {
            // Own index for the foreign key (PostgreSQL does not create one; MySQL reuses it).
            self::addIndex($indexes, $s->table, 'index', [$f->name]);
            $meta = $c->lookup($f);
            $foreign[] = [$f->name, $meta['key'], $meta['table'], Php::indexName($s->table, [$f->name], 'foreign')];
        }

        return ['indexes' => $indexes, 'foreign' => $foreign];
    }

    /**
     * @param  list<array{0: string, 1: list<string>, 2: string}>  $indexes
     * @param  list<string>  $columns
     */
    private static function addIndex(array &$indexes, string $table, string $kind, array $columns): void
    {
        foreach ($indexes as $existing) {
            if ($existing[1] === $columns) {
                return;
            }
        }
        $indexes[] = [$kind, $columns, Php::indexName($table, $columns, $kind)];
    }
}
