#!/usr/bin/env bash
# End-to-end check of the Docker build environment (build-environment/build.sh).
#
# Builds the golden fixture under a project path, at the root, and with search on, and the documentation example, serves each over HTTP with WordPress absent
# (scripts/check-static-site.mjs), and checks the refusals: a non-empty output, and a source that fails validation.
# Requires Docker with Compose v2 and Node.js. The scratch directory is inside the checkout because Docker Desktop
# shares only some host paths.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
scratch="$root/.build-test"
fixture="$root/fixtures/source"
project_url=https://example.org/project/
root_url=https://example.org/
# Archive, pagination, feed, sitemap, and 404 routes the fixture must publish.
expected=(--expect topics/news/world/index.html --expect blog/page/2/index.html --expect feed.xml --expect wp-sitemap.xml --expect 404.html)

trap 'rm -rf "$scratch"' EXIT

check() {
	echo "ok - $1"
}

fail() {
	echo "not ok - $1" >&2
	exit 1
}

# Builds a source into an output directory; an optional URL overrides the source's address. Sets $status and $log
# without stopping on failure.
build() {
	status=0
	log="$("$root/build-environment/build.sh" "$1" "$2" ${3:+"$3"} 2>&1)" || status=$?
}

# Runs the HTTP check on an output directory; sets $status and $log. A URL overrides the address in the output's
# manifest, and an empty one uses the manifest's.
serve_check() {
	status=0
	log="$(node "$root/scripts/check-static-site.mjs" --output "$1" ${2:+--destination "$2"} "${@:3}" 2>&1)" || status=$?
}

rm -rf "$scratch"
mkdir -p "$scratch/out-project" "$scratch/out-root" "$scratch/out-bad" "$scratch/out-full"

# 1. The golden fixture builds with no address given, since its site.json records https://example.org/project/.
before="$(cd "$fixture" && find . -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum)"
build "$fixture" "$scratch/out-project"
[ "$status" -eq 0 ] || { echo "$log" >&2; fail "the fixture build exits 0"; }
check "the fixture build exits 0"
project="$scratch/out-project"
[ -f "$project/index.html" ] && [ -f "$project/404.html" ] && [ -f "$project/staticberg-manifest.json" ] || fail "index.html, 404.html, and the manifest are published"
check "index.html, 404.html, and the manifest are published"
[ -f "$project/topics/news/world/index.html" ] && [ ! -d "$project/category" ] || fail "the imported category base is used"
check "the imported category base is used (topics/, not category/)"
grep -q "$project_url" "$project/feed.xml" || fail "feeds use the production URL"
check "feeds use the production URL"
# Full URLs only: WordPress's protocol-relative `//localhost` dns-prefetch hint is a known exporter gap (see PLAN.md).
if grep -rn 'http://localhost' "$project" --include='*.html' --include='*.xml' | head -5 | grep .; then fail "the authoring address is absent from the output"; fi
check "the authoring address is absent from the output"
echo "$log" | grep -q 'docker/php8.4-wp7.2-wpcli' || fail "the build log names the environment image"
check "the build log names the environment image"
after="$(cd "$fixture" && find . -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum)"
[ "$before" = "$after" ] || fail "the source is unchanged by the build"
check "the source is unchanged by the build"

# 2. The output is served correctly over HTTP, at the recorded project path (taken from its manifest) and, with an
# address given, at the root for the same source.
serve_check "$project" "" "${expected[@]}"
[ "$status" -eq 0 ] || { echo "$log" >&2; fail "the project-path build is served correctly over HTTP"; }
check "the project-path build is served correctly over HTTP (archives, pagination, feeds, sitemap, 404)"
build "$fixture" "$scratch/out-root" "$root_url"
[ "$status" -eq 0 ] || { echo "$log" >&2; fail "the root build exits 0"; }
serve_check "$scratch/out-root" "$root_url" "${expected[@]}"
[ "$status" -eq 0 ] || { echo "$log" >&2; fail "the root build is served correctly over HTTP"; }
check "the root build is served correctly over HTTP"

