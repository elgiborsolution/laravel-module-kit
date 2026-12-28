<?php
use ElgiborSolution\ModuleKit\Generator\Code;
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$m = $s->model;
$u = $c->userClass();
$ns = 'Tests\\Feature\\Modules';
$uses = array_merge($c->lookupModels(), [$c->modelFqcn(), $c->userModel, $c->testCase, 'Illuminate\\Support\\Facades\\DB', 'Illuminate\\Testing\\TestResponse', 'Symfony\\Component\\HttpFoundation\\Response']);
if ($s->lifecycle !== null) {
    $uses[] = 'ElgiborSolution\\Support\\Http\\ApiResponse';
}
if ($s->attachments !== []) {
    $uses[] = 'ElgiborSolution\\Attachments\\Testing\\AttachmentsFake';
    $uses[] = 'Illuminate\\Http\\UploadedFile';
}
$fillable = array_map(fn ($f) => $f->name, $s->fields);
$required = array_map(fn ($f) => $f->name, $s->fieldsWhere(fn ($f) => $f->required()));
$requiredFiles = array_values(array_filter($s->attachments, fn ($a) => $a->required));
$unique = $s->fieldsWhere(fn ($f) => $f->unique)[0] ?? null;
$search = $s->fieldsWhere(fn ($f) => $f->search)[0] ?? null;
$filter = null;
foreach ($s->fields as $f) {
    if ($f->filter && ($f->type === 'lookup' || $f->type === 'boolean' || ($f->type === 'enum' && count($f->options) >= 2))) {
        $filter = $f;
        break;
    }
}
$sort = Code::sortProbe($s);
$plain = $s->fieldsWhere(fn ($f) => in_array($f->type, ['string', 'text'], true) && $f->extraRules() === [] && ! $f->unique)[0] ?? null;
$tenantLookups = array_values(array_filter($s->lookups(), fn ($f) => $f->lookup?->tenant && $f->lookup->dependsOn === null));
$childLookups = array_values(array_filter($s->lookups(), fn ($f) => $f->lookup?->dependsOn !== null));
$editable = $s->fieldsWhere(fn ($f) => in_array($f->type, ['string', 'text'], true) && $f->extraRules() === [] && ! $f->unique)[0] ?? null;
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses($uses, $ns) ?>


/**
 * <?= Php::comment($s->plural) ?> API: authorization, <?= $s->tenant ? 'tenant isolation, ' : '' ?>validation, mass assignment, list/search/filter/sort,
 * query count<?= $s->exportCsv ? ', export' : '' ?><?= $s->attachments !== [] ? ', attachments' : '' ?>. Uses Tests\TestCase::userWith() / bearer() from laravel-starter.
 * <?= $c->header() ?>

 */
class <?= $m ?>Test extends TestCase
{
    private const URI = <?= Php::str('/api/'.$s->slug()) ?>;
<?php if ($s->attachments !== []): ?>

    private AttachmentsFake $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->files = AttachmentsFake::fake();
    }
