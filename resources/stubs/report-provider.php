<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ns = $c->namespace.'\\Providers';
$abilities = ['viewAny'];
if ($s->report?->self !== null) {
    $abilities[] = 'viewAll';
}
if ($s->exportCsv) {
    $abilities[] = 'export';
}
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses([$c->namespace.'\\Policies\\'.$c->policy(), 'Illuminate\\Support\\Facades\\Gate', 'Illuminate\\Support\\ServiceProvider'], $ns) ?>


/**
 * Wires the <?= Php::comment($s->plural) ?> report: Gate abilities and routes. Registered in bootstrap/providers.php.
 * <?= $c->header() ?>

 */
class <?= $c->provider() ?> extends ServiceProvider
{
    public function boot(): void
    {
<?php foreach ($abilities as $a): ?>
        Gate::define(<?= Php::str($s->key().'.'.$a) ?>, [<?= $c->policy() ?>::class, <?= Php::str($a) ?>]);
<?php endforeach; ?>

        $this->loadRoutesFrom(base_path(<?= Php::str('routes/'.$s->key().'.php') ?>));
    }
}
