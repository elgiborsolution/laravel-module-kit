<?php
use ElgiborSolution\ModuleKit\Generator\Code;
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ns = $c->requestNamespace();
$m = $s->model;
$sorts = ['id', 'created_at'];
if ($s->number !== null) {
    $sorts[] = $s->number['field'];
}
foreach ($s->fields as $f) {
    if ($f->sort) {
        $sorts[] = $f->name;
    }
}
$filters = $s->fieldsWhere(fn ($f) => $f->filter);
$filterRule = function ($f) use ($c, $m): string {
    return match ($f->type) {
        'enum' => "'nullable', Rule::in(array_keys({$m}::".Code::optionsConst($f).'))',
        'lookup' => $c->lookup($f)['int'] ? "'nullable', 'integer'" : "'nullable', 'string', 'max:64'",
        'boolean' => "'nullable', 'boolean'",
        'date' => "'nullable', 'date_format:Y-m-d'",
        'integer' => "'nullable', 'integer'",
        default => "'nullable', 'string', ".Php::str('max:'.$f->maxLength()),
    };
};
$approvalStates = ElgiborSolution\ModuleKit\Generator\Code::APPROVAL_STATES;
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses([$c->modelFqcn(), 'Illuminate\\Foundation\\Http\\FormRequest', 'Illuminate\\Validation\\Rule'], $ns) ?>


/**
 * List / export query: only allow-listed filter, search and sort keys are accepted.
 * <?= $c->header() ?>

 */
class Index<?= $m ?>Request extends FormRequest
{
    /** Sortable columns (each has an index). */
    public const SORTS = <?= Php::arr($sorts) ?>;

    /** Filterable columns (each has an index). */
    public const FILTERS = <?= Php::arr(array_map(fn ($f) => $f->name, $filters)) ?>;

    public function authorize(): bool
    {
        return true; // the route middleware already ran the policy
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
            'page' => ['nullable', 'integer', 'min:1'],
<?php if ($s->workflow !== null): ?>
            'approval_status' => ['nullable', Rule::in(<?= Php::arr($approvalStates) ?>)],
<?php endif; ?>
<?php if ($s->lifecycle !== null): ?>
            <?= Php::str($s->lifecycle['field']) ?> => ['nullable', Rule::in(<?= $m ?>::STATES)],
<?php endif; ?>
            'filter' => ['nullable', 'array:'.implode(',', self::FILTERS)],
<?php foreach ($filters as $f): ?>
            <?= Php::str('filter.'.$f->name) ?> => [<?= $filterRule($f) ?>],
<?php endforeach; ?>
        ];
    }

    public function search(): ?string
    {
        $search = $this->validated('search');

        return is_string($search) && trim($search) !== '' ? trim($search) : null;
    }

    public function sortColumn(): string
    {
        $sort = $this->validated('sort');

        return is_string($sort) ? $sort : 'id';
    }

    /** Default order: newest first; an explicit sort defaults to ascending. */
    public function sortDirection(): string
    {
        $direction = $this->validated('direction');
        if ($direction === 'asc' || $direction === 'desc') {
            return $direction;
        }

        return $this->validated('sort') === null ? 'desc' : 'asc';
    }

    public function perPage(): int
    {
        $perPage = $this->validated('per_page');

        return is_numeric($perPage) ? (int) $perPage : 15;
    }

    /** Validated filter value, or null when absent. */
    public function filter(string $column): mixed
    {
        $filters = $this->validated('filter');

        return is_array($filters) ? ($filters[$column] ?? null) : null;
    }
}
