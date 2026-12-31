#!/bin/bash
# Local trial runtime for macOS, bound to 127.0.0.1. Usage: scripts/local-runtime.sh start|status|stop
# Data and secrets live in the git-ignored .local folder; stop never deletes anything.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
state="$root/.local/runtime"
php="${IDPS_PHP:-/Applications/MAMP/bin/php/php8.4.1/bin/php}"
mysqld="${IDPS_MYSQLD:-$(command -v mysqld || true)}"
umask 077
mkdir -p "$state"

# The pid file alone is not trusted: the process must still be the program we started.
running() {
  local pid
  [ -f "$state/$1.pid" ] || return 1
  pid="$(cat "$state/$1.pid")"
  [[ "$(ps -p "$pid" -o command= 2>/dev/null)" == *"$2"* ]]
}
listening() { lsof -nP -iTCP:"$1" -sTCP:LISTEN >/dev/null 2>&1; }

names=(mysql backend frontend queue scheduler ai)
marks=("$root/.local/mysql/data" "127.0.0.1:8000" "--port 5173" "queue:work" "schedule:work" "app.main:app")
ports=(3306 8000 5173 "" "" 8001)

launch() { # index, directory, command...
  local name="${names[$1]}" mark="${marks[$1]}" port="${ports[$1]}" directory="$2"
  shift 2
  if running "$name" "$mark"; then echo "$name: already running"; return; fi
  if [ -n "$port" ] && listening "$port"; then echo "$name: port $port is used by another program" >&2; exit 1; fi
  (cd "$directory" && exec nohup "$@" >"$state/$name.log" 2>&1 </dev/null) &
  echo $! >"$state/$name.pid"
  if [ -n "$port" ]; then
    for _ in $(seq 60); do listening "$port" && break; sleep 0.5; done
    listening "$port" || { echo "$name: did not start, see $state/$name.log" >&2; exit 1; }
  fi
  echo "$name: started"
}

case "${1:-status}" in
  start)
    [ -d "$root/.local/mysql/data" ] || { echo "Database folder is missing: $root/.local/mysql/data" >&2; exit 1; }
    [ -f "$root/apps/backend/.env" ] || { echo "apps/backend/.env is missing" >&2; exit 1; }
    launch 0 "$root/.local/mysql" "$mysqld" --no-defaults --datadir="$root/.local/mysql/data" --port=3306 --bind-address=127.0.0.1 --socket=/tmp/idps-local.sock --mysqlx=OFF --default-time-zone=+00:00
    export PHP_CLI_SERVER_WORKERS=4
    launch 1 "$root/apps/backend/public" "$php" -S 127.0.0.1:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
    unset PHP_CLI_SERVER_WORKERS
    launch 2 "$root/apps/frontend" node node_modules/vite/bin/vite.js --host 127.0.0.1 --port 5173 --strictPort
    launch 3 "$root/apps/backend" "$php" artisan queue:work database --sleep=2 --tries=3 --timeout=240 --no-interaction
    launch 4 "$root/apps/backend" "$php" artisan schedule:work --no-interaction
    if [ -x "$root/.local/ai-venv/bin/python" ]; then
      # Passed through the environment so the key never appears in the process list or logs.
      IDPS_AI_SERVICE_KEY="$(sed -n 's/^IDPS_AI_SERVICE_KEY=//p' "$root/apps/backend/.env" | tail -1)"
      export IDPS_AI_SERVICE_KEY IDPS_AI_ARTIFACT_DIR="$root/.local/ai-artifacts"
      launch 5 "$root/services/ai" "$root/.local/ai-venv/bin/python" -B -m uvicorn app.main:app --host 127.0.0.1 --port 8001
    else
      echo "ai: skipped, .local/ai-venv is not installed"
    fi
    echo "Open http://127.0.0.1:5173"
    ;;
  stop)
    for i in 5 4 3 2 1 0; do
      if running "${names[$i]}" "${marks[$i]}"; then
        pid="$(cat "$state/${names[$i]}.pid")"
        pkill -P "$pid" 2>/dev/null || true
        kill "$pid"
        for _ in $(seq 60); do kill -0 "$pid" 2>/dev/null || break; sleep 0.5; done
        echo "${names[$i]}: stopped"
      fi
      rm -f "$state/${names[$i]}.pid"
    done
    ;;
  status)
    for i in 0 1 2 3 4 5; do running "${names[$i]}" "${marks[$i]}" && echo "${names[$i]}: running" || echo "${names[$i]}: stopped"; done
    ;;
  *) echo "Usage: $0 start|status|stop" >&2; exit 2 ;;
esac
