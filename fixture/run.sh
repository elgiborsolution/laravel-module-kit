#!/usr/bin/env bash
# In the fixture app: generate every spec in modules/, check idempotency, run the generated tests, PHPStan level 8.
# Usage (from the app dir): run.sh <spec>...   (default: modules/*.yaml)
set -euo pipefail
specs=("$@")
[ ${#specs[@]} -gt 0 ] || specs=(modules/*.yaml)

for spec in "${specs[@]}"; do
  start=$(date +%s%N)
  php artisan esol:make-module "$spec"
  echo "generated $spec in $(( ($(date +%s%N) - start) / 1000000 )) ms (wall, incl. artisan boot)"
  # Idempotent: a second run finds nothing to change and writes nothing.
  php artisan esol:make-module "$spec" | tee /tmp/second-run.txt
  if grep -Eq '\| (create|overwrite) ' /tmp/second-run.txt; then echo "second run of $spec is not a no-op" >&2; exit 1; fi
done

php artisan test --compact tests/Feature/Modules  # the starter suite itself assumes the envelope is off
vendor/bin/phpstan analyse -c phpstan-modules.neon --memory-limit=1G --no-progress
