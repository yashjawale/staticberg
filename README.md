# Staticberg

Staticberg is a WordPress plugin that builds downloadable static sites. The active work is Milestone 0: prove a narrow one-page export against WordPress's normal rendering lifecycle.

## Development environment

The disposable `wp-env` environment is pinned to WordPress 7.1 and PHP 8.4. `wp-env` currently selects its own MariaDB LTS image. The environment requires Docker and Node.js. Use [nvm](https://github.com/nvm-sh/nvm) to select the project version, then install the locked JavaScript tools and start it:

```sh
nvm install
nvm use
npm ci
npm run env:start
```

Open <http://localhost:8890> (admin / password). `wp-env` mounts and activates Staticberg; WordPress 7.1 includes Twenty Twenty-Five. Seed the fixture homepage and activate that theme with `npm run env:fixture`. The first run downloads the required Docker images and WordPress core.

The plugin bootstrap requires Composer's generated autoloader. Run Composer before using the plugin. The project supports PHP 8.4 or newer. The pinned Composer container avoids requiring PHP, Composer, or development extensions on the host:

```sh
docker run --rm -v "$PWD":/app -w /app composer:2.8.12 install
```

Alternatively, on Ubuntu/Debian install the local tools with `sudo apt install php8.4-cli php8.4-xml composer` (`php8.4-xml` provides DOM and XMLReader), then run `composer install`.

## Build the plugin

Run `npm run build` to create an installable plugin directory at `build/staticberg/`. This packages the plugin bootstrap, uninstall handler, source classes/traits, README, and Composer's optimized production autoloader; it does not include development dependencies or the fixture theme. The build requires the Node version in `.nvmrc`, Composer on `PATH`, and PHP 8.4+. It installs production dependencies in a staging directory and leaves the development vendor tree untouched. The `build/` output is generated and must not be committed.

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

Milestone 0 now renders the homepage through WordPress's HTTP lifecycle, collects same-site image, stylesheet, and script resources referenced by that page, rewrites same-site URLs for a destination base path, writes static output, and packages it as a ZIP. The admin download is capability- and nonce-protected. Compatibility remains intentionally limited to the fixture page; arbitrary themes and dynamic backend features are not supported. See `PLAN.md` for the accepted scope and acceptance criteria. This environment is local-only and must not be exposed to an untrusted network.

## Manually test the renderer

With `wp-env` running and **Twenty Twenty-Five** active, invoke the renderer through WP-CLI:

```sh
npx wp-env run cli wp eval '$html = \Staticberg\Renderer::get_instance()->render_homepage(); echo "bytes=" . strlen($html) . PHP_EOL; echo "fixture=" . (str_contains($html, "Staticberg fixture") ? "found" : "missing") . PHP_EOL;'
```

The output should report non-zero bytes and `fixture=found`. In wp-env, the renderer uses the internal `wordpress` service alias; ordinary installations use the configured WordPress homepage URL. The `npm run env:fixture` setup is idempotent and creates the homepage content with a local plugin-hosted SVG.

## Manually test a static ZIP

1. In WordPress, open **Tools → Staticberg Export** and enter `http://localhost:8765/` as the destination URL. Download the ZIP.
2. Unpack it and serve the extracted directory with `python3 -m http.server 8765 --directory /path/to/extracted-site`.
3. Open <http://localhost:8765/>. Confirm the Twenty Twenty-Five page is styled and its SVG loads.
4. Repeat with destination `http://localhost:8765/my-project/`, unpack the ZIP into a `my-project/` subdirectory under the server root, and open <http://localhost:8765/my-project/>.
5. Stop `wp-env` and reload both static URLs. The page and copied local assets should remain available without the authoring WordPress server.

The renderer can also be invoked directly with `wp eval`; the ZIP packaging and admin page are separate adapters around the shared build service.

## Manual scaffold smoke test

1. Run Composer install as described above, then `npm ci` and `npm run env:start`.
2. Open <http://localhost:8890> and sign in as admin / password.
3. Run `npm run env:fixture`, then visit the homepage. The fixture content includes a navigation block and a local SVG, rendered with Twenty Twenty-Five.
4. Confirm the page and image load. This only tests plugin loading and fixture rendering—not the Milestone 0 static ZIP acceptance test.

Stop the environment with `npm run env:stop`. `wp-env` keeps its local database and uploads unless explicitly cleaned with `npx wp-env clean all`.
