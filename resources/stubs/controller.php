<?php
use ElgiborSolution\ModuleKit\Generator\Code;
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ns = $c->namespace.'\\Http\\Controllers';
$m = $s->model;
$v = '$'.$s->variable();
$rq = $c->requestNamespace();
$uses = array_merge($c->lookupModels(), [
    $c->modelFqcn(), "{$rq}\\Index{$m}Request", "{$rq}\\Store{$m}Request", "{$rq}\\Update{$m}Request",
    $c->namespace.'\\Http\\Resources\\'.$c->resourceClass(),
    'ElgiborSolution\\Support\\Http\\ApiResponse', 'Illuminate\\Database\\Eloquent\\Builder',
    'Illuminate\\Http\\JsonResponse', 'Illuminate\\Http\\Request', 'Illuminate\\Support\\Facades\\DB',
]);
if ($s->number !== null && $s->numberOnCreate()) {
    $uses[] = 'ElgiborSolution\\Support\\Numbering\\Sequence';
}
if ($s->attachments !== []) {
    $uses[] = 'ElgiborSolution\\Attachments\\AttachmentManager';
    $uses[] = 'Illuminate\\Http\\UploadedFile';
}
if ($s->lifecycle !== null) {
    $uses[] = "{$rq}\\Transition{$m}Request";
}
if ($s->workflow !== null) {
    $uses[] = 'ESolution\\ApprovalFlow\\Services\\WorkflowEngine';
}
if ($s->exportCsv) {
    $uses[] = 'Symfony\\Component\\HttpFoundation\\StreamedResponse';
}
if ($s->lookups() !== []) {
    $uses[] = 'Illuminate\\Database\\Query\\Builder as QueryBuilder';
}
$eager = [];
foreach ($s->lookups() as $f) {
    $meta = $c->lookup($f);
    $eager[] = $f->relation().':'.$meta['key'].','.$f->lookup?->label;
}
$tenantExpr = $s->tenant ? "{$m}::currentTenant()" : null;
$searchable = $s->fieldsWhere(fn ($f) => $f->search);
$attachmentNames = array_map(fn ($a) => $a->name, $s->attachments);
$filterValue = function ($f) use ($c): string {
    return match (true) {
        $f->type === 'boolean' => "filter_var(\$value, FILTER_VALIDATE_BOOLEAN)",
        $f->type === 'integer', $f->type === 'lookup' && $c->lookup($f)['int'] => '(int) $value',
        default => '(string) $value',
    };
};
$csvColumns = [];
if ($s->number !== null) {
    $csvColumns[] = [ucfirst(str_replace('_', ' ', $s->number['field'])), "{$v}->{$s->number['field']}"];
}
foreach ($s->fields as $f) {
    $csvColumns[] = [$f->label, match ($f->type) {
        'lookup' => "{$v}->{$f->relation()}?->getAttribute(".Php::str((string) $f->lookup?->label).')',
        'enum' => "{$m}::".Code::optionsConst($f)."[(string) {$v}->{$f->name}] ?? {$v}->{$f->name}",
        'date' => "{$v}->{$f->name}?->format('Y-m-d')",
        'datetime' => "{$v}->{$f->name}?->toIso8601String()",
        'boolean' => "{$v}->{$f->name} ? '1' : '0'",
        default => "{$v}->{$f->name}",
    }];
}
if ($s->workflow !== null) {
    $csvColumns[] = ['Approval status', "{$v}->approval_status"];
}
if ($s->lifecycle !== null) {
    $csvColumns[] = [ucfirst($s->lifecycle['field']), "{$v}->{$s->lifecycle['field']}"];
}
$csvColumns[] = ['Created at', "{$v}->created_at?->toIso8601String()"];
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses($uses, $ns) ?>


/**
 * <?= Php::comment($s->plural) ?> API. Every route is authorized by its `can:` middleware (policy: permission from
<?php if ($s->tenant): ?>
 * config('<?= $s->key() ?>.permissions') + same tenant); another tenant's row is a 404 (route binding).
<?php else: ?>
 * config('<?= $s->key() ?>.permissions')). tenant: false, so every tenant sees and edits the same rows.
<?php endif; ?>
 * <?= $c->header() ?>

 */
class <?= $c->controller() ?> extends Controller
{
    public function index(Index<?= $m ?>Request $request): JsonResponse
    {
        return ApiResponse::paginated(<?= $c->resourceClass() ?>::collection($this->query($request)->paginate($request->perPage())));
    }

