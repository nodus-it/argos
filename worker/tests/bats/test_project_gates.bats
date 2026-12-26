#!/usr/bin/env bats
# Own gates of a repository (.argos/gates/*.sh) and the static Compose check.

bats_require_minimum_version 1.5.0

setup() {
    SCRIPT=".tools/docker/worker/workspace/run-gates.sh"
    export ARGOS_AGENT_LIB_DIR="$PWD/worker/lib"
    rm -rf /workspace
    mkdir -p /workspace/.argos/gates
    git -C /workspace init -q
    # Stands in for docker-compose: a stack is invalid when it says so.
    export ARGOS_COMPOSE_BIN="$BATS_TEST_TMPDIR/docker-compose"
    printf '#!/usr/bin/env bash\n! grep -q broken ./*compose.y*ml\n' > "$ARGOS_COMPOSE_BIN"
    chmod +x "$ARGOS_COMPOSE_BIN"
}

teardown() {
    rm -rf /workspace
}

@test "own gates run in the checkout and report by exit code" {
    echo '[[ -d .argos/gates ]]' > /workspace/.argos/gates/yaml-lint.sh
    printf 'echo "line 3 is wrong"\nexit 1\n' > /workspace/.argos/gates/spelling.sh
    run --separate-stderr bash "$SCRIPT" --run r1
    [ "$status" -eq 0 ]
    [ "$(printf '%s' "$output" | jq -r '.yaml_lint + "," + .spelling + "," + .pest')" = "pass,fail,skip" ]
    run bash "$SCRIPT" --log-path spelling r1
    grep -q 'line 3 is wrong' "$output"
}

@test "an own gate cannot replace a built-in one" {
    echo 'exit 0' > /workspace/.argos/gates/pest.sh
    run --separate-stderr bash "$SCRIPT" --run r1
    [ "$(printf '%s' "$output" | jq -r '.pest + "," + .project_gates')" = "skip,fail" ]
}

@test "--only runs one own gate and refuses unknown ones" {
    echo 'exit 0' > /workspace/.argos/gates/one.sh
    echo 'exit 0' > /workspace/.argos/gates/two.sh
    run --separate-stderr bash "$SCRIPT" --run r1 --only two
    [ "$(printf '%s' "$output" | jq -r '(.one // "none") + "," + .two')" = "none,pass" ]
    run bash "$SCRIPT" --run r1 --only three
    [ "$status" -eq 2 ]
}

@test "every compose stack is checked" {
    mkdir -p /workspace/stacks/web /workspace/vendor/x
    echo 'services: {}' > /workspace/docker-compose.yml
    echo 'broken' > /workspace/vendor/x/compose.yml
    run --separate-stderr bash "$SCRIPT" --run r1
    [ "$(printf '%s' "$output" | jq -r '.compose')" = "pass" ]
    echo 'broken' > /workspace/stacks/web/compose.yaml
    run --separate-stderr bash "$SCRIPT" --run r2
    [ "$(printf '%s' "$output" | jq -r '.compose')" = "fail" ]
}
