#!/usr/bin/env bash
# Builds a static site from /source inside a new WordPress site, then publishes the result to /output.
#
# Contract (see compose.yaml):
#   /source   the repository source, mounted read-only
#   /output   an empty directory that receives the finished site, and only after validation passes
#   /workspace  scratch space, discarded with the container
#   STATICBERG_DESTINATION  optional: the public URL of the published site, including the project path. Overrides the
#                           "destination" in the source's .staticberg/site.json.
set -euo pipefail

SOURCE=/source
OUTPUT=/output
WORK_OUTPUT=/workspace/site
WP_DIR=/var/www/html
SERVER_PORT=8080
SERVER_PID=""

# Always stop the web server, whatever the outcome.
cleanup() {
	if [ -n "$SERVER_PID" ]; then
		kill "$SERVER_PID" 2>/dev/null || true
	fi
}
trap cleanup EXIT

fail() {
	echo "::error::$1" >&2
	exit 1
}

[ -d "$SOURCE" ] || fail "The source directory is not mounted at $SOURCE."
[ -d "$OUTPUT" ] || fail "The output directory is not mounted at $OUTPUT."
[ -w "$OUTPUT" ] || fail "The output directory is not writable. Run the container as your own user: set STATICBERG_UID and STATICBERG_GID."
# Refuse before installing anything: a stale output must never be mixed into a new build.
[ -z "$(ls -A "$OUTPUT")" ] || fail "The output directory is not empty. Use a new, empty directory."

cd "$WP_DIR"

wp config create \
	--dbhost="${DB_HOST:-db}" --dbname="${DB_NAME:-wordpress}" --dbuser="${DB_USER:-wordpress}" --dbpass="${DB_PASSWORD:-wordpress}" \
	--skip-check --quiet
# Installs WordPress at the address the renderer requests, over loopback inside this container.
wp core install \
	--url="http://localhost:${SERVER_PORT}" --title="Staticberg build" \
	--admin_user=admin --admin_email=build@example.invalid --skip-email --quiet
wp plugin activate staticberg --quiet

# Workers keep a request that triggers another request to the same server from deadlocking it.
PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:${SERVER_PORT}" -t "$WP_DIR" /usr/local/share/staticberg/router.php >/workspace/server.log 2>&1 &
SERVER_PID=$!
for _ in $(seq 1 30); do
	curl -fsS -o /dev/null "http://localhost:${SERVER_PORT}/" 2>/dev/null && break
	sleep 1
done
curl -fsS -o /dev/null "http://localhost:${SERVER_PORT}/" || fail "The local web server did not start. Log: $(tail -n 5 /workspace/server.log)"

# ci-build validates the output and exits nonzero for any finding; with `set -e` that stops here, leaving /output empty.
# ci-build reads the address from the source unless one is given here, and refuses before changing anything when neither is.
destination_args=()
if [ -n "${STATICBERG_DESTINATION:-}" ]; then
	destination_args=(--destination="$STATICBERG_DESTINATION")
fi
wp --user=admin staticberg ci-build --source="$SOURCE" "${destination_args[@]}" --output="$WORK_OUTPUT" --yes

# Publish only the validated site. The dot form also copies hidden files such as .nojekyll.
cp -a "$WORK_OUTPUT"/. "$OUTPUT"/
echo "Site written to the output directory."
