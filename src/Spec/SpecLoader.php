<?php

namespace ElgiborSolution\ModuleKit\Spec;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use stdClass;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads a YAML/JSON spec, validates it against resources/module-spec.schema.json, then the cross-field rules the
 * schema cannot express. Every problem is reported with its path before anything is generated.
 */
final class SpecLoader
{
    /** Columns/names the generator owns. */
    public const RESERVED = ['id', 'tenant_id', 'created_by', 'created_at', 'updated_at', 'deleted_at', 'approval_status', 'approved_at',
        'attachments', 'tenant', 'creator', 'lifecycle_actions', 'search', 'sort', 'direction', 'page', 'per_page', 'filter'];

    /** Rules the generator writes itself (scoped by tenant), or that would undo required/nullable handling. */
    private const OWNED_RULES = ['unique', 'exists', 'nullable', 'sometimes', 'present', 'bail'];

    private const SEARCHABLE = ['string', 'text', 'email', 'phone', 'region'];

    private const FILTERABLE = ['string', 'email', 'phone', 'enum', 'lookup', 'boolean', 'date', 'integer', 'region'];

    private const UNIQUABLE = ['string', 'email', 'phone', 'integer', 'region', 'date'];

    public function __construct(private readonly bool $checkClasses = true) {}

    public static function schemaPath(): string
    {
        return dirname(__DIR__, 2).'/resources/module-spec.schema.json';
    }

    public function load(string $file): ModuleSpec
    {
        if (! is_file($file) || ! is_readable($file)) {
            throw new SpecException($file, ['file not found or not readable']);
        }

        return $this->parse((string) file_get_contents($file), $file);
    }

    public function parse(string $contents, string $file = 'spec'): ModuleSpec
    {
        $data = $this->decode($contents, $file);

        $validator = new Validator;
        $validator->setMaxErrors(25);
        $validator->resolver()?->registerFile('https://github.com/elgiborsolution/laravel-module-kit/resources/module-spec.schema.json', self::schemaPath());
        $result = $validator->validate($this->toJson($data, ''), 'https://github.com/elgiborsolution/laravel-module-kit/resources/module-spec.schema.json');
        $error = $result->error();
        if ($error !== null) {
            $errors = [];
            foreach ((new ErrorFormatter)->format($error, true) as $pointer => $messages) {
                foreach ((array) $messages as $message) {
                    $errors[] = self::path((string) $pointer).': '.$message;
                }
            }
            throw new SpecException($file, array_values(array_unique($errors)));
        }

        /** @var array<string, mixed> $data */
        $report = ($data['kind'] ?? 'crud') === 'report';
        $errors = $report ? ReportSpecLoader::errors($data) : $this->semanticErrors($data);
        if ($errors !== []) {
            throw new SpecException($file, $errors);
        }

        return $report ? ReportSpecLoader::build($data) : $this->build($data);
    }

    /** /fields/6/lookup/model -> fields[6].lookup.model */
    public static function path(string $pointer): string
    {
        $out = '';
        foreach (array_filter(explode('/', $pointer), fn (string $p) => $p !== '') as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            $out .= ctype_digit($part) ? "[{$part}]" : ($out === '' ? $part : ".{$part}");
        }

        return $out === '' ? '(root)' : $out;
    }

