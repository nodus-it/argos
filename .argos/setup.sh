#!/usr/bin/env bash
# Setup for a fresh Argos worktree. Idempotent, non-interactive.
set -euo pipefail

[ -f .env ] || cp .env.example .env

# set_env KEY VALUE: replace (also commented-out) line or append.
set_env() {
  local k="$1" v="$2"
  if grep -qE "^#? *${k}=" .env; then
    sed -i -E "s|^#? *${k}=.*|${k}=${v}|" .env
  else
    printf '%s=%s\n' "$k" "$v" >> .env
  fi
}

# A dev environment (the example has no APP_ENV, so Laravel would assume production).
set_env APP_ENV local

# Task DB/Redis settings: Argos writes them to .env; if the example had them
# commented out and they are missing, take them from the task env file.
if ! grep -qE '^DB_HOST=' .env; then
  if [ -f .agent/task-env.json ] && command -v jq >/dev/null; then
    while IFS=$'\t' read -r k v; do set_env "$k" "$v"; done \
      < <(jq -r 'to_entries[] | [.key, (.value|tostring)] | @tsv' .agent/task-env.json)
  else
    touch database/database.sqlite
    set_env DB_CONNECTION sqlite
    set_env DB_DATABASE "$PWD/database/database.sqlite"
  fi
fi

composer install --no-interaction --prefer-dist --no-progress

grep -qE "^APP_KEY=.+" .env || { grep -qE "^#? *APP_KEY=" .env || echo "APP_KEY=" >> .env; sed -i -E "s/^#? *APP_KEY=.*/APP_KEY=/" .env; [ -n "${APP_KEY:-}" ] && set_env APP_KEY "$APP_KEY" || php artisan key:generate --force; }
php artisan migrate --force

npm ci --ignore-scripts --no-audit --no-fund
npm run build
