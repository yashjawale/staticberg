# Staticberg

Staticberg is a WordPress plugin that builds downloadable static sites. The active work is Milestone 0: prove a narrow one-page export against WordPress's normal rendering lifecycle.

## Development environment

The disposable environment is pinned to WordPress 7.1.0, PHP 8.5, and MariaDB 11.4.5. Start it with:

```sh
docker compose up -d
```

Open <http://localhost:8080>. Activate **Staticberg** in Plugins. The theme fixture directory is mounted as `staticberg-fixture`; activate it through Appearance → Themes. The first run requires Docker to pull the pinned images.

The plugin bootstrap requires Composer's generated autoloader. Run `composer install` from the repository root before activating the plugin (this requires PHP 8.5 and Composer on the host).

Install development dependencies on a PHP 8.5 host with Composer:

```sh
composer install
composer lint
composer cs
composer test
```

Commit `composer.lock` whenever development dependencies are resolved; do not use floating dependency versions in repeatable development.

## Current scope

The plugin scaffold, pinned disposable environment, and block-theme fixture are in progress. The renderer, asset collection, URL rewriting, ZIP action, and automated checks remain to be implemented. See `PLAN.md` for the accepted scope and acceptance criteria. This environment is local-only and must not be exposed to an untrusted network.

## Manual scaffold smoke test

1. Run `composer install`, then `docker compose up -d`.
2. Complete the WordPress setup at <http://localhost:8080>.
3. In Plugins, activate **Staticberg**. This currently only verifies plugin loading; there is no export UI yet.
4. In Appearance → Themes, activate **Staticberg Fixture**. Create/select a navigation menu in the Site Editor and visit the homepage. The fixture template includes a local SVG and a posts query.
5. Confirm the page and image load. This is only a WordPress/theme fixture smoke test—not the Milestone 0 static ZIP acceptance test.

Stop the services with `docker compose down`. The named database and WordPress volumes are retained; `docker compose down -v` deletes those local test databases and uploads.
