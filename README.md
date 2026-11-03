# Staticberg

Staticberg is a WordPress plugin that builds downloadable static sites. The current export work expands the renderer to discover and export published pages and posts, including the homepage and configured posts page.

## Development environment

The disposable `wp-env` environment is pinned to WordPress 7.1 and PHP 8.4. `wp-env` currently selects its own MariaDB LTS image. The environment requires Docker and Node.js. Use [nvm](https://github.com/nvm-sh/nvm) to select the project version, then install the locked JavaScript tools and start it:

```sh
nvm install
nvm use
npm ci
npm run env:start
```

Open <http://localhost:8890> (admin / password). `wp-env` mounts and activates Staticberg; WordPress 7.1 includes Twenty Twenty-Five. Run `npm run env:fixture` to activate that theme and restore WordPress's default posts homepage. The first run downloads the required Docker images and WordPress core.

Before using the plugin, generate Composer's autoloader as described below. For full-plugin development, run both asset and package watchers together:

```sh
npm run dev
```

This builds the admin assets once, then watches the admin UI and rebuilds the installable plugin at `build/staticberg/` as sources change. For an admin-only watch, use `npm run start:admin`; for a one-time asset build, use `npm run build:admin`.

Common local commands:

| Command | Purpose |
| --- | --- |
| `npm run env:start` | Start the disposable WordPress environment. |
| `npm run env:fixture` | Seed the development fixture site. |
| `npm run dev` | Watch admin assets and rebuild the installable plugin at `build/staticberg/`. |
| `npm run start:admin` | Watch and rebuild admin UI assets only. |
| `npm run watch` | Watch plugin sources and rebuild the installable plugin at `build/staticberg/`. |
| `npm run build:admin` | Build admin UI assets once. |
| `npm run test:admin` | Run JavaScript unit tests. |
| `npm run check:types` | Type-check the admin UI. |
| `npm run test:export` | Run WordPress end-to-end export checks (requires wp-env). |
| `npm run test:source` | Test stable portable post/page IDs (requires wp-env). |
| `npm run test:source-archive` | Test source ZIP round-trip and unsafe-entry rejection (requires wp-env). |
| `npm run test:source-import` | Test source import/export conflict and inclusion behavior (requires wp-env). |
| `npm run env:stop` | Stop the WordPress environment. |

`npm run test:export` currently runs against an already-started wp-env and is not wired into CI yet.

The plugin bootstrap requires Composer's generated autoloader. Run Composer before using the plugin. The project supports PHP 8.4 or newer. The pinned Composer container avoids requiring PHP, Composer, or development extensions on the host:

```sh
docker run --rm -v "$PWD":/app -w /app composer:2.8.12 install
```

Alternatively, on Ubuntu/Debian install the local tools with `sudo apt install php8.4-cli php8.4-xml composer` (`php8.4-xml` provides DOM and XMLReader), then run `composer install`.

## Build the plugin

The admin interface is written in `src/admin/index.tsx` and built with the WordPress `@wordpress/scripts` toolchain. `npm run build:admin` creates JavaScript and dependency metadata in `build/admin/`; `npm run start:admin` watches and rebuilds it during UI-only development, while `npm run dev` combines that watcher with installable package rebuilds. `npm run check:types` checks TSX types using `tsconfig.json`, including types needed by editors such as Zed. Run `npm run test:admin` for admin UI tests. The metadata file is used by PHP to enqueue the WordPress-provided React and component packages instead of bundling duplicate copies. With the wp-env CLI running, `npm run i18n:make-pot` builds the TSX bundle for string extraction, then extracts PHP and JavaScript translations into `languages/staticberg.pot`.

Run `npm run build` to build the admin UI and create an installable plugin directory at `build/staticberg/`. This packages the compiled admin assets, plugin bootstrap, uninstall handler, source classes/traits, translations, README, and Composer's optimized production autoloader; it does not include development dependencies or fixture tooling. The build requires the Node version in `.nvmrc`, Composer on `PATH`, and PHP 8.4+ with the DOM and ZIP extensions. It installs production dependencies in a staging directory and leaves the development vendor tree untouched. The `build/` output is generated and must not be committed.

For full-plugin development, `npm run dev` performs the initial admin build, watches admin assets, and rebuilds the installable package after changes under `src/`, `scripts/`, or `languages/`, and changes to the packaged root files. A local WordPress site can use the generated directory through a symlink, for example `ln -s /absolute/path/to/staticberg/build/staticberg /absolute/path/to/site/wp-content/plugins/staticberg-dev`; activate Staticberg in that site and leave the watcher running. The destination must not already exist. Watch builds use the same Composer and PHP extension requirements as `npm run build`.

Run the project checks with Composer in the same pinned container:

```sh
docker run --rm -v "$PWD":/app -w /app composer:2.8.12 run-script lint
docker run --rm -v "$PWD":/app -w /app composer:2.8.12 run-script cs
docker run --rm -v "$PWD":/app -w /app composer:2.8.12 run-script test
```

Install development dependencies on a PHP 8.4+ host with Composer:

```sh
composer install
composer lint
composer cs
composer test
```

Commit `composer.lock` whenever development dependencies are resolved; do not use floating dependency versions in repeatable development.

## Current scope

The exporter renders discovered published pages and posts through WordPress's HTTP lifecycle, collects same-site resources, rewrites URLs for a destination base path, writes static output, and packages it as a ZIP. It also discovers populated/empty category and tag archives plus valid listing pagination, exports core site feeds and supported core sitemaps, and renders `404.html`. The admin download is capability- and nonce-protected; `wp staticberg build` invokes the same build service. Compatibility remains intentionally limited to the Twenty Twenty-Five fixture; arbitrary themes and dynamic backend features are not supported. See `PLAN.md` for scope and acceptance criteria. This environment is local-only and must not be exposed to an untrusted network.

### Portable source round-trip

The version-1 source format supports validated directories and bounded, path-safe ZIP archives. Import/export of the current published post/page subset is available through WP-CLI:

```sh
wp staticberg source import --source=./portable-source.zip
wp staticberg source export --source=./portable-source --output=./portable-source-export.zip
wp staticberg source import
wp staticberg source export --output=./portable-source-export.zip
wp staticberg source adopt --ids=12,18
wp staticberg source adopt-patterns --ids=42,43
wp staticberg source exclude --ids=18
wp staticberg source include --ids=18
```

The **Staticberg → Portable source** admin controls import a source ZIP into an unlinked workspace and download a merged source ZIP. Admin import is disabled once a source is linked; switching to another source is not supported yet. Imported snapshots are retained privately outside the document root under the server's parent directory; define `STATICBERG_PRIVATE_DIR` to select another private writable storage root. CLI source import/export use this same retained snapshot by default; `--source` overrides it, and explicit CLI imports refresh the retained copy. When no source identity is linked, the first admin source export bootstraps supported published posts/pages and site settings, and includes the active theme only when it is a valid block theme. Unsupported WordPress data and themes are not silently represented as supported source data.

Import updates only records already linked by stable source UUID; unrelated slug collisions and divergent local/source edits are rejected. Source export produces a new directory or ZIP and does not modify the source checkout. Existing posts/pages and patterns are excluded until explicitly adopted; newly published posts/pages/patterns receive portable IDs automatically in a linked workspace. Adopt groups of patterns together when they reference one another, or include any unlinked referenced patterns in the same command. Pattern categories and descriptions are portable. Source removals do not delete WordPress content.

When exporting a child page whose parent is not represented in the portable source, Staticberg omits that parent reference rather than adopting unrelated content; the page exports without that hierarchy edge.

The exporter supports category/tag archive pagination but does not support author/date archives, custom taxonomies/post types, search, independent Query Loop pagination, or multipage single-post content. It reports detected unsupported links and pagination features in the manifest warnings rather than claiming they work. Empty category/tag archives are emitted when WordPress renders them successfully; no pagination routes are added when the query contains no posts. Pagination routes are derived from bounded WordPress queries, not link crawling. Pretty and query-style permalinks are mapped to static paths.

Manifest warning codes distinguish unavailable optional endpoints (`optional_route_not_found`), filtered feed/sitemap entries (`unsupported_feed_entries_filtered`, `unsupported_sitemap_urls_filtered`), and unsupported or unexported navigation (`unsupported_search_link`, `unsupported_preview_link`, `unsupported_author_archive_link`, `unsupported_date_archive_link`, `unsupported_admin_link`, `unsupported_rest_link`, `unsupported_taxonomy_archive_link`, `unsupported_post_type_link`, `unsupported_internal_route_link`, `unexported_internal_route_link`). `unsupported_independent_pagination` and `unsupported_multipage_content` identify unsupported pagination/content features. Each warning includes the output route containing the finding.

When WordPress core XML sitemaps are enabled, the export includes the sitemap index and supported published-post/page sitemap files. Unsupported sitemap types are removed from the index, and sitemap child locations are filtered against the final public route plan so private or otherwise unexported URLs are not advertised. Removed locations are reported in build warnings. A missing optional feed or sitemap endpoint is skipped and recorded in `staticberg-manifest.json`; required page/post render failures fail the build.

The export renders WordPress's public post feeds in its RSS2, RSS, RDF, and Atom formats. Feed endpoints are available as directory-index documents (for example, `feed/index.html`) and as `.xml` files for static hosts that use file extensions to select the XML content type. Comment feeds are excluded.

The export also includes WordPress's rendered `robots.txt`, rewrites its sitemap directive for the destination, and copies linked site icons and web app manifests with their referenced icon and screenshot assets.

Local stylesheets are scanned recursively for CSS `url()` and `@import` dependencies. Same-site resources are copied, and absolute or root-relative same-site URLs in copied stylesheets are rewritten for the destination; external resources remain external.

## Manually test the renderer

With `wp-env` running and **Twenty Twenty-Five** active, invoke the renderer through WP-CLI:

```sh
npx wp-env run cli wp eval '$html = \Staticberg\Renderer::get_instance()->render_document( home_url( "/" ) )["body"]; echo "bytes=" . strlen($html) . PHP_EOL; echo "fixture=" . (str_contains($html, "Staticberg fixture") ? "found" : "missing") . PHP_EOL;'
```

The output should report non-zero bytes and `Hello world!` present. In wp-env, the renderer uses the internal `wordpress` service alias; ordinary installations use the configured WordPress homepage URL. The `npm run env:fixture` setup is idempotent: it activates Twenty Twenty-Five, selects the default posts homepage, seeds complete post/page content from `fixtures/posts/` and `fixtures/pages/`, and removes only the old Staticberg-seeded homepage if present. The Sample Page remains unchanged; `fixtures/posts/hello-world.html` preserves the starter paragraph and adds the fixture image.

Fixture content is stored separately from setup logic. Add a `<post-slug>.html` or `<page-slug>.html` file under the matching directory with the complete Gutenberg content. The seeder discovers these files by filename and rejects collisions with existing non-fixture pages instead of overwriting them. See `fixtures/README.md` for the file conventions.

## Manually test a static ZIP

1. In WordPress, open **Tools → Staticberg Export** and enter `http://localhost:8765/` as the destination URL. Download the ZIP.
2. Unpack it and serve the extracted directory with `python3 -m http.server 8765 --directory /path/to/extracted-site`.
3. Open <http://localhost:8765/>. Confirm the default Twenty Twenty-Five homepage is styled and both its local theme assets and the fixture SVG load.
4. Repeat with destination `http://localhost:8765/my-project/`, unpack the ZIP into a `my-project/` subdirectory under the server root, and open <http://localhost:8765/my-project/>.
5. Stop `wp-env` and reload both static URLs. The page and copied local assets should remain available without the authoring WordPress server.

The renderer can also be invoked directly with `wp eval`. WP-CLI exposes the same build service without ZIP packaging:

```sh
npx wp-env run cli wp staticberg build --destination=https://example.org/project/ --output=/tmp/staticberg-site
```

The output directory must not already exist. Pass `--request-url=<reachable-wordpress-url>` when the configured homepage URL is not reachable from the CLI runtime. The ZIP packaging and admin page remain separate adapters around the shared build service.

## Manual scaffold smoke test

1. Run Composer install as described above, then `npm ci` and `npm run env:start`.
2. Open <http://localhost:8890> and sign in as admin / password.
3. Run `npm run env:fixture`, then visit the homepage. It uses the standard WordPress starter content with Twenty Twenty-Five's default templates and navigation, plus the fixture image in “Hello world!”.
4. Confirm the page and image load. This only tests plugin loading and default-theme rendering—not the Milestone 0 static ZIP acceptance test.

Stop the environment with `npm run env:stop`. `wp-env` keeps its local database and uploads unless explicitly cleaned with `npx wp-env clean all`.
