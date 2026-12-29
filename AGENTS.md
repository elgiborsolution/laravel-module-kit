# elgibor-solution/laravel-module-kit

Dev-only generator: `php artisan esol:make-module {spec} {--dry-run} {--force}` turns a module spec (YAML/JSON,
`resources/module-spec.schema.json` v1) into app code built on the elgiborsolution packages. Namespace
`ElgiborSolution\ModuleKit`.

## Layout

| Path | Purpose |
|---|---|
| `resources/module-spec.schema.json` | The spec format (single source; the Angular schematic copies it). Keep names stable within version 1 |
| `src/Spec/SpecLoader.php` | Parse (YAML without tags/objects, or JSON) -> JSON Schema (opis) -> cross-field rules -> `ModuleSpec` |
| `src/Spec/{ModuleSpec,Field,Lookup,Attachment}.php` | Validated, typed spec |
| `src/Spec/{ReportSpec,ReportSpecLoader,Formula}.php` | `kind: report`: cross-field rules + build; the formula grammar (parsed at generate time, compiled to PHP, never eval'd) |
| `src/Generator/{ReportInspector,ReportCode}.php` | Report facts read from the app (models, relations, tables, columns; errors with paths) and report code fragments |
| `src/Generator/ModuleGenerator.php` | Spec + `Context` -> `list<GeneratedFile>`; pure, deterministic |
| `src/Generator/Context.php` | Class names + facts from the app (lookup tables/keys, installed package features) |
| `src/Generator/{Code,Php,OpenApi}.php` | Per-field fragments, escaped literals (`Php::str/val/arr/block/comment`), OpenAPI fragment |
| `resources/stubs/*.php` | Plain PHP templates (no eval); the newline after a closing `?>` is dropped, so leave an empty line after a line ending in an echo |
| `src/Console/MakeModuleCommand.php` | Load -> package check -> plan -> conflict check -> write -> register provider |
| `fixture/` | laravel-starter fixture app for CI: lookup models, the report fixture's source tables/models/factories/seeder, `setup.sh`, `run.sh`, PHPStan config for generated code |
| `tests/Fixtures/golden/` | Files kit 1.0.0 generated for the 3 crud fixtures (`GoldenOutputTest`) and kit 1.1.0 for the 2 report fixtures (`specs/` frozen copies, `ReportGenerationTest`). Must stay green: never regenerate them to make a change pass |

## Rules for changing the generator

- Spec values reach generated code only through `Php::*` (literals) or `Php::comment()` (comments). Never
  interpolate spec text raw into PHP.
- Generated code must follow the packages' LLM guide: tenant from `TenantResolver`, `unique(tenant_id, x)`,
  `Sequence::next()` inside `DB::transaction($fn, 3)`, side effects after commit, `can:` on every route,
  attachments authorized by the record policy only, no float money, allow-listed sort/filter.
- Every change to generated output must keep the fixture app green: `fixture/setup.sh <starter> .` then
  `fixture/run.sh` in the app (SQLite, MySQL 8.4, PostgreSQL 16, envelope on/off, PHPStan level 8).
- New spec keys: schema + `SpecLoader` (semantic rules with paths) + stubs + README spec table + tests.
- Backward compatibility: a crud spec valid under 1.0, and a report spec valid under 1.1, must generate byte-identical
  files (golden tests). New report behaviour is gated on the spec's version (`ReportSpec::v12()`). Report-only
  code goes in `report-*` stubs and the `ModuleGenerator::report()` branch.
- Reports: the API contract (row keys, `pivot`, `meta.period/pivot/totals`, detail `children`, CSV columns) is
  shared with the `@elgiborsolution/ui` report schematic. Change it only together with the UI, and record it in
  the README.
