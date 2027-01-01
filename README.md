# Staticberg

Staticberg is a WordPress plugin that builds downloadable static sites. The current export work expands the renderer to discover and export published pages and posts, including the homepage and configured posts page.

<a href="https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/yashjawale/staticberg/playground-main/blueprint.json">
  <img src="https://raw.githubusercontent.com/adamziel/playground-preview/refs/heads/trunk/assets/playground-preview-button.svg" alt="Try in WordPress Playground" width="220" height="57">
</a>

## Playground previews

The button above opens the latest build of `main` in [WordPress Playground](https://wordpress.org/playground/), on the Staticberg export screen. `.github/workflows/playground-main.yml` publishes that build to the `playground-main` branch after each push to `main`. Each pull request gets a comment with its own preview link, made by the [Playground PR preview action](https://github.com/WordPress/action-wp-playground-pr-preview). Those preview the plugin; a site's source repository can preview its own pull requests too (see [Pull request previews](#pull-request-previews)).

Playground cannot serve a site's HTTP requests to itself, which the exporter uses to render pages. The preview blueprint therefore installs a must-use plugin (`.github/playground/loopback.php`) that renders each page in a separate PHP process. It is not part of the plugin. A preview tries the admin screen and the export, but not the real HTTP rendering, which CI covers with wp-env. WP-CLI commands such as `ci-build` are not available there.

## Development environment

The disposable `wp-env` environment is pinned to WordPress 7.1 and PHP 8.4. `wp-env` currently selects its own MariaDB LTS image. The environment requires Docker and Node.js. Use [nvm](https://github.com/nvm-sh/nvm) to select the project version, then install the locked JavaScript tools and start it:

```sh
nvm install
nvm use
npm ci
npm run env:start
```

Open <http://localhost:8890> (admin / password). `wp-env` mounts and activates Staticberg; WordPress 7.1 includes Twenty Twenty-Five. Run `npm run env:fixture` on a new site to activate that theme and import the sample content from `fixtures/source/`. The first run downloads the required Docker images and WordPress core.

Before using the plugin, generate Composer's autoloader as described below. To work on the admin JavaScript/TypeScript UI, start the watcher in a separate terminal:

```sh
npm run start:admin
```

It watches `src/admin/` and rebuilds the assets in `build/admin/` as you edit. For a one-time asset build, use `npm run build:admin`. Keep the watcher running while developing the UI; restart it if the build process exits.

Common local commands:

| Command | Purpose |
| --- | --- |
| `npm run env:start` | Start the disposable WordPress environment. |
| `npm run env:fixture` | Import the sample site from `fixtures/source/` (needs a fresh site; run `env:reset` first otherwise). |
| `npm run env:reset` | Reset the site to a fresh install (database and uploads) with Staticberg and Twenty Twenty-Five active. |
| `npm run start:admin` | Watch and rebuild admin UI assets during development. |
| `npm run build:admin` | Build admin UI assets once. |
| `npm run test:admin` | Run JavaScript unit tests. |
| `npm run check:types` | Type-check the admin UI and the search results script. |
| `npm run test:export` | Run WordPress end-to-end export checks (requires wp-env and the imported fixture; sets `/blog/%postname%/` permalinks first). |
| `npm run test:source` | Run the source export/import round-trip checks (requires wp-env; deletes all content, so run it on a disposable site). |
| `npm run test:theme` | Install and rebuild from each theme source using local fixture packages (requires wp-env; deletes all content). |
| `npm run test:ci-build` | Run `ci-build` end to end: refusals, a validated build under a project path, a broken link, and a bad source (requires wp-env; deletes all content). |
| `npm run test:docs` | Build the Markdown documentation example, then check read-only pages, export, re-import, and broken links (requires wp-env; deletes all content). |
| `npm run test:dashboard` | Run a background build and the REST endpoints: permissions, cancel, resume, problems, change detection, CLI parity, and cleanup (requires wp-env; deletes all content). |
| `npm run test:import` | Upload and import sources through the REST endpoints: parity with a CLI import, consent, refusals that change nothing, and partial failure (requires wp-env; deletes all content). |
| `npm run test:build-environment` | Build the Docker build environment image, build the fixture at a project path and at the root and the documentation example, serve each over HTTP with WordPress absent, and check refusals and a failing source (requires Docker with Compose v2 and Node.js). |
| `npm run env:stop` | Stop the WordPress environment. |

GitHub Actions (`.github/workflows/ci.yml`) runs on every pull request and push to `main`: PHP lint, PHPCS, and PHPUnit; type checks of the admin screen and search script, admin unit tests, and the package build; the wp-env integration tests, and the Docker build environment test (which also serves the built fixture over HTTP), and a lint of the workflows. Separate workflows publish the [Playground previews](#playground-previews). To reproduce the integration job locally: `npm run env:start && npm run test:source && npm run test:theme && npm run test:ci-build && npm run test:docs && npm run test:dashboard && npm run test:import && npm run env:reset && npm run env:fixture && npm run test:export`.

The plugin bootstrap requires Composer's generated autoloader. Run Composer before using the plugin. The project supports PHP 8.4 or newer. The pinned Composer container avoids requiring PHP, Composer, or development extensions on the host:

```sh
docker run --rm -v "$PWD":/app -w /app composer:2.8.12 install
```

Alternatively, on Ubuntu/Debian install the local tools with `sudo apt install php8.4-cli php8.4-xml composer` (`php8.4-xml` provides DOM and XMLReader), then run `composer install`.

## Build the plugin

The admin interface is written in `src/admin/index.tsx` and built with the WordPress `@wordpress/scripts` toolchain. `npm run build:admin` creates JavaScript and dependency metadata in `build/admin/`; `npm run start:admin` watches and rebuilds it during UI development. `npm run check:types` checks TSX types using `tsconfig.json`, including types needed by editors such as Zed, and `src/search/search.js`, which stays plain JavaScript because builds copy it as written (its types are in comments). Run `npm run test:admin` for admin UI tests. The metadata file is used by PHP to enqueue the WordPress-provided React and component packages instead of bundling duplicate copies. With the wp-env CLI running, `npm run i18n:make-pot` builds the TSX bundle for string extraction, then extracts PHP and JavaScript translations into `languages/staticberg.pot`.

Inside `src/admin/`, `components/` is grouped by screen (with `shared/` for what several screens use), `hooks/` holds the React hooks, `reducers/` the state transitions, `lib/` the REST calls and other code that is not React, and `tests/` the tests.

Run `npm run build` to build the admin UI and create an installable plugin directory at `build/staticberg/`. This packages the compiled admin assets, plugin bootstrap, uninstall handler, source classes/traits, translations, README, and Composer's optimized production autoloader; it does not include development dependencies or fixture tooling. The build requires the Node version in `.nvmrc`, Composer on `PATH`, and PHP 8.4+ with the DOM and ZIP extensions. It installs production dependencies in a staging directory and leaves the development vendor tree untouched. The `build/` output is generated and must not be committed.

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

The exporter renders discovered published pages, posts, and [custom post type](#custom-post-types-and-taxonomies) items through WordPress's HTTP lifecycle, collects same-site resources, rewrites URLs for a destination base path, writes static output, and packages it as a ZIP. It also discovers populated/empty category, tag, and custom taxonomy archives plus valid listing pagination, exports core site feeds and supported core sitemaps, and renders `404.html`. Administrators can build and download from the admin screen; `wp staticberg build` runs the same build service in one process, then checks the output as the admin build does: a broken link or missing file makes it exit nonzero, and the output is kept for inspection but must not be published. Links to author archives and to the WordPress dashboard are replaced by their text. Compatibility remains intentionally limited to the Twenty Twenty-Five fixture; arbitrary themes and dynamic backend features are not supported. See `PLAN.md` for scope and acceptance criteria. This environment is local-only and must not be exposed to an untrusted network.

The exporter supports category, tag, and custom taxonomy archive pagination but does not support author/date archives, search other than the [opt-in Pagefind search](#search), independent Query Loop pagination, or multipage single-post content. It reports detected unsupported links and pagination features in the manifest warnings rather than claiming they work. Empty term archives are emitted when WordPress renders them successfully; no pagination routes are added when the query contains no posts. Pagination routes are derived from bounded WordPress queries, not link crawling. Pretty and query-style permalinks are mapped to static paths.

Manifest warning codes distinguish unavailable optional endpoints (`optional_route_not_found`), filtered feed/sitemap entries (`unsupported_feed_entries_filtered`, `unsupported_sitemap_urls_filtered`), removed links (`author_archive_link_removed`, `admin_link_removed`, `date_archive_link_removed`: a link replaced by its text), and unsupported or unexported navigation (`unsupported_search_link`, `unsupported_preview_link`, `unsupported_author_archive_link`, `unsupported_date_archive_link`, `unsupported_admin_link` (these three remain for elements other than links), `unsupported_rest_link`, `unsupported_taxonomy_archive_link`, `unsupported_post_type_link`, `unsupported_internal_route_link`, `unexported_internal_route_link`). `unsupported_independent_pagination` and `unsupported_multipage_content` identify unsupported pagination/content features; for the latter, only the first page of the post is exported and its page numbers are removed. `comment_form_removed`, `login_form_removed`, `archive_dropdown_removed`, and `category_dropdown_removed` mean a control that needs WordPress was taken out of the page. Password-protected posts are left out of the build, including from listings, feeds, and previous/next links; a password-protected front page fails the build. `unavailable_script_asset` means a script or style names a local file that could not be copied; its `target` is that file's path, and it is reported once, on the first route that names it. Each warning includes the output route containing the finding, and a link that will not work also has its address as `target`, one warning per address. Head links that advertise the REST API, oEmbed, and XML-RPC are removed from exported pages without a warning.

When WordPress core XML sitemaps are enabled, the export includes the sitemap index and the sitemaps of published posts, pages, custom post types, and Markdown documentation, and of the categories, tags, and custom taxonomy terms that have content, as WordPress lists them. Author and post format sitemaps are removed from the index, and sitemap child locations are filtered against the final public route plan so private or otherwise unexported URLs are not advertised. Removed locations are reported in build warnings. A missing optional feed or sitemap endpoint is skipped and recorded in `staticberg-manifest.json`; required page, post, custom post type, and documentation render failures fail the build.

The export renders WordPress's public post feeds in its RSS2, RSS, RDF, and Atom formats. Feed endpoints are available as directory-index documents (for example, `feed/index.html`) and as `.xml` files for static hosts that use file extensions to select the XML content type. Comment feeds are excluded.

The export also includes WordPress's rendered `robots.txt`, rewrites its sitemap directive for the destination, and copies linked site icons and web app manifests with their referenced icon and screenshot assets.

Local stylesheets are scanned recursively for CSS `url()` and `@import` dependencies. Same-site resources are copied, and absolute or root-relative same-site URLs in copied stylesheets are rewritten for the destination; external resources remain external.

### Custom post types and taxonomies

A build shows the custom post types and taxonomies that plugins and themes register; Staticberg has no screen or setting for defining them. Every type that is public and publicly queryable, the same ones WordPress puts in its sitemaps, gets:

- A page for each published item without a password, rendered with the theme's templates.
- Its archive and that archive's pagination, when the type is registered with `has_archive`.
- Its sitemap, links from other pages, [search](#search) results, and a place in the dashboard's list of changes since the last build.

Every public and publicly queryable custom taxonomy of posts, pages, or those types gets an archive for each of its terms, empty ones included, with its pagination.

Category, tag, custom taxonomy, and post type archives have as many pages as they do on the WordPress site, including when a plugin changes how many items they show with `pre_get_posts`. Not exported: post type and term feeds.

### Custom post types in source

The [portable source](#export-and-import-portable-source) carries the items of the same post types, so a site rebuilt from it, including by the [GitHub Pages workflow](#publish-to-github-pages), has them.

- Each item is a file in `content/types/<post type>/`, with its parent for a hierarchical type, excerpt, template, featured image, menu order, post format, and terms.
- Public custom taxonomies are carried with all their terms, their hierarchy, and their assignments, including ones attached to posts or pages.
- Menu links, Query Loop filters, Terms Query blocks, and synced patterns can point at these items and terms.
- The plugin or theme that registers a type or taxonomy must be active before import. Source [declares plugins](#plugins) it can pin; import stops before changing anything, and names the file, when a type is still missing.
- Not carried: term metadata, taxonomies that are not public, and the items of types without public pages (export warns).

### Custom fields in source

A custom field of a post, page, or custom post type item is carried when WordPress, a plugin, or a theme registers it with `show_in_rest`, for example with `register_post_meta()`. The text of the Footnotes block is such a field. There is nothing to configure.

- Values are written under `meta` in the item's file: text, numbers, true or false, and lists or groups of these. Links to your site and uploaded files in them work on the rebuilt site.
- The code that registers a field must be active before import, and import stops before changing anything when a field is not registered.
- Whole numbers are copied as they are. A field that holds the ID of a post, image, or term will point at the wrong item, so export names the fields that hold whole numbers.
- Not carried: fields that are not registered with `show_in_rest`, including most fields of field plugins such as ACF, and term and user fields. Export names the fields it leaves out, except hidden ones (names starting with `_`).

## Export and import portable source

`wp staticberg export` writes a site's public content as a portable source snapshot; `wp staticberg import` recreates it in an empty site. Source entities are identified by slugs and paths, never database IDs, so unchanged content produces no diff.

```bash
wp staticberg export --output=./snapshot   # a new directory, or a path ending in .zip
wp staticberg export --output=./snapshot --destination=https://owner.github.io/project/   # records this address instead of the saved one
wp --user=<administrator> staticberg install-theme --source=./snapshot --yes
wp --user=<administrator> staticberg install-plugin --source=./snapshot --yes   # when the source declares plugins
wp --user=<administrator> staticberg import --source=./snapshot [--yes]  # a directory or a ZIP
```

- **Included:** published posts, pages, and [custom post type items](#custom-post-types-in-source) (frontmatter plus native block markup, including whether a post is sticky and its post format), categories, tags, and custom taxonomy terms with hierarchy, the media they reference, core settings (title, tagline, language, timezone, permalinks, front page and posts page, posts per page), the site logo and site icon, the active theme's design customizations (templates, template parts, global styles, patterns with their categories, navigation menus, and installed Font Library fonts with their files), the theme and [plugin](#plugins) declarations, and the website address saved in Staticberg's settings (`destination` in `.staticberg/site.json`, which import saves again). Every export records it, so the source always says where the site is published, and export fails with a message when no address is saved; `wp staticberg export --destination=<url>` records another one for that export. The dashboard's download asks for the address under **Settings** first. Drafts, private, scheduled, and password-protected content are never exported. Design records of themes that are not active are not exported; export warns. A font file on another server (for example a CDN fallback in a font's sources) stays a URL; export warns for each active font that loads one, because the published site depends on that server.
- **Import** requires an empty site. When the source records a website address, import saves it as the site's address; the dashboard's review step shows it and names the saved address it would replace, and the CLI prints a warning after replacing one. WordPress's untouched sample content is removed only when you pass `--yes`; without it, import stops and changes nothing. It also stops before changing anything when a media, image, or font file already exists in uploads, for example after resetting only the database, or when its folder cannot be written to. Run it as an administrator (`--user=`), because other users' markup is rewritten by WordPress's KSES filters. If an import fails, reset the site and retry; there is no rollback.
- **Export fails** instead of losing data when a reference is broken: a template, pattern, or menu that points at an unpublished page or menu, media that is not in the media library, a menu link or Query Loop filter that points at an item or term that is not exported, or an author filter, since users are not part of source; and a font face whose file is missing. Messages name the affected file. The menu WordPress creates by itself when a block theme first renders, a plain list of all pages, is left out unless a template or part uses it.
- **Git workflow:** the plugin never runs Git. To update a repository, delete its Staticberg-owned paths (`.staticberg/`, `content/`, `public/media/`, `public/design/`, and `themes/<slug>/` for a local theme), extract or copy the new snapshot over the checkout, and review `git diff`; only real changes appear.
- **Media:** only each upload's main file is exported; WordPress regenerates image sizes on import. For a photo over 2560px or one stored sideways, the main file is WordPress's `-scaled` or `-rotated` copy; the original upload is not exported, and content references are renamed to match.
- **Limits:** the format is version 1 (`formatVersion` in each JSON file, except `.staticberg/global-styles.json`, which is WordPress's own `theme.json` shape). Comments, users, [unregistered custom fields](#custom-fields-in-source), and plugin settings and data are not part of it.

### Themes

Source records where the active theme comes from, pinned so a rebuild uses the same code. Only block themes without a parent theme are supported.

| `--theme-source` | What is recorded | Extra options |
| --- | --- | --- |
| `wordpress.org` | Slug and the active theme's exact version. | None. |
| `github` | A public GitHub repository, a release tag, the name of a ZIP file attached to that release, and the file's SHA-256. | `--theme-repository`, `--theme-release`, and `--theme-asset` when the release has several ZIP files. |
| `local` | The theme files, committed under `themes/<slug>/`. Hidden files and `node_modules` are left out. Check that nothing else in the theme is private. | None. |

- Staticberg remembers, per theme folder, what an import, theme install, or export recorded. Without `--theme-source`, export uses the record for the active theme, so you can switch themes and back. With no record it assumes WordPress.org and warns; pass `--theme-source` if that is wrong.
- A WordPress.org theme is declared at its currently installed version. A GitHub theme is declared as the release that was recorded for its folder.
- To start from a GitHub theme: `wp --user=<administrator> staticberg install-theme --repository=https://github.com/owner/name --release=v1.2.0 --yes`. Later exports declare what was installed. See [GitHub releases](#github-releases) for `--asset` and `--slug`.
- `install-theme` is the only command that adds theme code to a site, and needs `--yes`. A matching installed theme is only activated, and a different one is refused.
- To move a GitHub theme to another release, add `--replace` (with `--yes`). It replaces only a theme that Staticberg installed from GitHub; a Git checkout, hidden files, `node_modules`, or a symlinked folder stop it. A release that is not a block theme, or that WordPress refuses (such as one needing a newer PHP), leaves the old one in place. Site Editor changes live in the database and are part of source, so they are kept and may hide changes the new release makes to the same templates.
- A source must declare a theme, and `import` refuses to run unless that theme is already active. A GitHub theme must also have been installed by Staticberg from the declared ZIP. A copy you put there yourself is not recognized; delete it and run `install-theme`.
- Staticberg trusts its record of what it installed and does not look for later edits. If you edit a GitHub theme's files, export still names the release, so rebuilds do not have your edits, and an update overwrites them.

#### GitHub releases

GitHub themes and plugins are installed from a ZIP file attached to a release, the file its author builds for people to install. GitHub's own "Source code" downloads are not used, so a repository whose releases have no attached file cannot be installed this way. Composer and npm are never run.

- The file is used if the release has only one ZIP file, or one named `<slug>.zip` or `<repository>.zip`. Otherwise name it with `--asset`, or **ZIP file name** in the dashboard.
- The folder to install into is the one inside the ZIP, unless it has none or its name carries the version; then it is the repository's name. `--slug` sets it.
- Source records the file's SHA-256, and a build or import refuses a file that no longer matches it. Builds download the file directly and do not call GitHub's API.
- WordPress's installer unpacks and places the files, as when you upload a ZIP yourself. Hidden files and `node_modules` are left out.

#### Updates from GitHub

Newer releases of the themes and plugins Staticberg installed from GitHub show up where WordPress lists all updates: **Dashboard → Updates**, **Plugins**, and **Appearance → Themes**. Update them there, or with `wp theme update` and `wp plugin update`.

- They never update automatically, whatever the site's settings, because an update changes the code your source pins. WordPress shows "Auto-updates disabled" for them.
- Only releases with a ZIP file to install and a tag that is a plain version, such as `v1.3.0` or `1.3.0`, count. Drafts and pre-releases are ignored. The version shown is the tag's.
- An update follows the rules of `--replace`: a folder holding a Git checkout, hidden files, `node_modules`, or a symlink is not overwritten, but your edits to other files are. The old version stays when the new one needs a newer WordPress or PHP, is not a block theme, or renames a plugin's main file. A plugin the new release newly requires is not checked for.
- An update waits while a dashboard build is running.
- The new code is first run by the next request, so a release that fails there is not rolled back. WordPress's recovery mode, or deleting the folder, gets the site back.
- Afterwards, build again. If the source is in Git, export it and commit, so `.staticberg/site.json` names the new release; a pull request then builds with it.
- WordPress matches themes and plugins by folder name, so it could offer WordPress.org's one of the same name, which would replace your code. Staticberg hides that offer. A security fix published only on WordPress.org is therefore not offered; it reaches you once released on GitHub. The offer returns once you delete the theme or plugin.
- WordPress decides when to check, about twice a day; **Check again** under **Dashboard → Updates** checks now. The check asks GitHub's API without signing in, which allows 60 requests an hour from one address.

### Plugins

Source lists the active plugins under `plugins` in `.staticberg/site.json`, pinned as the theme is, so a rebuild (CI, a pull request preview, or an import) installs the same code. It is meant for plugins that add blocks or change how pages look.

```json
"plugins": [
    { "source": "github", "slug": "my-blocks", "repository": "https://github.com/owner/my-blocks", "release": "v1.2.0", "asset": "my-blocks.zip", "sha256": "<64-character SHA-256>" },
    { "source": "wordpress.org", "slug": "simpletoc", "version": "7.4.4" }
]
```

- **WordPress.org plugins:** install and activate them under **Plugins** as usual. Export records the installed version, so updating the plugin and exporting again moves the pin. When WordPress has not yet checked where a plugin comes from, export assumes WordPress.org and warns.
- **Your own and paid plugins:** add `Update URI: false` to the header comment of the plugin's main file. WordPress matches plugins by folder name, so without it a plugin whose folder has the name of a WordPress.org plugin is recorded as that one, with no warning, and a rebuild installs different code. With the header, export leaves the plugin out once WordPress has checked for updates; until then it records it as a WordPress.org plugin and warns.
- **GitHub plugins:** install them with Staticberg, from **Add a plugin from GitHub** on the **Source** tab or with `wp --user=<administrator> staticberg install-plugin --repository=https://github.com/owner/name --release=v1.2.0 --yes`. Only then does Staticberg know the release. It does not look for later edits to the files, so export names the release even if you changed them. The repository must be public and the release must have a ZIP file of the plugin, ready to run; see [GitHub releases](#github-releases). Updating them is covered under [Plugin updates](#plugin-updates).
- **Left out, with a warning:** a plugin that is neither (uploaded as a ZIP, or a paid plugin), and a single-file plugin without a folder such as Hello Dolly.
- **Not carried:** plugin settings, [unregistered custom fields](#custom-fields-in-source), and database tables. A plugin that creates pages or posts when activated makes the new site count as not empty, so importing into it fails. Features that need a server, such as forms, carts, and logins, do not work on the published site, and the build does not detect them.
- Declared plugins run on every build, including a pull request's in CI. Review a change to `plugins` as you would any code that gets executed. `import` refuses to run until they are installed and active as declared, and `install-plugin` replaces a different installed plugin only with `--replace`. A plugin that calls an outside service while rendering can change the output from one build to the next.

#### Plugin updates

Plugins update under **Plugins** as usual; export again to move the pin. [Updates from GitHub](#updates-from-github) says what is different for a GitHub plugin. To choose the release yourself, run `install-plugin` again with the new `--release` and `--replace --yes`; with `--source`, `--replace` moves installed GitHub plugins to the releases the source declares.

See [`fixtures/source/README.md`](fixtures/source/README.md) for the format. Check the round trip with `npm run test:source` (WordPress integration) and `composer test` (unit tests).

## Markdown documentation

A source can hold documentation written in Markdown, alone or beside Gutenberg content. Contributors edit the files; building them needs no WordPress installation of their own. [`fixtures/docs-source/`](fixtures/docs-source/) is a working example.

```text
.staticberg/site.json
references/
  index.md              # Landing page of the section: /references/
  configuration.md      # /references/configuration/
  advanced/
    index.md            # Every folder with documents needs one
    tuning.md
public/images/          # Images any document may use
```

List the sections in `.staticberg/site.json`, in the order they appear in navigation:

```json
"docs": {
    "sections": [
        { "title": "References", "directory": "references" },
        { "title": "Contributing", "directory": "contributing" }
    ]
}
```

- **Sections:** `directory` is one folder at the repository root. Pages, and posts under `/%postname%/` permalinks, cannot use a section's address. To make a section the home page, set `"homepage": { "show": "page", "page": "references" }`; nothing is redirected there otherwise. A documentation page cannot be the posts page.
- **Documents:** each starts with YAML frontmatter. `title` is required, except for a section's `index.md`, which defaults to the section's title. `order` (an integer) positions a page among its siblings; pages without it follow, by filename. `navLabel` is a shorter label for the navigation menu. `visibility: hidden` publishes the page but leaves it, and any pages below it, out of the menu. No other keys are accepted. A first `#` heading that repeats the title is not shown twice.
- **Names:** file and folder names become the address, so use lowercase letters, numbers, hyphens, and underscores (`README.md` inside a section is refused). Numbers alone, `feed`, `embed`, and `page` are reserved.
- **Markdown:** GitHub Flavored Markdown with heading anchors. `javascript:` and `data:` addresses fail the build.
- **Alerts:** as on GitHub, a quote whose first line is only `[!NOTE]`, `[!TIP]`, `[!IMPORTANT]`, `[!WARNING]`, or `[!CAUTION]` is shown with that title, an icon, and a color, as a group block. Alerts inside lists or other quotes stay ordinary quotes. In the editor, the block inserter offers the same five alerts for your own pages and posts. A theme can change the colors and border width in `theme.json` (`settings.custom.staticberg.alert`), or style the `markdown-alert-*` classes in CSS:

  ```json
  { "settings": { "custom": { "staticberg": { "alert": { "note": "var(--wp--preset--color--accent-1)", "warning": "#b45309", "width": "2px" } } } } }
  ```
- **Code:** every code block has a copy button, and a fenced block that names a language, such as ` ```js `, is also highlighted; see [Code and alerts](#code-and-alerts).
- **HTML:** allowed, with GitHub's tag filter: `script`, `iframe`, `style`, `textarea`, `title`, `xmp`, `noembed`, `noframes`, and `plaintext` show as text, and comments are not published. This is not a sanitizer (an attribute such as `onerror` still runs), so review Markdown changes as you would code. Links in `<a href>` and images in `<img src>` are resolved and checked like Markdown ones; other attributes, such as `srcset`, are left as written.
- **Links and images:** link to other documents by their `.md` file, relative to the document or starting with `/` for the repository root, as GitHub does. A `/` path that is not a file is a link to a page of the site. Images must be PNG, JPEG, GIF, WebP, or AVIF files in `public/images/` or a section folder. A link or image that cannot be resolved fails before anything is imported.

Importing creates one navigation menu holding the whole tree and one item per document in a **Documentation** post type of its own, so the site's Pages list and Page List blocks show only your own pages. These items and the menu record where they came from and are **read-only** in WordPress: change the Markdown file and import again. Export skips them and keeps the `docs` configuration, but does **not** write your Markdown files or `public/images/`; keep those folders from your repository when you replace the owned paths with a new snapshot.

Each paragraph, heading, list, quote, code block, table, separator, and standalone image becomes the matching WordPress block, so the theme's block styles apply. Documentation uses the theme's page template, or a `single-staticberg_doc` template if the theme or `.staticberg/templates/` has one. A site with no menu of its own shows the documentation menu wherever the theme shows navigation without a chosen menu, such as Twenty Twenty-Five's header; your own pages are not in that menu, so make your own menu if a mixed site needs them. For a sidebar layout, use a theme that follows the [documentation theme contract](docs/documentation-themes.md).

If the home page is a documentation page, do not save **Settings → Reading** in WordPress: that screen only offers ordinary pages and would replace the choice.

## Code and alerts

These work on any page or post, not only Markdown documentation, and keep their content if Staticberg is removed.

- **Code:** in the editor, choose **Highlighting → Language** in a Code block's settings; in Markdown, name the language after the opening fence. The published block is highlighted and, over HTTPS or on localhost, has a copy button. Choose **Plain text** for the button without colors; a Markdown block that names no language is imported that way, while a block made in the editor has no button until you choose. The editor colors the block the same way as you type, except for colors set by CSS aimed at the published page's spans rather than in `theme.json`. Formatting such as bold text or a link stays, along with the colors. A block in a language the highlighter does not know keeps its text uncolored. A theme can change the colors in `theme.json` (`settings.custom.staticberg.code`: `keyword`, `string`, `number`, `type`, `property`, `comment`, `addition`, `deletion`).
- **Alerts:** insert **Note alert**, **Tip alert**, **Important alert**, **Warning alert**, or **Caution alert** from the block inserter. Each is an ordinary group block with a title you can edit. To change a kind, click the alert and choose another under **Alert → Kind** in the block settings; a title you have not rewritten changes with it.

A source checkout needs `npm run build:editor` for the editor controls; the built plugin includes them.

## Search

Search is off by default. Turn on **Search on the static site** before your first build, or later on the **Settings** tab and then build again. Your theme's core **Search** block keeps its design and submits to a results page at `/search/`, which is the theme's search template with [Pagefind](https://pagefind.app) results in place of the list of posts. When nothing is found it shows that list's **No Results** block, so its wording is edited in the Site Editor; a template without one gets a plain message. Searching happens in the visitor's browser; no server or third-party service is involved. It needs JavaScript.

Posts, pages, and Markdown documentation are searched by their title and content, as on WordPress. What the template adds around them, such as the author or categories, is not searched. A template without the Post Content block has its whole `<main>` element searched, without menus, comments, post navigation, and Query Loops. Listings and archives are not results, so a post is found once. A Search block limited to pages or posts finds only those.

Pagefind is a program that indexes the built site, and the plugin neither bundles nor downloads it:

- **GitHub Actions and the Docker build environment** include a pinned Pagefind. There is nothing to install.
- **Builds on your WordPress server** (the admin screen and `wp staticberg build`) need Pagefind installed on that server, and PHP allowed to run programs (`proc_open`). Download `pagefind_extended` from [Pagefind's releases](https://github.com/Pagefind/pagefind/releases) and put it on the `PATH`, or name it in `wp-config.php`: `define( 'STATICBERG_PAGEFIND', '/path/to/pagefind_extended' );`. An environment variable of that name works too. Without it, a build with search on fails rather than publishing a search box that finds nothing. The Settings tab says when Pagefind is missing.

The source records the setting as `"search": true` in `.staticberg/site.json`, and import applies it. The build fails if a page's address is `/search/`, `/pagefind/`, or `/staticberg-search/`, which search writes to.

Not covered: the Search block's query parameters other than the post type are ignored, search forms other than the block are left as they are and reported, links to `/search/term/` addresses are not rewritten, and Pagefind matches words from their start rather than any substring as WordPress does. A word that matches nothing can also fall back to a shorter word, so it shows unrelated results instead of none.

## Build from source in a fresh WordPress (CI)

`wp staticberg ci-build` builds and checks a static site from committed source alone. It is the single command a CI job runs inside a new WordPress site; it needs no access to the site the source came from.

```bash
wp --user=<administrator> staticberg ci-build \
  --source=./site-source \
  --output=./site-output \
  --yes
```

It installs and activates the theme and plugins the source declares, imports the source and builds the site, each in a new process (a process that has just installed the theme or imported would hold stale theme and permalink state), and validates the output. `--yes` is required, because the command installs theme and plugin code and deletes WordPress's sample content; it refuses a site that already has content. The site is built for the `destination` recorded in the source's `.staticberg/site.json`: the public URL, with the project path for a GitHub project site. `--destination=<url>` overrides it, for a build that goes somewhere else, such as a preview; it must pass the same rule as the recorded address, so an address with a space, `?`, `#`, or credentials is refused before anything is installed. With neither, the command stops before it installs or imports anything, because a wrong address would still pass every check. `--output` must not exist.

Validation re-reads the finished files the way a static host would. It fails the command (nonzero exit, output kept at `--output` for inspection and not to be published) for:

- a missing `index.html` or `404.html`, or XML that is not well formed;
- a link, stylesheet, script, image, font, sitemap URL, or feed URL on the destination that is not in the output (`broken_link`, `missing_asset`);
- a root-relative URL that ignores the project path (`outside_base_path`);
- the authoring site's URL left in any text file (`authoring_url_present`).

External URLs are never fetched. REST, oEmbed, and XML-RPC advertisements are removed from exported pages, and comment-feed advertisements are not treated as links. Build warnings (unsupported features) are printed but do not fail the run. Under GitHub Actions (`GITHUB_ACTIONS=true`) every line is a workflow annotation, so problems appear on the run page. The first line logs the build environment: Staticberg, WordPress, and PHP versions, and the image label from `STATICBERG_BUILD_ENVIRONMENT` when set.

### Docker build environment

[`build-environment/`](build-environment/) packages everything `ci-build` needs, so a clean checkout builds without WordPress installed: a pinned image (PHP 8.4, WordPress 7.2, WP-CLI 3.0.1, and Pagefind 1.6.0 for [search](#search), each download checksum-verified, plus the production plugin) and a separate throwaway MariaDB service that lives in memory and publishes no port. Each run installs WordPress, starts PHP's web server on loopback, and runs `ci-build` against it. `build.sh` takes the source directory (mounted read-only), a new empty output directory, and optionally a public site URL that overrides the one the source records, runs the build as your user so the output stays yours, and removes the services afterwards so every build gets a fresh database.

```bash
build-environment/build.sh /absolute/path/to/site-source /absolute/path/to/new-empty-directory
build-environment/build.sh /absolute/path/to/site-source /absolute/path/to/new-empty-directory https://preview.example.com/   # override
```

The site is built in scratch space and copied to the output directory only after validation passes, so a failed build leaves the output empty and exits nonzero. A non-empty output directory is refused before anything is installed. The build log's first line names the image (`docker/php8.4-wp7.2-wpcli3.0.1-pagefind1.6.0`). The image tracks the PHP and Docker base tags, not their digests, and downloads the theme (unless the source bundles it) and plugins the source declares, so the container needs network access in that case. It ships without the admin screen's JavaScript, which a build does not use.

## Publish to GitHub Pages

The dashboard's **Source** tab downloads that source and shows these steps with your destination filled in.

Staticberg publishes from a repository that holds your source (`.staticberg/`, `content/`, `public/`, and any [Markdown documentation](#markdown-documentation) folders; see [the source format](fixtures/source/README.md)). Nothing generated is committed: a workflow builds the site from source on every run.

1. Copy [`examples/github-pages/staticberg.yml`](examples/github-pages/staticberg.yml) to `.github/workflows/staticberg.yml` in your source repository. Change `branches: [main]` if you publish from another branch.
2. In the repository's **Settings > Pages**, set **Source** to **GitHub Actions**.
3. Make sure the source records the address the site is published at. The dashboard writes the address saved under **Settings** into the source you download, as `destination` in `.staticberg/site.json`; for a source you write by hand, add `"destination": "https://<owner>.github.io/<repository>/"` (a project site), `"https://<owner>.github.io/"` (a repository named `<owner>.github.io`), or your custom domain. The build fails without one, because Staticberg does not guess it: a wrong address would still pass every check, and **whenever your account's user site (`<owner>.github.io`) has a custom domain**, GitHub serves every project site of the account under that domain and redirects the `github.io` address to it, so feeds, sitemaps, and canonical links built for the `github.io` address would point at a redirect. **Settings > Pages** shows the address GitHub serves the site at. Because the address is in the repository, pull requests from forks build for it too.
4. Push. The workflow builds the site in the [Docker build environment](#docker-build-environment), validates it, serves it over HTTP with WordPress absent, and then deploys it.

What each trigger does:

- **Pull request:** builds, validates, and serves the output, then keeps it as a downloadable `github-pages` artifact. The job has a read-only token and no secrets, and nothing is published to Pages. Pages permissions exist only on the `deploy` job, which runs only for a push to the configured branch. A pull request from a branch of the repository also gets [previews](#pull-request-previews).
- **Push to the configured branch:** the same build, then `actions/deploy-pages`.

The build step is `ci-build`, so a broken link, missing asset, or wrong project path fails the run with annotations on the run page and nothing is deployed. The serve step (`scripts/check-static-site.mjs`) then requests every route and every same-site link and asset the way GitHub Pages serves them, checks that feeds and sitemaps use the production URL, and checks that a missing path returns your `404.html` with status 404. Run it yourself against any output: `node scripts/check-static-site.mjs --output ./site`. It takes the address from the output's `staticberg-manifest.json`, which records the address the site was built for; `--destination <url>` overrides it.

The workflow's build step is the root [`action.yml`](action.yml), a composite action: `uses: yashjawale/staticberg@v0`. The version after `@` is the only Staticberg version in the workflow. The action, the [Docker build environment](#docker-build-environment), and the serve check are all read from that tag or commit, and the image is built on every run (about three minutes cold). It builds and checks the site but does not publish it, so the same action can feed any host.

| Input | Default | Purpose |
| --- | --- | --- |
| `source` | `.` | Directory that holds the checked-out source. |
| `destination` | the source's | Public URL of the site, including any project path. Overrides the `destination` in `.staticberg/site.json`; when neither gives one, the run fails. |
| `check` | `true` | Serve the output over HTTP and request every route and local link. Set `false` only if a later step runs `scripts/check-static-site.mjs` itself. |

It returns `path` (the built site, for `actions/upload-pages-artifact` or any other deploy step) and `url`.

`@v0` follows each release of the 0.x series. While the major version is 0, a minor release may still change the action's inputs or the source format, so read the release notes before moving between minor versions; `@v1` will promise compatibility. A source that needs a later feature needs a release that has it. To pin exactly, use a full commit SHA with the version beside it, `uses: yashjawale/staticberg@<sha> # v0.1.0`, or an exact tag such as `@v0.1.0`. Dependabot reads those references and opens a pull request when a newer release exists:

```yaml
# .github/dependabot.yml in your source repository
version: 2
updates:
  - package-ecosystem: github-actions
    directory: /
    schedule:
      interval: weekly
```

A pull request's theme and plugin code runs inside the build container, which has no repository token or secrets, but review a source change as you would any code that gets executed.

**Releasing (maintainers):** push a `vMAJOR.MINOR.PATCH` tag on the release commit (`git tag v0.1.1 <commit> && git push origin v0.1.1`). [`release-tags.yml`](.github/workflows/release-tags.yml) then moves the `vMAJOR` tag (`v0`) to it, unless a newer release of that major already exists, so a fix to an older release cannot pull the alias back. Moving it by hand is the same two commands with `-f`: `git tag -f v0 <commit> && git push -f origin v0`. Once the major version is 1, a change that stops an existing source from building needs a new major tag; until then it needs at least a new minor version and a note in the release. The workflow template and the action are released together, so a published template always matches a published action.

### Pull request previews

The workflow also previews a pull request in [WordPress Playground](https://wordpress.org/playground/) and comments two links on it, updated on each push:

- **The static site**, as it would be published, with no WordPress behind it.
- **WordPress with the pull request's source imported**, signed in as an administrator, to try the dashboard, the editor, an export, or a plugin on it.

There is nothing to set up: no secrets, settings, or Pages changes. To turn previews off, delete the `preview`, `preview-link`, and `preview-cleanup` jobs. For a source in a subdirectory, give the [`preview` action](preview/action.yml) the same `source:` as the build step.

The `preview` job builds the site again for a placeholder address, compiles the plugin and its dashboard, and keeps both, with the committed source, as an artifact. The `preview-link` job [uploads them](preview/publish/action.yml) to a prerelease named `staticberg-previews` in your repository and writes the comment. When the pull request is closed or merged, the `preview-cleanup` job [deletes its files](preview/cleanup/action.yml) and replaces the buttons in the comment; reopening publishes them again. `preview-link` and `preview-cleanup` are the only preview jobs with write access, and they run nothing from the pull request.

A workflow copied before cleanup was added does not get it from the actions; copy [the workflow](examples/github-pages/staticberg.yml) again.

- Only pull requests from branches of the same repository get previews, because a fork's workflow token is read-only. Private repositories are skipped, because Playground cannot download their files.
- The preview files are public release assets. GitHub runs no cleanup for a pull request with a merge conflict, or for one closed with the CLI or API after its base branch moved and before GitHub rechecked that it can merge. A cleanup run can also fail or be cancelled. The next preview of any pull request then removes the files and updates that comment.
- Removing a file does not recall copies already downloaded, and the commit stays in Git. A secret committed by mistake still has to be revoked.
- Changes made in a preview stay in your browser; nothing is written to the repository.
- Both previews include the [plugins](#plugins) the source declares.
- In the WordPress preview, pages are rendered without real HTTP requests, so a build there is not the check CI makes. A build with search on fails there, because Playground cannot run Pagefind; the static preview includes search.
- In the static preview, canonical links, feeds, and sitemaps hold paths rather than your site's address.

## Build from the admin screen

**Staticberg** in the admin menu builds the site without WP-CLI. The build runs in short steps, through WP-Cron and through the screen's own progress requests, so no request renders the whole site and one build runs at a time. On a site with `DISABLE_WP_CRON`, the build moves only while the screen is open and resumes when someone returns.

Every admin build is checked like a [CI build](#build-from-source-in-a-fresh-wordpress-ci). A build with a broken link, a missing file, or a page that cannot be rendered cannot be downloaded: the screen lists each problem once, says where to fix it when it can tell, and keeps the previous successful build available. It lists separately what will not work on a static site (such as a search box) and what was changed automatically (links to author pages and to the WordPress dashboard become plain text). Only the last successful build is kept, in an unlisted folder under uploads that is served through a capability- and nonce-checked endpoint; deleting the plugin removes it. On servers that ignore `.htaccess`, such as nginx, that folder is protected only by its unguessable name.

The **Settings** tab saves the address the site is published at, which the next build uses, and turns [search](#search) on or off. After a successful build, the screen lists what was published, edited, or removed since it started (posts, pages, documentation, menus, patterns, templates, categories, tags, styles, the theme, plugins, settings, and the address) and offers to build again; the previous download stays available. It compares content, so saving without changing anything does not count. It does not notice a theme or plugin whose files changed without a new version number, or a media file replaced under the same name.

The **Source** tab downloads the same [portable source](#export-and-import-portable-source) as `wp staticberg export`, and lists what is left out. If nothing has recorded where the theme comes from, it asks, with no answer preselected; otherwise it shows the recorded answer, which can be changed. Counts and warnings stay with the download until the next export. The export runs in one request, so a very large site may need the command instead. Only the latest source ZIP is kept, in the same private folder as builds.

On an empty site, **Start from existing source** (on the first screen and the Source tab) loads a source ZIP, as `install-theme` and `import` would. The ZIP needs `.staticberg/` at its top level, so a ZIP downloaded from GitHub has to be unpacked and zipped again without its wrapping folder. Uploading only checks it. The screen then shows what it holds and asks separately to delete WordPress's sample content and to install or activate the source's theme and plugins, which is code that runs on the site. A failed import has no rollback: reset the site. The screen remembers an import that stopped partway and offers no other until then. A site with content says why import is unavailable. The upload is limited by the server's upload size, and the import runs in one request. If a server or proxy drops that request while PHP carries on, the screen waits and reports how it ended; use the commands for a large site, or a host that stops long PHP processes.

## Manually test the renderer

With `wp-env` running and **Twenty Twenty-Five** active, invoke the renderer through WP-CLI:

```sh
npx wp-env run cli wp eval '$html = \Staticberg\Build\Renderer::get_instance()->render_document( home_url( "/" ) )["body"]; echo "bytes=" . strlen($html) . PHP_EOL; echo "fixture=" . (str_contains($html, "Staticberg fixture") ? "found" : "missing") . PHP_EOL;'
```

The output should report non-zero bytes, and `fixture=found` when the fixture is imported. In wp-env, the renderer uses the internal `wordpress` service alias; ordinary installations use the configured WordPress homepage URL.

`npm run env:fixture` imports [`fixtures/source/`](fixtures/source/README.md) with `wp staticberg import`, so the sample site is the same content the source round-trip test checks. Import needs an empty site: to start over, run `npm run env:reset && npm run env:fixture`. The reset deletes the local database and uploads.

## Manually test a static ZIP

1. In WordPress, open **Staticberg** in the admin menu, enter `http://localhost:8765/` as the destination URL, and build the site. When it says the site is ready, choose **Download website files**.
2. Unpack it and serve the extracted directory with `python3 -m http.server 8765 --directory /path/to/extracted-site`.
3. Open <http://localhost:8765/>. Confirm the fixture homepage is styled by Twenty Twenty-Five and both the local theme assets and the cover image load.
4. Repeat with destination `http://localhost:8765/my-project/`, unpack the ZIP into a `my-project/` subdirectory under the server root, and open <http://localhost:8765/my-project/>.
5. Stop `wp-env` and reload both static URLs. The page and copied local assets should remain available without the authoring WordPress server.

The renderer can also be invoked directly with `wp eval`. WP-CLI exposes the same build service without ZIP packaging:

```sh
npx wp-env run cli wp staticberg build --destination=https://example.org/project/ --output=/tmp/staticberg-site
```

`--destination` defaults to the address saved in Staticberg's settings (an import saves the one its source records), and the command stops when there is none. The output directory must not already exist. Pass `--request-url=<reachable-wordpress-url>` when the configured homepage URL is not reachable from the CLI runtime. The ZIP packaging and admin page remain separate adapters around the shared build service.

## Manual scaffold smoke test

1. Run Composer install as described above, then `npm ci` and `npm run env:start`.
2. Open <http://localhost:8890> and sign in as admin / password.
3. Run `npm run env:fixture` (run `npm run env:reset` first if the site already has content), then visit the homepage. It shows the “Welcome to the fixture” cover with Twenty Twenty-Five's default templates and navigation.
4. Confirm the page and image load. This only tests plugin loading and default-theme rendering—not the Milestone 0 static ZIP acceptance test.

Stop the environment with `npm run env:stop`. `wp-env` keeps its local database and uploads until you run `npm run env:reset`.
