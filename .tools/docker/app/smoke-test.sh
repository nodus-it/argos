#!/usr/bin/env bash
# smoke-test.sh — checks a finished app image the way it ships: without dev
# packages, against a throwaway SQLite database.
#
# Usage: smoke-test.sh <image>
set -euo pipefail
IFS=$'\n\t'

image="${1:?usage: smoke-test.sh <image>}"
port="${SMOKE_PORT:-18099}"
name="argos-smoke-$$"

cleanup() { docker rm -f "$name" >/dev/null 2>&1 || true; }
trap cleanup EXIT

docker run --rm --entrypoint php "$image" -r \
    'exit(function_exists("imagewebp") && function_exists("imagejpeg") ? 0 : 1);' \
    || { echo "smoke: gd lacks WebP or JPEG support" >&2; exit 1; }

# The entrypoint needs the whole stack; of its work only the signing keys matter here.
docker run -d --name "$name" -p "127.0.0.1:${port}:8000" \
    -e APP_ENV=production -e APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" \
    -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: \
    -e CACHE_STORE=array -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync \
    --entrypoint sh "$image" -c \
    'php artisan passport:keys --force --no-interaction && exec php artisan serve --host=0.0.0.0 --port=8000' >/dev/null

status=000
for _ in $(seq 1 30); do
    status="$(curl -s -o /dev/null -w '%{http_code}' -X POST "http://127.0.0.1:${port}/mcp" \
        -H 'Content-Type: application/json' -H 'Accept: application/json' \
        -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' || true)"
    [[ "$status" == "000" ]] || break
    sleep 1
done

if [[ "$status" != "401" ]]; then
    echo "smoke: POST /mcp answered ${status}, expected 401" >&2
    docker logs "$name" 2>&1 | tail -n 40 >&2
    exit 1
fi
echo "smoke: ok"
