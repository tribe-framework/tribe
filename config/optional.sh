#!/bin/bash

COMPOSE=/workdir/docker-compose.yml

compose_re() {
    printf '^([[:space:]]*)%s-[[:space:]]*(\\./)?%s[[:space:]]*$' "$1" "$2"
}

base_path() {
    printf 'config/docker-compose\\.(%s)\\.yml' "$1"
}

optional_path() {
    printf 'config/%s/docker-compose\\.%s\\.yml' "$1" "$1"
}

included() {
    [ -f "$COMPOSE" ] && grep -Eq "$(compose_re '' "$1")" "$COMPOSE"
}

include_file() {
    local line="config/$1/docker-compose.$1.yml" off_re base_re next
    off_re=$(compose_re '#[[:space:]]*' "$(optional_path "$1")")
    base_re=$(compose_re '' "$(base_path "$2")")
    if grep -Eq "$off_re" "$COMPOSE"; then
        next=$(sed -E "s@$off_re@\\1- $line@" "$COMPOSE")
    else
        next=$(sed -E "s@$base_re@&\\n\\1- $line@" "$COMPOSE")
    fi
    printf '%s\n' "$next" | grep -Eq "$(compose_re '' "$(optional_path "$1")")" || return 1
    printf '%s\n' "$next" > "$COMPOSE"
}

exclude_file() {
    local next
    next=$(sed -E "s@$(compose_re '' "$(optional_path "$1")")@\\1# - config/$1/docker-compose.$1.yml@" "$COMPOSE")
    printf '%s\n' "$next" > "$COMPOSE"
}

own_label() {
    docker inspect -f "{{index .Config.Labels \"com.docker.compose.$1\"}}" "$(hostname)"
}

compose() {
    local dir project
    if ! docker compose version >/dev/null 2>&1; then
        apk add --no-cache docker-cli-compose >/dev/null || return 1
    fi
    dir=$(own_label project.working_dir) && project=$(own_label project) || return 1
    if [ ! -e "$dir" ]; then
        mkdir -p "$(dirname "$dir")" && ln -s /workdir "$dir" || return 1
    fi
    if [ ! "$dir" -ef /workdir ]; then
        echo "Could not open the project folder $dir. Switch it on the host instead."
        return 1
    fi
    echo "\$ docker compose $*"
    (cd "$dir" && docker compose -p "$project" --ansi never --progress plain "$@")
}

switch_optional() {
    local name=$1 state=$2 file="config/$1/docker-compose.$1.yml" before
    if [ ! -f "/workdir/$file" ]; then
        echo "$file is missing. Update the framework first."
        return 1
    fi
    if [ "$state" = on ]; then
        included "$(optional_path "$name")" && { echo "Already on."; return 0; }
        before=$(cat "$COMPOSE")
        include_file "$name" 'tribe|thread' || { echo "docker-compose.yml has no include to add $file after."; return 1; }
        echo "Added $file to docker-compose.yml"
        if ! compose up -d --no-deps "$name"; then
            printf '%s\n' "$before" > "$COMPOSE"
            echo "Restored docker-compose.yml"
            return 1
        fi
    else
        included "$(optional_path "$name")" || { echo "Already off."; return 0; }
        compose rm --stop --force "$name" || return 1
        exclude_file "$name"
        echo "Commented out $file in docker-compose.yml"
    fi
}

write_job() {
    rm -f "$JOBS/job.tmp"
    echo "$*" > "$JOBS/job.tmp"
    mv -f "$JOBS/job.tmp" "$JOBS/job"
}

heartbeat() {
    while true; do touch "$JOBS/heartbeat"; sleep 3; done
}

start_stack() {
    docker run -d --rm --name "$(own_label project)_compose" --hostname "$(hostname)" --volumes-from "$(hostname)" alpine:3 \
        sh -c 'apk add --no-cache bash docker-cli docker-cli-compose docker-cli-buildx >/dev/null && exec bash /workdir/config/optional.sh up "$1"' sh "$1"
}

stack_up() {
    heartbeat &
    if compose up -d >> "$JOBS/log" 2>&1; then
        write_job "$1 up stack success"
    else
        write_job "$1 up stack error"
    fi
}

settle_job() {
    local id name state result
    docker wait "$(own_label project)_compose" >/dev/null 2>&1
    if [ -f "$JOBS/job" ] && read -r id name state result < "$JOBS/job" && [ "$result" = running ]; then
        write_job "$id $name $state error"
    fi
}

watch() {
    local id name state
    mkdir -p "$JOBS"
    chown 33:33 "$JOBS"
    heartbeat &
    settle_job
    while true; do
        if [ -f "$JOBS/request" ]; then
            read -r id name state < "$JOBS/request"
            rm -f "$JOBS/log"
            : > "$JOBS/log"
            write_job "$id $name $state running"
            rm -f "$JOBS/request"
            case "$name $state" in
                'centrifugo on'|'centrifugo off'|'cronicle on'|'cronicle off')
                    if switch_optional "$name" "$state" >> "$JOBS/log" 2>&1; then
                        write_job "$id $name $state success"
                    else
                        write_job "$id $name $state error"
                    fi
                    ;;
                'up stack')
                    start_stack "$id" >> "$JOBS/log" 2>&1
                    settle_job
                    ;;
                *) write_job "$id $name $state error" ;;
            esac
        fi
        sleep 1
    done
}

JOBS=/uploads/.versions/optional

case "${1:-}" in
    watch) watch ;;
    up) stack_up "$2" ;;
esac
