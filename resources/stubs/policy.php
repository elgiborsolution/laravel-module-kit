<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ns = $c->namespace.'\\Policies';
$m = $s->model;
$v = '$'.$s->variable();
$u = $c->userClass();
$uses = [$c->modelFqcn(), $c->userModel];
if ($s->tenant) {
    $uses[] = 'ElgiborSolution\\Support\\Tenancy\\TenantResolver';
}
$record = fn (string $action) => $s->tenant ? "\$this->allowed(\$user, '{$action}') && \$this->sameTenant(\$user, {$v})" : "\$this->allowed(\$user, '{$action}')";
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses($uses, $ns) ?>


/**
 * Who may do what with <?= Php::comment($s->plural) ?>: the permission named in config('<?= $s->key() ?>.permissions')<?php if ($s->tenant): ?> and, for a row, the
 * same tenant (TenantResolver::allows: the user's own tenant or one the elgibor.tenant-access Gate allows).
<?php else: ?>.
 * tenant: false: rows are shared by every tenant.
<?php endif; ?>
 * Method names are not 3-segment abilities, so laravel-authentication's Gate::before never short-circuits them.
 * `view` also decides attachment downloads (the app's attachments.view Gate calls it).
 * <?= $c->header() ?>

 */
class <?= $c->policy() ?>

{
    public function viewAny(<?= $u ?> $user): bool
    {
        return $this->allowed($user, 'view');
    }

    public function view(<?= $u ?> $user, <?= $m ?> <?= $v ?>): bool
    {
        return <?= $record('view') ?>;
    }

    public function create(<?= $u ?> $user): bool
    {
        return $this->allowed($user, 'create');
    }

    public function update(<?= $u ?> $user, <?= $m ?> <?= $v ?>): bool
    {
        return <?= $record('edit') ?>;
    }

    public function delete(<?= $u ?> $user, <?= $m ?> <?= $v ?>): bool
    {
        return <?= $record('delete') ?>;
    }
<?php if ($s->exportCsv): ?>

    public function export(<?= $u ?> $user): bool
    {
        return $this->allowed($user, 'export');
    }
<?php endif; ?>
<?php if ($s->lookups() !== []): ?>

    /** Lookup options feed the list filters and the form. */
    public function lookup(<?= $u ?> $user): bool
    {
        return $this->allowed($user, 'view') || $this->allowed($user, 'create') || $this->allowed($user, 'edit');
    }
<?php endif; ?>

    private function allowed(<?= $u ?> $user, string $action): bool
    {
        return $user->can((string) config(<?= Php::str($s->key().'.permissions.') ?>.$action));
    }
<?php if ($s->tenant): ?>

    private function sameTenant(<?= $u ?> $user, <?= $m ?> <?= $v ?>): bool
    {
        return <?= $v ?>->tenant_id !== '' && app(TenantResolver::class)->allows($user, <?= $v ?>->tenant_id);
    }
<?php endif; ?>
}
