<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ns = $c->namespace.'\\Listeners';
$m = $s->model;
$v = '$'.$s->variable();
$u = $c->userClass();
$events = $c->approvalEvents();
$n = $s->notifications;
$uses = [$c->modelFqcn(), $c->userModel, 'ESolution\\ApprovalFlow\\Events\\ApprovalEvent', 'Illuminate\\Support\\Facades\\Notification'];
foreach (array_unique(array_keys($events)) as $event) {
    $uses[] = 'ESolution\\ApprovalFlow\\Events\\'.$event;
}
foreach (array_keys($n) as $event) {
    $uses[] = $c->namespace.'\\Notifications\\'.$m.'\\'.$m.ucfirst($event);
}
$completed = isset($events['ApprovalCompleted']);
$numberOnApproved = $s->number !== null && ! $s->numberOnCreate();
if ($completed && ($numberOnApproved || $s->lifecycle !== null || $s->provisionUser !== null)) {
    $uses[] = 'Illuminate\\Support\\Facades\\DB';
}
if ($completed && $numberOnApproved) {
    $uses[] = 'ElgiborSolution\\Support\\Numbering\\Sequence';
}
if ($completed && $s->lifecycle !== null) {
    $uses[] = 'ElgiborSolution\\Support\\Lifecycle\\Lifecycle';
}
if ($completed && $s->provisionUser !== null) {
    $uses[] = 'ElgiborSolution\\Authentication\\Facades\\UserProvisioner';
    $uses[] = 'ElgiborSolution\\Authentication\\Provisioning\\UserProvisioningException';
}
if ($completed && isset($n['approved'])) {
    $uses[] = 'Illuminate\\Support\\Facades\\Cache';
}
if (isset($events['ApprovalSubmitted'])) {
    $uses[] = 'ESolution\\ApprovalFlow\\Models\\ApprovalTask';
}
$provision = null;
if ($s->provisionUser !== null) {
    $p = $s->provisionUser;
    $provision = $p['columns'] + array_filter([
        'roles' => $p['roles'],
        'activation_channels' => $p['activation_channels'] !== [] ? $p['activation_channels'] : null,
        'match' => $p['match'], 'force_link' => $p['force_link'] ? true : null,
    ], fn ($value) => $value !== null);
}
$stateWork = $completed && ($numberOnApproved || $s->lifecycle !== null || $provision !== null);
$tenantArg = $s->tenant ? "{$v}->tenant_id" : "''";
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses($uses, $ns) ?>


/**
 * approval-flow events of <?= Php::comment($s->plural) ?> (registered in <?= $c->provider() ?>). Events arrive at least once (outbox, inside
 * the row's tenant), so every step is idempotent. Only rows of this model<?= $s->tenant ? ' and of the event\'s tenant' : '' ?> are touched.
 * <?= $c->header() ?>

 */
class <?= $c->listener() ?>

