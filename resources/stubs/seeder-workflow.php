<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ns = 'Database\\Seeders';
$wf = (array) $s->workflow;
$uses = [$c->modelFqcn(), 'ESolution\\ApprovalFlow\\Models\\ApprovalWorkflow', 'ESolution\\ApprovalFlow\\Models\\ApprovalWorkflowStep',
    'Illuminate\\Database\\Seeder', 'Illuminate\\Support\\Facades\\DB', 'Illuminate\\Support\\Str'];
$labels = [];
foreach ($s->fields as $f) {
    $labels[$f->name] = $f->label;
}
foreach ($s->attachments as $a) {
    $labels[$a->name] = $a->label;
}
$steps = [];
foreach ($wf['stages'] as $stage) {
    $options = ['key' => $stage['key'], 'label' => $stage['label'], 'permission' => $s->permission($stage['permission'])];
    if ($stage['checklist'] !== []) {
        $options['checklist'] = array_map(fn (string $item) => ['key' => $item, 'label' => $labels[$item] ?? $item, 'required' => true], $stage['checklist']);
    }
    foreach (['allow_return', 'reason_required_on_reject', 'reason_required_on_return'] as $flag) {
        if ($stage[$flag]) {
            $options[$flag] = true;
        }
    }
    $steps[] = ['name' => $stage['label'], 'resolver_key' => $stage['approvers'], 'options' => $options];
}
if ($s->provisionUser !== null) {
    $uses[] = 'ElgiborSolution\\Authentication\\Models\\Role';
}
$workflowOptions = $wf['max_resubmits'] !== null ? ['max_resubmits' => $wf['max_resubmits']] : [];
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses($uses, $ns) ?>


/**
 * <?= $s->provisionUser !== null ? 'The provisioned user\'s role, and the a' : 'A' ?>pproval workflow of <?= Php::comment($s->plural) ?> for every tenant (tenant_id null; a tenant overrides it with an active
 * workflow of the same slug). Idempotent: an existing workflow with the slug, in any status, is left alone, so
 * changes made through /api/approval-admin survive re-seeding.
 * <?= $c->header() ?>

 */
class <?= $c->seeder() ?> extends Seeder
{
    /** Stages in order: step name, approver resolver, approval-flow step options. */
    public const STEPS = <?= Php::block($steps, 4) ?>;

    public function run(): void
    {
<?php if ($s->provisionUser !== null): ?>
        // The role on_approved.provision_user gives the new user (UserProvisioner refuses an unknown role).
<?php foreach ($s->provisionUser['roles'] as $role): ?>
        Role::query()->firstOrCreate(['role_name' => <?= Php::str($role) ?>], ['is_active' => true]);
<?php endforeach; ?>

<?php endif; ?>
        if (ApprovalWorkflow::query()->whereNull('tenant_id')->where('slug', <?= $s->model ?>::APPROVAL_MODULE)->exists()) {
            return;
        }

        DB::transaction(function () {
            $workflow = ApprovalWorkflow::forceCreate([
                'id' => (string) Str::uuid(),
                'tenant_id' => null,
                'slug' => <?= $s->model ?>::APPROVAL_MODULE,
                'name' => <?= Php::str($s->plural) ?>,
                'status' => 'active',
                'rejection_target' => 'draft',
                'options' => <?= Php::arr($workflowOptions) ?>,
            ]);
            foreach (self::STEPS as $i => $step) {
                ApprovalWorkflowStep::forceCreate([
                    'id' => (string) Str::uuid(),
                    'workflow_id' => $workflow->id,
                    'order' => $i + 1,
                    'name' => $step['name'],
                    'resolver_key' => $step['resolver_key'],
                    'approval_type' => 'any',
                    'options' => $step['options'],
                ]);
            }
        });
    }
}