    public function show(<?= $m ?> <?= $v ?>): JsonResponse
    {
        return ApiResponse::success(new <?= $c->resourceClass() ?>(<?= $v ?>->load(<?= Php::arr(array_merge($eager, $s->attachments !== [] ? ['attachments'] : [])) ?>)));
    }

    public function store(Store<?= $m ?>Request $request): JsonResponse
    {
<?php if ($s->tenant): ?>
        $tenant = <?= $tenantExpr ?>;
<?php endif; ?>
        $user = $request->user();

        // Short transaction: row (+ files) then the number last, so the Sequence counter row is locked only
        // until the commit right after it. A rollback releases the number; stored files are pruned
        // (attachments:prune). Notifications/side effects run after commit.
        <?= $v ?> = DB::transaction(function () use ($request<?= $s->tenant ? ', $tenant' : '' ?>, $user) {
            <?= $v ?> = new <?= $m ?>($request->safe()->except('attachments'));
<?php if ($s->tenant): ?>
            <?= $v ?>->tenant_id = $tenant;
<?php endif; ?>
            <?= $v ?>->created_by = $user === null ? null : (int) $user->getAuthIdentifier();
<?php if ($s->workflow !== null): ?>
            <?= $v ?>->approval_status = 'draft';
<?php endif; ?>
            <?= $v ?>->save();
<?php if ($s->lifecycle !== null && $s->workflow === null): ?>
            <?= $v ?>->startLifecycle($user); // initial state + history row
<?php endif; ?>
<?php if ($s->attachments !== []): ?>
            $this->storeFiles($request, <?= $v ?>, false);
<?php endif; ?>
<?php if ($s->workflow !== null && $s->workflow['submit_on_create']): ?>
            $this->submitForApproval(<?= $v ?>);
<?php endif; ?>
<?php if ($s->numberOnCreate()): ?>
            <?= $v ?>-><?= $s->number['field'] ?> = Sequence::next(<?= Php::str($s->number['format']) ?>, tenant: <?= $s->tenant ? '$tenant' : "''" ?>);
            <?= $v ?>->save();
<?php endif; ?>

            return <?= $v ?>;
        }, 3);

        return ApiResponse::created(new <?= $c->resourceClass() ?>(<?= $v ?><?= $s->workflow !== null && $s->workflow['submit_on_create'] ? '->refresh()' : '' ?>->load(<?= Php::arr(array_merge($eager, $s->attachments !== [] ? ['attachments'] : [])) ?>)));
    }

    public function update(Update<?= $m ?>Request $request, <?= $m ?> <?= $v ?>): JsonResponse
    {
<?php if ($s->workflow !== null): ?>
        if (in_array(<?= $v ?>->approval_status, ['pending_approval', 'approved'], true)) {
            abort(409, 'A record awaiting or past approval cannot be edited.'); // approvers decide on what was submitted
        }
<?php endif; ?>
        DB::transaction(function () use ($request, <?= $v ?>) {
            <?= $v ?>->fill($request->safe()->except('attachments'))->save();
<?php if ($s->attachments !== []): ?>
            $this->storeFiles($request, <?= $v ?>, true);
<?php endif; ?>
        }, 3);

        return ApiResponse::success(new <?= $c->resourceClass() ?>(<?= $v ?>->load(<?= Php::arr(array_merge($eager, $s->attachments !== [] ? ['attachments'] : [])) ?>)));
    }

    public function destroy(<?= $m ?> <?= $v ?>): JsonResponse
    {
<?php if ($s->workflow !== null): ?>
        if (in_array(<?= $v ?>->approval_status, ['pending_approval', 'approved'], true)) {
            abort(409, 'A record awaiting or past approval cannot be deleted.');
        }
<?php endif; ?>
        <?= $v ?>->delete(); // its attachments become orphans and are purged by attachments:prune

        return ApiResponse::success(null, 'Deleted.');
    }
<?php if ($s->workflow !== null): ?>

    /**
     * Submit for approval: a draft<?= $s->workflow['submit_on_create'] ? '' : ' (records are not submitted on create)' ?>, or again after a rejection or cancel. A request returned for
     * revision continues with POST /api/approval/{instance}/resubmit.
     */
    public function submit(<?= $m ?> <?= $v ?>): JsonResponse
    {
        DB::transaction(function () use (<?= $v ?>) {
            $status = <?= $m ?>::query()->whereKey(<?= $v ?>->id)->lockForUpdate()->value('approval_status'); // one open request per row
            if (! in_array($status, ['draft', 'rejected', 'cancelled'], true)) {
                abort(409, 'The record cannot be submitted now.');
            }
            $this->submitForApproval(<?= $v ?>);
        }, 3);

        return ApiResponse::success(new <?= $c->resourceClass() ?>(<?= $v ?>->refresh()->load(<?= Php::arr($eager) ?>)));
    }

