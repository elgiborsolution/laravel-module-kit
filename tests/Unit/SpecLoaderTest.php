<?php

namespace ElgiborSolution\ModuleKit\Tests\Unit;

use ElgiborSolution\ModuleKit\Spec\SpecException;
use ElgiborSolution\ModuleKit\Spec\SpecLoader;
use ElgiborSolution\ModuleKit\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

class SpecLoaderTest extends TestCase
{
    public function test_the_brief_example_loads_with_defaults_applied(): void
    {
        $spec = (new SpecLoader)->load(self::spec('salesman.yaml'));

        $this->assertSame(['DataSales', 'Salesmen', 'Salesman', 'salesmen'], [$spec->module, $spec->resource, $spec->model, $spec->table]);
        $this->assertTrue($spec->tenant);
        $this->assertSame(['field' => 'code', 'format' => 'SLS/{YEAR}/{SEQ:5}', 'on' => 'create'], $spec->number);
        $this->assertCount(10, $spec->fields);
        $this->assertSame('subdistrict', $spec->field('ktp_village')?->level);
        $this->assertSame('company_id', $spec->field('branch_id')?->lookup?->parentColumn);
        $this->assertSame(['L' => 'Laki-laki', 'P' => 'Perempuan'], $spec->field('gender')?->options);
        $this->assertSame(['image/jpeg', 'image/png', 'application/pdf'], $spec->attachments[0]->mimeTypes());
        $this->assertSame(['active', 'idle', 'resigned'], $spec->lifecycle['states'] ?? null);
        $this->assertSame('salesmen_approved', $spec->notifications['approved']['template']);
        $this->assertSame(['key' => 'team.salesmen', 'parent' => 'team', 'label' => 'Pendaftaran Salesman', 'icon' => 'user-plus', 'order' => null], $spec->menu);
        $this->assertSame([
            'view' => 'DataSales.Salesmen.View', 'create' => 'DataSales.Salesmen.Create', 'edit' => 'DataSales.Salesmen.Edit',
            'delete' => 'DataSales.Salesmen.Delete', 'export' => 'DataSales.Salesmen.Export',
            'approve_hrd' => 'DataSales.Salesmen.ApproveHrd', 'approve_admin' => 'DataSales.Salesmen.ApproveAdmin',
            'idle' => 'DataSales.Salesmen.Idle', 'activate' => 'DataSales.Salesmen.Activate', 'resign' => 'DataSales.Salesmen.Resign',
        ], $spec->permissions());
    }

    public function test_json_specs_and_numeric_enum_keys_work(): void
    {
        $data = Yaml::parseFile(self::spec('product.yaml'));
        $data['fields'][] = ['name' => 'grade', 'type' => 'enum', 'options' => [0 => 'Zero', 1 => 'One']];
        $spec = (new SpecLoader(checkClasses: false))->parse((string) json_encode($data), 'product.json');

        $this->assertFalse($spec->tenant);
        $this->assertSame(['0' => 'Zero', '1' => 'One'], $spec->field('grade')?->options);
    }