<?php endif; ?>

    public function test_guests_get_401(): void
    {
        $this->getJson(self::URI)->assertUnauthorized();
        $this->postJson(self::URI, [])->assertUnauthorized();
    }

    public function test_every_route_needs_its_permission(): void
    {
        $row = <?= $m ?>::factory()->create();
        $nobody = $this->actor([]);
        $this->send($nobody, 'GET', self::URI)->assertForbidden();
        $this->send($nobody, 'POST', self::URI, $this->payload())->assertForbidden();
        $this->send($nobody, 'GET', $this->uri($row))->assertForbidden();
        $this->send($nobody, 'PUT', $this->uri($row), $this->payload())->assertForbidden();
        $this->send($nobody, 'DELETE', $this->uri($row))->assertForbidden();
<?php if ($s->exportCsv): ?>
        $this->send($nobody, 'GET', self::URI.'/export')->assertForbidden();
<?php endif; ?>
<?php if ($s->lookups() !== []): ?>
        $this->send($nobody, 'GET', self::URI.'/lookups/<?= $s->lookups()[0]->name ?>')->assertForbidden();
<?php endif; ?>
<?php foreach ($s->attachments as $a): ?>
        $this->send($nobody, 'GET', $this->uri($row).'/attachments/<?= $a->name ?>')->assertForbidden();
<?php break; endforeach; ?>

        $viewer = $this->actor(['view']);
        $this->send($viewer, 'GET', $this->uri($row))->assertOk();
        $this->send($viewer, 'POST', self::URI, $this->payload())->assertForbidden();
        $this->send($viewer, 'PUT', $this->uri($row), $this->payload())->assertForbidden();
        $this->send($viewer, 'DELETE', $this->uri($row))->assertForbidden();
<?php if ($s->exportCsv): ?>
        $this->send($viewer, 'GET', self::URI.'/export')->assertForbidden();
<?php endif; ?>
        $this->assertSame(1, <?= $m ?>::query()->count());
    }
<?php if ($s->tenant): ?>

    public function test_another_tenants_row_is_not_found(): void
    {
        $row = <?= $m ?>::factory()->create(['tenant_id' => '1']);
        $stranger = $this->actor(['view', 'edit', 'delete'], '2');

        $this->send($stranger, 'GET', $this->uri($row))->assertNotFound();
        $this->send($stranger, 'PUT', $this->uri($row), $this->payload('2'))->assertNotFound();
        $this->send($stranger, 'DELETE', $this->uri($row))->assertNotFound();
<?php foreach ($s->attachments as $a): ?>
        $this->send($stranger, 'GET', $this->uri($row).'/attachments/<?= $a->name ?>')->assertNotFound();
<?php break; endforeach; ?>
        $this->assertSame([], $this->ids($this->send($stranger, 'GET', self::URI)->assertOk()));
        $this->assertModelExists($row);
    }
<?php endif; ?>

    public function test_create_takes_only_validated_input<?= $s->number !== null ? '_and_numbers_the_row' : '' ?>(): void
    {
        $user = $this->actor(['create']);
        $body = $this->payload('1', [
            'id' => 999999,
            'tenant_id' => '2',
            'created_by' => 999999,
<?php if ($s->number !== null): ?>
            <?= Php::str($s->number['field']) ?> => 'FORGED',
<?php endif; ?>
<?php if ($s->workflow !== null): ?>
            'approval_status' => 'approved',
<?php endif; ?>
<?php if ($s->lifecycle !== null): ?>
            <?= Php::str($s->lifecycle['field']) ?> => 'forged',
<?php endif; ?>
        ]);

        $res = $this->send($user, 'POST', self::URI, $body)->assertCreated();

        $row = <?= $m ?>::query()->findOrFail((int) $res->json('data.id'));
        $this->assertNotSame(999999, $row->id);
<?php if ($s->tenant): ?>
        $this->assertSame('1', $row->tenant_id);
<?php endif; ?>
        $this->assertSame($user->getKey(), $row->created_by);
<?php if ($s->number !== null): ?>
        $this->assertMatchesRegularExpression(<?= Php::str(Code::numberRegex($s->number['format'])) ?>, (string) $row-><?= $s->number['field'] ?>);
<?php endif; ?>
<?php if ($s->workflow !== null): ?>
        $this->assertNotSame('approved', $row->approval_status);
<?php endif; ?>
<?php if ($s->lifecycle !== null && $s->workflow === null): ?>
        $this->assertSame(<?= Php::str($s->lifecycle['initial']) ?>, $row-><?= $s->lifecycle['field'] ?>); // started on create
<?php elseif ($s->lifecycle !== null): ?>
        $this->assertNull($row-><?= $s->lifecycle['field'] ?>); // starts on approval
<?php endif; ?>
<?php foreach ($s->fields as $f): ?>
<?php if (in_array($f->type, ['string', 'email', 'enum', 'region'], true)): ?>
        $this->assertSame($body[<?= Php::str($f->name) ?>], $row-><?= $f->name ?>);
<?php endif; ?>
<?php endforeach; ?>
<?php foreach ($s->attachments as $a): ?>
        $this->files->assertStored(<?= Php::str($c->collection($a->name)) ?>);
<?php endforeach; ?>
    }
