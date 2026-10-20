#!/usr/bin/env bash
# =============================================================================
# Validates that a production .env file does not carry unsafe development flags.
#
# Refuses to proceed (fail-closed) when APP_ENV is not production, APP_DEBUG is
# not false, SESSION_SECURE_COOKIE is not true, APP_URL is not https://, or
# INERTIA_ENCRYPT_HISTORY is explicitly disabled. Never sources .env directly.
#
# Usage: bash deploy/check-env.sh [path/to/.env]
# =============================================================================

set -euo pipefail

ENV_FILE="${1:-.env}"

if [[ ! -f "$ENV_FILE" || ! -r "$ENV_FILE" ]]; then
    echo "✗ Environment file not found or not readable: $ENV_FILE" >&2
    exit 1
fi

has_env() {
    local key="$1"
    grep -Eq "^[[:space:]]*(export[[:space:]]+)?${key}[[:space:]]*=" -- "$ENV_FILE"
}

read_env() {
    local key="$1"
    local line value
    local dq_re='^"([^"]*)"([[:space:]]*(#.*)?)?$'
    local sq_re="^'([^']*)'([[:space:]]*(#.*)?)?\$"

    # Take the last matching non-comment assignment, matching Dotenv precedence.
    line="$(grep -E "^[[:space:]]*(export[[:space:]]+)?${key}[[:space:]]*=" -- "$ENV_FILE" | tail -n 1 || true)"
    if [[ -z "$line" ]]; then
        return 0
    fi

    value="${line#*=}"
    value="${value%$'\r'}"
    value="$(printf '%s' "$value" | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')"

    if [[ "$value" =~ $dq_re ]]; then
        value="${BASH_REMATCH[1]}"
    elif [[ "$value" =~ $sq_re ]]; then
        value="${BASH_REMATCH[1]}"
    else
        value="$(printf '%s' "$value" | sed -E 's/#.*$//; s/[[:space:]]+$//')"
    fi

    printf '%s' "$value" | tr '[:upper:]' '[:lower:]'
}

app_env="$(read_env APP_ENV)"
app_debug="$(read_env APP_DEBUG)"
session_secure="$(read_env SESSION_SECURE_COOKIE)"
app_url="$(read_env APP_URL)"

errors=0

if [[ "$app_env" != "production" ]]; then
    echo "✗ Refusing to proceed: APP_ENV must be 'production' in ${ENV_FILE} (got '${app_env:-<unset>}')." >&2
    errors=1
fi

if [[ "$app_debug" != "false" ]]; then
    echo "✗ Refusing to proceed: APP_DEBUG must be 'false' in ${ENV_FILE} (got '${app_debug:-<unset>}')." >&2
    errors=1
fi

if [[ "$session_secure" != "true" ]]; then
    echo "✗ Refusing to proceed: SESSION_SECURE_COOKIE must be 'true' in ${ENV_FILE} (got '${session_secure:-<unset>}')." >&2
    errors=1
fi

if [[ ! "$app_url" =~ ^https://[^[:space:]/#]+(/[^[:space:]#]*)?$ ]]; then
    echo "✗ Refusing to proceed: APP_URL must start with 'https://' in ${ENV_FILE} (got '${app_url:-<unset>}')." >&2
    errors=1
fi

if has_env INERTIA_ENCRYPT_HISTORY; then
    inertia_encrypt="$(read_env INERTIA_ENCRYPT_HISTORY)"
    case "$inertia_encrypt" in
        true|'(true)'|1)
            ;;
        *)
            echo "✗ Refusing to proceed: INERTIA_ENCRYPT_HISTORY must not be disabled in ${ENV_FILE} (got '${inertia_encrypt:-<empty>}')." >&2
            errors=1
            ;;
    esac
fi

exit "$errors"
