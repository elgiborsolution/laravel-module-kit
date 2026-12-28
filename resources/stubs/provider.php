<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ns = $c->namespace.'\\Providers';
$uses = [$c->modelFqcn(), $c->namespace.'\\Policies\\'.$c->policy(), 'Illuminate\\Support\\Facades\\Gate', 'Illuminate\\Support\\ServiceProvider'];
if ($s->workflow !== null) {
    $uses[] = 'Illuminate\\Support\\Facades\\Event';
    $uses[] = 'ESolution\\ApprovalFlow\\ApprovalFlow';
    $uses[] = $c->userModel;
    foreach (array_keys($c->approvalEvents()) as $event) {
        $uses[] = 'ESolution\\ApprovalFlow\\Events\\'.$event;
    }
    if ($c->approvalEvents() !== []) {
        $uses[] = $c->namespace.'\\Listeners\\'.$c->listener();
    }
}
$collections = [];
foreach ($s->attachments as $a) {
    $collections[$c->collection($a->name)] = ['mimes' => $a->mimeTypes(), 'max_size' => $a->maxKb * 1024, 'max_files' => 1];
}
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses($uses, $ns) ?>


/**
 * Wires the <?= Php::comment($s->plural) ?> module: policy, routes<?= $collections !== [] ? ', attachment collection rules' : '' ?><?= $s->workflow !== null ? ', approval-flow type + listeners' : '' ?>. Registered in bootstrap/providers.php.
 * <?= $c->header() ?>

 */
class <?= $c->provider() ?> extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(<?= $s->model ?>::class, <?= $c->policy() ?>::class);

        $this->loadRoutesFrom(base_path(<?= Php::str('routes/'.$s->key().'.php') ?>));
<?php if ($collections !== []): ?>

        // laravel-attachments rules per attachment type (content-sniffed); entries in config/attachments.php win.
        config(['attachments.collections' => (array) config('attachments.collections', []) + <?= Php::block($collections, 8) ?>]);
<?php endif; ?>
<?php if ($s->workflow !== null): ?>

        // approval-flow only loads and writes registered types; a submit for another tenant's row is a 404.
        config(['approval-flow.approvable_types' => (array) config('approval-flow.approvable_types', []) + [
            <?= $s->model ?>::APPROVAL_TYPE => ['model' => <?= $s->model ?>::class, <?= $s->tenant ? "'tenant_column' => 'tenant_id'" : "'tenant_scoped' => false" ?>],
        ]]);

        // Approver names in the approval timeline (one query), unless the app registered its own; after every
        // provider booted, so AppServiceProvider wins whatever the order.
        $this->app->booted(function () {
            // shortcut: approval-flow 2.1 has no getter for this hook, so its static is read; use the getter once it ships one.
            if ((new \ReflectionProperty(ApprovalFlow::class, 'actorNames'))->getValue() === null) {
                ApprovalFlow::resolveActorNamesUsing(fn (array $ids): array => <?= $c->userClass() ?>::query()->whereKey($ids)->pluck('name', 'id')->all());
            }
        });
<?php foreach ($c->approvalEvents() as $event => $method): ?>
        Event::listen(<?= $event ?>::class, [<?= $c->listener() ?>::class, <?= Php::str($method) ?>]);
<?php endforeach; ?>
<?php endif; ?>
    }
}