<?php if ($s->numberOnCreate()): ?>

    public function test_numbers_are_sequential_per_tenant(): void
    {
        $first = $this->send($this->actor(['create']), 'POST', self::URI, $this->payload())->assertCreated()->json(<?= Php::str('data.'.$s->number['field']) ?>);
        $second = $this->send($this->actor(['create']), 'POST', self::URI, $this->payload())->assertCreated()->json(<?= Php::str('data.'.$s->number['field']) ?>);
        $this->assertIsString($first);
        $this->assertIsString($second);
        $this->assertNotSame($first, $second);
<?php if ($s->tenant): ?>
        $other = $this->send($this->actor(['create'], '2'), 'POST', self::URI, $this->payload('2'))->assertCreated()->json(<?= Php::str('data.'.$s->number['field']) ?>);
        $this->assertSame($first, $other); // each tenant has its own series
<?php endif; ?>
    }
<?php endif; ?>

    public function test_invalid_input_is_422(): void
    {
        $user = $this->actor(['create']);
        $this->send($user, 'POST', self::URI, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(<?= Php::arr(array_merge($required, $requiredFiles !== [] ? ['attachments'] : [])) ?>, 'errors');
<?php foreach ($s->fields as $f): ?>
<?php if (in_array($f->type, ['email', 'phone', 'enum', 'date', 'integer', 'decimal', 'region'], true)): ?>
        $this->send($user, 'POST', self::URI, $this->payload('1', [<?= Php::str($f->name) ?> => 'not-valid!']))
            ->assertUnprocessable()->assertJsonValidationErrors([<?= Php::str($f->name) ?>], 'errors');
<?php endif; ?>
<?php endforeach; ?>
        $this->assertSame(0, <?= $m ?>::query()->count());
    }
<?php if ($unique !== null): ?>

    public function test_unique_fields_are_unique<?= $s->tenant ? '_per_tenant' : '' ?>(): void
    {
        $existing = <?= $m ?>::factory()->create();

        $this->send($this->actor(['create']), 'POST', self::URI, $this->payload('1', [<?= Php::str($unique->name) ?> => $existing-><?= $unique->name ?>]))
            ->assertUnprocessable()->assertJsonValidationErrors([<?= Php::str($unique->name) ?>], 'errors');
<?php if ($s->tenant): ?>
        $this->send($this->actor(['create'], '2'), 'POST', self::URI, $this->payload('2', [<?= Php::str($unique->name) ?> => $existing-><?= $unique->name ?>]))
            ->assertCreated();
<?php endif; ?>
<?php if ($editable !== null): ?>

        // Updating a row keeps its own value.
        $this->send($this->actor(['edit']), 'PUT', $this->uri($existing), $this->payload('1', [<?= Php::str($unique->name) ?> => $existing-><?= $unique->name ?>]))
            ->assertOk();
<?php endif; ?>
    }
<?php endif; ?>
<?php if ($tenantLookups !== [] || $childLookups !== []): ?>

    public function test_lookups_must_belong_to_the_tenant_and_parent(): void
    {
        $user = $this->actor(['create']);
<?php foreach ($tenantLookups as $f): ?>
        $foreign = <?= $f->lookup?->shortModel() ?>::factory()->create(['tenant_id' => '2']);
        $this->send($user, 'POST', self::URI, $this->payload('1', [<?= Php::str($f->name) ?> => $foreign->getKey()]))
            ->assertUnprocessable()->assertJsonValidationErrors([<?= Php::str($f->name) ?>], 'errors');
<?php endforeach; ?>
<?php foreach ($childLookups as $f): ?>
<?php $l = $f->lookup; $parentField = $s->field((string) $l?->dependsOn); ?>
        $body = $this->payload();
        $otherParent = <?= $parentField?->lookup?->shortModel() ?>::factory()->create(<?= $parentField?->lookup?->tenant ? "['tenant_id' => '1']" : '' ?>);
        $child = <?= $l?->shortModel() ?>::factory()->create([<?= $l?->tenant ? "'tenant_id' => '1', " : '' ?><?= Php::str((string) $l?->parentColumn) ?> => $otherParent->getKey()]);
        $this->send($user, 'POST', self::URI, array_merge($body, [<?= Php::str($f->name) ?> => $child->getKey()]))
            ->assertUnprocessable()->assertJsonValidationErrors([<?= Php::str($f->name) ?>], 'errors');
<?php endforeach; ?>
        $this->assertSame(0, <?= $m ?>::query()->count());
    }

    public function test_lookup_options_are_scoped(): void
    {
        $user = $this->actor(['create']);
<?php $f = $s->lookups()[0]; $l = $f->lookup; ?>
        $mine = <?= $l?->shortModel() ?>::factory()->create(<?= $l?->tenant ? "['tenant_id' => '1']" : '' ?>);
<?php if ($l?->tenant): ?>
        $theirs = <?= $l->shortModel() ?>::factory()->create(['tenant_id' => '2']);
<?php endif; ?>
<?php if ($l?->dependsOn === null): ?>
        $values = array_column((array) $this->send($user, 'GET', self::URI.'/lookups/<?= $f->name ?>')->assertOk()->json('data'), 'value');
        $this->assertContains($mine->getKey(), $values);
<?php if ($l?->tenant): ?>
        $this->assertNotContains($theirs->getKey(), $values);
<?php endif; ?>
<?php endif; ?>
<?php foreach ($childLookups as $cf): ?>
<?php $cl = $cf->lookup; $parentField = $s->field((string) $cl?->dependsOn); ?>
        $parentA = <?= $parentField?->lookup?->shortModel() ?>::factory()->create(<?= $parentField?->lookup?->tenant ? "['tenant_id' => '1']" : '' ?>);
        $parentB = <?= $parentField?->lookup?->shortModel() ?>::factory()->create(<?= $parentField?->lookup?->tenant ? "['tenant_id' => '1']" : '' ?>);
        $childA = <?= $cl?->shortModel() ?>::factory()->create([<?= $cl?->tenant ? "'tenant_id' => '1', " : '' ?><?= Php::str((string) $cl?->parentColumn) ?> => $parentA->getKey()]);
        $childB = <?= $cl?->shortModel() ?>::factory()->create([<?= $cl?->tenant ? "'tenant_id' => '1', " : '' ?><?= Php::str((string) $cl?->parentColumn) ?> => $parentB->getKey()]);
        $this->send($user, 'GET', self::URI.'/lookups/<?= $cf->name ?>')->assertUnprocessable(); // parent required
        $values = array_column((array) $this->send($user, 'GET', self::URI.'/lookups/<?= $cf->name ?>?parent='.$parentA->getKey())->assertOk()->json('data'), 'value');
        $this->assertSame([$childA->getKey()], $values);
        $this->assertNotContains($childB->getKey(), $values);
<?php endforeach; ?>
        $this->send($user, 'GET', self::URI.'/lookups/unknown')->assertNotFound();
    }
<?php endif; ?>

    public function test_update_and_delete(): void
    {
        $row = <?= $m ?>::factory()->create();
<?php if ($editable !== null): ?>
        $body = $this->payload('1', [<?= Php::str($editable->name) ?> => 'changed value']);
        $this->send($this->actor(['edit']), 'PUT', $this->uri($row), $body)
            ->assertOk()->assertJsonPath(<?= Php::str('data.'.$editable->name) ?>, 'changed value');
        $this->assertSame('changed value', $row->refresh()-><?= $editable->name ?>);
<?php else: ?>
        $this->send($this->actor(['edit']), 'PUT', $this->uri($row), $this->payload())->assertOk();
<?php endif; ?>
<?php if ($s->tenant): ?>
        $this->assertSame('1', $row->refresh()->tenant_id);
<?php endif; ?>
<?php if ($s->lifecycle !== null): ?>

        // The lifecycle column changes only through transition()/startLifecycle(), never by mass update.
        $state = $row->refresh()-><?= $s->lifecycle['field'] ?>;
        $this->send($this->actor(['edit']), 'PUT', $this->uri($row), $this->payload('1', [<?= Php::str($s->lifecycle['field']) ?> => 'forged']))->assertOk();
        $this->assertSame($state, $row->refresh()-><?= $s->lifecycle['field'] ?>);
<?php endif; ?>

        $this->send($this->actor(['delete']), 'DELETE', $this->uri($row))->assertOk();
        $this->assertModelMissing($row);
    }

<?php if ($s->lifecycle !== null): ?>
<?php
$lc = $s->lifecycle;
$tr = array_values(array_filter($lc['transitions'], fn ($t) => in_array($lc['initial'], $t['from'], true)))[0] ?? null;
?>
<?php if ($tr !== null): ?>
<?php $perm = Illuminate\Support\Str::snake($tr['action']); $body = Php::arr(['action' => $tr['action'], 'reason' => 'Test reason']); ?>
    public function test_lifecycle_actions_follow_permission_state_and_reason(): void
    {
        $row = <?= $m ?>::factory()->create(); // in the initial state "<?= $lc['initial'] ?>"
        $uri = $this->uri($row).'/transitions';

        $this->assertErrorCode($this->send($this->actor(['view']), 'POST', $uri, <?= $body ?>)->assertForbidden(), 'LIFECYCLE_FORBIDDEN');
        $user = $this->actor(['view', <?= Php::str($perm) ?>]);
        $this->assertContains(<?= Php::str($tr['action']) ?>, (array) $this->send($user, 'GET', $this->uri($row))->assertOk()->json('data.lifecycle_actions'));
<?php if ($tr['reason_required']): ?>
        $this->assertErrorCode($this->send($user, 'POST', $uri, ['action' => <?= Php::str($tr['action']) ?>])->assertUnprocessable(), 'LIFECYCLE_REASON_REQUIRED');
<?php endif; ?>
        $this->send($user, 'POST', $uri, ['action' => 'NoSuchAction'])->assertUnprocessable()->assertJsonValidationErrors(['action'], 'errors');
<?php if ($s->tenant): ?>
        $this->send($this->actor(['view', <?= Php::str($perm) ?>], '2'), 'POST', $uri, <?= $body ?>)->assertNotFound();
<?php endif; ?>

        $this->send($user, 'POST', $uri, <?= $body ?>)->assertOk()->assertJsonPath(<?= Php::str('data.'.$lc['field']) ?>, <?= Php::str($tr['to']) ?>);
        $this->assertSame(<?= Php::str($tr['to']) ?>, $row->refresh()-><?= $lc['field'] ?>);
        $this->assertErrorCode($this->send($user, 'POST', $uri, <?= $body ?>)->assertUnprocessable(), 'LIFECYCLE_TRANSITION_NOT_ALLOWED');

        $history = (array) $this->send($user, 'GET', $uri)->assertOk()->json('data');
        $this->assertCount(1, $history);
        $this->assertSame([<?= Php::str($tr['action']) ?>, <?= Php::str($lc['initial']) ?>, <?= Php::str($tr['to']) ?>, 'Test reason'], [$history[0]['action'], $history[0]['from'], $history[0]['to'], $history[0]['reason']]);
    }

<?php endif; ?>
<?php endif; ?>
    public function test_list_is_scoped_searchable_filterable_and_sortable(): void
    {
        $user = $this->actor(['view']);
        $a = <?= $m ?>::factory()->create(<?= $filter !== null && $filter->type === 'enum' ? '['.Php::str($filter->name).' => '.Php::str((string) array_keys($filter->options)[0]).']' : ($filter !== null && $filter->type === 'boolean' ? '['.Php::str($filter->name).' => true]' : '') ?>);
        $b = <?= $m ?>::factory()->create(<?= $filter !== null && $filter->type === 'enum' ? '['.Php::str($filter->name).' => '.Php::str((string) array_keys($filter->options)[1]).']' : ($filter !== null && $filter->type === 'boolean' ? '['.Php::str($filter->name).' => false]' : '') ?>);
<?php if ($s->tenant): ?>
        $other = <?= $m ?>::factory()->create(['tenant_id' => '2']);
<?php endif; ?>

        $res = $this->send($user, 'GET', self::URI)->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->ids($res));
<?php if ($search !== null): ?>

        $this->assertStringNotContainsString((string) $a-><?= $search->name ?>, (string) $b-><?= $search->name ?>);
        $found = $this->ids($this->send($user, 'GET', self::URI.'?'.http_build_query(['search' => $a-><?= $search->name ?>]))->assertOk());
        $this->assertContains($a->id, $found);
        $this->assertNotContains($b->id, $found);
<?php endif; ?>
<?php if ($filter !== null): ?>

        $filtered = $this->ids($this->send($user, 'GET', self::URI.'?'.http_build_query(['filter' => [<?= Php::str($filter->name) ?> => <?= $filter->type === 'boolean' ? '1' : '$a->'.$filter->name ?>]]))->assertOk());
        $this->assertContains($a->id, $filtered);
        $this->assertNotContains($b->id, $filtered);
<?php endif; ?>
<?php if ($sort !== null): ?>
<?php [$lo, $hi] = Code::sortValues($sort); ?>

        $a->forceFill([<?= Php::str($sort->name) ?> => <?= Php::str($lo) ?>])->save();
        $b->forceFill([<?= Php::str($sort->name) ?> => <?= Php::str($hi) ?>])->save();
        $this->assertSame([$a->id, $b->id], $this->ids($this->send($user, 'GET', self::URI.'?sort=<?= $sort->name ?>&direction=asc')->assertOk()));
        $this->assertSame([$b->id, $a->id], $this->ids($this->send($user, 'GET', self::URI.'?sort=<?= $sort->name ?>&direction=desc')->assertOk()));
<?php endif; ?>

        $this->send($user, 'GET', self::URI.'?sort=password')->assertUnprocessable();
        $this->send($user, 'GET', self::URI.'?filter[password]=x')->assertUnprocessable();
        $this->send($user, 'GET', self::URI.'?per_page=1000')->assertUnprocessable();
    }

    public function test_list_query_count_does_not_grow_with_rows(): void
    {
        $user = $this->actor(['view']);
        <?= $m ?>::factory()->count(2)->create();
        $this->send($user, 'GET', self::URI)->assertOk(); // warm caches (token, role permissions)

        $few = $this->countQueries(fn () => $this->send($user, 'GET', self::URI.'?per_page=100')->assertOk()->assertJsonCount(2, 'data'));
        <?= $m ?>::factory()->count(6)->create();
        $many = $this->countQueries(fn () => $this->send($user, 'GET', self::URI.'?per_page=100')->assertOk()->assertJsonCount(8, 'data'));

        $this->assertSame($few, $many, 'list queries grow with rows (N+1)');
    }
