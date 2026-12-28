#!/usr/bin/env bash
# Turn a laravel-starter checkout into the generated-code fixture app: lookup models, the kit (path repository),
# larastan. Usage: fixture/setup.sh <starter-dir> <module-kit-dir>
set -euo pipefail
APP=$(cd "$1" && pwd)
KIT=$(cd "$2" && pwd)

cp -R "$KIT/fixture/app/." "$APP/app/"
cp -R "$KIT/fixture/database/." "$APP/database/"
cp "$KIT/fixture/phpstan.neon" "$APP/phpstan-modules.neon"
mkdir -p "$APP/modules"
cp "$KIT"/tests/Fixtures/specs/*.yaml "$APP/modules/"

cd "$APP"
# Package versions the generated code targets (newer than the starter's constraints). Unreleased siblings use a
# VCS repository entry on their branch until the coordinator tags them.
SIBLINGS=(
  "elgibor-solution/laravel-support:^1.3"
  "elgibor-solution/laravel-authentication:^3.2"
  "e-solution/laravel-approval-flow:dev-feat/2.1-registration-workflows as 2.1.0" # E1, unreleased (PR #10)
)
composer config repositories.approval-flow '{"type": "vcs", "url": "https://github.com/elgiborsolution/laravel-approval-flow"}'

composer config repositories.module-kit "{\"type\": \"path\", \"url\": \"$KIT\", \"options\": {\"symlink\": false}}"
composer require --no-interaction --no-update "${SIBLINGS[@]}"
composer require --dev --no-interaction --no-update elgibor-solution/laravel-module-kit:@dev larastan/larastan:^3.0
composer update --no-interaction --no-progress -W elgibor-solution/laravel-module-kit larastan/larastan "${SIBLINGS[@]%%:*}"
cp -n .env.example .env
php artisan key:generate --ansi
