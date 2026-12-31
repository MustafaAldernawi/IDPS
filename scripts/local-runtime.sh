#!/bin/bash
# Local trial runtime for macOS, bound to 127.0.0.1. Usage: scripts/local-runtime.sh start|status|stop|start-mysql|demo-reset|demo-start|demo-stop
# The demo commands use a separate idps_demo database, ports and storage. demo-reset recreates that database only.
# Data and secrets live in the git-ignored .local folder; stop never deletes anything.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
state="$root/.local/runtime"
first() { local path; for path in "$@"; do if [ -x "$path" ]; then echo "$path"; return; fi; done; }
php="${IDPS_PHP:-$(first /Applications/MAMP/bin/php/php8.4.1/bin/php /opt/homebrew/opt/php@8.4/bin/php /usr/local/opt/php@8.4/bin/php "$(command -v php || true)")}"
mysqld="${IDPS_MYSQLD:-$(first "$(command -v mysqld || true)" /opt/homebrew/opt/mysql@8.4/bin/mysqld /usr/local/opt/mysql@8.4/bin/mysqld)}"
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

names=(mysql backend frontend queue scheduler ai demo-backend demo-frontend demo-queue demo-scheduler)
marks=("$root/.local/mysql/data" "127.0.0.1:8000" "--port 5173" "queue:work" "schedule:work" "app.main:app" "127.0.0.1:8010" "--port 5174" "queue:work" "schedule:work")
ports=(3306 8000 5173 "" "" 8001 8010 5174 "" "")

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

start_mysql() {
  [ -d "$root/.local/mysql/data" ] || { echo "Database folder is missing: $root/.local/mysql/data" >&2; exit 1; }
  [ -f "$root/apps/backend/.env" ] || { echo "apps/backend/.env is missing" >&2; exit 1; }
  launch 0 "$root/.local/mysql" "$mysqld" --no-defaults --datadir="$root/.local/mysql/data" --port=3306 --bind-address=127.0.0.1 --socket=/tmp/idps-local.sock --mysqlx=OFF --default-time-zone=+00:00
}
stop_all() { # indexes...
  local i pid
  for i in "$@"; do
    if running "${names[$i]}" "${marks[$i]}"; then
      pid="$(cat "$state/${names[$i]}.pid")"
      pkill -P "$pid" 2>/dev/null || true
      kill "$pid"
      for _ in $(seq 60); do kill -0 "$pid" 2>/dev/null || break; sleep 0.5; done
      echo "${names[$i]}: stopped"
    fi
    rm -f "$state/${names[$i]}.pid"
  done
}
demo_env() { # Real environment variables take precedence over apps/backend/.env.
  export DB_DATABASE=idps_demo LARAVEL_STORAGE_PATH="$root/.local/demo-storage"
  mkdir -p "$LARAVEL_STORAGE_PATH"/{app,logs,framework/{cache/data,sessions,views}}
  demo_php=("$php" -d variables_order=EGPCS)
}

case "${1:-status}" in
  start)
    start_mysql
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
  start-mysql)
    start_mysql
    ;;
  stop)
    stop_all 9 8 7 6 5 4 3 2 1 0
    ;;
  demo-reset)
    start_mysql
    stop_all 9 8 7 6
    demo_env
    IDPS_SETUP_PASSWORD="$(cat "$root/.local/mysql/root-password")"
    export IDPS_SETUP_PASSWORD IDPS_SETUP_DATABASE=idps_demo
    "$php" "$root/scripts/reset_local_demo.php"
    cd "$root/apps/backend"
    "${demo_php[@]}" artisan migrate --database=mysql_migrations --force --no-interaction >"$state/demo-reset.log" 2>&1 || { echo "Migration failed, see $state/demo-reset.log" >&2; exit 1; }
    "$php" "$root/scripts/harden_local_mysql.php"
    unset IDPS_SETUP_PASSWORD
    echo "Writing demonstration data, about a minute..."
    "${demo_php[@]}" artisan db:seed --class=DemoOperationsSeeder --force --no-interaction
    echo "Accounts: .local/demo-accounts.json"
    ;;
  demo-start)
    start_mysql
    [ -f "$root/.local/demo-accounts.json" ] || { echo "Run demo-reset first" >&2; exit 1; }
    demo_env
    PHP_CLI_SERVER_WORKERS=4 launch 6 "$root/apps/backend/public" "${demo_php[@]}" -S 127.0.0.1:8010 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
    IDPS_API_TARGET=http://127.0.0.1:8010 VITE_IDPS_DEMO=1 launch 7 "$root/apps/frontend" node node_modules/vite/bin/vite.js --host 127.0.0.1 --port 5174 --strictPort
    launch 8 "$root/apps/backend" "${demo_php[@]}" artisan queue:work database --sleep=2 --tries=3 --timeout=240 --no-interaction
    launch 9 "$root/apps/backend" "${demo_php[@]}" artisan schedule:work --no-interaction
    # Browsers share cookies between ports of one host, so the demo uses the other local host name.
    echo "Open http://localhost:5174"
    ;;
  demo-stop)
    stop_all 9 8 7 6
    ;;
  status)
    for i in 0 1 2 3 4 5 6 7 8 9; do running "${names[$i]}" "${marks[$i]}" && echo "${names[$i]}: running" || echo "${names[$i]}: stopped"; done
    ;;
  *) echo "Usage: $0 start|status|stop|start-mysql|demo-reset|demo-start|demo-stop" >&2; exit 2 ;;
esac
