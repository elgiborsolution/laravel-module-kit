# Upgrade guide

## 1.0 to 1.1

Nothing to do. Every 1.0 spec stays valid and generates byte-identical files, so regenerating an existing module
changes nothing. `kind: report` is opt-in. To use it, write a spec with `kind: report` over a model you already
have (see the README section "Reports"). The model's related models need factories for the generated test.

## 1.0.0

First release; nothing to upgrade. Requires PHP ^8.3, Laravel 12 or 13 (dev dependency).
