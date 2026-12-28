<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ns = $c->namespace.'\\Providers';
$uses = [$c->modelFqcn(), $c->namespace.'\\Policies\\'.$c->policy(), 'Illuminate\\Support\\Facades\\Gate', 'Illuminate\\Support\\ServiceProvider'];
$collections = [];
foreach ($s->attachments as $a) {
    $collections[$c->collection($a->name)] = ['mimes' => $a->mimeTypes(), 'max_size' => $a->maxKb * 1024, 'max_files' => 1];
}
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses($uses, $ns) ?>


/**
 * Wires the <?= Php::comment($s->plural) ?> module: policy, routes<?= $collections !== [] ? ', attachment collection rules' : '' ?>. Registered in bootstrap/providers.php.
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
    }
}
