<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ns = $c->namespace.'\\Http\\Resources';
$m = $s->model;
$v = '$'.$s->variable();
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses([$c->modelFqcn(), 'Illuminate\\Http\\Request', 'Illuminate\\Http\\Resources\\Json\\JsonResource'], $ns) ?>


/**
 * JSON shape of a <?= Php::comment($s->singular) ?>: explicit keys only (new columns are not exposed until added here).
 * <?= $c->header() ?>

 *
 * @property <?= $m ?> $resource
 */
class <?= $c->resourceClass() ?> extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        <?= $v ?> = $this->resource;

        return [
            'id' => <?= $v ?>->id,
<?php if ($s->number !== null): ?>
            <?= Php::str($s->number['field']) ?> => <?= $v ?>-><?= $s->number['field'] ?>,
<?php endif; ?>
<?php foreach ($s->fields as $f): ?>
<?php if ($f->type === 'date'): ?>
            <?= Php::str($f->name) ?> => <?= $v ?>-><?= $f->name ?>?->format('Y-m-d'),
<?php elseif ($f->type === 'datetime'): ?>
            <?= Php::str($f->name) ?> => <?= $v ?>-><?= $f->name ?>?->toIso8601String(),
<?php else: ?>
            <?= Php::str($f->name) ?> => <?= $v ?>-><?= $f->name ?>,
<?php endif; ?>
<?php if ($f->type === 'lookup'): ?>
            <?= Php::str($f->relationKey()) ?> => $this->whenLoaded(<?= Php::str($f->relation()) ?>, fn () => <?= $v ?>-><?= $f->relation() ?> === null ? null : [
                'id' => <?= $v ?>-><?= $f->relation() ?>->getKey(),
                <?= Php::str($f->lookup?->label ?? 'name') ?> => <?= $v ?>-><?= $f->relation() ?>->getAttribute(<?= Php::str($f->lookup?->label ?? 'name') ?>),
            ]),
<?php endif; ?>
<?php endforeach; ?>
<?php if ($s->workflow !== null): ?>
            'approval_status' => <?= $v ?>->approval_status,
<?php endif; ?>
<?php if ($s->lifecycle !== null): ?>
            <?= Php::str($s->lifecycle['field']) ?> => <?= $v ?>-><?= $s->lifecycle['field'] ?>,
            'lifecycle_actions' => <?= $v ?>->allowedTransitions($request->user()),
<?php endif; ?>
<?php if ($s->attachments !== []): ?>
            'attachments' => $this->whenLoaded('attachments', fn () => $this->files()),
<?php endif; ?>
            'created_at' => <?= $v ?>->created_at?->toIso8601String(),
            'updated_at' => <?= $v ?>->updated_at?->toIso8601String(),
        ];
    }
<?php if ($s->attachments !== []): ?>

    /**
     * Attachment metadata per type (download URL: GET .../{id}/attachments/{name}).
     *
     * @return array<string, array{id: string, name: string, mime: string, size: int}|null>
     */
    private function files(): array
    {
        $files = [];
        foreach (<?= Php::arr(array_combine(array_map(fn ($a) => $a->name, $s->attachments), array_map(fn ($a) => $c->collection($a->name), $s->attachments))) ?> as $name => $collection) {
            $file = $this->resource->attachments->firstWhere('collection', $collection);
            $files[$name] = $file === null ? null : [
                'id' => (string) $file->getKey(),
                'name' => (string) $file->original_name,
                'mime' => (string) $file->mime,
                'size' => (int) $file->size,
            ];
        }

        return $files;
    }
<?php endif; ?>
}
