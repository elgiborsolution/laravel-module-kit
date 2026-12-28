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
