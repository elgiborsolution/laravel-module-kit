# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [SemVer](https://semver.org/).

## [Unreleased] - proposed 1.2.0

### Added

- `kind: report`, `version: 1.2`: `detail.columns[]` and `detail.children.columns[]` items may be
  `{name, label?, type?}` (type `string|number|money|percent|date|datetime`). Typed numeric detail values are JSON
  numbers rounded to 2 places, dates `YYYY-MM-DD`, datetimes `YYYY-MM-DD HH:MM:SS` (fractions/offsets dropped);
  only real `YYYY-MM-DD[ HH:MM:SS]` values are read (strict, no relative dates); anything else is `null` instead of
  failing the page. String items are unchanged.
- `version: 1.2` reports: exists filters accept `1`, `0` or `all` (`all` = not applied, skipping a `default`), so
  an embedded `filter[id]` report can show its row regardless of e.g. `has_spd`.
- `version: 1.2` reports: `filter[id]=<id>` on the list, totals and export locks the report to one row. It is
  ANDed with every scope (tenant, `scope.where`, `scope.self`): an id outside them gives an empty list. Integer
  keys take digits only (else 422). Documented in the OpenAPI fragment; generated tests cover own row, another
  user's row (empty list, zero totals, header-only CSV), out-of-scope/other-tenant ids and non-digit ids.
- Golden test for the 1.1 report fixtures (`tests/Fixtures/golden/specs/`, output from 1.1.0).

### Changed

- The schema accepts `version: 1.2`. A report spec may declare `1.1` or `1.2`; `{name, ...}` detail items need
  `1.2`, and a 1.2 report can't name an exists filter `id`. 1.0 crud and 1.1 report specs generate byte-identical
  files. Generated 1.2 report files say "module spec v1.2".
- Fixtures `summary-bk.yaml` (typed, labelled detail columns) and `sales-activity.yaml` are now `version: 1.2`
  (their 1.1 copies stay in the golden test). Fixture tables: `sales_visit_schedules.period_end` is a text date and
  `achievement_category_bks.nominal_bk` has 3 decimals, so the generated tests cover bad dates and rounding.

## [1.1.0] - 2026-12-28

### Added

- `kind: report`: a read-only report module over an existing model, with no migration and no changes to the model.
  Spec keys: `period` (month | date_range), `scope.where` (bound conditions, `any` groups, relation conditions,
  period-relative values such as `period_end+15d`), `scope.self` (own rows unless `ViewAll`), `columns` (source
  column, `latest`, `aggregate`, `formula`, `lookup`; `search`/`sort`/`filter`/`list`/`total`), `filters`
  (`exists`), `pivot` (one column per lookup row, `sum_as`, display `type` sent as `meta.pivot[].type`), `detail` (paginated, `children`), `export: [csv]`.
- Generated for reports: index/detail FormRequests that allow-list query parameters (an unknown parameter is a
  422), a controller (aggregates as period-bound subqueries, one grouped query per pivot value source, totals in
  one query, CSV streamed in chunks in the list's sort order, formula-injection-safe text cells, numbers
  unquoted), a policy registered as Gate abilities (View, ViewAll, Export), routes, config (permissions, menu), a
  feature test (401/403/422, self scope, first/last-day period bounds incl. 23:59:59 on datetime columns,
  period-relative scope bounds, exact formula values incl. division by 0, pivot, totals with out-of-scope and
  other-tenant rows, search/filter/sort, constant query count for 2 vs 15 rows, CSV injection cells, detail 404)
  and an OpenAPI fragment. Relations are read through their methods, so a relation's own `where` applies to
  aggregates, pivots, `latest` and detail alike.
- `formula`: a fixed grammar (`ratio`, `percent`, `diff`, `sum`, `mean_nonzero`, `min`, `max`) parsed when
  generating and compiled to PHP, never evaluated at runtime. Dividing by 0 or null gives 0.
- Generate-time checks against the app for reports, with paths: models (an `id` primary key), relations
  (hasMany/hasOne where required), and table columns. `total: true` is only accepted on sum/count aggregates and
  formulas over totalled columns.
- `fixture/`: source tables, models, factories and a demo seeder (`SummaryBkSeeder`) for the BK-style report
  fixture `tests/Fixtures/specs/summary-bk.yaml` (and `sales-activity.yaml`: tenant, date range, constrained
  relations, datetime period column), now part of the CI matrix (SQLite, MySQL 8.4, PostgreSQL 16,
  envelope on/off, PHPStan level 8).
- Golden test: the 1.0 fixture specs generate byte-identical files (`tests/Fixtures/golden`).

### Changed

- The schema accepts `version: 1.1` (and still `1`) and a `kind` key; `kind: report` needs `version: 1.1`. Crud
  specs are validated exactly as before. Generated report files say "module spec v1.1"; crud output is unchanged.

## [1.0.0] - 2026-12-28

### Added

- `esol:make-module {spec} {--dry-run} {--force}`: validates the whole spec, refuses to overwrite changed files
  without `--force`, writes deterministic output, registers the module's service provider.
- Module spec JSON Schema version 1 (`resources/module-spec.schema.json`) and loader with path-qualified errors
  (schema and cross-field rules).
- Generated: migration (tenant-scoped unique and filter/sort indexes, lookup foreign keys), model (tenant-scoped
  route binding, lookups, attachments, lifecycle), factory, index/store/update/transition FormRequests (tenant-scoped
  unique/exists, dependent lookups, phone normalisation, `IndonesianRegionCode`), API resource, controller
  (`ApiResponse`, `Sequence` numbering, streamed CSV export, lookup options, signed attachment URLs, lifecycle
  transitions/history), policy, routes (`PackageRoutes`), config (routes, permissions, menu), queued notifications,
  feature tests, OpenAPI fragment.
- Workflow (approval-flow 2.1): `HasApprovalFlow`, submit on create or `POST /{id}/submit`, edit/delete guards
  while awaiting approval, `approvable_types` registration, workflow seeder with stage options, approval listener
  (lifecycle start, `on: approved` number, notifications), `workflow.type` (approvable_types key), workflow
  feature tests (stages in order, checklist, reject with reason, return/resubmit, idempotent completion).
- `on_approved.provision_user` (laravel-authentication 3.2): `<users column>: <field>` map checked against the users
  table when generating; `UserProvisioner::provisionFor()` in a savepoint of the completion transaction (a 409
  refusal still completes the approval and is reported to the requester); `match` / `force_link`; privileged user
  columns refused.
- Targets laravel-support ^1.3, laravel-authentication ^3.2 and laravel-approval-flow ^2.1 (composer `suggest`).
- `approved_at` on workflow tables: written once by the approval listener, the guard against redelivered events
  (no cache needed). The workflow seeder creates the provision_user role; an unknown role is handled like a 409.
- Default `ApprovalFlow::resolveActorNamesUsing()` (one query) in workflow module providers, unless the app set one.
- Safety: only files carrying the `Generated by esol:make-module` marker are reused or overwritten (even with
  `--force`); framework/package table, config and class names are reserved; the migration fails if the table
  already exists; approved records are final (PUT/DELETE 409).
