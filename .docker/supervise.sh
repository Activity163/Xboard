#!/bin/sh
# Lightweight PID 1 process supervisor for the all-in-one Xboard container.
#
# The previous Python supervisord implementation kept a ~24 MiB Python process
# resident just to watch three children. This shell version uses no extra
# runtime, forwards graceful shutdown to each role, and exits non-zero when a
# required child dies so Docker's restart policy can bring the container back.
set -u

PID_REDIS=""
PID_WEB=""
PID_QUEUE=""
PID_HORIZON=""
PID_CADDY=""

stop_pid() {
    pid="$1"
    [ -n "$pid" ] || return 0
    kill -TERM "$pid" 2>/dev/null || true
    wait "$pid" 2>/dev/null || true
}

stop_all() {
    # Stop queue consumers first so an in-flight traffic job can finish while
    # Redis is still available. Redis is stopped last.
    stop_pid "$PID_HORIZON"
    stop_pid "$PID_QUEUE"
    stop_pid "$PID_CADDY"
    stop_pid "$PID_WEB"
    stop_pid "$PID_REDIS"
}

on_signal() {
    trap - TERM INT
    echo "[supervisor] stopping children"
    stop_all
    echo "[supervisor] stopped"
    exit 0
}

fail_child() {
    name="$1"
    pid="$2"
    code=0
    wait "$pid" 2>/dev/null || code=$?
    trap - TERM INT
    echo "[supervisor] ${name} (pid ${pid}) exited with status ${code}; stopping container" >&2
    stop_all
    exit "${code:-1}"
}

trap on_signal TERM INT

if [ "${ENABLE_REDIS:-true}" = "true" ]; then
    # Redis is an in-process cache/queue for this single container. Avoid RDB
    # fork/COW spikes and bound worst-case growth; queued traffic jobs are
    # short-lived and survive worker restarts within the running container.
    su-exec redis redis-server --dir /data --save "" --appendonly no --port 0 \
        --unixsocket /data/redis.sock --unixsocketperm 777 \
        --maxmemory 128mb --maxmemory-policy noeviction &
    PID_REDIS=$!
    i=0
    while [ "$i" -lt 50 ]; do
        [ -S /data/redis.sock ] && break
        kill -0 "$PID_REDIS" 2>/dev/null || fail_child redis "$PID_REDIS"
        i=$((i + 1))
        sleep 0.1
    done
    if [ ! -S /data/redis.sock ]; then
        echo "[supervisor] redis socket did not become ready" >&2
        stop_all
        exit 1
    fi
fi

if [ "${ENABLE_WEB:-true}" = "true" ]; then
    su-exec www php /www/artisan octane:start \
        --host="${OCTANE_HOST}" --port="${OCTANE_PORT}" \
        --workers="${OCTANE_WORKERS}" --task-workers="${OCTANE_TASK_WORKERS}" \
        --max-requests="${OCTANE_MAX_REQUESTS}" &
    PID_WEB=$!
fi

if [ "${ENABLE_HORIZON:-false}" = "true" ]; then
    # Explicit opt-in: the legacy Horizon dashboard queue backend.
    su-exec www php /www/artisan horizon &
    PID_HORIZON=$!
elif [ "${ENABLE_QUEUE_WORKER:-true}" = "true" ]; then
    # One direct Laravel queue worker replaces Horizon's master + supervisor +
    # per-queue workers for the single traffic_fetch queue used by this panel.
    su-exec www php /www/artisan queue:work redis \
        --queue=traffic_fetch,default --sleep=1 --tries=3 --timeout=30 \
        --memory="${QUEUE_WORKER_MEMORY_MB:-64}" --backoff=1 \
        --max-time="${QUEUE_WORKER_MAX_TIME:-3600}" \
        --max-jobs="${QUEUE_WORKER_MAX_JOBS:-10000}" &
    PID_QUEUE=$!
fi

if [ "${ENABLE_CADDY:-false}" = "true" ]; then
    caddy run --config /etc/caddy/Caddyfile --adapter caddyfile &
    PID_CADDY=$!
fi

echo "[supervisor] redis=${PID_REDIS:-off} web=${PID_WEB:-off} queue=${PID_QUEUE:-off} horizon=${PID_HORIZON:-off} caddy=${PID_CADDY:-off}"

while :; do
    sleep 2
    for role in redis web queue horizon caddy; do
        case "$role" in
            redis) pid="$PID_REDIS" ;;
            web) pid="$PID_WEB" ;;
            queue) pid="$PID_QUEUE" ;;
            horizon) pid="$PID_HORIZON" ;;
            caddy) pid="$PID_CADDY" ;;
        esac
        if [ -n "$pid" ] && ! kill -0 "$pid" 2>/dev/null; then
            fail_child "$role" "$pid"
        fi
    done
done
