#!/usr/bin/env bash
# Install WordPress with the plugin, the theme and the demo content, serve it
# with PHP's built-in server, sign every page and run the site checks of the
# conformance suite against it (signatures, endpoint, levels, facts).
#
# Expects PHP with mysqli, Composer, WP-CLI, uv and a reachable MySQL/MariaDB.
# Run from a checkout with submodules. Configure with:
#   DB_HOST (mariadb), DB_NAME (wordpress), DB_USER (wordpress), DB_PASSWORD (wordpress),
#   SITE_PORT (8080), WP_VERSION (latest)

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WP_ROOT="$ROOT/wordpress"
PORT="${SITE_PORT:-8080}"
SITE_URL="http://127.0.0.1:$PORT"
export WP_CLI_ALLOW_ROOT=1

step() { printf '\n== %s\n' "$1"; }
wp() { command wp --path="$WP_ROOT" "$@"; }

step "Checks available"
test -f "$ROOT/tests/conformance/reference/python/verify_site.py" \
    || { echo "tests/conformance is missing: clone with submodules" >&2; exit 1; }

step "Plugin dependencies"
composer install --no-dev --no-interaction --no-progress --working-dir="$ROOT"

step "WordPress"
wp core download --version="${WP_VERSION:-latest}" --locale=en_US --skip-content --force
wp config create --force --skip-check \
    --dbhost="${DB_HOST:-mariadb}" --dbname="${DB_NAME:-wordpress}" \
    --dbuser="${DB_USER:-wordpress}" --dbpass="${DB_PASSWORD:-wordpress}"
install -d -m 700 "$ROOT/.keys"
wp config set CMS_PROVENANCE_KEY_DIR "$ROOT/.keys"

for attempt in $(seq 1 30); do
    # Plain mysqli: `wp db check` needs the mysqlcheck binary, which the PHP images lack.
    php -r 'exit(@mysqli_connect(getenv("DB_HOST") ?: "mariadb", getenv("DB_USER") ?: "wordpress", getenv("DB_PASSWORD") ?: "wordpress", getenv("DB_NAME") ?: "wordpress") ? 0 : 1);' && break
    [ "$attempt" = 30 ] && { echo "database not reachable at ${DB_HOST:-mariadb}" >&2; exit 1; }
    sleep 2
done

wp core install --url="$SITE_URL" --title="CMS Provenance CI" \
    --admin_user=admin --admin_password=admin --admin_email=admin@example.org --skip-email
wp rewrite structure '/%postname%/'

step "Plugin, theme, demo content"
mkdir -p "$WP_ROOT/wp-content/plugins" "$WP_ROOT/wp-content/themes"
ln -sfn ../../.. "$WP_ROOT/wp-content/plugins/cms-provenance"
ln -sfn ../../../themes/provenance-paper "$WP_ROOT/wp-content/themes/provenance-paper"
wp plugin activate cms-provenance
wp theme activate provenance-paper
wp eval-file "$ROOT/demo/import.php" --user=admin

step "WordPress tests"
for test in "$ROOT"/tests/wordpress/*.php; do
    wp eval-file "$test"
done

step "Serve $SITE_URL"
PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:$PORT" -t "$WP_ROOT" "$ROOT/ci/router.php" >"$ROOT/php-server.log" 2>&1 &
SERVER_PID=$!
trap 'kill "$SERVER_PID" 2>/dev/null || true' EXIT
for attempt in $(seq 1 30); do
    curl -sf -o /dev/null "$SITE_URL/" && break
    [ "$attempt" = 30 ] && { cat "$ROOT/php-server.log"; exit 1; }
    sleep 1
done

step "Sign"
wp cps sign-all

step "Conformance checks"
cd "$ROOT/tests/conformance/reference/python"
uv run --quiet python verify_site.py "$SITE_URL/"
uv run --quiet python check_endpoint.py "$SITE_URL/"
uv run --quiet python check_site.py "$SITE_URL/"
uv run --quiet python check_facts.py "$SITE_URL/"
