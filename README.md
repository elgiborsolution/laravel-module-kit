# laravel-module-kit

Generate production-grade Laravel modules from a YAML spec using the elgiborsolution packages.

`php artisan esol:make-module modules/salesman.yaml` reads one module spec and writes the module's code into
your app: migration, model, factory, FormRequests, controller, API resource, policy, routes, config (permissions +
menu), lifecycle, notifications, feature tests and an OpenAPI fragment. The code is plain Laravel that uses the
package primitives (`ApiResponse`, `PackageRoutes`, `TenantResolver`, `Sequence`, `HasLifecycle`,
`IndonesianRegionCode`, laravel-attachments, laravel-authentication permissions and menu, WhatsApp/email
notification channels). It lives in your git history, gets reviewed, and is yours to edit.

The kit is a dev dependency: nothing from it runs in production.

- One spec format, `resources/module-spec.schema.json` (JSON Schema 2020-12, version 1), shared with the Angular
  schematic (`ng generate @elgiborsolution/ui:module`).
- The whole spec is validated (schema plus cross-field rules) before anything is written. Every error carries its
  path, e.g. `fields[7].lookup.depends_on: 'division_id' is not a lookup field of this spec`.
- Idempotent and deterministic. Same spec, same files. A second run writes nothing. A file you changed is never
  overwritten unless you pass `--force`. `--dry-run` lists what would be written.

## Installation

```bash
composer require --dev elgibor-solution/laravel-module-kit
```

The target app is a Laravel 12/13 app started from `laravel-starter` (PHP ^8.3). Generated code needs:

