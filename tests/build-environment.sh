#!/usr/bin/env bash
# End-to-end check of the Docker build environment (build-environment/compose.yaml).
#
# Builds the image, then builds the golden fixture under a project path and at the root and serves each over HTTP with
# WordPress absent (scripts/check-static-site.mjs). It also checks that the source mount stays unchanged, that a
# non-empty output is refused, and that a source failing validation publishes nothing. Requires Docker with Compose v2
# and Node.js.
# Uses a scratch directory inside the checkout because Docker Desktop shares only some host paths.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
scratch="$root/.build-test"
compose=(docker compose -f "$root/build-environment/compose.yaml")

# Compose interpolates every variable even for `build` and `down`, so the paths get placeholders until a run sets real ones.
export STATICBERG_DESTINATION=https://example.org/project/ STATICBERG_SOURCE="$root" STATICBERG_OUTPUT="$scratch"
STATICBERG_UID="$(id -u)"
STATICBERG_GID="$(id -g)"
export STATICBERG_UID STATICBERG_GID

cleanup() {
	"${compose[@]}" down >/dev/null 2>&1 || true
	rm -rf "$scratch"
}
trap cleanup EXIT

check() {
	echo "ok - $1"
}

fail() {
	echo "not ok - $1" >&2
	exit 1
}

# Runs one build with the given source and output directories, and optionally a destination URL; sets $status and $log.
run_build() {
	set +e
	log="$(STATICBERG_SOURCE="$1" STATICBERG_OUTPUT="$2" STATICBERG_DESTINATION="${3:-$STATICBERG_DESTINATION}" "${compose[@]}" run --rm build 2>&1)"
	status=$?
	set -e
}

rm -rf "$scratch"
mkdir -p "$scratch/out-good" "$scratch/out-root" "$scratch/out-bad" "$scratch/out-full"
"${compose[@]}" build build

# 1. The golden fixture builds, validates, and is published to /output with its project-path URLs.
fixture="$root/fixtures/source"
before="$(cd "$fixture" && find . -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum)"
run_build "$fixture" "$scratch/out-good"
[ "$status" -eq 0 ] || { echo "$log" >&2; fail "the fixture build exits 0"; }
check "the fixture build exits 0"
[ -f "$scratch/out-good/index.html" ] && [ -f "$scratch/out-good/404.html" ] && [ -f "$scratch/out-good/staticberg-manifest.json" ] || fail "index.html, 404.html, and the manifest are published"
check "index.html, 404.html, and the manifest are published"
[ -f "$scratch/out-good/topics/news/world/index.html" ] && [ ! -d "$scratch/out-good/category" ] || fail "the imported category base is used"
check "the imported category base is used (topics/, not category/)"
grep -q 'https://example.org/project/' "$scratch/out-good/feed.xml" || fail "feeds use the production URL"
check "feeds use the production URL"
# Full URLs only: WordPress's protocol-relative `//localhost` dns-prefetch hint is a known exporter gap (see PLAN.md).
if grep -rn 'http://localhost' "$scratch/out-good" --include='*.html' --include='*.xml' | head -5 | grep .; then fail "the authoring address is absent from the output"; fi
check "the authoring address is absent from the output"
echo "$log" | grep -q 'docker/php8.4-wp7.2-wpcli' || fail "the build log names the environment image"
check "the build log names the environment image"

# Archive, pagination, feed, sitemap, and 404 routes the fixture must publish, then serve over HTTP without WordPress.
expected=(--expect topics/news/world/index.html --expect blog/page/2/index.html --expect feed.xml --expect wp-sitemap.xml --expect 404.html)
node "$root/scripts/check-static-site.mjs" --output "$scratch/out-good" --destination "$STATICBERG_DESTINATION" "${expected[@]}" || fail "the project-path build is served correctly over HTTP"
check "the project-path build is served correctly over HTTP (archives, pagination, feeds, sitemap, 404)"

# The same source built for the site root is served correctly at the root.
run_build "$fixture" "$scratch/out-root" https://example.org/
[ "$status" -eq 0 ] || { echo "$log" >&2; fail "the root build exits 0"; }
node "$root/scripts/check-static-site.mjs" --output "$scratch/out-root" --destination https://example.org/ "${expected[@]}" || fail "the root build is served correctly over HTTP"
check "the root build is served correctly over HTTP"

# The HTTP check must fail when something is missing or the site is served from the wrong path.
cp -R "$scratch/out-good" "$scratch/out-broken"
rm "$scratch/out-broken/topics/news/world/index.html"
if node "$root/scripts/check-static-site.mjs" --output "$scratch/out-broken" --destination "$STATICBERG_DESTINATION" >/dev/null 2>&1; then fail "the HTTP check fails for a missing page"; fi
check "the HTTP check fails for a missing page"
if node "$root/scripts/check-static-site.mjs" --output "$scratch/out-good" --destination https://example.org/ >/dev/null 2>&1; then fail "the HTTP check fails for a site served from the wrong path"; fi
check "the HTTP check fails for a site served from the wrong path"

# 2. The source mount is read-only, so a build never changes it.
after="$(cd "$fixture" && find . -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum)"
[ "$before" = "$after" ] || fail "the source is unchanged by the build"
check "the source is unchanged by the build"

# 3. A non-empty output directory is refused before anything is installed.
echo keep > "$scratch/out-full/existing.txt"
run_build "$fixture" "$scratch/out-full"
[ "$status" -ne 0 ] && echo "$log" | grep -q 'not empty' && [ "$(ls -A "$scratch/out-full")" = "existing.txt" ] || fail "a non-empty output is refused untouched"
check "a non-empty output is refused untouched"

# 4. A source that fails validation exits nonzero and publishes nothing.
cp -R "$fixture" "$scratch/bad-source"
rm "$scratch/bad-source/public/media/2026/10/photo.png"
run_build "$scratch/bad-source" "$scratch/out-bad"
[ "$status" -ne 0 ] || fail "a source with missing media exits nonzero"
check "a source with missing media exits nonzero"
[ -z "$(ls -A "$scratch/out-bad")" ] || fail "a failed build publishes nothing"
check "a failed build publishes nothing"