<?php if ($s->exportCsv): ?>

    public function test_export_streams_csv_of_the_tenant(): void
    {
        $user = $this->actor(['export']);
        $row = <?= $m ?>::factory()->create(<?= $plain !== null ? '['.Php::str($plain->name).' => \'=HYPERLINK("x")\']' : '' ?>);
<?php if ($s->tenant): ?>
        <?= $m ?>::factory()->create(['tenant_id' => '2']);
<?php endif; ?>

        $res = $this->send($user, 'GET', self::URI.'/export')->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $res->headers->get('Content-Type'));
        $lines = array_values(array_filter(explode("\n", (string) $res->streamedContent())));
        $this->assertCount(2, $lines); // header + the tenant's one row
<?php if ($plain !== null): ?>
        $this->assertStringContainsString('\'=HYPERLINK', $lines[1]); // formula neutralised
<?php endif; ?>
    }
<?php endif; ?>
<?php if ($s->attachments !== []): ?>

    public function test_attachments_download_through_the_record_policy(): void
    {
        $res = $this->send($this->actor(['create']), 'POST', self::URI, $this->payload())->assertCreated();
        $row = <?= $m ?>::query()->findOrFail((int) $res->json('data.id'));
<?php $a = $s->attachments[0]; ?>
        $res->assertJsonPath(<?= Php::str('data.attachments.'.$a->name.'.name') ?>, fn ($name) => is_string($name) && $name !== '');

        $viewer = $this->actor(['view']);
        $url = $this->send($viewer, 'GET', $this->uri($row).'/attachments/<?= $a->name ?>')->assertOk()->json('data.url');
        $this->assertIsString($url);
        $this->send($this->actor([]), 'GET', $url)->assertForbidden();
<?php if ($s->tenant): ?>
        $this->send($this->actor(['view'], '2'), 'GET', $url)->assertNotFound();
<?php endif; ?>
        $this->send($viewer, 'GET', $url)->assertOk();

        // Replacing a file on update keeps one file per type.
        $this->send($this->actor(['edit']), 'PUT', $this->uri($row), $this->payload('1', ['attachments' => [<?= Php::str($a->name) ?> => <?= Code::fakeUpload($a) ?>]]))->assertOk();
        $this->assertCount(1, $row->attachments(<?= Php::str($c->collection($a->name)) ?>)->get());
    }
