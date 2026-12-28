# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [SemVer](https://semver.org/).

## [Unreleased] - proposed 1.0.0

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
