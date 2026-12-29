<?php

namespace ElgiborSolution\ModuleKit\Generator;

use ElgiborSolution\ModuleKit\Spec\Field;

/** OpenAPI 3.1 fragment of a generated module (paths + schemas, envelope responses, x-permission per operation). */
final class OpenApi
{
    public static function fragment(Context $c): string
    {
        $s = $c->spec;
        $base = '/api/'.$s->slug();
        $m = $s->model;
        $ref = fn (string $name) => ['$ref' => "#/components/schemas/{$name}"];
        $envelope = fn (array $data, bool $meta = false) => ['type' => 'object', 'required' => ['status', 'message', 'data', 'errors'], 'properties' => array_filter([
            'status' => ['type' => 'integer'], 'message' => ['type' => 'string'], 'data' => $data, 'errors' => ['type' => ['object', 'null']],
            'meta' => $meta ? $ref('PageMeta') : null,
        ])];
        $json = fn (array $schema) => ['content' => ['application/json' => ['schema' => $schema]]];
        $errors = [
            '401' => ['description' => 'Unauthenticated'],
            '403' => ['description' => 'Missing permission or no tenant'],
        ];
        $notFound = ['404' => ['description' => 'Not found (also another tenant\'s row)']];
        $invalid = ['422' => ['description' => 'Validation failed'] + $json($envelope(['type' => 'null']))];
        $conflict = $s->workflow !== null ? ['409' => ['description' => 'Awaiting approval (update, delete) or approved (delete)']] : [];
        $idParam = ['name' => $s->variable(), 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']];
        $op = fn (string $summary, string $action, array $extra) => ['summary' => $summary, 'tags' => [$s->plural], 'x-permission' => $s->permission($action)] + $extra;

        $query = [
            ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 100]],
            ['name' => 'sort', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => self::sorts($c)]],
            ['name' => 'direction', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['asc', 'desc']]],
            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]],
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1]],
        ];
        foreach ($s->fields as $f) {
            if ($f->filter) {
                $query[] = ['name' => "filter[{$f->name}]", 'in' => 'query', 'schema' => self::scalar($f, $c)];
            }
        }
        if ($s->workflow !== null) {
            $query[] = ['name' => 'approval_status', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => Code::APPROVAL_STATES]];
        }
        if ($s->lifecycle !== null) {
            $query[] = ['name' => $s->lifecycle['field'], 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => $s->lifecycle['states']]];
        }

        $body = ['required' => true, 'content' => [
            'application/json' => ['schema' => $ref("{$m}Input")],
            'multipart/form-data' => ['schema' => $ref("{$m}Input")],
        ]];
        $paths = [
            $base => [
                'get' => $op("List {$s->plural}", 'View', ['parameters' => $query, 'responses' => ['200' => ['description' => 'Page'] + $json($envelope(['type' => 'array', 'items' => $ref($m)], true))] + $errors + $invalid]),
                'post' => $op("Create a {$s->singular}", 'Create', ['requestBody' => $body, 'responses' => ['201' => ['description' => 'Created'] + $json($envelope($ref($m)))] + $errors + $invalid]),
            ],
            "{$base}/{{$s->variable()}}" => [
                'get' => $op("Show a {$s->singular}", 'View', ['parameters' => [$idParam], 'responses' => ['200' => ['description' => 'OK'] + $json($envelope($ref($m)))] + $errors + $notFound]),
                'put' => $op("Replace a {$s->singular}", 'Edit', ['parameters' => [$idParam], 'requestBody' => $body, 'responses' => ['200' => ['description' => 'Updated'] + $json($envelope($ref($m)))] + $errors + $notFound + $invalid + $conflict]),
                'delete' => $op("Delete a {$s->singular}", 'Delete', ['parameters' => [$idParam], 'responses' => ['200' => ['description' => 'Deleted'] + $json($envelope(['type' => 'null']))] + $errors + $notFound + $conflict]),
            ],
        ];
        if ($s->exportCsv) {
            $paths["{$base}/export"] = ['get' => $op("Export {$s->plural} (CSV)", 'Export', ['parameters' => $query, 'responses' => ['200' => ['description' => 'Streamed CSV', 'content' => ['text/csv' => ['schema' => ['type' => 'string']]]]] + $errors + $invalid])];
        }
        if ($s->workflow !== null) {
            $paths["{$base}/{{$s->variable()}}/submit"] = ['post' => $op("Submit a {$s->singular} for approval", 'Edit', [
                'description' => "Allowed for approval_status draft, rejected or cancelled (else 409). Approve, reject, return, resubmit and the timeline are approval-flow routes: /api/approval/{instance}/..., GET /api/approval/subjects/{$s->alias()}/{id}.",
                'parameters' => [$idParam],
                'responses' => ['200' => ['description' => 'Submitted'] + $json($envelope($ref($m)))] + $errors + $notFound + ['409' => ['description' => 'Not submittable in its approval_status']],
            ])];
        }
        if ($s->lookups() !== []) {
            $paths["{$base}/lookups/{field}"] = ['get' => $op('Lookup options', 'View', [
                'description' => "Needs {$s->permission('View')}, {$s->permission('Create')} or {$s->permission('Edit')}. Dependent fields need ?parent=.",
                'parameters' => [
                    ['name' => 'field', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'enum' => array_map(fn (Field $f) => $f->name, $s->lookups())]],
                    ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 100]],
                    ['name' => 'parent', 'in' => 'query', 'schema' => ['type' => ['integer', 'string']]],
                ],
                'responses' => ['200' => ['description' => 'Max 50 options'] + $json($envelope(['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['value' => [], 'label' => []]]]))] + $errors + $invalid,
            ])];
        }
        if ($s->attachments !== []) {
            $paths["{$base}/{{$s->variable()}}/attachments/{name}"] = ['get' => $op('Signed download URL of an attachment', 'View', [
                'parameters' => [$idParam, ['name' => 'name', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'enum' => array_map(fn ($a) => $a->name, $s->attachments)]]],
                'responses' => ['200' => ['description' => 'URL'] + $json($envelope(['type' => 'object', 'properties' => ['url' => ['type' => 'string'], 'expires_at' => ['type' => 'string', 'format' => 'date-time']]]))] + $errors + $notFound,
            ])];
        }

        $props = ['id' => ['type' => 'integer']];
        $input = [];
        $required = [];
        if ($s->number !== null) {
            $props[$s->number['field']] = ['type' => ['string', 'null'], 'readOnly' => true];
        }
        foreach ($s->fields as $f) {
            $schema = self::scalar($f, $c);
            if (! $f->required() && $f->type !== 'boolean') {
                $schema['type'] = [$schema['type'], 'null'];
            }
            $props[$f->name] = $schema;
            $input[$f->name] = $schema;
            if ($f->required()) {
                $required[] = $f->name;
            }
            if ($f->type === 'lookup') {
                $props[$f->relationKey()] = ['type' => ['object', 'null'], 'properties' => ['id' => [], (string) $f->lookup?->label => ['type' => 'string']]];
            }
        }
        if ($s->workflow !== null) {
            $props['approval_status'] = ['type' => 'string'];
        }
        if ($s->lifecycle !== null) {
            $props[$s->lifecycle['field']] = ['type' => ['string', 'null'], 'enum' => [...$s->lifecycle['states'], null]];
        }
        if ($s->attachments !== []) {
            $files = [];
            $fileInput = [];
            foreach ($s->attachments as $a) {
                $files[$a->name] = ['type' => ['object', 'null'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'mime' => ['type' => 'string'], 'size' => ['type' => 'integer']]];
                $fileInput[$a->name] = ['type' => 'string', 'format' => 'binary', 'description' => "{$a->label}: ".implode(', ', $a->mimes).", max {$a->maxKb} KB".($a->required ? ', required on create' : '')];
            }
            $props['attachments'] = ['type' => 'object', 'description' => 'Show/create/update responses only', 'properties' => $files];
            $input['attachments'] = ['type' => 'object', 'properties' => $fileInput];
        }
        $props['created_at'] = ['type' => ['string', 'null'], 'format' => 'date-time'];
        $props['updated_at'] = ['type' => ['string', 'null'], 'format' => 'date-time'];

        $doc = [
            'openapi' => '3.1.0',
            'info' => ['title' => "{$s->plural} ({$s->module}.{$s->resource})", 'version' => '1', 'description' => $c->header().' Responses use the ApiResponse envelope.'],
            'paths' => $paths,
            'components' => ['schemas' => [
                $m => ['type' => 'object', 'properties' => $props],
                "{$m}Input" => ['type' => 'object', 'required' => $required, 'properties' => $input],
                'PageMeta' => ['type' => 'object', 'properties' => ['current_page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'], 'total' => ['type' => 'integer'], 'last_page' => ['type' => 'integer']]],
            ]],
        ];

        return json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    /** kind: report: list (+ export, detail, lookups), row/meta schemas with pivot and totals. */
    public static function report(Context $c): string
    {
        $s = $c->spec;
        /** @var \ElgiborSolution\ModuleKit\Spec\ReportSpec $r */
        $r = $s->report;
        $k = new ReportCode($c);
        $b = $c->base();
        $base = '/api/'.$s->slug();
        $ref = fn (string $name) => ['$ref' => "#/components/schemas/{$name}"];
        $page = fn (string $item, string $meta) => ['type' => 'object', 'required' => ['status', 'message', 'data', 'errors', 'meta'], 'properties' => [
            'status' => ['type' => 'integer'], 'message' => ['type' => 'string'], 'data' => ['type' => 'array', 'items' => $ref($item)],
            'errors' => ['type' => ['object', 'null']], 'meta' => $ref($meta),
        ]];
        $json = fn (array $schema) => ['content' => ['application/json' => ['schema' => $schema]]];
        $errors = [
            '401' => ['description' => 'Unauthenticated'],
            '403' => ['description' => 'Missing permission'.($s->tenant ? ' or no tenant' : '')],
            '422' => ['description' => 'Missing/invalid period or an unknown or invalid parameter'],
        ];
        $op = fn (string $summary, string $action, array $extra) => ['summary' => $summary, 'tags' => [$s->plural], 'x-permission' => $s->permission($action)] + $extra;
        $month = $r->period['type'] === 'month';
        $period = $month
            ? [['name' => 'period', 'in' => 'query', 'required' => $r->period['required'], 'schema' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}$', 'description' => 'YYYY-MM; default the '.$r->period['default'].' month']]]
            : [['name' => 'from', 'in' => 'query', 'required' => $r->period['required'], 'schema' => ['type' => 'string', 'format' => 'date']],
                ['name' => 'to', 'in' => 'query', 'required' => $r->period['required'], 'schema' => ['type' => 'string', 'format' => 'date', 'description' => 'At most '.$r->period['max_days'].' days after from']]];
        $pageParams = [
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1]],
            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]],
        ];
        $sorts = array_keys($k->sorts());
        $query = array_merge($period, $pageParams, [
            ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 100]],
            ['name' => 'sort', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => array_merge($sorts, array_map(fn ($v) => '-'.$v, $sorts))]],
        ]);
        foreach ($r->columnsWhere(fn ($col) => $col['filter']) as $col) {
            $query[] = ['name' => "filter[{$col['name']}]", 'in' => 'query', 'schema' => $col['type'] === 'lookup' && ! $k->lookupInt($col) ? ['type' => 'string'] : self::reportScalar($col['type'])];
        }
        if ($r->v12()) {
            $query[] = ['name' => 'filter[id]', 'in' => 'query', 'schema' => (bool) ($c->report['source']['int'] ?? false) ? ['type' => 'string', 'pattern' => '^[0-9]{1,18}$'] : ['type' => 'string', 'maxLength' => 64],
                'description' => 'Lock the report to one row (list, totals, export). ANDed with every scope: an id outside it gives an empty list.'];
        }
        foreach ($r->filters as $f) {
            $query[] = ['name' => "filter[{$f['name']}]", 'in' => 'query', 'schema' => ($r->v12() ? ['type' => 'string', 'enum' => ['1', '0', 'all']] : ['type' => 'boolean'])
                + ['description' => "{$f['label']}: 1 = with a {$f['relation']} row, 0 = without".($r->v12() ? ', all = not applied' : '').($f['default'] !== null ? '; default '.($f['default'] ? '1' : '0') : '')]];
        }

        $paths = [$base => ['get' => $op("{$s->plural} report", 'View', [
            'description' => 'Read-only report. Each row: id, the listed columns'.($r->pivots !== [] ? ', pivot: {<key>: number} with one key per meta.pivot entry' : '').'. Numbers are JSON numbers (aggregates and pivot cells without data are 0; division by 0 gives 0; percent columns are 0-100).'
                .($r->self !== null ? " Users without {$s->permission($r->self['permission'])} only see rows whose {$r->self['column']} is their {$r->self['user_attribute']}." : ''),
            'parameters' => $query,
            'responses' => ['200' => ['description' => 'Page'] + $json($page("{$b}Row", "{$b}Meta"))] + $errors,
        ])]];
        if ($s->exportCsv) {
            $paths["{$base}/export"] = ['get' => $op("Export {$s->plural} (CSV)", 'Export', [
                'description' => 'Same scope, filters, search and sort as the list (page/per_page ignored). Columns: the listed columns (lookup labels), then one per pivot column ("<group>: <label>"). Text cells starting with tab or CR, or with = + - @ after leading whitespace, are prefixed with a quote; numbers are written as they are. File name '.$s->slug().'-<period>.csv.',
                'parameters' => array_merge($query, [['name' => 'format', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['csv']]]]),
                'responses' => ['200' => ['description' => 'Streamed CSV', 'content' => ['text/csv' => ['schema' => ['type' => 'string']]]]] + $errors,
            ])];
        }
        if ($r->detail !== null) {
            $paths["{$base}/{id}/detail"] = ['get' => $op("Detail of one {$s->singular} row", 'View', [
                'description' => "The row's {$r->detail['relation']}".($r->detail['period_column'] !== null ? ' in the period' : '').', paginated'.($r->detail['children'] !== null ? ", each with children ({$r->detail['children']['relation']})" : '').'. Values are raw column values.',
                'parameters' => array_merge([['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => (bool) ($c->report['source']['int'] ?? false) ? ['type' => 'integer'] : ['type' => 'string']]], $period, $pageParams),
                'responses' => ['200' => ['description' => 'Page'] + $json($page("{$b}DetailRow", "{$b}DetailMeta"))] + $errors + ['404' => ['description' => 'Unknown id or a row outside the user\'s scope']],
            ])];
        }
        $lookups = $r->columnsWhere(fn ($col) => $col['type'] === 'lookup');
        if ($lookups !== []) {
            $paths["{$base}/lookups/{field}"] = ['get' => $op('Lookup options (filters)', 'View', [
                'parameters' => [
                    ['name' => 'field', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'enum' => array_column($lookups, 'name')]],
                    ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 100]],
                ],
                'description' => 'search is the only query parameter (anything else is a 422).',
                'responses' => ['200' => ['description' => 'Max 50 options'] + $json(['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['value' => [], 'label' => []]]]]])] + $errors,
            ])];
        }

        $row = ['id' => ['type' => ['integer', 'string']]];
        foreach ($r->columns as $col) {
            if (! $col['list']) {
                continue;
            }
            $schema = self::reportScalar($col['type']) + ['title' => $col['label']];
            if ($col['source'] === 'column' || $col['source'] === 'latest') {
                $schema['type'] = [$schema['type'], 'null'];
            }
            $row[$col['name']] = $schema;
            if ($col['type'] === 'lookup') {
                $row[ReportCode::labelKey($col['name'])] = ['type' => ['string', 'null'], 'title' => $col['label']];
            }
        }
        if ($r->pivots !== []) {
            $row['pivot'] = ['type' => 'object', 'additionalProperties' => ['type' => 'number'], 'description' => 'meta.pivot key => value'];
        }
        $pageMeta = ['current_page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'], 'total' => ['type' => 'integer'], 'last_page' => ['type' => 'integer']];
        $periodSchema = ['type' => 'object', 'properties' => ['start' => ['type' => 'string', 'format' => 'date'], 'end' => ['type' => 'string', 'format' => 'date']]];
        $meta = $pageMeta + ['period' => $periodSchema, 'pivot' => ['type' => 'array', 'description' => 'Pivot columns in order; keys are stable per lookup row (<pivot key>_<lookup id>)',
            'items' => ['type' => 'object', 'required' => ['group', 'key', 'label', 'type'], 'properties' => ['group' => ['type' => 'string'], 'key' => ['type' => 'string'], 'label' => ['type' => 'string'],
                'type' => ['enum' => ['number', 'money', 'percent'], 'description' => 'Display type of the cells (pivot[].type, default number)']]]]];
        $totals = $r->columnsWhere(fn ($col) => $col['total']);
        if ($totals !== []) {
            $meta['totals'] = ['type' => 'object', 'description' => 'Over every filtered row, not only this page', 'properties' => array_combine(array_column($totals, 'name'), array_map(fn ($col) => ['type' => 'number', 'title' => $col['label']], $totals))];
        }
        $schemas = ["{$b}Row" => ['type' => 'object', 'properties' => $row], "{$b}Meta" => ['type' => 'object', 'properties' => $meta]];
        if ($r->detail !== null) {
            $detail = ['id' => ['type' => ['integer', 'string']]];
            foreach ($r->detail['columns'] as $col) {
                $detail[\ElgiborSolution\ModuleKit\Spec\ReportSpec::detailKey($col)] = self::detailColumn($col, $r->detail['labels'], $r->detail['types']);
            }
            if ($r->detail['children'] !== null) {
                $child = ['id' => ['type' => ['integer', 'string']]];
                foreach ($r->detail['children']['columns'] as $col) {
                    $child[\ElgiborSolution\ModuleKit\Spec\ReportSpec::detailKey($col)] = self::detailColumn($col, $r->detail['children']['labels'], $r->detail['children']['types']);
                }
                $detail['children'] = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => $child]];
            }
            $schemas["{$b}DetailRow"] = ['type' => 'object', 'properties' => $detail];
            $schemas["{$b}DetailMeta"] = ['type' => 'object', 'properties' => $pageMeta + ['period' => $periodSchema]];
        }

        $doc = [
            'openapi' => '3.1.0',
            'info' => ['title' => "{$s->plural} report ({$s->module}.{$s->resource})", 'version' => '1', 'description' => $c->header().' The page body {status, message, data, errors, meta} is the same with the ApiResponse envelope on or off; errors use the envelope when it is on.'],
            'paths' => $paths,
            'components' => ['schemas' => $schemas],
        ];

        return json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * Schema of a detail column: raw value (string item), or the 1.2 type's format.
     *
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $types
     * @return array<string, mixed>
     */
    private static function detailColumn(string $col, array $labels, array $types): array
    {
        if (! isset($types[$col])) {
            return ['description' => "Raw value of {$col}"];
        }

        return match ($types[$col]) {
            'number', 'money', 'percent' => ['type' => ['number', 'null'], 'description' => "{$types[$col]} (2 decimals)"],
            'date' => ['type' => ['string', 'null'], 'format' => 'date'],
            'datetime' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD HH:MM:SS'],
            default => ['type' => ['string', 'null']],
        } + ['title' => $labels[$col] ?? $col];
    }

    /** @return array{type: string} */
    private static function reportScalar(string $type): array
    {
        return match ($type) {
            'integer' => ['type' => 'integer'],
            'decimal', 'money', 'percent' => ['type' => 'number'],
            'boolean' => ['type' => 'boolean'],
            'lookup' => ['type' => 'integer'],
            default => ['type' => 'string'],
        };
    }

    /** @return list<string> */
    public static function sorts(Context $c): array
    {
        $sorts = ['id', 'created_at'];
        if ($c->spec->number !== null) {
            $sorts[] = $c->spec->number['field'];
        }
        foreach ($c->spec->fields as $f) {
            if ($f->sort) {
                $sorts[] = $f->name;
            }
        }

        return $sorts;
    }

    /** @return array<string, mixed> */
    private static function scalar(Field $f, Context $c): array
    {
        return match ($f->type) {
            'integer' => ['type' => 'integer'],
            'decimal' => ['type' => 'string', 'pattern' => '^-?\d+(\.\d+)?$', 'description' => "decimal({$f->precision},{$f->scale}) as a string"],
            'boolean' => ['type' => 'boolean'],
            'date' => ['type' => 'string', 'format' => 'date'],
            'datetime' => ['type' => 'string', 'format' => 'date-time'],
            'email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 255],
            'phone' => ['type' => 'string', 'description' => 'Normalised to +<country><number>'],
            'enum' => ['type' => 'string', 'enum' => array_map('strval', array_keys($f->options))],
            'lookup' => ['type' => $c->lookup($f)['int'] ? 'integer' : 'string', 'description' => 'Options: GET lookups/'.$f->name],
            'region' => ['type' => 'string', 'pattern' => trim(Code::REGION_REGEX[(string) $f->level], '/'), 'description' => "Official {$f->level} code"],
            default => ['type' => 'string', 'maxLength' => $f->maxLength()],
        } + ['title' => $f->label];
    }
}
