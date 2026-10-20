#!/usr/bin/env bash
# =============================================================================
# First-time server setup for e-accountant.bg.
#
# Run this once on the server, after the hosting account exists, SSH access is
# enabled and the database has been created in sPanel. Afterwards, ordinary
# releases go out with ./deploy.sh from a local checkout.
#
# Usage, on the server:
#   bash ~/e-accountant-app/deploy/bootstrap-server.sh
#
# Or in one step from your machine, before the code is there:
#   ssh eaccountant 'git clone git@github.com:FileSubmit/e-accountant.bg.git ~/e-accountant-app \
#       && bash ~/e-accountant-app/deploy/bootstrap-server.sh'
# =============================================================================

set -euo pipefail
export PATH="$HOME/.local/bin:$PATH"

ACCOUNT="$(whoami)"
APP_DIR="${APP_DIR:-$HOME/e-accountant-app}"
DOC_ROOT="${DOC_ROOT:-$HOME/e-accountant.bg}"
PHP="${PHP:-/usr/bin/php85}"
DOMAIN="${DOMAIN:-e-accountant.bg}"

GREEN='\033[0;32m'; YELLOW='\033[1;33m'; RED='\033[0;31m'; NC='\033[0m'
step() { echo -e "${YELLOW}▸ $1${NC}"; }
ok()   { echo -e "${GREEN}✓ $1${NC}"; }
warn() { echo -e "${RED}! $1${NC}"; }

[[ -d "$APP_DIR" ]] || { warn "Not found: $APP_DIR — clone the repository there first."; exit 1; }
cd "$APP_DIR"

step "Checking the toolchain"
[[ -x "$PHP" ]] || { warn "PHP not found at $PHP"; exit 1; }
"$PHP" -r 'echo "PHP ".PHP_VERSION.PHP_EOL;'
command -v composer >/dev/null || { warn "composer is not on PATH"; exit 1; }
for ext in bcmath gd intl mbstring zip pdo_mysql; do
    "$PHP" -r 'exit(extension_loaded($argv[1]) ? 0 : 1);' "$ext" || warn "PHP extension missing: $ext"
done
if ! "$PHP" -r 'exit(extension_loaded("pcntl") ? 0 : 1);'; then
    warn "PHP CLI extension missing: pcntl — queue:work --timeout will be silently ignored"
elif ! "$PHP" -r 'exit((function_exists("pcntl_async_signals") && function_exists("pcntl_signal") && function_exists("pcntl_alarm")) ? 0 : 1);'; then
    warn "PHP CLI pcntl signal/alarm functions are disabled (disable_functions) — queue:work will fatally crash on startup"
fi
ok "Toolchain looks usable"

step "Installing PHP dependencies"
COMPOSER_BIN="$(command -v composer)"
"$PHP" "$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction

step "Preparing the environment file"
if [[ ! -f .env ]]; then
    (umask 077 && cp .env.example .env)
    chmod 600 .env
    "$PHP" artisan key:generate
    chmod 600 .env
    ok "Created .env (mode 0600) — fill in the database and mail settings, then run this script again"
    echo
    echo "    Required in .env:"
    echo "      APP_ENV=production"
    echo "      APP_DEBUG=false"
    echo "      APP_URL=https://${DOMAIN}"
    echo "      DB_DATABASE=${ACCOUNT}_..."
    echo "      DB_USERNAME=${ACCOUNT}_..."
    echo "      DB_PASSWORD=..."
    echo "      SESSION_SECURE_COOKIE=true"
    echo "      MAIL_MAILER=smtp  (and the mailbox settings)"
    echo
    exit 0
fi

chmod 600 .env
bash deploy/check-env.sh .env

step "Checking the database connection"
if ! "$PHP" artisan db:show --json >/dev/null 2>&1; then
    warn "Cannot reach the database. Create it in sPanel (MySQL Databases),"
    warn "then put its name, user and password into .env and run this again."
    exit 1
fi
ok "Database reachable"

step "Running migrations"
"$PHP" artisan migrate --force

step "Filling the document root"
# Only the front controller, .user.ini and static assets belong in the served
# tree; the application itself stays in $APP_DIR, out of reach of the web server.
mkdir -p "$DOC_ROOT"
rsync -a --exclude index.php --exclude .htaccess --exclude .user.ini "$APP_DIR/public/" "$DOC_ROOT/"
cp deploy/docroot-index.php "$DOC_ROOT/index.php"
cp deploy/.htaccess "$DOC_ROOT/.htaccess"
ok "Document root prepared at $DOC_ROOT"

step "Applying PHP limits for uploads"
cp deploy/php.ini "$DOC_ROOT/.user.ini"
rm -f "$APP_DIR/php.ini"

step "Preparing writable directories"
mkdir -p storage/app/private/companies storage/logs storage/framework/cache/data bootstrap/cache "$HOME/backups"
chmod -R u+rwX storage bootstrap/cache
chmod 600 .env
chmod -R go-rwx storage/app/private storage/logs storage/framework/cache bootstrap/cache "$HOME/backups"
chmod 700 storage/app/private storage/logs "$HOME/backups"
chmod 700 bootstrap/cache storage/framework/cache storage/framework/cache/data

step "Caching configuration"
(
    umask 077
    "$PHP" artisan config:cache
    "$PHP" artisan route:cache
    "$PHP" artisan view:cache
    "$PHP" artisan event:cache
)
chmod -R go-rwx bootstrap/cache storage/framework/cache
chmod 700 bootstrap/cache storage/framework/cache storage/framework/cache/data
find bootstrap/cache -maxdepth 1 -type f -name '*.php' -exec chmod 600 {} +
chmod 600 bootstrap/cache/config.php

step "Installing the scheduler cron entry"
APP_DIR="$APP_DIR" PHP="$PHP" bash deploy/install-cron.sh
ok "Cron entry installed"

echo
ok "Server is ready."
echo
echo "Next:"
echo "  1. Create the first account:"
echo "       cd ${APP_DIR} && ${PHP} artisan app:make-superadmin admin@example.com"
echo "  2. Upload the built assets from your machine, into the application's"
echo "     public/build — that is where Laravel reads the manifest from:"
echo "       npm run build && rsync -az --delete public/build/ eaccountant:${APP_DIR}/public/build/"
echo "  3. Check it over:"
echo "       curl -s -o /dev/null -w '%{http_code}' https://${DOMAIN}/login"
echo "     A 404 there while /index.php/login works means the vhost is not"
echo "     reading .htaccess; enable rewrite for the domain in the panel."
