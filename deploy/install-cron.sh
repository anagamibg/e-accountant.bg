#!/usr/bin/env bash
# =============================================================================
# Installs, or corrects, the scheduler's cron entry.
#
# The host offers a per-account cron entry and no process manager, so this one
# line is what drains the queue, takes the nightly backup and prunes what
# would otherwise grow without end.
#
# -d memory_limit is set here for schedule:run and also explicitly passed to
# the spawned queue:work child processes in routes/console.php (PHP does not
# propagate -d overrides to background subprocesses, and .user.ini is read by
# the web SAPI only). A queued parse of a 50,000-row spreadsheet peaks at two
# to three hundred megabytes, against a host CLI default that is commonly 128.
#
# Run from the application directory. Both bootstrap-server.sh and the remote
# half of deploy.sh call it, so an entry installed by an older release is
# replaced rather than left alone.
# =============================================================================

set -euo pipefail

APP_DIR="${APP_DIR:-$PWD}"
PHP="${PHP:-/usr/bin/php85}"

LINE="* * * * * cd ${APP_DIR} && ${PHP} -d memory_limit=1G artisan schedule:run >> /dev/null 2>&1"

current="$(crontab -l 2>/dev/null || true)"

if printf '%s\n' "$current" | grep -Fqx -- "$LINE"; then
    echo "→ Cron entry is current"
    exit 0
fi

# Everything else the account schedules, kept as it is. Built in a variable
# rather than piped into crontab, because grep finding nothing to keep is the
# ordinary case on a fresh account and would take the whole pipeline — and
# with it the release that called this — down with it.
kept="$(printf '%s\n' "$current" | grep -v 'artisan schedule:run' | grep -v '^[[:space:]]*$' || true)"

if [[ -n "$kept" ]]; then
    printf '%s\n%s\n' "$kept" "$LINE" | crontab -
else
    printf '%s\n' "$LINE" | crontab -
fi

echo "→ Cron entry updated"