    /** @return array<mixed> */
    private function decode(string $contents, string $file): array
    {
        if (preg_match('/\.json$/i', $file) === 1) {
            $data = json_decode($contents, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new SpecException($file, ['invalid JSON: '.json_last_error_msg()]);
            }
        } else {
            try {
                // No objects, no custom tags, no PHP constants: plain data only.
                $data = Yaml::parse($contents, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
            } catch (ParseException $e) {
                throw new SpecException($file, ['invalid YAML: '.$e->getMessage()]);
            }
        }
        if (! is_array($data)) {
            throw new SpecException($file, ['(root): must be a mapping']);
        }

        return $data;
    }

    /** PHP arrays -> JSON values for the schema validator; `options` stays an object even with numeric keys. */
    private function toJson(mixed $value, string $key): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value) && $key !== 'options' && ($value !== [] || ! in_array($key, ['label', 'lookup', 'number', 'workflow', 'lifecycle', 'on_approved', 'notifications', 'menu', 'approvers', 'provision_user',
            'period', 'scope', 'self', 'latest', 'aggregate', 'detail', 'children'], true))) {
            return array_map(fn ($v) => $this->toJson($v, ''), $value);
        }
        $object = new stdClass;
        foreach ($value as $k => $v) {
            $object->{(string) $k} = $this->toJson($v, (string) $k);
        }

        return $object;
    }

    /**
     * Rules the schema cannot express. $d is schema-valid.
     *
     * @param  array<string, mixed>  $d
     * @return list<string>
     */
    private function semanticErrors(array $d): array
    {
        $e = [];
        /** @var list<array<string, mixed>> $fields */
        $fields = $d['fields'];
        /** @var list<array<string, mixed>> $attachments */
        $attachments = $d['attachments'] ?? [];
        $names = [];
        $byName = [];

        if ($d['model'] === 'User') {
            $e[] = 'model: User is the auth model; choose another name';
        } elseif (in_array($d['model'], self::RESERVED_MODELS, true)) {
            $e[] = "model: '{$d['model']}' is reserved (framework or package class)";
        }
        $table = (string) $d['table'];
        if (in_array($table, self::RESERVED_TABLES, true) || in_array(str_replace('_', '-', $table), self::RESERVED_CONFIG, true)
            || array_filter(self::RESERVED_TABLE_PREFIXES, fn (string $p) => str_starts_with($table, $p)) !== []) {
            $e[] = "table: '{$table}' is reserved (framework/package table, or its config/routes file name)";
        }

        foreach ($fields as $i => $f) {
            $p = "fields[{$i}]";
            $name = (string) $f['name'];
            $type = (string) $f['type'];
            if (isset($names[$name])) {
                $e[] = "{$p}.name: duplicate field '{$name}' (also fields[{$names[$name]}])";
            }
            $names[$name] = $i;
            $byName[$name] = $f;
            if (in_array($name, self::RESERVED, true)) {
                $e[] = "{$p}.name: '{$name}' is reserved (generated by the kit)";
            }
            foreach (['length' => ['string'], 'precision' => ['decimal'], 'scale' => ['decimal'], 'options' => ['enum'], 'lookup' => ['lookup'], 'level' => ['region'], 'within' => ['region']] as $key => $types) {
                if (array_key_exists($key, $f) && ! in_array($type, $types, true)) {
                    $e[] = "{$p}.{$key}: only allowed for type ".implode('/', $types).", field is {$type}";
                }
            }
            if ($type === 'decimal' && (int) ($f['scale'] ?? 2) > (int) ($f['precision'] ?? 18)) {
                $e[] = "{$p}.scale: must not exceed precision";
            }
            foreach ((array) ($f['rules'] ?? []) as $j => $rule) {
                $ruleName = Str::before((string) $rule, ':');
                if (in_array($ruleName, self::OWNED_RULES, true)) {
                    $hint = match ($ruleName) {
                        'unique' => 'use unique: true (scoped to the tenant)',
                        'exists' => 'use type: lookup (scoped to the tenant)',
                        default => 'the kit derives it from `required`',
                    };
                    $e[] = "{$p}.rules[{$j}]: '{$ruleName}' is not allowed; {$hint}";
                }
            }
            if (($f['search'] ?? false) && ! in_array($type, self::SEARCHABLE, true)) {
                $e[] = "{$p}.search: only for ".implode('/', self::SEARCHABLE).' fields';
            }
            if (($f['filter'] ?? false) && ! in_array($type, self::FILTERABLE, true)) {
                $e[] = "{$p}.filter: only for ".implode('/', self::FILTERABLE).' fields';
            }
            if (($f['sort'] ?? false) && in_array($type, ['text', 'lookup'], true)) {
                $e[] = "{$p}.sort: not supported for {$type} fields";
            }
            if (($f['unique'] ?? false) && ! in_array($type, self::UNIQUABLE, true)) {
                $e[] = "{$p}.unique: only for ".implode('/', self::UNIQUABLE).' fields';
            }
            if ($type === 'lookup' && ! str_ends_with($name, '_id')) {
                $e[] = "{$p}.name: lookup fields end with _id (relation = name without _id)";
            }
        }

        $depth = ['province' => 1, 'city' => 2, 'district' => 3, 'subdistrict' => 4, 'village' => 4];
        foreach ($fields as $i => $f) {
            if (! isset($f['within'])) {
                continue;
            }
            $parent = $byName[$f['within']] ?? null;
            if ($parent === null || $parent['type'] !== 'region') {
                $e[] = "fields[{$i}].within: '{$f['within']}' is not a region field of this spec";
            } elseif (($depth[$parent['level'] ?? ''] ?? 9) >= ($depth[$f['level'] ?? ''] ?? 0)) {
                $e[] = "fields[{$i}].within: '{$f['within']}' must be a higher region level than {$f['level']}";
            }
        }

        // Lookup relations, parents and classes.
        foreach ($fields as $i => $f) {
            if ($f['type'] !== 'lookup') {
                continue;
            }
            /** @var array<string, mixed> $lookup */
            $lookup = $f['lookup'];
            $p = "fields[{$i}].lookup";
            $relation = Str::beforeLast((string) $f['name'], '_id');
            if (isset($byName[$relation]) || in_array($relation, self::RESERVED, true)) {
                $e[] = "fields[{$i}].name: relation '{$relation}' collides with a field or reserved name";
            }
            $parent = $lookup['depends_on'] ?? null;
            if (is_string($parent)) {
                if ($parent === $f['name']) {
                    $e[] = "{$p}.depends_on: a field cannot depend on itself";
                } elseif (! isset($byName[$parent]) || $byName[$parent]['type'] !== 'lookup') {
                    $e[] = "{$p}.depends_on: '{$parent}' is not a lookup field of this spec";
                } else {
                    // Walk the parent chain: a cycle would make validation unsatisfiable.
                    $seen = [(string) $f['name'] => true];
                    for ($at = $parent; is_string($at) && isset($byName[$at]); $at = $byName[$at]['lookup']['depends_on'] ?? null) {
                        if (isset($seen[$at])) {
                            $e[] = "{$p}.depends_on: cycle through '{$at}'";
                            break;
                        }
                        $seen[$at] = true;
                    }
                }
            } elseif (isset($lookup['parent_column'])) {
                $e[] = "{$p}.parent_column: only with depends_on";
            }
            if (($lookup['tenant'] ?? false) === true && ($d['tenant'] ?? true) === false) {
                $e[] = "{$p}.tenant: a tenant-scoped lookup needs tenant: true on the module";
            }
            if ($this->checkClasses) {
                $class = (string) $lookup['model'];
                if (! class_exists($class)) {
                    $e[] = "{$p}.model: class {$class} not found (create the model first)";
                } elseif (! is_subclass_of($class, Model::class)) {
                    $e[] = "{$p}.model: {$class} is not an Eloquent model";
                }
            }
        }

        $attachmentNames = [];
        foreach ($attachments as $i => $a) {
            $name = (string) $a['name'];
            if (isset($attachmentNames[$name])) {
                $e[] = "attachments[{$i}].name: duplicate attachment '{$name}'";
            }
            $attachmentNames[$name] = true;
        }

        $number = $d['number'] ?? null;
        if (is_array($number)) {
            $field = (string) $number['field'];
            if (isset($byName[$field]) || in_array($field, self::RESERVED, true)) {
                $e[] = "number.field: '{$field}' is generated; do not also list it in fields or use a reserved name";
            }
            $format = (string) $number['format'];
            preg_match_all('/\{([^}]*)\}/', $format, $m);
            $seq = 0;
            foreach ($m[1] as $token) {
                if (preg_match('/^SEQ(:(\d+))?$/', $token, $t) === 1) {
                    $seq++;
                    if (isset($t[2]) && ((int) $t[2] < 1 || (int) $t[2] > 20)) {
                        $e[] = "number.format: {SEQ:n} width must be 1-20";
                    }
                } elseif (! in_array($token, ['YEAR', 'YY', 'MONTH', 'DAY'], true)) {
                    $e[] = "number.format: unknown token {{$token}} (allowed: {YEAR} {YY} {MONTH} {DAY} {SEQ} {SEQ:n})";
                }
            }
            if ($seq !== 1) {
                $e[] = "number.format: needs exactly one {SEQ} or {SEQ:n}, found {$seq}";
            }
            if (($number['on'] ?? 'create') === 'approved' && ! isset($d['workflow'])) {
                $e[] = 'number.on: approved needs a workflow';
            }
        }

        $actions = array_fill_keys(ModuleSpec::CRUD, 'CRUD permission');
        $workflow = $d['workflow'] ?? null;
        if (is_array($workflow)) {
            if (! isset($workflow['type']) && preg_match('/^[a-z][a-z0-9-]{0,63}$/', Str::kebab((string) $d['model'])) !== 1) {
                $e[] = 'workflow.type: the kebab-case model name is too long; set workflow.type';
            }
            $keys = [];
            foreach ((array) $workflow['stages'] as $i => $s) {
                $p = "workflow.stages[{$i}]";
                if (isset($keys[$s['key']])) {
                    $e[] = "{$p}.key: duplicate stage '{$s['key']}'";
                }
                $keys[$s['key']] = true;
                if (isset($actions[$s['permission']])) {
                    $e[] = "{$p}.permission: '{$s['permission']}' is already used ({$actions[$s['permission']]})";
                }
                $actions[$s['permission']] = $p;
                foreach ((array) ($s['checklist'] ?? []) as $j => $item) {
                    if (! isset($byName[$item]) && ! isset($attachmentNames[$item])) {
                        $e[] = "{$p}.checklist[{$j}]: '{$item}' is neither a field nor an attachment";
                    }
                }
                if (($s['reason_required_on_return'] ?? false) && ! ($s['allow_return'] ?? false)) {
                    $e[] = "{$p}.reason_required_on_return: needs allow_return: true";
                }
            }
        }

        $lifecycle = $d['lifecycle'] ?? null;
        if (is_array($lifecycle)) {
            $field = (string) $lifecycle['field'];
            if (isset($byName[$field]) || in_array($field, self::RESERVED, true) || $field === ($number['field'] ?? null)) {
                $e[] = "lifecycle.field: '{$field}' is generated; do not also list it in fields or use a reserved name";
            }
            $states = [$lifecycle['initial'] => true];
            foreach ((array) $lifecycle['transitions'] as $i => $t) {
                $p = "lifecycle.transitions[{$i}]";
                if (isset($actions[$t['action']])) {
                    $e[] = "{$p}.action: '{$t['action']}' is already used ({$actions[$t['action']]})";
                }
                $actions[$t['action']] = $p;
                foreach ((array) $t['from'] as $from) {
                    $states[$from] = true;
                }
                $states[$t['to']] = true;
                if (in_array($t['to'], (array) $t['from'], true)) {
                    $e[] = "{$p}.to: a transition must change the state";
                }
            }
            $reachable = [$lifecycle['initial'] => true];
            foreach ((array) $lifecycle['transitions'] as $t) {
                $reachable[$t['to']] = true;
            }
            foreach (array_keys($states) as $state) {
                if (! isset($reachable[$state])) {
                    $e[] = "lifecycle: state '{$state}' is never reached (not initial, not a transition target)";
                }
            }
        }

        $provision = $d['on_approved']['provision_user'] ?? null;
        if (is_array($provision)) {
            if (! is_array($workflow)) {
                $e[] = 'on_approved: needs a workflow';
            }
            foreach (array_diff_key($provision, array_flip(self::PROVISION_OPTIONS)) as $column => $source) {
                if (self::privilegedUserColumn((string) $column)) {
                    $e[] = "on_approved.provision_user.{$column}: '{$column}' is a privileged user column";
                } elseif (! isset($byName[$source])) {
                    $e[] = "on_approved.provision_user.{$column}: '{$source}' is not a field";
                }
            }
            if (isset($provision['match']) && ! isset($provision[$provision['match']])) {
                $e[] = "on_approved.provision_user.match: '{$provision['match']}' is not mapped";
            }
            if (($provision['force_link'] ?? false) && ! isset($provision['match'])) {
                $e[] = 'on_approved.provision_user.force_link: needs match';
            }
        }

        foreach ((array) ($d['notifications'] ?? []) as $event => $n) {
            if (! is_array($workflow)) {
                $e[] = "notifications.{$event}: needs a workflow";
            }
            if ($n['to'] === 'approvers' && $event !== 'submitted') {
                $e[] = "notifications.{$event}.to: approvers are notified only on submitted";
            }
        }

        return $e;
    }

    /** @param  array<string, mixed>  $d  schema- and semantically valid */
    private function build(array $d): ModuleSpec
    {
        $tenant = (bool) ($d['tenant'] ?? true);
        $fields = [];
        foreach ((array) $d['fields'] as $f) {
            $lookup = null;
            if (isset($f['lookup'])) {
                $l = $f['lookup'];
                $lookup = new Lookup((string) $l['model'], (string) $l['label'], $l['key'] ?? null, $l['depends_on'] ?? null,
                    isset($l['depends_on']) ? (string) ($l['parent_column'] ?? $l['depends_on']) : null, (bool) ($l['tenant'] ?? $tenant));
            }
            $level = $f['level'] ?? null;
            $fields[] = new Field(
                name: (string) $f['name'],
                type: (string) $f['type'],
                label: (string) ($f['label'] ?? Str::headline((string) Str::beforeLast((string) $f['name'], '_id'))),
                length: isset($f['length']) ? (int) $f['length'] : null,
                precision: (int) ($f['precision'] ?? 18),
                scale: (int) ($f['scale'] ?? 2),
                rules: array_values(array_map('strval', (array) ($f['rules'] ?? []))),
                unique: (bool) ($f['unique'] ?? false),
                list: (bool) ($f['list'] ?? false),
                search: (bool) ($f['search'] ?? false),
                sort: (bool) ($f['sort'] ?? false),
                filter: (bool) ($f['filter'] ?? false),
                options: array_map('strval', array_combine(array_map('strval', array_keys((array) ($f['options'] ?? []))), array_values((array) ($f['options'] ?? [])))),
                lookup: $lookup,
                level: $level === 'village' ? 'subdistrict' : $level,
                within: isset($f['within']) ? (string) $f['within'] : null,
            );
        }

        $attachments = [];
        foreach ((array) ($d['attachments'] ?? []) as $a) {
            $attachments[] = new Attachment((string) $a['name'], (string) ($a['label'] ?? Str::headline((string) $a['name'])),
                (bool) ($a['required'] ?? false), array_values(array_map('strval', (array) ($a['mimes'] ?? ['jpg', 'png', 'pdf']))), (int) ($a['max_kb'] ?? 4096));
        }

        $workflow = null;
        if (isset($d['workflow'])) {
            $stages = [];
            foreach ((array) $d['workflow']['stages'] as $s) {
                $stages[] = [
                    'key' => (string) $s['key'], 'label' => (string) $s['label'], 'permission' => (string) $s['permission'],
                    'approvers' => (string) $s['approvers']['type'],
                    'checklist' => array_values(array_map('strval', (array) ($s['checklist'] ?? []))),
                    'reason_required_on_reject' => (bool) ($s['reason_required_on_reject'] ?? false),
                    'reason_required_on_return' => (bool) ($s['reason_required_on_return'] ?? false),
                    'allow_return' => (bool) ($s['allow_return'] ?? false),
                ];
            }
            $workflow = [
                'type' => (string) ($d['workflow']['type'] ?? Str::kebab((string) $d['model'])),
                'submit_on_create' => (bool) ($d['workflow']['submit_on_create'] ?? true),
                'max_resubmits' => isset($d['workflow']['max_resubmits']) ? (int) $d['workflow']['max_resubmits'] : null,
                'stages' => $stages,
            ];
        }

        $lifecycle = null;
        if (isset($d['lifecycle'])) {
            $l = $d['lifecycle'];
            $transitions = [];
            $states = [(string) $l['initial']];
            foreach ((array) $l['transitions'] as $t) {
                $from = array_values(array_map('strval', (array) $t['from']));
                $transitions[] = ['action' => (string) $t['action'], 'from' => $from, 'to' => (string) $t['to'], 'reason_required' => (bool) ($t['reason_required'] ?? false)];
                array_push($states, ...$from);
                $states[] = (string) $t['to'];
            }
            $lifecycle = ['field' => (string) $l['field'], 'initial' => (string) $l['initial'], 'states' => array_values(array_unique($states)), 'transitions' => $transitions];
        }

        $provision = null;
        if (isset($d['on_approved']['provision_user'])) {
            $p = $d['on_approved']['provision_user'];
            $provision = [
                'columns' => array_map('strval', array_diff_key($p, array_flip(self::PROVISION_OPTIONS))),
                'roles' => array_values(array_map('strval', (array) $p['roles'])),
                'activation_channels' => array_values(array_map('strval', (array) ($p['activation_channels'] ?? []))),
                'match' => isset($p['match']) ? (string) $p['match'] : null,
                'force_link' => (bool) ($p['force_link'] ?? false),
            ];
        }

        $notifications = [];
        foreach (['submitted', 'approved', 'rejected', 'returned'] as $event) {
            if (isset($d['notifications'][$event])) {
                $n = $d['notifications'][$event];
                $notifications[$event] = [
                    'to' => (string) $n['to'],
                    'channels' => array_values(array_map('strval', (array) $n['channels'])),
                    'template' => (string) ($n['template'] ?? "{$d['table']}_{$event}"),
                ];
            }
        }

        $menu = null;
        if (isset($d['menu'])) {
            $m = $d['menu'];
            $parent = isset($m['parent']) ? self::menuKey((string) $m['parent']) : null;
            $menu = [
                'key' => ($parent !== null ? $parent.'.' : '').str_replace('_', '-', (string) $d['table']),
                'parent' => $parent,
                'label' => (string) $m['label'],
                'icon' => isset($m['icon']) ? (string) $m['icon'] : null,
                'order' => isset($m['order']) ? (int) $m['order'] : null,
            ];
        }

        $number = null;
        if (isset($d['number'])) {
            $number = ['field' => (string) $d['number']['field'], 'format' => (string) $d['number']['format'], 'on' => (string) ($d['number']['on'] ?? 'create')];
        }

        return new ModuleSpec(
            module: (string) $d['module'],
            resource: (string) $d['resource'],
            model: (string) $d['model'],
            table: (string) $d['table'],
            singular: (string) $d['label']['singular'],
            plural: (string) $d['label']['plural'],
            tenant: $tenant,
            number: $number,
            fields: $fields,
            attachments: $attachments,
            workflow: $workflow,
            lifecycle: $lifecycle,
            provisionUser: $provision,
            notifications: $notifications,
            exportCsv: in_array('csv', (array) ($d['export'] ?? []), true),
            menu: $menu,
        );
    }

    /** "Team" -> team, "Master Data" -> master-data, "sales.setup" stays. */
    public static function menuKey(string $parent): string
    {
        return trim((string) preg_replace('/[^a-z0-9.]+/', '-', strtolower($parent)), '-.');
    }

    /** Framework and elgibor package tables a module must not take over. */
    private const RESERVED_TABLES = ['users', 'password_reset_tokens', 'password_resets', 'sessions', 'cache', 'cache_locks',
        'jobs', 'job_batches', 'failed_jobs', 'migrations', 'notifications', 'personal_access_tokens', 'roles', 'permissions',
        'role_permissions', 'menu_items', 'user_activations', 'user_provisions', 'attachments', 'sequences'];

    private const RESERVED_TABLE_PREFIXES = ['approval_', 'oauth_', 'elgibor_', 'telescope_', 'pulse_'];

    /** config/<name>.php and routes/<name>.php files of the framework and the packages (name = table, _ as -). */
    public const RESERVED_CONFIG = ['app', 'auth', 'broadcasting', 'cache', 'cors', 'database', 'filesystems', 'hashing',
        'logging', 'mail', 'queue', 'sanctum', 'passport', 'services', 'session', 'view', 'web', 'api', 'console', 'channels',
        'module-kit', 'approval-flow', 'authentication', 'attachments', 'elgibor'];

    /** Model names that clash with framework/package classes apps import next to App\Models. */
    private const RESERVED_MODELS = ['App', 'Model', 'Role', 'Permission', 'Attachment', 'Notification', 'Sequence', 'Menu', 'MenuItem'];

    /** provision_user keys that are options, not users columns. */
    private const PROVISION_OPTIONS = ['roles', 'activation_channels', 'match', 'force_link'];

    /** Columns UserProvisioner refuses to fill (laravel-authentication 3.2); the provision map must not read them either. */
    private static function privilegedUserColumn(string $name): bool
    {
        return in_array($name, ['id', 'roles_id', 'uuid', 'tenant_id', 'is_admin', 'email_verified_at', 'remember_token'], true)
            || str_starts_with($name, 'two_factor_') || str_starts_with($name, 'password');
    }
}