    /** approval-flow request for the row (module workflow, tasks for the first stage; approval_status becomes pending_approval). */
    private function submitForApproval(<?= $m ?> <?= $v ?>): void
    {
        app(WorkflowEngine::class)->submit(
            module: <?= $m ?>::APPROVAL_MODULE,
            approvableType: <?= $v ?>->getMorphClass(),
            approvableId: (string) <?= $v ?>->id,
            tenantId: <?= $s->tenant ? "{$v}->tenant_id" : 'null' ?>,
        );
    }
<?php endif; ?>
<?php if ($s->attachments !== []): ?>

    /** Short-lived signed download URL; the download re-checks tenant + the `attachments.view` Gate (record policy). */
    public function attachment(<?= $m ?> <?= $v ?>, string $name): JsonResponse
    {
        $file = in_array($name, <?= Php::arr($attachmentNames) ?>, true) ? <?= $v ?>->firstAttachment(<?= Php::str($s->key().'-') ?>.$name) : null;
        if ($file === null) {
            abort(404);
        }
        $ttl = (int) config('attachments.url_ttl', 300);

        return ApiResponse::success([
            'url' => app(AttachmentManager::class)->temporaryUrl($file, false, $ttl),
            'expires_at' => now()->addSeconds($ttl)->toIso8601String(),
        ]);
    }
<?php endif; ?>
<?php if ($s->lifecycle !== null): ?>

    /** Lifecycle action (Idle, Resign, ...): its own permission, allowed-from check, reason rule; row-locked. */
    public function transition(Transition<?= $m ?>Request $request, <?= $m ?> <?= $v ?>): JsonResponse
    {
        <?= $v ?>->transition($request->action(), $request->reason(), $request->user());

        return ApiResponse::success(new <?= $c->resourceClass() ?>(<?= $v ?>->load(<?= Php::arr($eager) ?>)));
    }

    /** Lifecycle history, oldest first. */
    public function history(<?= $m ?> <?= $v ?>): JsonResponse
    {
        return ApiResponse::success(<?= $v ?>->lifecycleHistory()->limit(500)->get()->map(fn ($h) => [
            'action' => $h->action,
            'from' => $h->from_state,
            'to' => $h->to_state,
            'reason' => $h->reason,
            'actor_id' => $h->actor_id,
            'at' => $h->created_at->toIso8601String(),
        ])->values()->all());
    }
<?php endif; ?>
<?php if ($s->exportCsv): ?>

    /** Streamed CSV of the filtered list (constant memory: lazyById pages of 500 with eager-loaded lookups). */
    public function export(Index<?= $m ?>Request $request): StreamedResponse
    {
        $query = $this->query($request)->reorder();

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, <?= Php::arr(array_map(fn ($col) => $col[0], $csvColumns)) ?>, ',', '"', '');
            foreach ($query->lazyById(500, <?= Php::str($s->table.'.id') ?>, 'id') as <?= $v ?>) {
                fputcsv($out, array_map(self::cell(...), [
<?php foreach ($csvColumns as [$label, $expr]): ?>
                    <?= $expr ?>,
<?php endforeach; ?>
                ]), ',', '"', '');
            }
            fclose($out);
        }, <?= Php::str($s->key().'-') ?>.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Spreadsheet formula injection guard: a cell starting with = + - @ tab or CR is prefixed with a quote. */
    private static function cell(mixed $value): string
    {
        $value = is_scalar($value) ? (string) $value : '';

        return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'".$value : $value;
    }
<?php endif; ?>
<?php if ($s->lookups() !== []): ?>

    /** Options for a lookup field (tenant-scoped, max 50); a dependent field needs ?parent=. */
    public function lookup(Request $request, string $field): JsonResponse
    {
        $input = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $search = isset($input['search']) && is_string($input['search']) ? $input['search'] : null;
<?php if ($s->tenant): ?>
        $tenant = <?= $tenantExpr ?>;
<?php endif; ?>

        return ApiResponse::success(match ($field) {
<?php foreach ($s->lookups() as $f): ?>
<?php $meta = $c->lookup($f); $l = $f->lookup; ?>
            <?= Php::str($f->name) ?> => $this->options(<?= $l?->shortModel() ?>::query()<?= $l?->tenant ? "->where('tenant_id', \$tenant)" : '' ?><?= $l?->dependsOn !== null ? '->where('.Php::str((string) $l->parentColumn).', $this->parent($request, '.($c->lookup($s->field($l->dependsOn) ?? $f)['int'] ? 'true' : 'false').'))' : '' ?>->toBase(), <?= Php::str($meta['key']) ?>, <?= Php::str((string) $l?->label) ?>, $search),
<?php endforeach; ?>
            default => abort(404),
        });
    }

    /** @return list<array{value: mixed, label: mixed}> */
    private function options(QueryBuilder $query, string $key, string $label, ?string $search): array
    {
        if ($search !== null) {
            self::contains($query, $label, $search);
        }

        return array_values($query->orderBy($label)->limit(50)->get([$key.' as value', $label.' as label'])
            ->map(fn (object $row) => ['value' => $row->value ?? null, 'label' => $row->label ?? null])->all());
    }
