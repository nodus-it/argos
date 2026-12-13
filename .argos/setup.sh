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

# Task DB/Redis settings: take them from .env, the process environment or the
# task env file (in that order) and write them to .env.
task_env() { # KEY -> value of .agent/task-env.json
  [ -f .agent/task-env.json ] && command -v jq >/dev/null && jq -r --arg k "$1" '.[$k] // empty' .agent/task-env.json || true
}
env_val() { # KEY -> .env value, else process env, else task env file
  local v
  v="$(grep -E "^$1=" .env | tail -1 | cut -d= -f2- || true)"
  [ -n "$v" ] || v="${!1:-}"
  [ -n "$v" ] || v="$(task_env "$1")"
  printf '%s' "$v"
}

if [ "$(env_val DB_CONNECTION)" = "mariadb" ] || [ "$(env_val DB_CONNECTION)" = "mysql" ]; then
  # config/database.php reads the server connection from ARGOS_DB_*, not DB_*.
  set_env DB_CONNECTION mariadb
  set_env ARGOS_DB_HOST "$(env_val DB_HOST)"
  set_env ARGOS_DB_PORT "$(env_val DB_PORT)"
  set_env ARGOS_DB_DATABASE "$(env_val DB_DATABASE)"
  set_env ARGOS_DB_USERNAME "$(env_val DB_USERNAME)"
  set_env ARGOS_DB_PASSWORD "$(env_val DB_PASSWORD)"
  for k in REDIS_HOST REDIS_PORT REDIS_PREFIX CACHE_PREFIX; do
    [ -z "$(env_val "$k")" ] || set_env "$k" "$(env_val "$k")"
  done
else
  touch database/database.sqlite
  set_env DB_CONNECTION sqlite
  set_env DB_DATABASE "$PWD/database/database.sqlite"
fi

composer install --no-interaction --prefer-dist --no-progress

grep -qE "^APP_KEY=.+" .env || { grep -qE "^#? *APP_KEY=" .env || echo "APP_KEY=" >> .env; sed -i -E "s/^#? *APP_KEY=.*/APP_KEY=/" .env; [ -n "${APP_KEY:-}" ] && set_env APP_KEY "$APP_KEY" || php artisan key:generate --force; }
php artisan migrate --force

npm ci --ignore-scripts --no-audit --no-fund
npm run build