# The same source with search on and a Search block on its home page: the block submits to the results page,
# and Pagefind's index and the page's files are published under the project path.
cp -R "$fixture" "$scratch/search-source"
node -e 'const f=process.argv[1]; const j=JSON.parse(require("fs").readFileSync(f,"utf8")); j.search=true; require("fs").writeFileSync(f, JSON.stringify(j,null,4)+"\n")' "$scratch/search-source/.staticberg/site.json"
printf '\n<!-- wp:search {"label":"Search","buttonText":"Search"} /-->\n' >> "$scratch/search-source/content/pages/home.html"
mkdir -p "$scratch/out-search"
build "$scratch/search-source" "$scratch/out-search"
[ "$status" -eq 0 ] || { echo "$log" >&2; fail "the build with search exits 0"; }
search="$scratch/out-search"
[ -f "$search/search/index.html" ] && [ -f "$search/pagefind/pagefind.js" ] && [ -f "$search/pagefind/pagefind-entry.json" ] || fail "the results page and the index are published"
check "the results page and the index are published"
grep -q "action=\"${project_url}search/\"" "$search/index.html" || fail "the Search block submits to the results page"
grep -q 'data-staticberg-search' "$search/search/index.html" || fail "the results page has a place for results"
check "the Search block submits to the results page"
grep -q 'staticberg-search/search\.js?ver=[0-9a-f]\{12\}"' "$search/search/index.html" || fail "the results script is versioned"
check "the results script is versioned"
grep -q 'class="staticberg-search__none" hidden.*wp-block-query-no-results' <(tr '\n' ' ' <"$search/search/index.html") || fail "the theme's No Results block is kept for the script"
check "the theme's No Results block is kept for the script"
grep -q 'data-pagefind-body' "$search/index.html" && ! grep -q 'data-pagefind-body' "$search/blog/index.html" || fail "content is indexed and listings are not"
check "content is indexed and listings are not"
grep -q 'data-pagefind-filter="type\[content\]" content="page"' "$search/index.html" && grep -q 'wp-block-post-content[^"]*" data-pagefind-body' "$search/about/index.html" || fail "pages are indexed by their content and type"
check "pages are indexed by their content and type"
[ ! -e "$project/pagefind" ] || fail "a source without search publishes no index"
check "a source without search publishes no index"
serve_check "$search" "" "${expected[@]}" --expect search/index.html
[ "$status" -eq 0 ] || { echo "$log" >&2; fail "the build with search is served correctly over HTTP"; }
check "the build with search is served correctly over HTTP"

# The Markdown documentation example, which has no Gutenberg content and no posts.
mkdir -p "$scratch/out-docs"
build "$root/fixtures/docs-source" "$scratch/out-docs"
[ "$status" -eq 0 ] || { echo "$log" >&2; fail "the documentation build exits 0"; }
serve_check "$scratch/out-docs" "" --expect references/advanced/tuning/index.html --expect contributing/development/index.html --expect wp-sitemap.xml --expect 404.html
[ "$status" -eq 0 ] || { echo "$log" >&2; fail "the documentation build is served correctly over HTTP"; }
check "the documentation build is served correctly over HTTP"

# 3. The HTTP check fails, with the right reason, for a missing page and for a site served from the wrong path.
cp -R "$project" "$scratch/out-broken"
rm "$scratch/out-broken/topics/news/world/index.html"
serve_check "$scratch/out-broken" "$project_url"
{ [ "$status" -ne 0 ] && echo "$log" | grep -q 'topics/news/world/ returned 404'; } || fail "the HTTP check reports a missing page"
check "the HTTP check reports a missing page"
serve_check "$project" "$root_url"
{ [ "$status" -ne 0 ] && echo "$log" | grep -q 'links to /project/.*returned 404'; } || fail "the HTTP check reports a site built for another path"
check "the HTTP check reports a site built for another path"

# 3b. A source that records no address, with none given, is refused before anything is installed or written.
cp -R "$fixture" "$scratch/no-address"
node -e 'const f=process.argv[1]; const j=JSON.parse(require("fs").readFileSync(f,"utf8")); delete j.destination; require("fs").writeFileSync(f, JSON.stringify(j,null,4)+"\n")' "$scratch/no-address/.staticberg/site.json"
mkdir -p "$scratch/out-none"
build "$scratch/no-address" "$scratch/out-none"
{ [ "$status" -ne 0 ] && echo "$log" | grep -q 'does not say where the site is published' && [ -z "$(ls -A "$scratch/out-none")" ]; } || { echo "$log" >&2; fail "a source without an address is refused"; }
check "a source without an address is refused"

# 4. A non-empty output directory is refused before anything is installed.
echo keep > "$scratch/out-full/existing.txt"
build "$fixture" "$scratch/out-full"
{ [ "$status" -ne 0 ] && echo "$log" | grep -q 'not empty' && [ "$(ls -A "$scratch/out-full")" = "existing.txt" ]; } || fail "a non-empty output is refused untouched"
check "a non-empty output is refused untouched"

# 5. A source that fails validation exits nonzero and publishes nothing.
cp -R "$fixture" "$scratch/bad-source"
rm "$scratch/bad-source/public/media/2026/10/photo.png"
build "$scratch/bad-source" "$scratch/out-bad"
[ "$status" -ne 0 ] || fail "a source with missing media exits nonzero"
check "a source with missing media exits nonzero"
[ -z "$(ls -A "$scratch/out-bad")" ] || fail "a failed build publishes nothing"
check "a failed build publishes nothing"
