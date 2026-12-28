<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$b = $c->base();
$ns = $c->namespace.'\\Http\\Requests\\'.$b;
$params = $s->report?->period['type'] === 'month' ? ['period', 'page', 'per_page'] : ['from', 'to', 'page', 'per_page'];
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

/**
 * <?= Php::comment($s->plural) ?> detail of one row: period and page only (anything else is a 422).
 * <?= $c->header() ?>

 */
class Detail<?= $b ?>Request extends Index<?= $b ?>Request
{
    protected const PARAMS = <?= Php::arr($params) ?>;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return array_intersect_key(parent::rules(), array_flip(self::PARAMS));
    }
}