<?php if (array_filter($s->lookups(), fn ($f) => $f->lookup?->dependsOn !== null) !== []): ?>

    private function parent(Request $request, bool $integer): int|string
    {
        $parent = $request->validate(['parent' => $integer ? ['required', 'integer'] : ['required', 'string', 'max:64']])['parent'];

        return $integer ? (int) $parent : (string) $parent;
    }
<?php endif; ?>
<?php endif; ?>

    /**
     * Tenant-scoped list query with allow-listed filters, search and sort; lookups eager-loaded (no N+1).
     *
     * @return Builder<<?= $m ?>>
     */
    private function query(Index<?= $m ?>Request $request): Builder
    {
        $query = <?= $m ?>::query()<?= $s->tenant ? "->forTenant({$tenantExpr})" : '' ?><?= $eager !== [] ? '->with('.Php::arr($eager).')' : '' ?>;
<?php foreach ($s->fieldsWhere(fn ($f) => $f->filter) as $f): ?>
        if (($value = $request->filter(<?= Php::str($f->name) ?>)) !== null) {
            $query->where(<?= Php::str($f->name) ?>, <?= $filterValue($f) ?>);
        }
<?php endforeach; ?>
<?php if ($s->workflow !== null): ?>
        if (is_string($value = $request->validated('approval_status'))) {
            $query->where('approval_status', $value);
        }
<?php endif; ?>
<?php if ($s->lifecycle !== null): ?>
        if (is_string($value = $request->validated(<?= Php::str($s->lifecycle['field']) ?>))) {
            $query->where(<?= Php::str($s->lifecycle['field']) ?>, $value);
        }
<?php endif; ?>
<?php if ($searchable !== []): ?>
        if (($search = $request->search()) !== null) {
            $query->where(function (Builder $q) use ($search) {
<?php foreach ($searchable as $i => $f): ?>
                self::contains($q, <?= Php::str($f->name) ?>, $search<?= $i === 0 ? '' : ", 'or'" ?>);
<?php endforeach; ?>
            });
        }
<?php endif; ?>

        return $query->orderBy($request->sortColumn(), $request->sortDirection())->orderBy('id', $request->sortDirection());
    }
<?php if ($searchable !== [] || $s->lookups() !== []): ?>

    /**
     * Case-insensitive "contains" with % and _ taken literally: LIKE ... ESCAPE '\' on every driver (SQLite has no
     * default escape character).
     *
     * @param  Builder<<?= $m ?>>|<?= $s->lookups() !== [] ? 'QueryBuilder' : '\\Illuminate\\Database\\Query\\Builder' ?>  $query
     */
    private static function contains(Builder|<?= $s->lookups() !== [] ? 'QueryBuilder' : '\\Illuminate\\Database\\Query\\Builder' ?> $query, string $column, string $search, string $boolean = 'and'): void
    {
        $query->whereRaw('lower('.DB::getQueryGrammar()->wrap($column).') like ? escape ?', ['%'.addcslashes(mb_strtolower($search), '\\%_').'%', '\\'], $boolean);
    }
<?php endif; ?>
<?php if ($s->attachments !== []): ?>

    /** Store uploaded files (one per type); on update a new file replaces the previous one. */
    private function storeFiles(Request $request, <?= $m ?> <?= $v ?>, bool $replace): void
    {
        foreach (<?= Php::arr($attachmentNames) ?> as $name) {
            $file = $request->file("attachments.{$name}");
            if (! $file instanceof UploadedFile) {
                continue;
            }
            $collection = <?= Php::str($s->key().'-') ?>.$name;
            if ($replace) {
                foreach (<?= $v ?>->attachments($collection)->get() as $old) {
                    <?= $v ?>->detach($old);
                }
            }
            <?= $v ?>->attach($file, $collection);
        }
    }
<?php endif; ?>
}
