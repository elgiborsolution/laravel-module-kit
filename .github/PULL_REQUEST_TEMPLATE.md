## Summary
<!-- What changes and why. Link the issue. -->

## Breaking changes / upgrade steps
<!-- "None", or what apps must change. Breaking → next major + UPGRADE.md. -->

## Checklist
- [ ] Tests added or updated; a behaviour fix starts with a failing test
- [ ] `composer test`, `composer validate --strict`, `composer audit` pass (and `composer openapi:check` / PHPStan where the repo has them)
- [ ] Money stays bcmath numeric strings — no float casts in money paths
- [ ] New or changed abilities are 3-segment `Module.Resource.Action` and listed in config `permissions`
- [ ] Tenant comes from the resolver, never a raw header without authorization
- [ ] Webhooks verify signatures and are idempotent on provider retries
- [ ] Migrations: released ones untouched; new ones rerun-safe on MySQL, PostgreSQL and SQLite
- [ ] CHANGELOG entry (Keep a Changelog) with the proposed version; README / AGENTS.md / llms.txt updated if behaviour or config changed

## Test plan
<!-- Commands run and results; harness run (MySQL + PostgreSQL) for cross-package changes. -->