<?php endif; ?>

    /** @param  list<string>  $actions  keys of config('<?= $s->key() ?>.permissions') */
    private function actor(array $actions, string $tenant = '1'): <?= $u ?>

    {
        return $this->userWith(array_map(fn (string $a): string => (string) config(<?= Php::str($s->key().'.permissions.') ?>.$a), $actions), ['tenant_id' => $tenant]);
    }

    /**
     * Valid request body (lookup rows created in $tenant), plus $overrides.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(string $tenant = '1', array $overrides = []): array
    {
        $raw = <?= $m ?>::factory()->raw(<?= $s->tenant ? "['tenant_id' => \$tenant]" : '' ?>);
        $body = array_intersect_key($raw, array_flip(<?= Php::arr($fillable) ?>));
<?php if ($s->attachments !== []): ?>
        $body['attachments'] = [
<?php foreach ($s->attachments as $a): ?>
            <?= Php::str($a->name) ?> => <?= Code::fakeUpload($a) ?>,
<?php endforeach; ?>
        ];
<?php endif; ?>

        return array_merge($body, $overrides);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function send(<?= $u ?> $user, string $method, string $uri, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $headers = $this->bearer($user);

        return match ($method) {
            // multipart, so files travel; PUT through method spoofing
            'POST' => $this->post($uri, $data, $headers),
            'PUT' => $this->post($uri, $data + ['_method' => 'PUT'], $headers),
            default => $this->json($method, $uri, $data, $headers),
        };
    }

    private function uri(<?= $m ?> $row): string
    {
        return self::URI.'/'.$row->id;
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<int>
     */
    private function ids(TestResponse $response): array
    {
        return array_map('intval', array_column((array) $response->json('data'), 'id'));
    }

<?php if ($s->lifecycle !== null): ?>
    /**
     * Domain error code: in the body only when the app enables the ApiResponse envelope (ELGIBOR_RESPONSE_ENVELOPE).
     *
     * @param  TestResponse<Response>  $response
     */
    private function assertErrorCode(TestResponse $response, string $code): void
    {
        if (ApiResponse::enabled()) {
            $response->assertJsonPath('code', $code);
        }
    }

<?php endif; ?>
    private function countQueries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
