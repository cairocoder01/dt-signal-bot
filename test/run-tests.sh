#!/usr/bin/env bash
#
# Runs the PHPUnit suite locally against a throwaway MariaDB container and a WordPress + DT theme
# install kept outside the repo. Everything it creates is specific to this plugin, so it doesn't
# disturb other plugins' test installs.
#
#   ./test/run-tests.sh                 single site
#   ./test/run-tests.sh --multisite     multisite (what CI also runs)
#   ./test/run-tests.sh --filter Codes  any other arguments go to phpunit
#   ./test/run-tests.sh clean           remove the WordPress install and the database container
#
# DT_THEME_SOURCE=/path/to/disciple-tools-theme tests against a local theme checkout instead of
# the latest theme release (re-run `clean` when switching).
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

BASE="${TMPDIR:-/tmp}"
BASE="${BASE%/}/dt-signal-bot-tests"
CONTAINER=dt-signal-bot-test-db
PORT="${DT_SIGNAL_BOT_TEST_DB_PORT:-33317}"

export WP_TESTS_DIR="$BASE/wordpress-tests-lib"
export WP_CORE_DIR="$BASE/wordpress"
export WP_PLUGIN_FILE="$WP_CORE_DIR/wp-content/plugins/dt-signal-bot/dt-signal-bot.php"

if [ "${1:-}" = "clean" ]; then
    docker rm -f "$CONTAINER" >/dev/null 2>&1 || true
    rm -rf "$BASE"
    echo "Removed $BASE and the $CONTAINER container"
    exit 0
fi

MULTISITE=0
ARGS=()
for arg in "$@"; do
    if [ "$arg" = "--multisite" ]; then
        MULTISITE=1
    else
        ARGS+=("$arg")
    fi
done

state=$(docker inspect -f '{{.State.Running}}' "$CONTAINER" 2>/dev/null || true)
if [ "$state" = "false" ]; then
    docker start "$CONTAINER" >/dev/null
elif [ -z "$state" ]; then
    docker run -d --name "$CONTAINER" -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=wordpress_test \
        -p "127.0.0.1:$PORT:3306" mariadb:11 >/dev/null
fi
for _ in $(seq 1 60); do
    if docker exec "$CONTAINER" mariadb-admin ping -uroot -proot --silent >/dev/null 2>&1; then
        break
    fi
    sleep 1
done

if [ ! -f "$WP_TESTS_DIR/wp-tests-config.php" ] || [ ! -e "$WP_CORE_DIR/wp-content/themes/disciple-tools-theme/style.css" ]; then
    mkdir -p "$BASE"
    TMPDIR="$BASE" ./test/install-wp-tests.sh wordpress_test root root "127.0.0.1:$PORT" latest true
fi
# Keep the plugin symlink pointing at this checkout.
mkdir -p "$WP_CORE_DIR/wp-content/plugins"
ln -sfn "$(pwd)" "$WP_CORE_DIR/wp-content/plugins/dt-signal-bot"

if [ ! -x vendor/bin/phpunit ]; then
    composer install --no-interaction
fi

WP_MULTISITE=$MULTISITE vendor/bin/phpunit ${ARGS[@]+"${ARGS[@]}"}
