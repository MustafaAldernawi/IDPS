#!/bin/bash
# Prepares a new Mac with demonstration data only. Safe to run again after a failure.
# It refuses to touch a computer that already has its own IDPS setup.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"
umask 077
backend="$root/apps/backend"
marker="$root/.local/new-device-setup"
fail() { echo "ERROR: $*" >&2; exit 1; }
first() { local path; for path in "$@"; do if [ -n "$path" ] && [ -x "$path" ]; then echo "$path"; return; fi; done; }

if [ ! -f "$marker" ] && { [ -e "$backend/.env" ] || [ -e "$root/.local/mysql" ] || [ -e "$root/.local/mysql.json" ]; }; then
  fail "IDPS is already set up here. Nothing was changed. Use scripts/local-runtime.sh start"
fi

brew_opt="$(first /opt/homebrew/bin/brew /usr/local/bin/brew)"; brew_opt="${brew_opt%/bin/brew}/opt"
php="${IDPS_PHP:-$(first "$brew_opt/php@8.4/bin/php" /Applications/MAMP/bin/php/php8.4.1/bin/php "$(command -v php || true)")}"
mysqld="${IDPS_MYSQLD:-$(first "$brew_opt/mysql@8.4/bin/mysqld" "$(command -v mysqld || true)")}"
python="${IDPS_SETUP_PYTHON:-$(first "$brew_opt/python@3.13/bin/python3.13" "$(command -v python3.13 || true)" "$(command -v python3 || true)")}"
composer="$(command -v composer || true)"
[ -n "$php" ] || fail "PHP 8.4 is missing"
[ -n "$mysqld" ] || fail "MySQL 8.4 is missing"
[ -n "$python" ] || fail "Python 3.13 is missing"
[ -n "$composer" ] || fail "Composer is missing"
command -v node >/dev/null && command -v npm >/dev/null || fail "Node.js 24 is missing"
"$php" -r 'exit(PHP_VERSION_ID >= 80401 ? 0 : 1);' || fail "PHP 8.4.1 or newer is required"
for extension in pdo_mysql bcmath zip gd mbstring fileinfo openssl dom; do
  "$php" -r "exit(extension_loaded('$extension') ? 0 : 1);" || fail "PHP extension $extension is missing"
done
node -e 'const [a,b]=process.versions.node.split(".").map(Number); process.exit((a===22&&b>=18)||(a===24&&b>=12)||a>24?0:1)' || fail "Node.js 24.12 or newer is required"
"$python" -c 'import sys; sys.exit(sys.version_info < (3, 11))' || fail "Python 3.13 is required"
export IDPS_PHP="$php" IDPS_MYSQLD="$mysqld" PATH="$(dirname "$php"):$PATH"

mkdir -p "$root/.local"
touch "$marker"
echo "Installing packages, a few minutes..."
"$composer" install --working-dir="$backend" --no-interaction --prefer-dist >"$root/.local/setup-composer.log" 2>&1 & composer_job=$!
npm --prefix "$root/apps/frontend" ci --ignore-scripts >"$root/.local/setup-npm.log" 2>&1 & npm_job=$!
{ [ -x "$root/.local/ai-venv/bin/python" ] || "$python" -m venv "$root/.local/ai-venv"; } && "$root/.local/ai-venv/bin/python" -m pip install -q -r services/ai/requirements.txt >"$root/.local/setup-python.log" 2>&1 & python_job=$!
failed=""
wait $composer_job || failed="$failed composer"
wait $npm_job || failed="$failed npm"
wait $python_job || failed="$failed python"
[ -z "$failed" ] || fail "Could not install:$failed. See .local/setup-*.log"
"$root/.local/ai-venv/bin/python" -c 'import xgboost' 2>/dev/null || fail "XGBoost cannot load. Run: brew install libomp"

[ -f "$backend/.env" ] || cp "$backend/.env.example" "$backend/.env"
if [ ! -f "$root/.local/mysql/ready" ]; then
  # Without the ready file the folder only holds an interrupted first initialisation by this script.
  "$root/scripts/local-runtime.sh" stop >/dev/null
  rm -rf "$root/.local/mysql"
  mkdir -p "$root/.local/mysql"
  "$mysqld" --no-defaults --initialize-insecure --datadir="$root/.local/mysql/data" >"$root/.local/setup-mysql.log" 2>&1 || fail "MySQL could not be prepared. See .local/setup-mysql.log"
  "$root/scripts/local-runtime.sh" start-mysql
  openssl rand -hex 24 | tr -d '\n' >"$root/.local/mysql/root-password"
  "$php" -r '$p = new PDO("mysql:host=127.0.0.1;port=3306", "root", "", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $p->exec("ALTER USER CURRENT_USER() IDENTIFIED BY ".$p->quote(file_get_contents($argv[1])));' "$root/.local/mysql/root-password"
  touch "$root/.local/mysql/ready"
else
  "$root/scripts/local-runtime.sh" start-mysql
fi
IDPS_SETUP_PASSWORD="$(cat "$root/.local/mysql/root-password")" "$php" scripts/setup_local_mysql.php

set_env() { IDPS_KEY="$1" IDPS_VALUE="$2" "$php" -r '$f = $argv[1]; $k = getenv("IDPS_KEY"); $l = $k."=".getenv("IDPS_VALUE"); $c = file_get_contents($f); $p = "/^".$k."=.*$/m"; file_put_contents($f, preg_match($p, $c) ? preg_replace_callback($p, fn () => $l, $c) : rtrim($c)."\n".$l."\n");' "$backend/.env"; }
grep -q '^APP_KEY=base64:' "$backend/.env" || "$php" "$backend/artisan" key:generate --no-interaction >/dev/null
grep -q '^IDPS_AI_SERVICE_KEY=.' "$backend/.env" || set_env IDPS_AI_SERVICE_KEY "$(openssl rand -hex 24)"
set_env DB_DATABASE idps_demo
set_env IDPS_PYTHON "\"$root/.local/ai-venv/bin/python\""
echo 'VITE_IDPS_DEMO=1' >"$root/apps/frontend/.env.local"
"$root/scripts/local-runtime.sh" demo-reset
echo
echo "Done. Start with: scripts/local-runtime.sh start"
echo "Then open http://127.0.0.1:5173. Accounts: .local/demo-accounts.json"
