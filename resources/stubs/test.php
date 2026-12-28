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
$wf = $s->workflow;
$events = $c->approvalEvents();
$superiorStage = $wf !== null && in_array('requester_superior', array_column($wf['stages'], 'approvers'), true);
if ($wf !== null) {
    array_push($uses, 'ESolution\\ApprovalFlow\\ApprovalFlow', 'ESolution\\ApprovalFlow\\Models\\ApprovalInstance',
        'ESolution\\ApprovalFlow\\Models\\ApprovalTask', 'Database\\Seeders\\'.$c->seeder());
    if ($s->notifications !== []) {
        $uses[] = 'Illuminate\\Support\\Facades\\Notification';
        foreach (array_keys($s->notifications) as $event) {
            $uses[] = $c->namespace.'\\Notifications\\'.$m.'\\'.$m.ucfirst($event);
        }
    }
    if ($s->provisionUser !== null) {
        $uses[] = 'ElgiborSolution\\Authentication\\Testing\\UserProvisionerFake';
        $uses[] = 'ElgiborSolution\\Authentication\\Facades\\UserProvisioner';
        $uses[] = 'ElgiborSolution\\Authentication\\Models\\Role';
    }
    if (isset($events['ApprovalCompleted'])) {
        $uses[] = 'ESolution\\ApprovalFlow\\Events\\ApprovalCompleted';
        $uses[] = $c->namespace.'\\Listeners\\'.$c->listener();
    }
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
<?php endif; ?>
<?php if ($superiorStage): ?>

    /** Returned by the requester_superior resolver registered in setUp(). */
    private ?<?= $u ?> $superior = null;
<?php endif; ?>
<?php if ($s->attachments !== [] || $wf !== null): ?>

    protected function setUp(): void
    {
        parent::setUp();
<?php if ($s->attachments !== []): ?>
        $this->files = AttachmentsFake::fake();
<?php endif; ?>
<?php if ($wf !== null): ?>
        // Approval events reach the listener right after commit (production: outbox worker or this same setting).
        config(['approval-flow.events.sync' => true]);
        $this->seed(<?= $c->seeder() ?>::class);
<?php if ($superiorStage): ?>
        ApprovalFlow::resolveSuperiorUsing(fn (): mixed => $this->superior?->getKey());
<?php endif; ?>
<?php if ($s->notifications !== []): ?>
        Notification::fake();
<?php endif; ?>
<?php endif; ?>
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
<?php if ($wf !== null): ?>
        $this->send($nobody, 'POST', $this->uri($row).'/submit')->assertForbidden();
<?php endif; ?>
<?php if ($s->lifecycle !== null): ?>
        $this->send($nobody, 'POST', $this->uri($row).'/transitions', ['action' => <?= Php::str($s->lifecycle['transitions'][0]['action']) ?>, 'reason' => 'x'])->assertForbidden();
        $this->send($nobody, 'GET', $this->uri($row).'/transitions')->assertForbidden();
<?php endif; ?>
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
<?php if ($wf !== null): ?>
        $this->send($stranger, 'POST', $this->uri($row).'/submit')->assertNotFound();
<?php endif; ?>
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
        $this->assertSame([], $this->ids($this->send($user, 'GET', self::URI.'?search=%25')->assertOk())); // % is literal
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
        $csv = fopen('php://memory', 'r+');
        $this->assertIsResource($csv);
        fwrite($csv, (string) $res->streamedContent());
        rewind($csv);
        $rows = [];
        while (($cells = fgetcsv($csv, null, ',', '"', '')) !== false) {
            $rows[] = $cells;
        }
        $this->assertCount(2, $rows); // header + the tenant's one row
<?php if ($plain !== null): ?>
        $column = array_search(<?= Php::str($plain->label) ?>, $rows[0], true);
        $this->assertIsInt($column);
        $this->assertSame('\'=HYPERLINK("x")', $rows[1][$column]); // formula neutralised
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
<?php if ($wf !== null && $wf['submit_on_create']): ?>
        $row->forceFill(['approval_status' => 'draft'])->saveQuietly(); // edits are refused while awaiting approval
<?php endif; ?>
        $this->send($this->actor(['edit']), 'PUT', $this->uri($row), $this->payload('1', ['attachments' => [<?= Php::str($a->name) ?> => <?= Code::fakeUpload($a) ?>]]))->assertOk();
        $this->assertCount(1, $row->attachments(<?= Php::str($c->collection($a->name)) ?>)->get());
    }
<?php endif; ?>

<?php if ($wf !== null): ?>
<?php
$stages = $wf['stages'];
$perm = fn (array $stage): string => Illuminate\Support\Str::snake($stage['permission']);
$checklist = fn (array $stage): string => Php::arr(array_fill_keys($stage['checklist'], ['valid' => true]));
$first = $stages[0];
$onApproved = $s->number !== null && ! $s->numberOnCreate();
$n = $s->notifications;
?>
    public function test_<?= $wf['submit_on_create'] ? 'create_submits_the_row' : 'submit_sends_the_row' ?>_for_approval(): void
    {
        $approvers = $this->approvers();
<?php if ($s->tenant && $first['approvers'] === 'permission'): ?>
        $foreign = $this->actor([<?= Php::str($perm($first)) ?>], '2'); // same permission, another tenant
<?php endif; ?>
        $requester = $this->actor(['create', 'edit']);
<?php if ($wf['submit_on_create']): ?>
        $res = $this->send($requester, 'POST', self::URI, $this->payload())->assertCreated()->assertJsonPath('data.approval_status', 'pending_approval');
        $row = <?= $m ?>::query()->findOrFail((int) $res->json('data.id'));
<?php else: ?>
        $res = $this->send($requester, 'POST', self::URI, $this->payload())->assertCreated()->assertJsonPath('data.approval_status', 'draft');
        $row = <?= $m ?>::query()->findOrFail((int) $res->json('data.id'));
        $this->send($requester, 'POST', $this->uri($row).'/submit')->assertOk()->assertJsonPath('data.approval_status', 'pending_approval');
<?php endif; ?>

        $this->task($row, $approvers[0]); // the first stage's approver has the task
<?php if ($s->tenant && $first['approvers'] === 'permission'): ?>
        $this->assertFalse(ApprovalTask::query()->where('assignee_id', (string) $foreign->getKey())->exists());
<?php endif; ?>
<?php if ($s->lifecycle !== null): ?>
        $this->assertNull($row-><?= $s->lifecycle['field'] ?>); // starts on approval
<?php endif; ?>
<?php if ($onApproved): ?>
        $this->assertNull($row-><?= $s->number['field'] ?>); // numbered on approval
<?php endif; ?>
<?php if (isset($n['submitted'])): ?>
        Notification::assertSentTo($approvers[0], <?= $m ?>Submitted::class);
<?php endif; ?>
        $this->send($requester, 'POST', $this->uri($row).'/submit')->assertStatus(409); // one open request per row

        // Timeline under the registered approvable type (workflow.type).
        $timeline = '/api/approval/subjects/'.<?= $m ?>::APPROVAL_TYPE.'/'.$row->id;
        $this->app['auth']->forgetGuards();
        $this->getJson($timeline, $this->bearer($requester))->assertOk()
            ->assertJsonPath('data.subject.type', <?= $m ?>::APPROVAL_TYPE)
            ->assertJsonPath('data.instance.submitted_by.name', $requester->name) // actor names (module provider)
            ->assertJsonPath('data.steps.0.approvers.0.name', $approvers[0]->name);
<?php if ($s->tenant): ?>
        $this->app['auth']->forgetGuards();
        $this->getJson($timeline, $this->bearer($this->actor(['view'], '2')))->assertNotFound();
<?php endif; ?>
    }

    public function test_the_apps_own_actor_names_resolver_wins(): void
    {
        ApprovalFlow::resolveActorNamesUsing($own = fn (array $ids): array => array_fill_keys($ids, 'From the app'));
        try {
            // Booting the module provider again (the app is booted: its booted() callback runs at once) keeps the app's resolver.
            (new \<?= $c->namespace ?>\Providers\<?= $c->provider() ?>($this->app))->boot();
            $this->assertSame($own, ApprovalFlow::actorNamesResolver());
        } finally {
            ApprovalFlow::resolveActorNamesUsing(null); // the next app boot registers the module default again
        }
    }

    public function test_approval_runs_every_stage_in_order(): void
    {
<?php if ($s->provisionUser !== null): ?>
        $provisioner = UserProvisionerFake::fake();
<?php endif; ?>
        $approvers = $this->approvers();
        $requester = $this->actor(['create', 'edit']);
        $row = $this->created($requester);

<?php if ($first['checklist'] !== []): ?>
        $task = $this->task($row, $approvers[0]);
        $this->approval($approvers[0], $task->instance_id.'/approve', ['task_id' => $task->id])->assertUnprocessable(); // checklist required
<?php endif; ?>
        $this->approveAll($row, $approvers);

        $row->refresh();
        $this->assertSame('approved', $row->approval_status);
<?php if ($s->lifecycle !== null): ?>
        $this->assertSame(<?= Php::str($s->lifecycle['initial']) ?>, $row-><?= $s->lifecycle['field'] ?>);
<?php endif; ?>
<?php if ($onApproved): ?>
        $this->assertMatchesRegularExpression(<?= Php::str(Code::numberRegex($s->number['format'])) ?>, (string) $row-><?= $s->number['field'] ?>);
<?php endif; ?>
<?php if ($s->provisionUser !== null): ?>
        $provisioner->assertProvisionedFor($row);
<?php endif; ?>
<?php if (isset($n['approved'])): ?>
        Notification::assertSentTo($requester, <?= $m ?>Approved::class);
<?php endif; ?>
        $this->send($requester, 'PUT', $this->uri($row), $this->payload())->assertStatus(409); // approved rows are final
        $this->send($this->actor(['delete']), 'DELETE', $this->uri($row))->assertStatus(409);
    }
<?php if ($s->provisionUser !== null): ?>
<?php $pu = $s->provisionUser; ?>

    public function test_approval_provisions_a_user_account_pending_activation(): void
    {
        // The role comes from <?= $c->seeder() ?> (setUp).
        $approvers = $this->approvers();
        $row = $this->created($this->actor(['create', 'edit']));

        $this->approveAll($row, $approvers); // the real UserProvisioner

        $user = UserProvisioner::userFor($row->refresh());
        $this->assertInstanceOf(<?= $u ?>::class, $user);
        $this->assertTrue(UserProvisioner::isPending($user));
<?php foreach ($pu['columns'] as $column => $source): ?>
        $this->assertSame((string) $row-><?= $source ?>, (string) $user->getAttribute(<?= Php::str($column) ?>));
<?php endforeach; ?>
<?php if ($s->tenant): ?>
        $this->assertSame($row->tenant_id, (string) $user->getAttribute('tenant_id'));
<?php endif; ?>
    }


    public function test_a_missing_role_still_completes_the_approval(): void
    {
        Role::query()->whereIn('role_name', <?= Php::arr($pu['roles']) ?>)->delete(); // e.g. renamed after seeding
        $approvers = $this->approvers();
        $requester = $this->actor(['create', 'edit']);
        $row = $this->created($requester);

        $this->approveAll($row, $approvers);

        $row->refresh();
        $this->assertSame('approved', $row->approval_status);
<?php if ($s->lifecycle !== null): ?>
        $this->assertSame(<?= Php::str($s->lifecycle['initial']) ?>, $row-><?= $s->lifecycle['field'] ?>);
<?php endif; ?>
        $this->assertNull(UserProvisioner::userFor($row));
<?php if (isset($n['approved'])): ?>
        Notification::assertSentTo($requester, <?= $m ?>Approved::class, fn (<?= $m ?>Approved $n): bool => str_contains((string) $n->reason, 'does not exist'));
<?php endif; ?>
    }
<?php if (isset($pu['columns']['email'])): ?>

    public function test_a_refused_user_account_still_completes_the_approval(): void
    {
        $approvers = $this->approvers();
        $requester = $this->actor(['create', 'edit']);
        $row = $this->created($requester);
        <?= $u ?>::factory()->create(['email' => $row-><?= $pu['columns']['email'] ?>, 'tenant_id' => '1']); // the identifier is taken: 409

        $this->approveAll($row, $approvers);

        $row->refresh();
        $this->assertSame('approved', $row->approval_status);
<?php if ($s->lifecycle !== null): ?>
        $this->assertSame(<?= Php::str($s->lifecycle['initial']) ?>, $row-><?= $s->lifecycle['field'] ?>);
<?php endif; ?>
        $this->assertNull(UserProvisioner::userFor($row));
<?php if (isset($n['approved'])): ?>
        Notification::assertSentTo($requester, <?= $m ?>Approved::class, fn (<?= $m ?>Approved $n): bool => str_starts_with((string) $n->reason, 'User account not created'));
<?php endif; ?>
    }
<?php endif; ?>
<?php endif; ?>

    public function test_rejection_<?= $first['reason_required_on_reject'] ? 'needs_a_reason_and_' : '' ?>allows_a_new_submit(): void
    {
        $approvers = $this->approvers();
        $requester = $this->actor(['create', 'edit']);
        $row = $this->created($requester);
        $task = $this->task($row, $approvers[0]);

<?php if ($first['reason_required_on_reject']): ?>
        $this->approval($approvers[0], $task->instance_id.'/reject', ['task_id' => $task->id])->assertUnprocessable();
<?php endif; ?>
        $this->approval($approvers[0], $task->instance_id.'/reject', ['task_id' => $task->id, 'reason' => 'Data does not match'])->assertOk();
        $this->assertSame('rejected', $row->refresh()->approval_status);
<?php if (isset($n['rejected'])): ?>
        Notification::assertSentTo($requester, <?= $m ?>Rejected::class, fn (<?= $m ?>Rejected $n): bool => $n->reason === 'Data does not match');
<?php endif; ?>

        $this->send($requester, 'PUT', $this->uri($row), $this->payload())->assertOk();
        $this->send($requester, 'POST', $this->uri($row).'/submit')->assertOk()->assertJsonPath('data.approval_status', 'pending_approval');
        $this->task($row, $approvers[0]); // a new request starts at the first stage
    }
<?php if ($first['allow_return']): ?>

    public function test_return_for_revision_then_resubmit(): void
    {
        $approvers = $this->approvers();
        $requester = $this->actor(['create', 'edit']);
        $row = $this->created($requester);
        $task = $this->task($row, $approvers[0]);

<?php if ($first['reason_required_on_return']): ?>
        $this->approval($approvers[0], $task->instance_id.'/return', ['task_id' => $task->id])->assertUnprocessable();
<?php endif; ?>
        $this->approval($approvers[0], $task->instance_id.'/return', ['task_id' => $task->id, 'reason' => 'Photo is blurred'])->assertOk();
        $this->assertSame('returned', $row->refresh()->approval_status);
<?php if (isset($n['returned'])): ?>
        Notification::assertSentTo($requester, <?= $m ?>Returned::class, fn (<?= $m ?>Returned $n): bool => $n->reason === 'Photo is blurred');
<?php endif; ?>

        $this->send($requester, 'PUT', $this->uri($row), $this->payload())->assertOk(); // the requester fixes the row
        $this->send($requester, 'POST', $this->uri($row).'/submit')->assertStatus(409); // a returned request is resubmitted
        $this->approval($requester, $task->instance_id.'/resubmit')->assertOk();
        $this->assertSame('pending_approval', $row->refresh()->approval_status);
        $this->task($row, $approvers[0]);
    }
<?php endif; ?>

    public function test_rows_awaiting_approval_cannot_be_changed_or_deleted(): void
    {
        $this->approvers();
        $requester = $this->actor(['create', 'edit', 'delete']);
        $row = $this->created($requester);

        $this->send($requester, 'PUT', $this->uri($row), $this->payload())->assertStatus(409);
        $this->send($requester, 'DELETE', $this->uri($row))->assertStatus(409);
        $this->assertModelExists($row);
    }
<?php if (isset($events['ApprovalCompleted']) && ($onApproved || $s->lifecycle !== null)): ?>

    public function test_completed_event_is_applied_once<?= $s->tenant ? '_and_only_in_its_tenant' : '' ?>(): void
    {
<?php if ($s->provisionUser !== null): ?>
        UserProvisionerFake::fake();
<?php endif; ?>
        $requester = $this->actor([]);
        $row = <?= $m ?>::factory()->create(['approval_status' => 'approved', 'created_by' => $requester->id<?= $s->lifecycle !== null ? ', '.Php::str($s->lifecycle['field']).' => null' : '' ?>]);
        $listener = app(<?= $c->listener() ?>::class);
        $event = fn (?string $tenant): ApprovalCompleted => new ApprovalCompleted('instance-1', $row->getMorphClass(), (string) $row->id, 'approved', null, $tenant);
<?php if ($s->tenant): ?>

        $listener->completed($event('2')); // another tenant's event never touches the row
<?php if ($s->lifecycle !== null): ?>
        $this->assertNull($row->refresh()-><?= $s->lifecycle['field'] ?>);
<?php endif; ?>
<?php if ($onApproved): ?>
        $this->assertNull($row->refresh()-><?= $s->number['field'] ?>);
<?php endif; ?>
<?php endif; ?>

        $listener->completed($event(<?= $s->tenant ? "'1'" : 'null' ?>));
<?php if ($onApproved): ?>
        $number = $row->refresh()-><?= $s->number['field'] ?>;
<?php endif; ?>
        $listener->completed($event(<?= $s->tenant ? "'1'" : 'null' ?>)); // redelivered (outbox: at least once)
        $row->refresh();
<?php if ($s->lifecycle !== null): ?>
        $this->assertSame(<?= Php::str($s->lifecycle['initial']) ?>, $row-><?= $s->lifecycle['field'] ?>);
        $this->assertSame(1, $row->lifecycleHistory()->count());
<?php endif; ?>
<?php if ($onApproved): ?>
        $this->assertNotNull($number);
        $this->assertSame($number, $row-><?= $s->number['field'] ?>);
<?php endif; ?>
<?php if (isset($n['approved'])): ?>
        Notification::assertSentToTimes($requester, <?= $m ?>Approved::class, 1);
<?php endif; ?>
    }
<?php endif; ?>

    /**
     * One approver per stage, in stage order (holders of the stage permission; requester_superior stages: $this->superior).
     *
     * @return array{<?= implode(', ', array_fill(0, count($stages), $u)) ?>}
     */
    private function approvers(): array
    {
<?php
$superiorPerms = [];
foreach ($stages as $stage) {
    if ($stage['approvers'] === 'requester_superior') {
        $superiorPerms[] = $perm($stage);
    }
}
?>
<?php if ($superiorPerms !== []): ?>
        $superior = $this->superior = $this->actor(<?= Php::arr(array_values(array_unique($superiorPerms))) ?>);
<?php endif; ?>
<?php foreach ($stages as $i => $stage): ?>
<?php if ($stage['approvers'] !== 'requester_superior'): ?>
        $stage<?= $i ?> = $this->actor([<?= Php::str($perm($stage)) ?>]);
<?php endif; ?>
<?php endforeach; ?>

        return [<?= implode(', ', array_map(fn ($i) => $stages[$i]['approvers'] === 'requester_superior' ? '$superior' : '$stage'.$i, array_keys($stages))) ?>];
    }

    /** A row created (and submitted) by $requester through the API. */
    private function created(<?= $u ?> $requester): <?= $m ?>

    {
        $id = (int) $this->send($requester, 'POST', self::URI, $this->payload())->assertCreated()->json('data.id');
<?php if (! $wf['submit_on_create']): ?>
        $this->send($requester, 'POST', self::URI.'/'.$id.'/submit')->assertOk();
<?php endif; ?>

        return <?= $m ?>::query()->findOrFail($id);
    }

    /** The approver's pending task on the row's open request. */
    private function task(<?= $m ?> $row, <?= $u ?> $approver): ApprovalTask
    {
        $instance = ApprovalInstance::query()->where('approvable_type', $row->getMorphClass())->where('approvable_id', (string) $row->id)
            ->whereIn('state', ['pending', 'returned'])->firstOrFail();
        $task = ApprovalTask::query()->where('instance_id', $instance->id)->where('assignee_type', 'user')
            ->where('assignee_id', (string) $approver->getKey())->where('state', 'pending')->first();
        $this->assertInstanceOf(ApprovalTask::class, $task, 'the approver has no pending task');

        return $task;
    }

    /**
     * Every stage approves in order (required checklist items valid).
     *
     * @param  array{<?= implode(', ', array_fill(0, count($stages), $u)) ?>}  $approvers
     */
    private function approveAll(<?= $m ?> $row, array $approvers): void
    {
<?php foreach ($stages as $i => $stage): ?>
        $task = $this->task($row, $approvers[<?= $i ?>]);
        $this->approval($approvers[<?= $i ?>], $task->instance_id.'/approve', ['task_id' => $task->id<?= $stage['checklist'] !== [] ? ", 'checklist' => ".$checklist($stage) : '' ?>])->assertOk();
<?php endforeach; ?>
    }

    /**
     * POST /api/approval/{path} as $user (JSON: checklist values are booleans).
     *
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function approval(<?= $u ?> $user, string $path, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->json('POST', '/api/approval/'.$path, $body, $this->bearer($user));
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
