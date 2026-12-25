#!/usr/bin/env bash
# Starts, stops and checks the two long-running chim processes:
#   notify-server     (bin/notify-server.php: WebSocket 127.0.0.1:8101, internal HTTP 127.0.0.1:8102)
#   worker-supervisor (bin/worker-supervisor.php: background workers)
#
# Usage: chim-services.sh start|stop|restart|status
# Output of each process goes to $CHIM_DIR/log/<name>.out

set -u
CHIM_DIR="${CHIM_DIR:-/opt/chim}"
PHP="${PHP:-php}"
RUN_DIR="${RUN_DIR:-$HOME/.chim-services}"
SERVICES=(notify-server worker-supervisor)

mkdir -p "$RUN_DIR"

pid_of() {
    local pidfile="$RUN_DIR/$1.pid"
    [[ -f "$pidfile" ]] || return 1
    local pid
    pid="$(cat "$pidfile")"
    if kill -0 "$pid" 2>/dev/null && grep -q "bin/$1.php" "/proc/$pid/cmdline" 2>/dev/null; then
        echo "$pid"
        return 0
    fi
    rm -f "$pidfile"
    return 1
}

start_one() {
    local name="$1" pid
    if pid="$(pid_of "$name")"; then
        echo "$name already running (pid $pid)"
        return 0
    fi
    # A copy started by hand, outside this script, would hold the port or the lock.
    if pgrep -f "bin/$name.php" >/dev/null; then
        echo "$name is already running outside this script (pid $(pgrep -f "bin/$name.php" | tr '\n' ' '))"
        return 0
    fi
    cd "$CHIM_DIR" || { echo "cannot cd to $CHIM_DIR"; return 1; }
    # Its own session: closing the shell that started it (a wsl.exe call, for example) sends SIGHUP to the whole
    # process group. nohup protects the PHP process itself but not the workers the supervisor launches.
    setsid nohup "$PHP" "bin/$name.php" >>"log/$name.out" 2>&1 </dev/null &
    echo $! >"$RUN_DIR/$name.pid"
    sleep 1
    if pid="$(pid_of "$name")"; then
        echo "$name started (pid $pid), output in $CHIM_DIR/log/$name.out"
    else
        echo "$name failed to start; last lines of $CHIM_DIR/log/$name.out:"
        tail -n 20 "$CHIM_DIR/log/$name.out"
        return 1
    fi
}

stop_one() {
    local name="$1" pid
    if ! pid="$(pid_of "$name")"; then
        echo "$name not running"
        return 0
    fi
    kill -TERM "$pid"
    # The supervisor stops after the worker run in progress (up to --max-seconds, 120 s).
    for _ in $(seq 1 130); do
        kill -0 "$pid" 2>/dev/null || break
        sleep 1
    done
    if kill -0 "$pid" 2>/dev/null; then
        echo "$name did not stop in time, killing pid $pid"
        kill -KILL "$pid"
    fi
    rm -f "$RUN_DIR/$name.pid"
    echo "$name stopped"
}

status_one() {
    local name="$1" pid
    if pid="$(pid_of "$name")"; then
        echo "$name running (pid $pid)"
    elif pgrep -f "bin/$name.php" >/dev/null; then
        echo "$name running outside this script (pid $(pgrep -f "bin/$name.php" | tr '\n' ' '))"
    else
        echo "$name stopped"
    fi
}

case "${1:-}" in
    start)   for s in "${SERVICES[@]}"; do start_one "$s"; done ;;
    stop)    for s in "${SERVICES[@]}"; do stop_one "$s"; done ;;
    restart) for s in "${SERVICES[@]}"; do stop_one "$s"; done
             for s in "${SERVICES[@]}"; do start_one "$s"; done ;;
    status)  for s in "${SERVICES[@]}"; do status_one "$s"; done ;;
    *) echo "Usage: $0 start|stop|restart|status"; exit 1 ;;
esac
