<?php
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$m = $s->model;
?>
<?= "<?php\n" ?>

namespace <?= $c->requestNamespace() ?>;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Lifecycle action on a <?= Php::comment($s->singular) ?>. The lifecycle itself checks the action's permission, the allowed-from
 * state and the required reason (LIFECYCLE_* error codes).
 * <?= $c->header() ?>

 */
class Transition<?= $m ?>Request extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route: can view the record; lifecycle: the action's permission
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in(<?= Php::arr(array_map(fn ($t) => $t['action'], $s->lifecycle['transitions'] ?? [])) ?>)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function action(): string
    {
        return (string) $this->validated('action');
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
