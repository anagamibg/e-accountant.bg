#!/usr/bin/env bash
# =============================================================================
# Deploy e-accountant.bg to the sPanel VPS.
#
# The hosting panel fixes the document root at ~/e-accountant.bg and will not
# point it at the application's public/ directory, so the layout is:
#
#   ~/e-accountant-app   the application, outside anything the web server serves
#   ~/e-accountant.bg    the document root: front controller, .user.ini and static assets
#
# Nothing sensitive sits in the served tree, and .htaccess blocks dotfiles
# (including .user.ini), *.ini, *.log and storage/ with 404.
#
# Assets are built here rather than on the server: the box shares 4 GB of RAM
# between several sites, and a React production build is the heaviest step.
# Local HEAD must be clean and match origin/<branch> so the uploaded bundle
# and the server checkout are bound to the exact same commit SHA.
#
# Usage: ./deploy.sh
# =============================================================================

set -euo pipefail

SSH_ALIAS="${DEPLOY_SSH_ALIAS:-eaccountant}"
APP_DIR="${DEPLOY_APP_DIR:-/home/deploy/e-accountant-app}"
DOC_ROOT="${DEPLOY_DOC_ROOT:-/home/deploy/e-accountant.bg}"
REMOTE_PHP="${DEPLOY_REMOTE_PHP:-/usr/bin/php85}"
BRANCH="${DEPLOY_BRANCH:-main}"

GREEN='\033[0;32m'; YELLOW='\033[1;33m'; RED='\033[0;31m'; NC='\033[0m'
step() { echo -e "${YELLOW}▸ $1${NC}"; }
done_() { echo -e "${GREEN}✓ $1${NC}"; }
fail() { echo -e "${RED}✗ $1${NC}"; exit 1; }

