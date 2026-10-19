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

Open <http://localhost:8890> (admin / password). `wp-env` mounts and activates Staticberg and installs the `staticberg-fixture` theme. Activate that theme from Appearance → Themes. The first run downloads the required Docker images and WordPress core.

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

The plugin scaffold, pinned disposable environment, and block-theme fixture are in place. The first renderer now requests the homepage through WordPress's HTTP lifecycle and rejects failed, non-HTML, or empty responses. Asset collection, destination URL rewriting, static output, ZIP delivery, and end-to-end renderer tests remain to be implemented. See `PLAN.md` for the accepted scope and acceptance criteria. This environment is local-only and must not be exposed to an untrusted network.

## Manually test the renderer

With `wp-env` running and **Staticberg Fixture** active, invoke the renderer through WP-CLI:

```sh
npx wp-env run cli wp eval '$html = \Staticberg\Renderer::get_instance()->render_homepage("http://host.docker.internal:8890/"); echo "bytes=" . strlen($html) . PHP_EOL; echo "fixture=" . (str_contains($html, "Staticberg fixture") ? "found" : "missing") . PHP_EOL;'
```

The output should report non-zero bytes and `fixture=found`. The explicit URL is needed because the wp-env CLI container cannot reach the host-published site URL through `localhost`; ordinary installations can omit the argument and use the configured WordPress homepage URL.

## Manual scaffold smoke test

1. Run Composer install as described above, then `npm ci` and `npm run env:start`.
2. Open <http://localhost:8890> and sign in as admin / password.
3. Activate **Staticberg Fixture** under Appearance → Themes, then visit the homepage. The fixture template includes a local SVG and a posts query.
4. Confirm the page and image load. This only tests plugin loading and the theme fixture—not the Milestone 0 static ZIP acceptance test.

Stop the environment with `npm run env:stop`. `wp-env` keeps its local database and uploads unless explicitly cleaned with `npx wp-env clean all`.
