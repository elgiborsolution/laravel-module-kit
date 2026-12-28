<?php
use ElgiborSolution\ModuleKit\Generator\Php;
/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$m = $s->model;
?>
<?= "<?php\n" ?>

namespace <?= $c->requestNamespace() ?>;

use <?= $c->modelFqcn() ?>;

/**
 * Replace a <?= Php::comment($s->singular) ?> (PUT): the create rules, unique checks ignore this row, attachments optional.
 * <?= $c->header() ?>

 */
class Update<?= $m ?>Request extends Store<?= $m ?>Request
{
    protected function updating(): bool
    {
        return true;
    }

    protected function ignoreId(): ?int
    {
        $model = $this->route(<?= var_export($s->variable(), true) ?>);

        return $model instanceof <?= $m ?> ? $model->id : null;
    }
}