if [[ $# -gt 0 ]]; then
    fail "Unexpected arguments: $* (usage: ./deploy.sh)"
fi

step "Verifying clean working tree and commit provenance"
if [[ -n "$(git status --porcelain)" ]]; then
    fail "Working tree is not clean — commit or stash all changes before deploying."
fi

CURRENT_BRANCH="$(git rev-parse --abbrev-ref HEAD)"
if [[ "${CURRENT_BRANCH}" != "${BRANCH}" ]]; then
    fail "Expected branch '${BRANCH}', but HEAD is on '${CURRENT_BRANCH}'."
fi

git fetch origin "${BRANCH}" --quiet
DEPLOY_COMMIT="$(git rev-parse HEAD)"
REMOTE_COMMIT="$(git rev-parse "origin/${BRANCH}")"

if [[ "${DEPLOY_COMMIT}" != "${REMOTE_COMMIT}" ]]; then
    fail "Local HEAD (${DEPLOY_COMMIT}) does not match origin/${BRANCH} (${REMOTE_COMMIT}). Push or pull before deploying."
fi
done_ "Verified clean ${BRANCH} at ${DEPLOY_COMMIT}"

step "Auditing locked PHP and JavaScript dependencies"
composer audit --locked --no-dev || fail "Composer security audit failed — nothing was deployed."
npm audit --omit=dev --audit-level=moderate || fail "npm security audit failed — nothing was deployed."

step "Installing locked PHP dependencies"
composer install --no-interaction --prefer-dist --no-progress --quiet || fail "composer install failed."

step "Installing locked JavaScript dependencies"
npm ci --no-fund || fail "npm ci failed."

step "Running frontend checks and backend test suite"
npm run check || fail "Frontend lint/format check failed — nothing was deployed."
npm run types:check || fail "TypeScript type check failed — nothing was deployed."
composer test || fail "Tests failed — nothing was deployed."

step "Building assets for ${DEPLOY_COMMIT}"
npm run build || fail "Asset build failed."

# Stage built assets outside live public/build and DOC_ROOT so the running
# site never serves a manifest from this release against the previous release's
# PHP code or document root. The remote deploy swaps them into place atomically
# only after entering maintenance mode, checking out DEPLOY_COMMIT and
# validating the production .env file.
BUILD_STAGING="${APP_DIR}/storage/framework/build-staging"

step "Uploading staged build assets"
ssh "${SSH_ALIAS}" "rm -rf '${BUILD_STAGING}' && mkdir -p '${BUILD_STAGING}'"
rsync -az --delete public/build/ "${SSH_ALIAS}:${BUILD_STAGING}/"

step "Deploying ${DEPLOY_COMMIT} on the server"
ssh "${SSH_ALIAS}" bash -s <<REMOTE
set -euo pipefail
export PATH="\$HOME/.local/bin:\$PATH"
cd "${APP_DIR}"

IN_MAINTENANCE=0
DEPLOY_SUCCEEDED=0
cleanup() {
    local status=\$?
    rm -rf "${BUILD_STAGING}" || true
    if [[ "\${IN_MAINTENANCE}" -eq 1 && "\${DEPLOY_SUCCEEDED}" -ne 1 ]]; then
        echo "✗ Deployment aborted (exit \${status}) — site intentionally left in maintenance mode." >&2
    fi
}
trap cleanup EXIT

echo "→ Fetching pinned commit ${DEPLOY_COMMIT}"
git fetch origin "${BRANCH}" --quiet
git cat-file -e "${DEPLOY_COMMIT}^{commit}"

"${REMOTE_PHP}" artisan down --retry=30
IN_MAINTENANCE=1

echo "→ Checking out pinned commit ${DEPLOY_COMMIT}"
git reset --hard "${DEPLOY_COMMIT}" --quiet

echo "→ Validating production .env and tightening permissions"
chmod 600 .env
bash deploy/check-env.sh .env

echo "→ Installing PHP dependencies"
COMPOSER_BIN="\$(command -v composer || true)"
[[ -n "\${COMPOSER_BIN}" ]] || { echo "✗ composer is not on PATH" >&2; exit 1; }
"${REMOTE_PHP}" "\${COMPOSER_BIN}" install --no-dev --optimize-autoloader --no-interaction --quiet

echo "→ Running migrations"
"${REMOTE_PHP}" artisan migrate --force

echo "→ Promoting staged build assets"
rm -rf public/build
mv "${BUILD_STAGING}" public/build

echo "→ Refreshing the document root"
# --delete keeps the served tree to exactly what public/ holds, assets
# included, while preserving the front controller, .htaccess and .user.ini.
# A stale file left behind here is the one way something private could
# reappear in it: a mis-pathed cache once made Laravel write its log inside
# the document root.
rsync -a --delete --exclude index.php --exclude .htaccess --exclude .user.ini \
    public/ "${DOC_ROOT}/"
cp deploy/docroot-index.php "${DOC_ROOT}/index.php"
cp deploy/.htaccess "${DOC_ROOT}/.htaccess"

# Both of these live in the repository and neither was reaching the server on
# an ordinary release: PHP limits must sit in DOC_ROOT/.user.ini (where LSPHP
# reads per-directory settings for index.php, not in sibling APP_DIR/php.ini),
# and the cron entry is reconciled on every release.
echo "→ Checking CLI PHP pcntl support for queue timeouts"
if ! "${REMOTE_PHP}" -r 'exit(extension_loaded("pcntl") ? 0 : 1);'; then
    echo "! WARNING: ${REMOTE_PHP} lacks pcntl — queue:work --timeout will be silently ignored"
elif ! "${REMOTE_PHP}" -r 'exit((function_exists("pcntl_async_signals") && function_exists("pcntl_signal") && function_exists("pcntl_alarm")) ? 0 : 1);'; then
    echo "✗ ${REMOTE_PHP} loads pcntl but disables pcntl_async_signals/pcntl_signal/pcntl_alarm — queue:work would crash on every cron tick" >&2
    exit 1
fi

echo "→ Applying PHP limits and the cron entry"
cp deploy/php.ini "${DOC_ROOT}/.user.ini"
rm -f "${APP_DIR}/php.ini"
APP_DIR="${APP_DIR}" PHP="${REMOTE_PHP}" bash deploy/install-cron.sh

echo "→ Tightening private storage, cache and backup permissions"
mkdir -p storage/app/private/companies storage/logs storage/framework/cache/data bootstrap/cache
chmod -R go-rwx storage/app/private storage/logs storage/framework/cache bootstrap/cache
chmod 700 storage/app/private storage/logs
chmod 700 bootstrap/cache storage/framework/cache storage/framework/cache/data
if [[ -d "\$HOME/backups" ]]; then
    chmod -R go-rwx "\$HOME/backups"
    chmod 700 "\$HOME/backups"
fi

echo "→ Caching configuration"
# Filesystem::replace() widens tempnam()'s 0600 mode to (0777 - umask()), so
# config:cache runs under umask 077 to keep APP_KEY, DB_PASSWORD and
# MAIL_PASSWORD unreadable to co-tenants on the shared VPS even transiently.
(
    umask 077
    "${REMOTE_PHP}" artisan optimize:clear
    "${REMOTE_PHP}" artisan config:cache
    "${REMOTE_PHP}" artisan route:cache
    "${REMOTE_PHP}" artisan view:cache
    "${REMOTE_PHP}" artisan event:cache
)
chmod -R go-rwx bootstrap/cache storage/framework/cache
chmod 700 bootstrap/cache storage/framework/cache storage/framework/cache/data
find bootstrap/cache -maxdepth 1 -type f -name '*.php' -exec chmod 600 {} +
chmod 600 bootstrap/cache/config.php

echo "→ Restarting queue workers"
"${REMOTE_PHP}" artisan queue:restart

echo "→ Bringing the site back online"
"${REMOTE_PHP}" artisan up
DEPLOY_SUCCEEDED=1
REMOTE

step "Checking the site"
code=$(curl -s --max-time 20 -o /dev/null -w '%{http_code}' https://e-accountant.bg/login || true)
code="${code:-000}"
if [[ "$code" == "200" ]]; then
    done_ "Deployed ${DEPLOY_COMMIT} — https://e-accountant.bg/ returns $code"
else
    fail "Deployed ${DEPLOY_COMMIT}, but /login returned $code. Check that .htaccess is honoured for the domain."
fi
