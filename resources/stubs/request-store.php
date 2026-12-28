<?php
use ElgiborSolution\ModuleKit\Generator\Code;
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ns = $c->requestNamespace();
$m = $s->model;
$phones = array_map(fn ($f) => $f->name, $s->fieldsWhere(fn ($f) => $f->type === 'phone'));
$regions = $s->fieldsWhere(fn ($f) => $f->type === 'region');
$parents = [];
foreach ($s->lookups() as $f) {
    if ($f->lookup?->dependsOn !== null) {
        $parents[$f->lookup->dependsOn] = true;
    }
}
$intParents = $parents !== [] && $c->lookup($s->field((string) array_key_first($parents)) ?? $s->fields[0])['int'];
$uses = array_merge($c->lookupModels(), [$c->modelFqcn(), 'Illuminate\\Foundation\\Http\\FormRequest']);
if ($s->fieldsWhere(fn ($f) => $f->unique || in_array($f->type, ['enum', 'lookup'], true)) !== []) {
    $uses[] = 'Illuminate\\Validation\\Rule';
}
if ($regions !== [] && $c->features['region_rule']) {
    $uses[] = 'ElgiborSolution\\Support\\Validation\\IndonesianRegionCode';
}
$requiredOnCreate = array_filter($s->attachments, fn ($a) => $a->required) !== [];
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses($uses, $ns) ?>


/**
 * Create a <?= Php::comment($s->singular) ?>. Only validated keys reach the model (see the controller); tenant, number and status
 * are never taken from input. Authorization: the route's `can:create` (policy).
 * <?= $c->header() ?>

 */
class Store<?= $m ?>Request extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route middleware already ran the policy
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
<?php if ($s->tenant): ?>
        $tenant = <?= $m ?>::currentTenant();

<?php endif; ?>
        return [
<?php foreach ($s->fields as $f): ?>
            <?= Php::str($f->name) ?> => [<?= implode(', ', Code::rules($f, $c)) ?>],
<?php endforeach; ?>
<?php if ($s->attachments !== []): ?>
            'attachments' => [<?= $requiredOnCreate ? "\$this->updating() ? 'nullable' : 'required'" : "'nullable'" ?>, <?= Php::str('array:'.implode(',', array_map(fn ($a) => $a->name, $s->attachments))) ?>],
<?php foreach ($s->attachments as $a): ?>
            <?= Php::str('attachments.'.$a->name) ?> => [<?= $a->required ? "\$this->updating() ? 'nullable' : 'required'" : "'nullable'" ?>, 'file', <?= Php::str('mimes:'.implode(',', $a->mimes)) ?>, <?= Php::str('max:'.$a->maxKb) ?>],
<?php endforeach; ?>
<?php endif; ?>
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return <?= Php::block(array_merge(
            array_combine(array_map(fn ($f) => $f->name, $s->fields), array_map(fn ($f) => $f->label, $s->fields)),
            array_combine(array_map(fn ($a) => 'attachments.'.$a->name, $s->attachments), array_map(fn ($a) => $a->label, $s->attachments)),
        ), 8) ?>;
    }

    /** PUT replaces the record: same rules, attachments optional (a new file replaces the old one). */
    protected function updating(): bool
    {
        return false;
    }

    /** Row ignored by unique rules (the updated row). */
    protected function ignoreId(): ?int
    {
        return null;
    }
<?php if ($phones !== []): ?>

    protected function prepareForValidation(): void
    {
        foreach (<?= Php::arr($phones) ?> as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $this->merge([$field => self::normalizePhone($value)]);
            }
        }
    }

    /** "0812-3456 7890" / "62812..." -> "+62812..." (Indonesian default); anything else is left to the regex rule. */
    public static function normalizePhone(string $phone): string
    {
        $phone = (string) preg_replace('/[\s().-]+/', '', $phone);

        return match (true) {
            str_starts_with($phone, '+') => $phone,
            str_starts_with($phone, '62') => '+'.$phone,
            str_starts_with($phone, '0') => '+62'.substr($phone, 1),
            default => $phone,
        };
    }
<?php endif; ?>
<?php if ($regions !== [] && ! $c->features['region_rule']): ?>

    /**
     * Region code rule, kept in one place.
     * shortcut: format check only, no `within` check; regenerate with laravel-support ^1.3 installed to get its
     * IndonesianRegionCode rule (format + parent consistency).
     */
    protected function regionRule(string $level): string
    {
        return match ($level) {
<?php foreach (Code::REGION_REGEX as $level => $regex): ?>
            <?= Php::str($level) ?> => <?= Php::str('regex:'.$regex) ?>,
<?php endforeach; ?>
            default => throw new \InvalidArgumentException("Unknown region level {$level}"),
        };
    }
<?php endif; ?>
<?php if ($parents !== []): ?>

    /** Submitted parent lookup value for a child's exists rule; a missing/invalid parent matches no child. */
    protected function parentKey(string $field): <?= $intParents ? 'int' : 'string' ?>

    {
        $value = $this->input($field);

<?php if ($intParents): ?>
        return is_numeric($value) ? (int) $value : 0;
<?php else: ?>
        return is_scalar($value) ? (string) $value : '';
<?php endif; ?>
    }
<?php endif; ?>
}
