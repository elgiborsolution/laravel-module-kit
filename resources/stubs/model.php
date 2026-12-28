<?php
use ElgiborSolution\ModuleKit\Generator\Code;
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ns = $c->namespace.'\\Models';
$uses = array_merge($c->lookupModels(), [
    'Database\\Factories\\'.$c->factory(),
    'Illuminate\\Database\\Eloquent\\Factories\\HasFactory',
    'Illuminate\\Database\\Eloquent\\Model',
]);
if ($s->lookups() !== []) {
    $uses[] = 'Illuminate\\Database\\Eloquent\\Relations\\BelongsTo';
}
if ($s->attachments !== []) {
    $uses[] = 'ElgiborSolution\\Attachments\\Concerns\\HasAttachments';
}
if ($s->tenant) {
    $uses[] = 'ElgiborSolution\\Support\\Tenancy\\TenantResolver';
    $uses[] = 'Illuminate\\Auth\\Access\\AuthorizationException';
    $uses[] = 'Illuminate\\Database\\Eloquent\\Builder';
}
if ($s->lifecycle !== null) {
    $uses[] = 'ElgiborSolution\\Support\\Lifecycle\\HasLifecycle';
    $uses[] = 'ElgiborSolution\\Support\\Lifecycle\\Lifecycle';
}
if ($s->workflow !== null) {
    $uses[] = 'ESolution\\ApprovalFlow\\Traits\\HasApprovalFlow';
}
$traits = array_merge($s->workflow !== null ? ['HasApprovalFlow'] : [], $s->attachments !== [] ? ['HasAttachments'] : [], ['HasFactory'], $s->lifecycle !== null ? ['HasLifecycle'] : []);
$lifecycleBlock = null;
if ($s->lifecycle !== null) {
    $lifecycleBlock = ['field' => $s->lifecycle['field'], 'initial' => $s->lifecycle['initial'], 'transitions' => array_map(
        fn ($t) => ['action' => $t['action'], 'from' => $t['from'], 'to' => $t['to'], 'reason_required' => $t['reason_required']],
        $s->lifecycle['transitions'],
    )];
}
$casts = [];
foreach ($s->fields as $f) {
    if (Code::cast($f) !== null) {
        $casts[$f->name] = Code::cast($f);
    }
}
if ($s->workflow !== null) {
    $casts['approved_at'] = 'datetime';
}
$casts['created_by'] = 'integer';
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses($uses, $ns) ?>


/**
 * <?= Php::comment($s->singular) ?> (table <?= $s->table ?>).
 * <?= $c->header() ?>

 *
 * @property int $id
<?php if ($s->tenant): ?>
 * @property string $tenant_id
<?php endif; ?>
<?php if ($s->number !== null): ?>
 * @property string|null $<?= $s->number['field'] ?>

<?php endif; ?>
<?php foreach ($s->fields as $f): ?>
 * @property <?= Code::docType($f, $c) ?> $<?= $f->name ?>

<?php endforeach; ?>
<?php if ($s->workflow !== null): ?>
 * @property string $approval_status
 * @property \Illuminate\Support\Carbon|null $approved_at
<?php endif; ?>
<?php if ($s->lifecycle !== null): ?>
 * @property string|null $<?= $s->lifecycle['field'] ?>

<?php endif; ?>
 * @property int|null $created_by
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
<?php foreach ($s->lookups() as $f): ?>
 * @property-read <?= $f->lookup?->shortModel() ?>|null $<?= $f->relation() ?>

<?php endforeach; ?>
 */
class <?= $s->model ?> extends Model
{
    /** @use HasFactory<<?= $c->factory() ?>> */
    use <?= implode(', ', $traits) ?>;

<?php foreach ($s->fields as $f): ?>
<?php if ($f->type === 'enum'): ?>
    /** Stored value => label of <?= $f->name ?>. */
    public const <?= Code::optionsConst($f) ?> = <?= Php::arr($f->options) ?>;

<?php endif; ?>
<?php endforeach; ?>
<?php if ($s->workflow !== null): ?>
    /** approval-flow module (workflow slug) and approvable_types alias, e.g. GET /api/approval/subjects/<?= $s->alias() ?>/{id}. */
    public const APPROVAL_MODULE = <?= Php::str($s->key()) ?>;

    public const APPROVAL_TYPE = <?= Php::str($s->alias()) ?>;

<?php endif; ?>
<?php if ($s->lifecycle !== null): ?>
    /** Lifecycle states of <?= $s->lifecycle['field'] ?>. */
    public const STATES = <?= Php::arr($s->lifecycle['states']) ?>;

<?php endif; ?>
    protected $table = <?= Php::str($s->table) ?>;
<?php $booleans = $s->fieldsWhere(fn ($f) => $f->type === 'boolean'); ?>
<?php if ($booleans !== []): ?>

    /** @var array<string, mixed> Same defaults as the columns, so a new model serializes them before refresh(). */
    protected $attributes = <?= Php::arr(array_fill_keys(array_map(fn ($f) => $f->name, $booleans), false)) ?>;
<?php endif; ?>

    /**
     * Columns a validated request may write. tenant_id, <?= $s->number !== null ? $s->number['field'].', ' : '' ?><?= $s->workflow !== null ? 'approval_status, approved_at, ' : '' ?><?= $s->lifecycle !== null ? $s->lifecycle['field'].', ' : '' ?>created_by are set by code only.
     *
     * @var list<string>
     */
    protected $fillable = <?= Php::arr(array_map(fn ($f) => $f->name, $s->fields)) ?>;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return <?= Php::block($casts, 8) ?>;
    }
<?php foreach ($s->lookups() as $f): ?>

    /** @return BelongsTo<<?= $f->lookup?->shortModel() ?>, $this> */
    public function <?= $f->relation() ?>(): BelongsTo
    {
        return $this->belongsTo(<?= $f->lookup?->shortModel() ?>::class, <?= Php::str($f->name) ?>, <?= Php::str($c->lookup($f)['key']) ?>);
    }
<?php endforeach; ?>
<?php if ($lifecycleBlock !== null): ?>

    /**
     * Status lifecycle (laravel-support HasLifecycle): each action needs <?= $s->module ?>.<?= $s->resource ?>.<Action>; transitions lock
     * the row, write elgibor_lifecycle_history and dispatch LifecycleTransitioned after commit.
     */
    public function lifecycle(): Lifecycle
    {
        return Lifecycle::fromArray(<?= Php::block($lifecycleBlock, 8) ?>, <?= Php::str($s->module.'.'.$s->resource) ?>);
    }
<?php endif; ?>
<?php if ($s->tenant): ?>

    /**
     * Rows of one tenant.
     *
     * @param  Builder<self>  $query
     */
    public function scopeForTenant(Builder $query, string $tenant): void
    {
        $query->where($this->qualifyColumn('tenant_id'), $tenant);
    }

    /** Tenant of the current request or runAs() block (TenantResolver); 403 without one. */
    public static function currentTenant(): string
    {
        $tenant = app(TenantResolver::class)->current();
        if ($tenant === null || $tenant === '') {
            throw new AuthorizationException('No tenant.');
        }

        return $tenant;
    }

    /**
     * Route binding only finds rows of the current tenant: another tenant's id is a 404.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return self::query()->forTenant(self::currentTenant())->where($field ?? $this->getRouteKeyName(), $value)->first();
    }
<?php endif; ?>
}