    /** @return iterable<string, array{0: callable(array<string, mixed>): array<string, mixed>, 1: string}> */
    public static function invalidSpecs(): iterable
    {
        yield 'unknown type' => [fn ($d) => self::set($d, 'fields.0.type', 'money'), 'fields[0].type'];
        yield 'unknown key' => [fn ($d) => self::set($d, 'fields.1.colour', 'red'), 'fields[1]'];
        yield 'bad module case' => [fn ($d) => self::set($d, 'module', 'data_sales'), 'module'];
        yield 'missing fields' => [fn ($d) => self::unset($d, 'fields'), 'fields'];
        yield 'version 2' => [fn ($d) => self::set($d, 'version', 2), 'version'];
        yield 'enum without options' => [fn ($d) => self::unset($d, 'fields.5.options'), 'fields[5]'];
        yield 'pipe in a rule' => [fn ($d) => self::set($d, 'fields.0.rules', ['required|email']), 'fields[0].rules[0]'];
        yield 'duplicate field' => [fn ($d) => self::set($d, 'fields.1.name', 'nik'), "fields[1].name: duplicate field 'nik'"];
        yield 'reserved name' => [fn ($d) => self::set($d, 'fields.1.name', 'tenant_id'), "fields[1].name: 'tenant_id' is reserved"];
        yield 'unique rule' => [fn ($d) => self::set($d, 'fields.0.rules', ['required', 'unique:salesmen,nik']), "fields[0].rules[1]: 'unique' is not allowed"];
        yield 'exists rule' => [fn ($d) => self::set($d, 'fields.0.rules', ['exists:users,id']), "fields[0].rules[0]: 'exists' is not allowed"];
        yield 'length on a date' => [fn ($d) => self::set($d, 'fields.4.length', 10), 'fields[4].length: only allowed for type string'];
        yield 'unknown parent' => [fn ($d) => self::set($d, 'fields.7.lookup.depends_on', 'division_id'), "fields[7].lookup.depends_on: 'division_id' is not a lookup field"];
        yield 'lookup class missing' => [fn ($d) => self::set($d, 'fields.6.lookup.model', 'App\\Models\\Nope'), 'fields[6].lookup.model: class App\\Models\\Nope not found'];
        yield 'lookup without _id' => [fn ($d) => self::set($d, 'fields.6.name', 'company'), 'fields[6].name: lookup fields end with _id'];
        yield 'search on a date' => [fn ($d) => self::set($d, 'fields.4.search', true), 'fields[4].search: only for'];
        yield 'number without SEQ' => [fn ($d) => self::set($d, 'number.format', 'SLS/{YEAR}'), 'number.format: needs exactly one {SEQ}'];
        yield 'number unknown token' => [fn ($d) => self::set($d, 'number.format', 'SLS/{branch}/{SEQ}'), 'number.format'];
        yield 'number field listed' => [fn ($d) => self::set($d, 'number.field', 'nik'), "number.field: 'nik' is generated"];
        yield 'checklist item unknown' => [fn ($d) => self::set($d, 'workflow.stages.0.checklist', ['ktp', 'npwp']), "workflow.stages[0].checklist[1]: 'npwp' is neither"];
        yield 'stage permission clash' => [fn ($d) => self::set($d, 'workflow.stages.1.permission', 'Edit'), "workflow.stages[1].permission: 'Edit' is already used"];
        yield 'lifecycle action clash' => [fn ($d) => self::set($d, 'lifecycle.transitions.0.action', 'ApproveHrd'), "lifecycle.transitions[0].action: 'ApproveHrd' is already used"];
        yield 'unreachable state' => [fn ($d) => self::set($d, 'lifecycle.transitions.1.from', ['suspended']), "lifecycle: state 'suspended' is never reached"];
        yield 'provision privileged column' => [fn ($d) => self::set($d, 'on_approved.provision_user.password', 'name'), "on_approved.provision_user.password: 'password' is a privileged user column"];
        yield 'provision two factor column' => [fn ($d) => self::set($d, 'on_approved.provision_user.two_factor_secret', 'name'), "on_approved.provision_user.two_factor_secret: 'two_factor_secret' is a privileged user column"];
        yield 'provision column name' => [fn ($d) => self::set($d, 'on_approved.provision_user', ['Bad-Col' => 'name', 'roles' => ['Salesman']]), 'on_approved.provision_user'];
        yield 'provision match not mapped' => [fn ($d) => self::set($d, 'on_approved.provision_user.match', 'username'), "on_approved.provision_user.match: 'username' is not mapped"];
        yield 'provision force_link without match' => [fn ($d) => self::set($d, 'on_approved.provision_user.force_link', true), 'on_approved.provision_user.force_link: needs match'];
        yield 'provision activation channel' => [fn ($d) => self::set($d, 'on_approved.provision_user.activation_channels', ['database']), 'on_approved.provision_user.activation_channels[0]'];
        yield 'framework table' => [fn ($d) => self::set($d, 'table', 'jobs'), "table: 'jobs' is reserved"];
        yield 'package table prefix' => [fn ($d) => self::set($d, 'table', 'approval_items'), "table: 'approval_items' is reserved"];
        yield 'config name' => [fn ($d) => self::set($d, 'table', 'auth'), "table: 'auth' is reserved"];
        yield 'framework class' => [fn ($d) => self::set($d, 'model', 'Role'), "model: 'Role' is reserved"];
        yield 'workflow type pattern' => [fn ($d) => self::set($d, 'workflow.type', 'Sales_Agent'), 'workflow.type'];
        yield 'provision unknown field' => [fn ($d) => self::set($d, 'on_approved.provision_user.phone_number', 'nip'), "on_approved.provision_user.phone_number: 'nip' is not a field"];
        yield 'notification without workflow' => [fn ($d) => self::unset(self::unset(self::unset($d, 'workflow'), 'on_approved'), 'number'), 'notifications.submitted: needs a workflow'];
        yield 'approvers on approved' => [fn ($d) => self::set($d, 'notifications.approved.to', 'approvers'), 'notifications.approved.to: approvers are notified only on submitted'];
        yield 'bad channel' => [fn ($d) => self::set($d, 'notifications.approved.channels', ['sms']), 'notifications.approved.channels[0]'];
    }

    /** @dataProvider invalidSpecs */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSpecs')]
    public function test_invalid_specs_fail_with_the_path(callable $mutate, string $expected): void
    {
        $data = $mutate(Yaml::parseFile(self::spec('salesman.yaml')));
        try {
            (new SpecLoader)->parse(Yaml::dump($data, 8), 'salesman.yaml');
            $this->fail('spec accepted');
        } catch (SpecException $e) {
            $this->assertStringContainsString($expected, implode("\n", $e->errors()));
        }
    }

    public function test_unreadable_and_malformed_files(): void
    {
        $loader = new SpecLoader;
        foreach (['missing.yaml' => 'file not found', 'bad.yaml' => 'invalid YAML', 'list.yaml' => '(root): must be a mapping'] as $file => $error) {
            try {
                match ($file) {
                    'missing.yaml' => $loader->load('/nonexistent/missing.yaml'),
                    'bad.yaml' => $loader->parse("version: 1\n  fields: [", $file),
                    default => $loader->parse('just a string', $file),
                };
                $this->fail("{$file} accepted");
            } catch (SpecException $e) {
                $this->assertStringContainsString($error, $e->getMessage());
            }
        }
    }

    public function test_yaml_tags_and_objects_are_refused(): void
    {
        $this->expectException(SpecException::class);
        (new SpecLoader)->parse("version: !php/object 'O:8:\"stdClass\":0:{}'\n", 'evil.yaml');
    }

    /** @param  array<string, mixed>  $d @return array<string, mixed> */
    private static function set(array $d, string $path, mixed $value): array
    {
        $ref = &$d;
        foreach (explode('.', $path) as $key) {
            $ref = &$ref[$key];
        }
        $ref = $value;

        return $d;
    }

    /** @param  array<string, mixed>  $d @return array<string, mixed> */
    private static function unset(array $d, string $path): array
    {
        $keys = explode('.', $path);
        $last = array_pop($keys);
        $ref = &$d;
        foreach ($keys as $key) {
            $ref = &$ref[$key];
        }
        unset($ref[$last]);

        return $d;
    }
}
