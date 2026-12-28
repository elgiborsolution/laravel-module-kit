#!/usr/bin/env bash
# In the fixture app: generate every spec in modules/, check idempotency, run the generated tests, PHPStan level 8.
# Usage (from the app dir): run.sh <spec>...   (default: modules/*.yaml)
set -euo pipefail
specs=("$@")
[ ${#specs[@]} -gt 0 ] || specs=(modules/*.yaml)

# provision_user is checked against the users table: generate against a migrated SQLite file (the test jobs may
# use :memory: or a server database).
gen_db="$PWD/database/module-kit.sqlite"
rm -f "$gen_db" && touch "$gen_db"
gen() { DB_CONNECTION=sqlite DB_DATABASE="$gen_db" php artisan "$@"; }
gen migrate --force --quiet

for spec in "${specs[@]}"; do
  start=$(date +%s%N)
  gen esol:make-module "$spec"
  echo "generated $spec in $(( ($(date +%s%N) - start) / 1000000 )) ms (wall, incl. artisan boot)"
  # Idempotent: a second run finds nothing to change and writes nothing.
  gen esol:make-module "$spec" | tee /tmp/second-run.txt
  if grep -Eq '\| (create|overwrite) ' /tmp/second-run.txt; then echo "second run of $spec is not a no-op" >&2; exit 1; fi
done

php artisan test --compact tests/Feature/Modules  # the starter suite itself assumes the envelope is off
vendor/bin/phpstan analyse -c phpstan-modules.neon --memory-limit=1G --no-progress
