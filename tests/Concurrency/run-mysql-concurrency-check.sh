#!/usr/bin/env bash
#
# MySQL concurrency check for quiz attempts, on a THROWAWAY local database.
# Never point this at production: it creates, migrates and drops
# "pathwise_concurrency_test" on the local MySQL server only.
#
# Usage (from the project root, Git Bash):
#   PHP=/path/to/php MYSQL=/path/to/mysql DB_USERNAME=root DB_PASSWORD=... \
#     bash tests/Concurrency/run-mysql-concurrency-check.sh [workers]
#
# Defaults: DB_USERNAME / DB_PASSWORD are read from .env when not set.
set -euo pipefail

WORKERS="${1:-12}"
PHP="${PHP:-php}"
MYSQL="${MYSQL:-mysql}"
DB_NAME="pathwise_concurrency_test"
SCRIPT="tests/Concurrency/mysql_concurrency_check.php"

env_value() { grep -E "^$1=" .env | head -1 | cut -d= -f2- | tr -d '"\r'; }
DB_USERNAME="${DB_USERNAME:-$(env_value DB_USERNAME)}"
DB_PASSWORD="${DB_PASSWORD:-$(env_value DB_PASSWORD)}"

mysql_local() { MYSQL_PWD="$DB_PASSWORD" "$MYSQL" -h 127.0.0.1 -u "$DB_USERNAME" "$@"; }

# Everything below runs against the throwaway database only.
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE="$DB_NAME" DB_USERNAME DB_PASSWORD
export APP_ENV=local CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array

cleanup() { mysql_local -e "DROP DATABASE IF EXISTS \`$DB_NAME\`;" || true; }
trap cleanup EXIT

mysql_local -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# Refuse to continue unless Laravel really points at the throwaway database.
ACTUAL="$("$PHP" artisan tinker --execute 'echo DB::connection()->getDatabaseName();' | tail -1 | tr -d '\r')"
if [ "$ACTUAL" != "$DB_NAME" ]; then
    echo "Laravel points at '$ACTUAL', not '$DB_NAME'. Stopping." >&2
    exit 2
fi

"$PHP" artisan migrate --force --no-interaction > /dev/null
"$PHP" "$SCRIPT" setup

for scenario in start_race finalize_race untimed_limit untimed_dup timed_limit reset_race; do
    START_AT="$("$PHP" -r 'printf("%.6F", microtime(true) + 4);')"
    pids=()
    for n in $(seq 1 "$WORKERS"); do
        "$PHP" "$SCRIPT" worker "$scenario" "$START_AT" "$n" &
        pids+=($!)
    done
    for pid in "${pids[@]}"; do wait "$pid"; done
done

"$PHP" "$SCRIPT" verify "$WORKERS"
