<?php
use ElgiborSolution\ModuleKit\Generator\Code;
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$uses = array_merge($c->lookupModels(), [$c->modelFqcn(), 'Illuminate\\Database\\Eloquent\\Factories\\Factory']);
?>
<?= "<?php\n" ?>

namespace Database\Factories;

<?= Context::uses($uses, 'Database\\Factories') ?>


/**
 * Valid <?= Php::comment($s->singular) ?> rows for tests and seeders. Lookup rows are created through their own factories.
 * <?= $c->header() ?>

 *
 * @extends Factory<<?= $s->model ?>>
 */
class <?= $c->factory() ?> extends Factory
{
    protected $model = <?= $s->model ?>::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
<?php if ($s->tenant): ?>
            'tenant_id' => '1',
<?php endif; ?>
<?php foreach ($s->fields as $f): ?>
            <?= Php::str($f->name) ?> => <?= Code::fake($f, $c) ?>,
<?php endforeach; ?>
<?php if ($s->lifecycle !== null): ?>
            <?= Php::str($s->lifecycle['field']) ?> => <?= Php::str($s->lifecycle['initial']) ?>,
<?php endif; ?>
        ];
    }
}
