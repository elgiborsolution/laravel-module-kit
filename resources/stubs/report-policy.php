<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ns = $c->namespace.'\\Policies';
$u = $c->userClass();
$r = $s->report;
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses([$c->userModel], $ns) ?>


/**
 * Who may read the <?= Php::comment($s->plural) ?> report: the permissions in config('<?= $s->key() ?>.permissions'). Registered as
 * Gate abilities "<?= $s->key() ?>.*" (not as the source model's policy, which stays the app's own).
 * <?= $c->header() ?>

 */
class <?= $c->policy() ?>

{
    /** List, detail and lookups. */
    public function viewAny(<?= $u ?> $user): bool
    {
        return $this->allowed($user, 'view');
    }
<?php if ($r?->self !== null): ?>

    /** Every row, not only the user's own (scope.self). */
    public function viewAll(<?= $u ?> $user): bool
    {
        return $this->allowed($user, <?= Php::str(Illuminate\Support\Str::snake($r->self['permission'])) ?>);
    }
<?php endif; ?>
<?php if ($s->exportCsv): ?>

    public function export(<?= $u ?> $user): bool
    {
        return $this->allowed($user, 'export');
    }
<?php endif; ?>

    private function allowed(<?= $u ?> $user, string $action): bool
    {
        return $user->can((string) config(<?= Php::str($s->key().'.permissions.') ?>.$action));
    }
}
