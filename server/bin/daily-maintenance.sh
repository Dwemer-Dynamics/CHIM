#!/bin/bash
# Startup and cron run as www-data. Keep one success date per job on the same inode we lock.
set -eu
cd "$(dirname "$0")/.."
job=$1
case "$job" in
    log|message) ;;
    *) exit 2 ;;
esac

exec 2>>log/maintenance.out
trap 'status=$?; echo "$(date -Is) $job maintenance failed (exit $status)" >&2' ERR
stamp="cache/$job-maintenance.last"
exec 9>>"$stamp"
flock -n -E 75 9 || {
    status=$?
    if [ "$status" -eq 75 ]; then exit 0; fi
    echo "Cannot lock $stamp" >&2
    exit "$status"
}

today=$(date +%F)
last=$(cat "$stamp")
if [ "$last" = "$today" ]; then exit 0; fi
/usr/bin/timeout -k 5s 600s "$2" "bin/$job-maintenance.php"
printf '%s\n' "$today" > "$stamp"