{
<?php if ($provision !== null): ?>
    /** on_approved.provision_user: users column => <?= $m ?> attribute, plus role and activation channels. */
    public const PROVISION_USER = <?= Php::block($provision, 4) ?>;

<?php endif; ?>
<?php if (isset($events['ApprovalSubmitted'])): ?>
    /** Tell the approvers of the current stage (pending tasks) that a request waits for them. */
    public function notifyApprovers(ApprovalSubmitted|ApprovalStepAdvanced|ApprovalResubmitted $event): void
    {
        if (($<?= $s->variable() ?> = $this->subject($event)) === null) {
            return;
        }
        $ids = ApprovalTask::query()->where('instance_id', $event->instanceId)->where('state', 'pending')
            ->where('assignee_type', 'user')->pluck('assignee_id')->all();
        if ($ids !== []) {
            Notification::send(<?= $u ?>::query()->whereKey($ids)->get(), new <?= $m ?>Submitted(<?= $v ?>->id, $this->reference(<?= $v ?>), <?= $s->tenant ? "{$v}->tenant_id" : 'null' ?>));
        }
    }

<?php endif; ?>
<?php if ($completed): ?>
    /** Every stage approved<?= $s->lifecycle !== null ? ': start the lifecycle' : '' ?><?= $numberOnApproved ? ', assign the number' : '' ?><?= $provision !== null ? ', provision the user' : '' ?><?= isset($n['approved']) ? ', tell the requester' : '' ?>. */
    public function completed(ApprovalCompleted $event): void
    {
<?php if ($provision !== null): ?>
        $provisioning = null; // why the user account was not created, if it was not
<?php endif; ?>
<?php if ($stateWork): ?>
        // One short transaction; the row lock serialises a redelivered event, and each step checks it is not done yet.
        <?= $v ?> = DB::transaction(function () use ($event<?= $provision !== null ? ', &$provisioning' : '' ?>) {
            <?= $v ?> = $this->subject($event, true);
            if (<?= $v ?> === null) {
                return null;
            }
<?php if ($s->lifecycle !== null): ?>
            if (<?= $v ?>-><?= $s->lifecycle['field'] ?> === null) {
                Lifecycle::asSystem(fn () => <?= $v ?>->startLifecycle()); // trusted code: no actor permission check
            }
<?php endif; ?>
<?php if ($provision !== null): ?>
            try {
                // Savepoint: a refusal (409, e.g. the identifier is taken) undoes only the provisioning; idempotent per <?= $m ?>.
                DB::transaction(fn () => UserProvisioner::provisionFor(<?= $v ?>, self::PROVISION_USER<?= $s->tenant ? ", {$v}->tenant_id" : '' ?>));
            } catch (UserProvisioningException $e) {
                report($e);
                $provisioning = $e->getMessage();
            }
<?php endif; ?>
<?php if ($numberOnApproved): ?>
            if (<?= $v ?>-><?= $s->number['field'] ?> === null) {
                // Last, so the Sequence counter row stays locked only until the commit right after it.
                <?= $v ?>-><?= $s->number['field'] ?> = Sequence::next(<?= Php::str($s->number['format']) ?>, tenant: <?= $tenantArg ?>);
                <?= $v ?>->save();
            }
<?php endif; ?>

            return <?= $v ?>;
        }, 3);
<?php else: ?>
        <?= $v ?> = $this->subject($event);
<?php endif; ?>
<?php if (isset($n['approved'])): ?>
        // Once per request, whatever the redeliveries.
        if (<?= $v ?> !== null && Cache::add(<?= Php::str($s->key().':approved:') ?>.$event->instanceId, true, now()->addDays(7))) {
            $this->notifyRequester($event, <?= $v ?>, new <?= $m ?>Approved(<?= $v ?>->id, $this->reference(<?= $v ?>), <?= $s->tenant ? "{$v}->tenant_id" : 'null' ?><?= $provision !== null ? ", \$provisioning === null ? null : 'User account not created: '.\$provisioning" : '' ?>));
        }
<?php endif; ?>
    }

<?php endif; ?>
<?php foreach (['ApprovalRejected' => 'rejected', 'ApprovalReturned' => 'returned'] as $class => $method): ?>
<?php if (isset($events[$class])): ?>
    /** A stage <?= $method ?> the request: tell the requester, with the reason. */
    public function <?= $method ?>(<?= $class ?> $event): void
    {
        if (($<?= $s->variable() ?> = $this->subject($event)) !== null) {
            $this->notifyRequester($event, <?= $v ?>, new <?= $m.ucfirst($method) ?>(<?= $v ?>->id, $this->reference(<?= $v ?>), <?= $s->tenant ? "{$v}->tenant_id" : 'null' ?>, $event->reason));
        }
    }

<?php endif; ?>
<?php endforeach; ?>
    /** The event's <?= $m ?><?= $s->tenant ? ' within the event\'s tenant' : '' ?>; null for other approvable types. */
    private function subject(ApprovalEvent $event, bool $lock = false): ?<?= $m ?>

    {
        if ($event->approvableType !== (new <?= $m ?>)->getMorphClass() || ! ctype_digit($event->approvableId)) {
            return null;
        }

        return <?= $m ?>::query()<?= $s->tenant ? '->forTenant((string) $event->tenantId)' : '' ?>->whereKey((int) $event->approvableId)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }
<?php if (array_intersect(['approved', 'rejected', 'returned'], array_keys($n)) !== []): ?>

    /** The user who submitted (2.1 action events name them; otherwise the creator, who submits on create). */
    private function notifyRequester(ApprovalEvent $event, <?= $m ?> <?= $v ?>, object $notification): void
    {
        $id = $event->requesterType === 'user' && $event->requesterId !== null ? $event->requesterId : <?= $v ?>->created_by;
        if ($id !== null) {
            Notification::send(<?= $u ?>::query()->whereKey($id)->get(), $notification);
        }
    }
<?php endif; ?>
<?php if ($n !== []): ?>

    private function reference(<?= $m ?> <?= $v ?>): string
    {
        return <?= $s->number !== null ? "{$v}->{$s->number['field']} ?? " : '' ?>'#'.<?= $v ?>->id;
    }
<?php endif; ?>
}