| Spec uses | App needs |
|---|---|
| anything | `elgibor-solution/laravel-support` ^1.2, `laravel-authentication` ^3.1 (permissions, menu, `api` guard) |
| `attachments` | `elgibor-solution/laravel-attachments` ^1.0 and the starter's `attachments.view` Gate (`AppServiceProvider`) |
| `lifecycle`, `region` with parent checks | `elgibor-solution/laravel-support` ^1.3 (`HasLifecycle`, `IndonesianRegionCode`) |
| `workflow` | `e-solution/laravel-approval-flow` ^2.1 with `default_status_field` = `approval_status` (laravel-starter's `config/approval-flow.php`) |
| `on_approved.provision_user` | `elgibor-solution/laravel-authentication` ^3.2 (`UserProvisioner`) |
| `notifications` channels `whatsapp` / `esolution-email` | `laravel-whatsapp-meta` ^3.1 / `laravel-email` ^3.1 |

When the spec uses a feature whose package is missing, the command refuses to run and names the package. Region
fields fall back to a format-only regex when support ^1.3 is not installed. Regenerate after upgrading to get
the real rule.

Lookup models (`type: lookup`) must exist before you generate, and must have a factory (`HasFactory`). The
generated factory and tests create lookup rows through it, passing `tenant_id` and the parent column.

## Configuration

Defaults work for an app started from laravel-starter. To change them, publish the config:
`php artisan vendor:publish --tag=module-kit-config`.

| Key | Default | Meaning |
|---|---|---|
| `namespace` | `App` | Root namespace of the generated classes |
| `paths.*` | `app`, `database`, `routes`, `config`, `tests/Feature/Modules`, `docs/openapi` | Output directories, relative to the base path |
| `user_model` | `auth.providers.users.model` | Model the policies type-hint |
| `test_case` | `Tests\TestCase` | Base class of the generated tests. Needs `userWith(array $permissions, array $attrs)` and `bearer($user)` as in laravel-starter |

### Usage

```bash
php artisan esol:make-module modules/salesman.yaml --dry-run   # list files, write nothing
php artisan esol:make-module modules/salesman.yaml             # write; refuses if a changed file would be overwritten
php artisan migrate
php artisan authentication:sync-permissions && php artisan authentication:sync-menu
php artisan test --filter=SalesmanTest
```

The command also registers the module's service provider in `bootstrap/providers.php` (once). `--force`
overwrites files that differ, including your edits and a migration you already ran: review `git diff`. After a
migration is released, change the schema with a new migration, not by regenerating.

### Spec format (version 1)

The authoritative definition is `resources/module-spec.schema.json`. Example (the brief's "Pendaftaran Salesman
Baru"): `tests/Fixtures/specs/salesman.yaml`.

| Key | Meaning |
|---|---|
| `version` | `1` |
| `module`, `resource` | Permission segments (StudlyCase): `DataSales.Salesmen.View` |
| `model`, `table`, `label.{singular,plural}` | Class, table, display names |
| `tenant` | Default `true`: `tenant_id string(64) NOT NULL default ''`, rows scoped through `TenantResolver`, `unique(tenant_id, x)` |
| `number` | `{field, format, on: create\|approved}`: `Sequence` number (gapless, per tenant), `format` with exactly one `{SEQ}`/`{SEQ:n}` plus `{YEAR}` `{YY}` `{MONTH}` `{DAY}` |
| `fields[]` | `name`, `type` (`string text integer decimal boolean date datetime email phone enum lookup region`), `label`, `length` (string), `precision`/`scale` (decimal), `rules` (extra Laravel rules; `required` makes the column NOT NULL), `unique`, `list`, `search`, `sort`, `filter`, `options` (enum), `lookup` {`model`, `label`, `key`, `depends_on`, `parent_column`, `tenant`}, `level` (region: `province city district subdistrict`, `village` = `subdistrict`), `within` (region parent field) |
| `attachments[]` | `name`, `label`, `required` (on create), `mimes` (`jpg jpeg png webp pdf`), `max_kb` |
| `workflow` | approval-flow 2.1: `submit_on_create`, `max_resubmits`, `stages[]` {`key`, `label`, `permission` (Action segment), `approvers.type` (`permission`\|`requester_superior`), `checklist` (field/attachment names), `reason_required_on_reject`, `reason_required_on_return`, `allow_return`} |
| `lifecycle` | support `HasLifecycle`: `field`, `initial`, `transitions[]` {`action`, `from[]`, `to`, `reason_required`}. Without a workflow it starts on create, with one on approval |
| `on_approved.provision_user` | auth 3.2 `UserProvisioner`: `username`, `name`, `email` (field names), `roles` (exactly one role name), `activation_channels` (`mail`, `whatsapp`, `esolution-email`), `match` (`username` or `email`: link a still-pending user with that identifier and the same role instead of a 409), `force_link` (bool, needs `match`, passed as `forceLink`). The three name fields cannot be privileged user columns (`id`, `roles_id`, `uuid`, `tenant_id`, `is_admin`, `email_verified_at`, `two_factor_*`, `password*`, `remember_token`) |
| `notifications` | `submitted\|approved\|rejected\|returned`: {`to`: `approvers` (submitted only) \| `requester`, `channels` (`database whatsapp esolution-email`), `template` (WhatsApp template, default `<table>_<event>`)} |
| `export` | `[csv]`: streamed CSV of the filtered list |
| `menu` | `parent` (menu key or label, normalised: `Team` -> `team`), `label`, `icon`, `order` |

Rules the schema cannot express are checked too: unique names, reserved columns (`id`, `tenant_id`,
`created_by`, `approval_status`, ...), `unique`/`exists` rules refused (use `unique: true` / `type: lookup`, which
are tenant-scoped), `depends_on` must name another lookup (no cycles), checklist items must be fields or
attachments, stage permissions and lifecycle actions must not clash with each other or with the CRUD
permissions, every lifecycle state must be reachable, and notifications and `on_approved` need a workflow.

### Generated code

For a spec with model `Salesman` and table `salesmen`:

| File | What it does |
|---|---|
| `database/migrations/*_create_salesmen_table.php` | Rerun-safe (`hasTable`), indexes for tenant + every filter/sort/unique column, `unique(tenant_id, x)`, foreign keys to lookups (`restrictOnDelete`) |
| `app/Models/Salesman.php` | `$fillable` = spec fields only, casts, `belongsTo` lookups, `HasAttachments`, `HasLifecycle` + `lifecycle()`, `HasApprovalFlow` + `APPROVAL_MODULE` / `APPROVAL_TYPE`, `forTenant()` scope, tenant-scoped route binding |
| `database/factories/SalesmanFactory.php` | Valid rows, lookups created in the same tenant/parent |
| `app/Http/Requests/Salesman/{Index,Store,Update,Transition}SalesmanRequest.php` | Allow-listed filter/sort/search/per_page; tenant-scoped `unique`/`exists`; `depends_on` child-belongs-to-parent check; phone normalisation; region rule; file rules |
| `app/Http/Resources/SalesmanResource.php` | Explicit JSON keys; lookups as `{id, label}`; attachment metadata; `lifecycle_actions` the user may take |
| `app/Http/Controllers/SalesmanController.php` | `ApiResponse` everywhere: list (paginated, eager loads), show, store (short `DB::transaction(fn, 3)`, number last), update, delete, export (streamed CSV, `lazyById`), lookups, attachment URL, lifecycle transition + history |
| `app/Policies/SalesmanPolicy.php` | Permission from `config('salesmen.permissions')` and, for a row, `TenantResolver::allows()` |
| `app/Providers/SalesmanServiceProvider.php` | Policy, routes, attachment collection rules, `approvable_types` entry (tenant column), listener registration |
| `routes/salesmen.php` | `PackageRoutes::api('salesmen')`, every route `->can(...)` |
| `config/salesmen.php` | `routes`, `permissions`, `menu` |
| `app/Notifications/Salesman/*.php` | Queued, after commit, scalars only, `->tenant()` on WhatsApp |
| `app/Listeners/SalesmanApprovalListener.php` | approval-flow events of this model and tenant only: on completion (one `DB::transaction(fn, 3)`, row-locked, each step skipped when already done) start the lifecycle (`Lifecycle::asSystem`), `UserProvisioner::provisionFor()`, assign an `on: approved` number last; notify approvers (new tasks) and the requester (approved/rejected/returned with the reason) |
| `database/seeders/SalesmanWorkflowSeeder.php` | The system-level workflow (slug = `Salesman::APPROVAL_MODULE`) with one step per stage and its options (key, label, 3-segment permission, checklist, return/reason flags). Leaves an existing workflow with that slug alone |
| `app/Providers/ApprovalResolversServiceProvider.php` | Written once for all modules: `permission` approvers from one indexed join over the auth role/permission tables (approval-flow's default asks the Gate per tenant user), actor names for the timeline |
| `tests/Feature/Modules/SalesmanTest.php` | See [Testing](#testing) |
| `docs/openapi/salesmen.json` | OpenAPI 3.1 fragment with `x-permission` per operation |

HTTP contract (prefix `config('salesmen.routes.prefix')`, default `api/salesmen`):

| Route | Ability |
|---|---|
| `GET /` `?search=&sort=&direction=&per_page=&page=&filter[x]=&<lifecycle field>=&approval_status=` | View |
| `POST /` (JSON or multipart, files under `attachments[<name>]`) | Create |
| `GET /{id}`, `PUT /{id}`, `DELETE /{id}` | View / Edit / Delete + same tenant (another tenant's id is a 404) |
| `GET /export` (same query as the list) | Export |
| `GET /lookups/{field}?search=&parent=` -> `[{value, label}]`, max 50 | View, Create or Edit |
| `GET /{id}/attachments/{name}` -> `{url, expires_at}` | View (the download re-checks tenant + `attachments.view`) |
| `POST /{id}/transitions` `{action, reason}`, `GET /{id}/transitions` (history) | View + the action's own permission |
| `POST /{id}/submit` (workflow; status `draft`, `rejected` or `cancelled`, else 409) | Edit + same tenant |

With a workflow, `submit_on_create` submits inside the create transaction (`approval_status` `pending_approval`).
Approve, reject, return, resubmit and the timeline are approval-flow's own routes: `POST /api/approval/{instance}/
{approve,reject,return,resubmit}` (`task_id`, `reason`, `checklist`) and `GET /api/approval/subjects/<model-kebab>/{id}`
(`allowed_actions`, `task_id`). `PUT` is a 409 while the record awaits approval, `DELETE` while it awaits or passed
approval. The lifecycle starts on approval. Approval events reach the listener through approval-flow's outbox: run
`approval:process-outbox` on a schedule, or set `approval-flow.events.sync` to true. A `requester_superior` stage
needs `ApprovalFlow::resolveSuperiorUsing()` in the app (the command reminds you).

Successful responses always use the `ApiResponse` envelope (`{status, message, data, errors}`, plus `meta` on
lists). Error bodies follow the app's `ELGIBOR_RESPONSE_ENVELOPE` switch, as on package routes.

### Security

- Authorization on every route: `auth:api`, then a policy ability (permission + tenant). Policy method names are
  not 3-segment abilities, so `Gate::before` never short-circuits the tenant check.
- The tenant only comes from `TenantResolver` (`current()`; a request without a tenant gets a 403). Route binding
  only finds rows of the current tenant. `tenant_id`, the number, the statuses and `created_by` are never
  mass-assigned: controllers fill from `$request->safe()`, and `$fillable` lists the spec fields only.
- Sort, filter and search columns come from allow-lists. Values are bound. `LIKE` wildcards in search input are
  escaped.
- Attachments are content-sniffed by laravel-attachments, stored privately, one file per type, and downloaded
  through short-lived signed URLs that follow the record's `view` policy.
- CSV export guards against formula injection (cells starting with `= + - @` tab or CR get a leading quote).
- The generator puts spec text into code only as escaped literals (`var_export`) or comment-safe text. Stubs are
  plain PHP files from the package, and nothing user-supplied is evaluated. YAML tags and objects are refused.

## Permissions

The kit declares none. Each generated module declares its permissions in `config/<table-kebab>.php`, where
`authentication:sync-permissions` picks them up: `Module.Resource.{View,Create,Edit,Delete}`, `Export` (with
`export`), one per workflow stage (`stages[].permission`), and one per lifecycle action.

## Events

The kit fires none. Generated modules use the package events: `LifecycleTransitioned` (support), approval-flow
2.1 events (workflow), `UserProvisioned` / `UserActivated` (auth 3.2).

## Testing

```bash
composer test       # spec loader, literal escaping, generator determinism, command behaviour
composer analyse    # PHPStan level 8, no baseline
composer lint
```

Every generated module ships `tests/Feature/Modules/<Model>Test.php`. It covers: 401 for guests; 403 on every
route without its permission; another tenant's row gives a 404; mass-assignment (forged `id`, `tenant_id`, number,
statuses, `created_by` are ignored); number format and per-tenant series; 422 on required/typed fields;
per-tenant unique; lookups from another tenant or another parent are rejected; scoped lookup options;
update/delete; list scoping, search, filter, sort and allow-list rejection; a query-count guard (the list runs
the same number of queries for 2 and 8 rows); streamed CSV export with formula escaping; attachment downloads
through the record policy; lifecycle permission, reason, allowed-from and history; and with a workflow: submit
on create, every stage approved in order (required checklist), rejection with a reason then a new submit,
return/resubmit, 409 on edits while awaiting approval, and a completed event applied once and only in its tenant
(`UserProvisionerFake`, `Notification::fake()`, `approval-flow.events.sync`).

CI (`generated` job) builds a laravel-starter app with `fixture/setup.sh` and runs `fixture/run.sh`. That
generates the fixture specs, checks that a second run is a no-op, runs the generated tests on SQLite (envelope
off and on), MySQL 8.4 and PostgreSQL 16, and runs PHPStan level 8 over the generated code.

## Performance

Generation (`esol:make-module`, in-command time, `salesman-basic.yaml`, 15 files / ~2,560 lines): 84-105 ms on a
2-vCPU Intel Xeon Gold 6138 VM (PHP 8.4, podman). With artisan boot: under 1 s.

Generated hot paths: the list and export are tenant-index-backed, eager-load lookups (constant query count,
asserted in the generated test) and page through `paginate` / `lazyById(500)` (export memory is constant). The
lookups endpoint is limited to 50 rows. The store transaction holds the `Sequence` counter row only for the
final update and commit. Search is a tenant-scoped `LIKE '%term%'`. It is fine for tens of thousands of rows per
tenant; add a full-text index for more.

## Upgrading

See [UPGRADE.md](UPGRADE.md). Regenerating a module with a newer kit and `--force` rewrites its files. Review
the diff, and keep your own edits.

## License

Apache-2.0
