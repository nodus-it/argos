#!/usr/bin/env bash
# lib/project_gates.sh — checks beyond the built-in PHP gates: the scripts a
# repository keeps in .argos/gates/, and a static check of its Docker Compose
# stacks (nothing is started).
#
# Functions:
#   project_gates_names             names of the gates this checkout has
#   project_gates_run  ITERATION    run them, print JSON, write logs
#
# Works on the checkout in QUALITY_DIR, logs like quality.sh.

# shellcheck shell=bash

# project_gates_is_builtin: Whether a name belongs to a built-in gate.
# Args: $1=name
# Returns: 0 when it does, 1 otherwise
project_gates_is_builtin() {
    case "$1" in
        artisan|pint|pest|phpunit|phpstan|migrations|debug_code|test_presence|compose|project_gates) return 0 ;;
        *) return 1 ;;
    esac
}

# project_gates_script: The script of an own gate.
# Args: $1=gate name (dashes of the file name are underscores)
# Output: absolute path, or nothing when there is none.
project_gates_script() {
    local file
    for file in "${QUALITY_DIR:-/workspace}"/.argos/gates/*.sh; do
        [[ -f "$file" ]] || continue
        if [[ "$(basename "$file" .sh | tr '-' '_')" == "$1" ]]; then
            printf '%s' "$file"
            return 0
        fi
    done
    return 0
}

# project_gates_compose_dirs: Folders with a Compose stack, at most three deep.
# Output: NUL-separated absolute paths.
project_gates_compose_dirs() {
    local file
    while IFS= read -r -d '' file; do
        printf '%s\0' "${file%/*}"
    done < <(find "${QUALITY_DIR:-/workspace}" -maxdepth 4 \
        \( -name vendor -o -name node_modules -o -name .git -o -name .agent \) -prune -o \
        -type f \( -name compose.yml -o -name compose.yaml -o -name docker-compose.yml -o -name docker-compose.yaml \) \
        -print0) | sort -zu
}

# project_gates_names: Names of the gates that apply to this checkout.
# `project_gates` stands for a script whose name cannot be used.
# Output: one name per line.
project_gates_names() {
    local file name invalid=0
    local -a stacks=()
    mapfile -d '' -t stacks < <(project_gates_compose_dirs)
    if (( ${#stacks[@]} > 0 )); then
        echo compose
    fi
    for file in "${QUALITY_DIR:-/workspace}"/.argos/gates/*.sh; do
        [[ -f "$file" ]] || continue
        name="$(basename "$file" .sh | tr '-' '_')"
        if [[ "$name" =~ ^[a-z_]{1,32}$ ]] && ! project_gates_is_builtin "$name"; then
            printf '%s\n' "$name"
        else
            invalid=1
        fi
    done
    if (( invalid )); then
        echo project_gates
    fi
    return 0
}

# project_gates_compose: Validate every Compose stack. Variables and env
# files stay unresolved: a checkout has no production .env.
# Returns: 0 when all are valid, 1 otherwise. Findings go to stdout.
project_gates_compose() {
    local dir failed=0 bin="${ARGOS_COMPOSE_BIN:-/opt/argos/bin/docker-compose}"
    if [[ ! -x "$bin" ]]; then
        echo "docker-compose is not available in this container"
        return 1
    fi
    while IFS= read -r -d '' dir; do
        printf '== %s\n' "${dir#"${QUALITY_DIR:-/workspace}"}/"
        (cd "$dir" && "$bin" config --quiet --no-interpolate --no-env-resolution) 2>&1 || failed=1
    done < <(project_gates_compose_dirs)
    return "$failed"
}

# project_gates_run: Run the gates of this checkout (QUALITY_ONLY: just that
# one). A script passes with exit code 0 and gets 15 minutes.
# Args: $1=iteration (used in log file names)
# Output: JSON object on stdout.
project_gates_run() {
    local iteration="${1:-1}" gates='{}' name log ok
    while IFS= read -r name; do
        [[ -z "${QUALITY_ONLY:-}" || "${QUALITY_ONLY:-}" == "$name" ]] || continue
        log="${QUALITY_DIR:-/workspace}/.agent/logs/${name}.${iteration}.log"
        ok=pass
        case "$name" in
            compose) project_gates_compose &> "$log" || ok=fail ;;
            project_gates)
                echo "Names in .argos/gates/ may only contain a-z, - and _ (at most 32 characters) and must not be the name of a built-in gate." > "$log"
                ok=fail
                ;;
            *) (cd "${QUALITY_DIR:-/workspace}" && timeout 900 bash "$(project_gates_script "$name")") &> "$log" < /dev/null || ok=fail ;;
        esac
        gates="$(printf '%s' "$gates" | jq --arg name "$name" --arg ok "$ok" '.[$name] = $ok')"
    done < <(project_gates_names)
    printf '%s' "$gates"
}
