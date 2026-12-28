#!/usr/bin/env bash
# Turn a laravel-starter checkout into the generated-code fixture app: lookup models, the kit (path repository),
# larastan. Usage: fixture/setup.sh <starter-dir> <module-kit-dir>
set -euo pipefail
APP=$(cd "$1" && pwd)
KIT=$(cd "$2" && pwd)

cp -R "$KIT/fixture/app/." "$APP/app/"
cp -R "$KIT/fixture/database/." "$APP/database/"
cp -R "$KIT/fixture/tests/." "$APP/tests/"  # hand-written checks next to the generated tests
cp "$KIT/fixture/phpstan.neon" "$APP/phpstan-modules.neon"
mkdir -p "$APP/modules"
cp "$KIT"/tests/Fixtures/specs/*.yaml "$APP/modules/"

cd "$APP"
# Package versions the generated code targets (newer than the starter's constraints).
SIBLINGS=(
  "elgibor-solution/laravel-support:^1.3"
  "elgibor-solution/laravel-authentication:^3.2"
  "e-solution/laravel-approval-flow:^2.1"
)

composer config repositories.module-kit "{\"type\": \"path\", \"url\": \"$KIT\", \"options\": {\"symlink\": false}}"
composer require --no-interaction --no-update "${SIBLINGS[@]}"
composer require --dev --no-interaction --no-update elgibor-solution/laravel-module-kit:@dev larastan/larastan:^3.0
composer update --no-interaction --no-progress -W elgibor-solution/laravel-module-kit larastan/larastan "${SIBLINGS[@]%%:*}"
cp -n .env.example .env
php artisan key:generate --ansi
