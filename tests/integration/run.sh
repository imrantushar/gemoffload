#!/bin/bash
# Integration tests against a throwaway WordPress and a local storage stand-in.
#
# Needs php, wp (WP-CLI), rsync and a MySQL server you can throw data away on.
# DROPS AND RECREATES the database named by DB_NAME, which must end in "_test".
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$HERE/../.." && pwd)"
WORK="${WORK_DIR:-$(mktemp -d)}"
WP="$WORK/wp"
export GO_MOCK="$WORK/bucket"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_USER="${DB_USER:-root}"
DB_PASS="${DB_PASS:-}"
DB_NAME="${DB_NAME:-gemoffload_test}"
PORT="${MOCK_PORT:-33931}"

case "$DB_NAME" in
	*_test) ;;
	*) echo "DB_NAME must end in _test: $DB_NAME" >&2; exit 1 ;;
esac

mkdir -p "$WP"
[ -f "$WP/wp-load.php" ] || wp core download --path="$WP" --quiet
rsync -a --delete --exclude node_modules --exclude .git "$PLUGIN/" "$WP/wp-content/plugins/gemoffload/"
mkdir -p "$WP/wp-content/mu-plugins"
cp "$PLUGIN/tests/sample-integration/sample-integration.php" "$WP/wp-content/mu-plugins/"

php -S "127.0.0.1:$PORT" "$HERE/mock-s3.php" >"$WORK/mock.log" 2>&1 &
MOCK_PID=$!
trap 'kill $MOCK_PID 2>/dev/null || true' EXIT

fresh_site() {
	rm -rf "$GO_MOCK" "$WP/wp-content/uploads" "$WP/wp-config.php"
	mkdir -p "$GO_MOCK"
	DB_HOST="$DB_HOST" DB_USER="$DB_USER" DB_PASS="$DB_PASS" DB_NAME="$DB_NAME" php -r '
		list( $host, $port ) = array_pad( explode( ":", getenv( "DB_HOST" ) ), 2, 3306 );
		$db = new mysqli( $host, getenv( "DB_USER" ), getenv( "DB_PASS" ), "", (int) $port );
		$name = getenv( "DB_NAME" );
		$db->query( "DROP DATABASE IF EXISTS `$name`" );
		$db->query( "CREATE DATABASE `$name` CHARACTER SET utf8mb4" );'
	wp --path="$WP" config create --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --skip-check --quiet --extra-php <<'PHP'
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_ACCESSIBLE_HOSTS', '127.0.0.1' );
define( 'GEMOFFLOAD_ACCESS_KEY_ID', 'testkey' );
define( 'GEMOFFLOAD_SECRET_ACCESS_KEY', 'testsecret' );
PHP
	wp --path="$WP" core install --url=http://gemoffload.test --title=Tests --admin_user=tester --admin_password="$(php -r 'echo bin2hex(random_bytes(16));')" --admin_email=tester@example.com --skip-email --quiet
	wp --path="$WP" plugin activate gemoffload --quiet
	wp --path="$WP" option update gemoffload_settings "{\"enabled\":true,\"provider\":\"custom\",\"endpoint\":{\"url\":\"http://127.0.0.1:$PORT\",\"region\":\"us-east-1\",\"path_style\":true},\"buckets\":{\"public\":{\"name\":\"pub\",\"public_url\":\"\"},\"private\":{\"name\":\"priv\"}}}" --format=json --quiet
}

failed=0
for test in "$HERE"/platform.php "$HERE"/queue.php "$HERE"/media.php "$HERE"/media-options.php "$HERE"/integrations.php "$HERE"/academy.php "$HERE"/products.php "$HERE"/storeengine.php "$HERE"/storeengine-suppliers.php "$HERE"/academy-files.php "$HERE"/documents-backup.php "$HERE"/backup-regressions.php "$HERE"/security-regressions.php "$HERE"/product-catalog.php; do
	echo "── $(basename "$test")"
	fresh_site
	if ! wp --path="$WP" eval-file "$test" 2>&1 | tee "$WORK/out.log"; then
		failed=1
	fi
	if grep -qE '^FAIL |Fatal error|Warning:' "$WORK/out.log" || ! grep -q '^PASS ' "$WORK/out.log"; then
		failed=1
	fi
	echo "$(grep -c '^PASS ' "$WORK/out.log" || true) passed, $(grep -c '^FAIL ' "$WORK/out.log" || true) failed"
done
exit $failed
