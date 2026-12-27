#!/usr/bin/env bash
# Run the job worker and the HTTP server in one container. If either exits,
# stop the other so the restart policy starts both again.
set -uo pipefail

php /app/bin/worker.php &
worker=$!

php -S "0.0.0.0:${SONGGRAB_PORT:-8080}" -t /app/public /app/public/index.php &
server=$!

shutdown() {
    trap - TERM INT
    kill "$worker" "$server" 2>/dev/null || true
    wait "$worker" 2>/dev/null || true
    wait "$server" 2>/dev/null || true
}

trap shutdown TERM INT

set +e
wait -n "$worker" "$server"
status=$?
set -e

shutdown
exit "$status"
