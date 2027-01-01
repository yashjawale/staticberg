# Staticberg implementation plan

Status: implementation roadmap with agreed product constraints and approved portable-data scope. Storage mapping is proposed below; planned scope does not imply implemented support.

## 1. Product definition

Staticberg is a WordPress plugin for creating static websites with Gutenberg and publishing them without a production WordPress server.

The repository contains editable source, not generated HTML. WordPress is the editing and build environment. Generated HTML is delivered as a downloadable ZIP or a deployment artifact.

Primary uses:

- Personal blogs and project sites.
- GitHub-hosted projects whose contributors propose website changes through pull requests.
- Documentation and wiki-like sites, including sites authored entirely in Markdown.

Initial deployment target: GitHub Pages. Cloudflare Pages and other providers come later.

## 2. Agreed decisions

- Staticberg is a work in progress with no release yet. The source format, commands, and stored options may change without migrations or backward compatibility; sources written by an earlier milestone may be rejected and need exporting again.
- Use one static export engine for WordPress downloads and automated builds.
- Support FSE/block themes only.
- Baseline: WordPress 7.1, PHP 8.4 or newer, and Twenty Twenty-Five (`twentytwentyfive`). PHP 8.4 is the minimum supported development/runtime version; test against it and the selected current PHP release. Use current stable patch releases within these lines and the current stable Twenty Twenty-Five release at initial setup, then pin exact versions/commits for development and CI; never use floating `latest` for repeatable builds. Broader/older PHP support is not an initial requirement.
- Theme PHP may run at build time; published sites must not require PHP or WordPress.
- Fail builds for broken required output; warn for unsupported functionality. Never silently omit content. Escalate an unsupported feature to an error if it prevents faithful export of required content.
- Export supported site routes and their local dependencies only. Preserve external links and external asset URLs; do not crawl external pages, mirror external assets, or test arbitrary third-party endpoints. Report external dependencies.
- Start with manual source import/export. Direct GitHub connection and PR creation are later features.
- The repository is the authoritative published source; WordPress is an editing workspace. Changes in WordPress become authoritative only after source is exported and accepted into the repository.
- The WordPress workspace is a disposable editing copy. Import only into an empty site; to pick up repository changes, reset the site and import again. Unexported WordPress edits are lost, so export first.
- Export writes a complete snapshot of supported public source. Git handles history, diffs, deletions, and conflicts; Staticberg does not merge, compare baselines, or synchronize.
- Keep generated HTML out of the source repository. GitHub Actions publishes a Pages artifact.
- Store configuration and optional theme overrides in `.staticberg/`.
- Store Gutenberg content and Markdown documents outside `.staticberg/`.
- Store committed media in `public/media/` and design assets in `public/design/`. Other files under `public/` are left untouched and are not yet supported as source content.
- Support three theme sources: WordPress.org (slug and exact version), GitHub (a ZIP file attached to a release, pinned by its SHA-256), and a local theme directory committed with the source.
- Markdown documentation sections are configured explicitly and determine top-level navigation.
- Markdown filenames determine slugs; other document metadata belongs in frontmatter.
- Allow Markdown documents and Gutenberg content in the same site; reject route collisions. Markdown remains file-owned and read-only in the WordPress editor initially.
- Exclude drafts, private/password-protected content, secrets, user accounts, and unnecessary personal information from default source export and public output.
- Staticberg Studio is a future, separate packaging/orchestration project, not an MVP dependency.

## 3. Delivery strategy: build vertical slices

The main risk is trying to complete a source format, importer, exporter, theme system, CI environment, and Git UI before anything works.

Instead, each milestone must produce a usable end-to-end result. Early milestones intentionally support a small subset of WordPress.

Dependency order:

```text
One-page static export
  → multi-page export + archives, pagination, feeds, sitemap, and 404
  → portable source round-trip
  → clean-environment rebuild
  → GitHub Actions / Pages
  → Markdown documentation
  → admin dashboard
  → direct GitHub collaboration
  → Studio
```

Keep each milestone to the smallest design that meets its acceptance checks. Do not begin with a custom theme, generic deployment-provider framework, or Git synchronization. Use an existing block theme as the reference fixture.

### Milestone 0 — Smallest working static export

Goal: prove that normal WordPress rendering can produce a usable static page.

Implement:

- Minimal plugin scaffold and development WordPress environment.
- Twenty Twenty-Five and a fixture site with a homepage, navigation, and a local image.
- A build service that renders the homepage through WordPress's normal HTTP request lifecycle.
- Collection of the local CSS, JavaScript, fonts, and images needed by that page.
- Destination URL/base-path rewriting.
- Static output directory and a downloadable ZIP through a minimal admin action.

Keep this deliberately narrow: one page, one theme, no source import, no Git, no docs support.

Acceptance:

- Download the ZIP, unpack it, and serve it using a plain static HTTP server.
- The page renders with its styles and image without contacting the authoring WordPress server.
- It works at both `/` and a project prefix such as `/my-project/`.
- The shared renderer does not depend on the ZIP packaging or admin UI.

This milestone is an architectural spike. Record unsupported assets or rendering behavior instead of pretending arbitrary themes already work.

### Milestone 1 — Complete core WordPress-to-static exporter

Goal: export a complete supported small blog before repository reconstruction or deployment automation exists. Archives, pagination, feeds, sitemap, and 404 output are exporter responsibilities shared by ZIP downloads and later CI builds, not GitHub-specific features.

Deliver in three sequential slices. These are work divisions within milestone 1, not new top-level milestones.

Use one shared larger blog fixture across 1A, 1B, and 1C rather than separate simplified sites per slice. Seed enough published posts to exercise multiple listing pages, populated and empty terms, nested categories, tags, and varied content assignments. Keep fixture IDs/order deterministic and derive expected routes from explicit settings. Reuse it for admin/CLI parity, archive/pagination, feed/sitemap, and 404 checks at both root and project-prefix destinations. Extend the existing fixture without overwriting unrelated local content.

#### 1A — Multi-page export and shared entry points

- Explicit route discovery for published pages and posts; homepage and post index support.
- Supported navigation and asset rewriting across multiple pages.
- A route/output manifest, build diagnostics, and clear failures for missing required assets.
- The same build service invoked by both an admin ZIP action and WP-CLI.
- Temporary-output cleanup and protection against simultaneous builds colliding.
- Explicit exclusions for search, previews, admin, REST endpoints, private content, and unsupported route types.

#### 1B — Archives and pagination

- Category and tag archive route discovery and rendering, including hierarchical category URLs where configured.
- Pagination for the posts homepage, configured posts page, and supported category/tag archives, honoring WordPress's posts-per-page setting and permalink rules.
- Discover valid pagination routes from the supported WordPress queries rather than by unbounded link crawling; do not emit nonexistent/out-of-range pages.
- Rewrite page-number, previous/next, archive, and content links consistently for root and project-prefix destinations.
- Define empty-archive behavior explicitly and test it against WordPress's response; do not guess that every term has a publishable archive.
- Keep author/date archives, arbitrary custom taxonomies, independently paginated Query Loop blocks, and multipage single-post content outside the initial guarantee. Detect relevant unsupported links/features and report them rather than implying support.
- Treat independently paginated Query Loop blocks as a separate future capability, not standard archive pagination: they can use block-specific query parameters and multiple independent pagination states on one page. Do not assume enumerating archive `/page/N/` routes covers them. Add a negative compatibility fixture/check so such blocks produce actionable diagnostics instead of silently shipping broken pagination.

#### 1C — Feeds, sitemap, and 404 output

- Complete and validate supported site-level RSS/feed output and core sitemap indexes/children, with production URLs and references only to exported, supported public routes.
- Generate a theme-rendered `404.html` suitable for GitHub Pages and generic static hosting; treat WordPress's expected 404 response as intentional for this route only. For ZIP exports, including this file is the complete 404 deliverable; host configuration and missing-path HTTP status handling are outside the ZIP export contract.
- Ensure XML URLs, content links, and pagination references are rewritten for the destination; sitemap/feed routes must not retain authoring URLs or advertise private/unsupported endpoints.
- Keep unavailable optional feeds/sitemaps distinct from broken configured/required output in diagnostics.
- Preserve and extend the existing route manifest and link/asset checks for these route types.

Basic feed/sitemap discovery already shipped in milestone 0 (see section 11). Milestone 1 completes the contract and validates its integration with archive/pagination routes; this reordering does not imply those existing features are new or already fully validated.

Acceptance:

- A small blog with multiple posts and pages exports successfully.
- Internal navigation stays within the published site.
- CLI and admin builds have equivalent normalized output.
- No generated files need to be committed anywhere.
- A fixture with more posts than the per-page limit exports every expected listing page exactly once, with working previous/next and page-number links and no out-of-range routes.
- Category/tag fixtures cover populated terms, nested categories, empty terms, and multiple archive pages. Supported internal links resolve at both root and project-prefix destinations.
- RSS/feed and sitemap XML are well-formed, use the destination URL, and exclude private/unsupported routes. Sitemap indexes resolve to exported child sitemaps.
- The static package contains a valid theme-rendered `404.html` with correctly rewritten links and local assets. ZIP acceptance does not require host-specific missing-path handling; verify GitHub Pages behavior separately in milestone 3.
- Serve the export with the authoring server unavailable and verify pages, archives, pagination, and their local assets work independently.

This is the complete core exporter milestone, not yet the repository-backed MVP or a claim of arbitrary WordPress feature compatibility. Preserve the actual milestone 0 implementation record; record new implementation/validation separately when shipped.

### Milestone 2 — Portable source round-trip

Goal: export supported public content, theme customizations, patterns, and design assets to a source folder or ZIP, import it into an empty WordPress site, and build the same routes and appearance.

Model:

- Import creates records in an empty site. If it fails, report the failure, reset the site, and retry; no custom rollback.
- Export writes a complete snapshot to a new directory or a ZIP. The plugin never runs Git. To update a repository, the user replaces the Staticberg-owned paths (section 4) with the snapshot, such as by extracting it over a clean checkout after deleting those paths, then reviews the Git diff. Document these steps. Finish building and validating the snapshot before writing anything.
- Source entities are identified by slugs and file paths, never generated IDs. Unchanged content must produce no source diff.
- "Empty" means no content beyond WordPress's untouched default sample content, which import removes after confirmation. Reject any other existing content.
- WP-CLI is the only import interface and the export interface for this milestone. An admin source import or download is later work, so keep import and export services free of CLI dependencies; the CLI is a thin adapter.

Deliver in three sequential pull requests. Each adds its own schema validation, WordPress integration tests, and documentation. Until 2C lands, export fails with a clear message on features it cannot yet preserve.

#### 2A — Content

- Versioned source format, validation, and a small documented fixture.
- Path-safe source directory and ZIP reading and writing.
- Published posts and pages with frontmatter and native block markup.
- Categories, tags, hierarchy, and assignments.
- Referenced media and portable media references.
- Core site settings, including permalinks, homepage/posts page, and pagination.
- CLI export and import into an empty site.

Acceptance (the declared theme is already installed and active):

- Export fixture site A and import into empty site B. Content, terms, media, and supported settings round-trip, and B builds successfully.
- Different database IDs and authoring URLs do not change public links or break blocks.
- Nested pages, including children with the same slug under different parents, survive the round-trip.
- Export → import → export produces equivalent normalized source.
- Replacing the owned paths of a checkout with a new snapshot after an edit or deletion produces a Git diff showing only that change.
- Normalized HTML and assets built from A and B match, excluding expected author differences.
- Drafts, private, scheduled, and password-protected content never appears in exported source.
- Content containing quotes, backslashes, and escaped block attributes survives the round-trip unchanged.
- Missing references and path collisions fail with a message naming the affected file.
- Unsupported block references or site entities cause actionable diagnostics, not silent data loss.

#### 2B — Themes

- The three theme sources declared in `site.json`.
- One explicit, confirmed CLI command that installs and activates the declared theme, including a local theme. It replaces an installed theme only when asked to update an untouched GitHub theme (`--replace`), and import never installs code implicitly.
- Export uses what import or theme install recorded for the active theme, so switching themes and back keeps each theme's source. With no record and none supplied, it assumes WordPress.org and warns.
- The same command can install a theme from a GitHub release, without a source.
- Only the local theme source copies theme files into the repository.
- Declarations must be pinned: an exact WordPress.org version, or a release's ZIP file with its SHA-256. Reject `latest` and version ranges with a message saying how to pin.

Acceptance:

- For each of the three theme sources, install and activate the theme on a clean site, import, and build. Normalized HTML and assets match the source site, excluding expected author differences.
- Theme installation tests use local fixture packages, not live WordPress.org or GitHub requests.

#### 2C — Design

- Customized templates, template parts, global styles, and navigation. First check which WordPress core export functions can be reused.
- Synced, partially synced, and unsynced patterns with categories and portable references. Export all published patterns.
- Logo, site icon, and the fonts and images used by global styles, templates, parts, or patterns.
- Installed and activated Font Library fonts, including their registrations. Do this last: fonts are the riskiest part, and may move to a follow-up PR if 2C grows large. (They were built second, in the same milestone branch: see the 2C record in section 13.)

Acceptance:

- Customized design, patterns, and design assets round-trip with equivalent normalized source.
- Normalized HTML and assets built from the source and reconstructed sites match at the same destination, excluding expected author differences. This includes archive, pagination, feed, and sitemap routes.
- Installed and activated Font Library fonts work on the reconstructed site.

### Milestone 3 — Repository-backed MVP and GitHub Pages

Goal: build and publish solely from committed source.

Implement:

- Repeatable build bootstrap: provision pinned WordPress and PHP versions in the build environment, install the declared theme, import source, invoke the shared exporter.
- A documented CLI entry point and a sample GitHub Actions workflow.
- Pages artifact upload and deployment; no generated-HTML commit.
- Project-site base-path handling and explicit production URL configuration.
- Link/asset validation and build logs suitable for CI.
- Run the milestone 1 archive, pagination, feed, sitemap, and 404 checks against fresh repository-backed builds. These features must already work through the shared exporter; milestone 3 adds CI/deployment validation rather than first implementing them.

Acceptance:

- A clean checkout builds without access to the original WordPress installation.
- A source-only pull request can be validated without publishing or exposing deployment credentials.
- A merge to the configured branch deploys to GitHub Pages.
- The same source can instead be imported into WordPress and downloaded as an HTML ZIP.
- The deployed fixture's archives and pagination links work under the project prefix, feeds/sitemaps use the production URL, and missing paths receive the host's expected 404 behavior.

This is the repository-backed MVP. Direct GitHub integration inside WordPress is not required: users can manually export source, commit it, and use Actions.

### Milestone 4 — Markdown documentation

Post-MVP.

Goal: contributors maintain documentation using Markdown without needing WordPress.

Delivered in slices: **4A** (configured sections, Markdown pages with local links and images, a validated build from source), then **4B** (the generated navigation menu, its frontmatter, and the documented theme contract), then **4C** (the GitHub Pages workflow template updated for Markdown, and a real Pages deploy of the example).

The plugin owns the menu and documents what themes can rely on; the theme decides where the menu appears. A documentation theme with a sidebar is a separate project, which a source uses like any other theme, and is not part of this milestone.

Implement:

- Configured documentation sections and recursive Markdown discovery.
- Frontmatter validation, nested routes, directory landing pages, and navigation ordering.
- One generated navigation menu holding the whole documentation tree, with sections in configured order, so themes can use it with a standard Navigation block. It is owned by the Markdown files: read-only and not exported.
- Markdown parsing with a defined safe HTML/link policy.
- Local Markdown link and image resolution, including `.md` links becoming published URLs.
- A documented theme contract for document layouts and sidebars, tested with a minimal theme fixture in this repository.
- Build-time transformation into content WordPress can render through the chosen theme.

Acceptance:

- A repository containing configuration, Markdown folders, and optional public assets builds without committed Gutenberg templates.
- Section order controls top-level navigation.
- Nested documents, code blocks, images, and relative links work under a GitHub project path.
- Original Markdown remains the source of truth; generated WordPress content is not exported back as replacement HTML.

Markdown documents are initially read-only in the WordPress editor and marked as generated from files. Mixed Markdown/Gutenberg sites are supported when this milestone lands. Do not promise lossless Markdown ↔ Gutenberg conversion.

### Milestone 5 — Admin dashboard

Status: 5A to 5D are implemented (see section 16).

Goal: someone comfortable with WordPress but not Git can build a static site, see whether it is ready to publish, and fix what is not, without WP-CLI.

Building the site is the main action; saving source is secondary. This is about emphasis in the UI only: the repository stays the authoritative source for sites that use one (section 2).

Delivered in slices: **5A**, then **5B**, **5C**, and **5D**.

#### 5A — Background builds and readable results

- Split the build into resumable steps of bounded duration, with job state saved between them. CLI and admin keep using the same build service; the CLI runs every step in one process.
- Run admin builds through WP-Cron, one at a time, behind a lock. While the dashboard is open, its progress requests also advance the build, so a site where WP-Cron does not run can still finish one. There, leaving the page pauses the build until someone returns.
- Provide capability- and nonce-checked REST endpoints to start, follow, and cancel a build, and to download its result.
- Validate every admin build with `OutputValidator`. A build with findings cannot be downloaded; the last successful build stays available until a new one succeeds.
- Keep only the last successful build, in a private location served through the checked download endpoint. Remove cancelled, failed, and abandoned output, and everything on uninstall.
- Continue past a page that cannot be rendered or an asset that cannot be copied, and report all such problems together. Today the first one stops the build. The build still fails, and the CLI still exits nonzero.
- Attach the affected route to render failures, and relate routes to an editable post, template, or template part where that can be established. Keep these database IDs in job state, never in the published manifest.
- Group repeated findings, so one broken footer link is one problem. Separate results into must fix, will not work on a static site, and adjusted automatically.
- Replace links to author archives with their text during the build and report it as an adjustment, for CLI builds too. Twenty Twenty-Five's default post template has such a link, so a site with posts otherwise fails validation.

Why steps must be short (found on 2026-12-23 in the Playground preview of PR 35): the current admin export builds the whole site inside one request. Playground abandons any request after 25 seconds (`DEFAULT_RESPONSE_TIMEOUT` in its `php-wasm/web-service-worker` messaging), and the browser shows "Failed to fetch". The preview renders each route in a new PHP process, so build time grows with every post: a default site took 8–9 seconds, one with seven posts 13–14 seconds, and two other requests in flight pushed one past the limit. Real hosts have similar PHP, proxy, and gateway limits. The abandoned build keeps running, and retries on top of it ended in "A published route could not be rendered" (probably PHP processes running out; not confirmed). The one-at-a-time lock in the current export stops the pile-up but not the timeout. So no single request, including a progress request that advances the build, may run the whole build: each step needs a time budget well under 25 seconds, whatever the size of the site. Check this in a Playground preview with enough posts that a one-request build would exceed it.

Acceptance: admin and CLI builds of the shared fixture have equivalent normalized output; an interrupted build resumes or fails cleanly, never leaving partial output that looks complete; a second build cannot start alongside the first; a broken link blocks the download and names the page; a default Twenty Twenty-Five site with posts passes validation; users without the capability can neither run nor download a build.

#### 5B — Overview and settings

- An Overview screen covering first run, building, problems found, ready, and changed since build. First run asks only for the destination URL.
- Saved destination URL, with an explanation of the project path it implies.
- Changes since the last successful build: added, edited, and removed content, plus menus, templates, styles, theme, and settings. Changes made while a build runs count as newer than it.
- Technical details (routes, codes, manifest) behind a disclosure.
- Verify the selected `@wordpress/ui` and `@wordpress/components` exports against the pinned WordPress release before use.

Acceptance: every state works by keyboard, and progress and results are announced to screen readers; saved settings and the last build survive a reload; an edit to a post, menu, or style marks the build out of date.

#### 5C — Source download and GitHub Pages guide

- Download portable source through the existing `SourceExporter`, with a summary of what is included and left out. Ask for the theme's origin only when it is not already recorded.
- Name the two downloads by purpose: website files (for a host) and site source (for Git).
- A GitHub Pages checklist with the workflow file and the destination URL to use. It makes no connection to GitHub.

Acceptance: source downloaded from the dashboard equals a CLI export of the same site, and following the guide with it publishes a site.

#### 5D — Import into an empty site

- Offer import only where `ImportGuard` would allow it; elsewhere explain why it is unavailable.
- Upload a source ZIP and validate it before changing anything. Confirm deletion of sample content separately from theme installation, which runs new code. This extends theme installation beyond the CLI, still as an explicit trusted action.
- Say before starting that a failed import has no rollback and needs a site reset.

Acceptance: importing the golden fixture through the dashboard matches a CLI import; a non-empty site, unsafe archive, or declined confirmation changes nothing.

Outside this milestone: connecting to GitHub, pull requests, scheduled builds, hosted previews, analytics, and choosing theme releases (which stays in the CLI).

### Later milestones

- Direct GitHub connection and pull requests, additional publishing providers, search, forms, comments, author profiles, and Studio.

## 4. Source format and portable data

This is the single description of the source format. Validate it with round-trip fixtures before declaring it stable.

```text
.staticberg/
  site.json            # Format version, site settings, theme declaration, logo/icon paths
  taxonomies.json      # Categories, tags, and custom taxonomy terms
  media.json           # Alt text, captions, and descriptions, keyed by media path
  patterns.json        # Patterns, sync status, categories, block markup
  navigation.json      # Navigation menus
  fonts.json           # Installed Font Library families and their faces
  global-styles.json   # Global-style overrides in native theme.json shape
  templates.json       # Template titles and template-part areas
  templates/<slug>.html
  parts/<slug>.html
content/
  posts/<slug>.html
  pages/<slug>.html
  pages/<parent-slug>/<slug>.html   # Child page
  types/<post-type>/<path>.html     # Custom post type item
public/
  media/               # Referenced uploads
  design/              # Referenced fonts and design images
themes/<slug>/         # Local theme source only
```

Content example, `content/posts/hello-world.html` (the filename supplies the slug; published status is implied):

```html
---
title: "Hello world"
date: "2026-10-18T10:00:00Z"
categories: ["news"]
---

<!-- wp:paragraph -->
<p>Hello from Staticberg.</p>
<!-- /wp:paragraph -->
```

Identity and references:

| Entity | Identified by |
| --- | --- |
| Posts | Slug, from the filename. |
| Pages | Path under `content/pages/` without `.html`, such as `docs/install`. Directories record the parent hierarchy: `docs/install.html` is a child of `docs.html`. |
| Custom post type items | Post type and path under `content/types/<post type>/`. |
| Categories, tags, and custom terms | Slug within its taxonomy. |
| Media | Path under `public/media/`, keeping the upload subpath, such as `public/media/2026/10/photo.jpg`. Import and export preserve it. |
| Design assets | Fonts: path under `public/design/fonts/`, in `.staticberg/fonts.json` (installed families and faces) and `.staticberg/global-styles.json` (active fonts). Design images are media-library files and use `public/media/`, so one attachment never has two source paths. Import and export preserve both. |
| Patterns, navigation, templates, and parts | Slug within its type. |

- Frontmatter, shared JSON files, and portable block references use these names. Resolve them to WordPress database IDs during import and back during export.
- A rename in WordPress is written to all references on the next export. A hand-made rename must update its references; validation reports broken ones. Ordinary URL links in content are not rewritten.
- References to files elsewhere under `public/` fail validation.
- Filenames use the WordPress slug, decoded from percent-encoding, as UTF-8 with case preserved. Export fails if a slug cannot be a safe filename (reserved characters or a name over 200 bytes); test non-English and long slugs.
- Export fails when two entities map to the same path (including case-only differences) or when a published page has a parent that is not exported.

Rules:

- Omit empty optional files and directories. Shared JSON files carry a format version.
- Use deterministic ordering and formatting; preserve meaningful list order.
- Define each datum in one place. PHP validators are the authority; publish JSON schemas only when an external tool needs them.
- Never put WordPress database IDs, authoring URLs, credentials, build output, or local mapping state in source.
- Use a real YAML/frontmatter parser with a restricted schema and explicit date/timezone semantics.
- Export owns `.staticberg/`, `content/`, `public/media/`, `public/design/`, and the local theme directory. Other repository files are left to the user.

| Data | Handling |
| --- | --- |
| Published posts and pages | Title, dates, excerpt, content, parent, template, terms, featured media, ordering. Exclude revisions, autosaves, trash, drafts, private, scheduled, and password-protected content. |
| Categories and tags | Names, slugs, descriptions, category hierarchy, assignments. |
| Core site settings | Allowlist title, tagline, language, timezone (named zone or UTC offset), permalinks, homepage/posts page, posts per page. No general options dump. Destination URL is a build input. |
| Media | Only public files referenced by exported content or design. Embedded file metadata may need privacy review. |
| Theme | One of the three declared sources. No lock file; the exact version or the ZIP's hash is the pin. |
| Design | Customized templates, parts, global styles, navigation, patterns, logo/icon, and used design assets. |
| Authors | Not exported initially; imported content belongs to the importing user and export warns that attribution is not preserved. |
| Plugins | Declared by WordPress.org version or GitHub release ZIP; their code is not copied into the source. Settings and stored data are not exported. |
| Custom post types and taxonomies | Items of public, publicly queryable types, and public custom taxonomies, as registered by plugins and themes. Source never registers them; import requires them. |
| Arbitrary metadata, block bindings | Not part of source; detect relevant use and report it. |
| Comments, accounts, credentials, sessions, analytics, caches, logs, revision history | Excluded. |

### Markdown documentation site

```text
.staticberg/
  site.json
references/
  index.md
  configuration.md
contributing/
  index.md
  development.md
public/
  images/
```

Illustrative configuration, not yet a frozen schema:

```json
{
  "formatVersion": 1,
  "site": {
    "title": "Project documentation",
    "language": "en-US",
    "timezone": "UTC"
  },
  "theme": {
    "source": "github",
    "slug": "docs-theme",
    "repository": "https://github.com/example/docs-theme",
    "release": "v1.0.0",
    "asset": "docs-theme.zip",
    "sha256": "<sha256>"
  },
  "docs": {
    "sections": [
      { "title": "References", "directory": "references" },
      { "title": "Contributing", "directory": "contributing" }
    ]
  }
}
```

Rules:

- An ordered sections array controls navbar order.
- Relative directories and filenames determine routes.
- `index.md` represents its directory's landing page.
- Frontmatter supports title, optional navigation label, order, and visibility.
- Use a deterministic filename fallback when order is absent.
- Validate duplicate routes, reserved paths, case collisions, and missing section landing pages.
- Decide root-homepage selection explicitly; do not silently redirect the first section.
- Themes use the exact declarations described above.
- Credentials, local authoring URLs, and WordPress database IDs do not belong in portable source.

### Font handling

- A dashboard font selection does not by itself determine whether a font is local or remote. Inspect the resulting registration and URLs.
- Externally hosted fonts, including Google Fonts stylesheets/font URLs, stay external. Preserve their URLs without downloading them, and report the published site's network dependency.
- Fonts installed locally through the WordPress Font Library, including Google Fonts downloaded by that library, are local assets. Export required font files under `public/` and their supported declarations in `.staticberg/global-styles.json`; rewrite URLs during import/build.
- Fonts bundled with the pinned theme come from that dependency and are collected into static output as needed. Do not duplicate unchanged theme assets in source `public/`.
- `.staticberg/global-styles.json` is a single optional file, not a directory: it uses WordPress's native schema and contains site-level overrides, not a copy of the base theme.

### Compatibility diagnostics

- Error examples: a required local image is missing, two sources map to the same route, a required block reference cannot be reconstructed, a required page fails to render, or a supported internal link points to a missing exported target.
- Warning examples: a search/form/comments feature requires a backend, an external font remains remotely hosted, or an unused installed plugin is outside the supported set.
- Never claim a warning-only feature works statically. Reports must identify affected pages/blocks and suggest removing the feature or using a static-compatible alternative.
- UI/CLI should distinguish unsupported data from intentionally excluded private data, without exposing private content in public CI logs.

### Baseline reference

Official PHP compatibility matrix consulted for the baseline: https://make.wordpress.org/core/handbook/references/php-compatibility-and-wordpress-versions/ (WordPress 7.1 supports the selected PHP baseline).

## 5. Internal architecture

Start with modules inside one WordPress plugin, not separately published packages.

| Module | Responsibility |
| --- | --- |
| Source schema | Parse, validate, normalize, and version portable source. |
| WordPress adapter | Map source entities and references to WordPress state and back. |
| Route planner | Enumerate supported output URLs and detect collisions. |
| Renderer | Render routes through WordPress's normal request lifecycle. |
| Asset collector/rewriter | Collect supported dependencies and rewrite links for the target URL. |
| Build service | Coordinate a build and report results independently of its caller. |
| Output packaging | Write directory output and ZIP downloads. |
| Admin/CLI adapters | Permissions, progress, arguments, and presentation. |
| CI bootstrap | Provision dependencies and invoke the same plugin commands. |

Code layout (refactor after milestone 2C): the entry points `Plugin`, `Admin`, and `Cli` live directly in `src/classes/`. The REST controllers live in `src/classes/rest/`. The build modules (route planner, renderer, asset collector/rewriter, build service, packaging) live in `src/classes/build/` under the `Staticberg\Build` namespace. Source schema and the WordPress adapter live in `src/classes/source/` under `Staticberg\Source`. Subdirectories group classes by area (`build/assets`, `build/changes`, `build/documents`, `build/job`, `build/results`, `build/routes`, `build/search`, `build/storage`, `build/urls`, `build/validation`; `source/blocks`, `source/content`, `source/design`, `source/fonts`, `source/format`, `source/github`, `source/import`, `source/markdown`, `source/media`, `source/plugins`, `source/settings`, `source/theme`). Those areas are folders only, not namespaces: Composer's classmap does not need paths to match namespaces, and closely linked source classes don't each need many `use` imports.

The exporter starts from the current WordPress site. Import is an optional preceding step, not something required for every admin download.

Keep deployment outside the renderer. Initially GitHub Actions handles uploading and publishing the completed directory.

### Automated build environment

- Start with a conventional workflow and a Docker Compose build environment; package a reusable GitHub Action only after the underlying flow works.
- A build container supplies PHP, WordPress, WP-CLI, Staticberg, and a local HTTP server. A separate disposable database service is acceptable; an all-in-one image is not required.
- Mount the checked-out source read-only where practical and use separate temporary workspace/output directories.
- Bootstrap WordPress, install the declared theme, import source, then invoke the plugin's WP-CLI build command. Do not directly execute an arbitrary plugin PHP file.
- The CLI calls the same PHP build service as the admin ZIP action. ZIP packaging is optional and separate from rendering.
- Upload the output directory using GitHub Pages artifact/deployment steps. The renderer has no GitHub-specific publishing logic.
- Version the build environment and record its identity in build diagnostics. Keep it separate from the future Studio image.

### Rendering decisions to validate early

- Prefer actual HTTP rendering to calling individual content/template functions: themes rely on the complete request lifecycle.
- Avoid long synchronous admin requests. The first spike may be synchronous, but useful multi-page exports need bounded batches or background execution.
- CLI orchestration may render through a temporary local HTTP server. Do not assume all WordPress hosting allows shell execution; admin export must have a hosting-compatible path.
- Use explicit WordPress route discovery rather than unbounded crawling. Inspect rendered resources to find required assets.
- Use structured URL/HTML/CSS handling where possible, not blanket string replacements.
- Copy supported local dependencies. Preserve external URLs without fetching or mirroring them; report external dependencies separately from missing local assets.
- Keep builds isolated from authoring state. Do not change the live site's URL just to render for another destination.

## 6. Portability risks to investigate

These are acceptance gates, not details to defer until after UI work:

1. Block attributes can contain attachment IDs, post IDs, navigation references, and absolute URLs. Define supported mappings and normalize them on export/import.
2. Global styles, navigation, template parts, synced patterns, and fonts may live in database entities rather than theme files. Explicitly support or reject them.
3. Theme PHP and dynamic blocks can render at build time, but features depending on authenticated requests, REST calls, AJAX, or a live backend will not work automatically.
4. Responsive images, CSS URLs/imports, script dependencies, and inline configuration may retain authoring URLs.
5. WordPress/plugin versions and external services affect reproducibility. Pin dependencies and distinguish semantic output equivalence from byte-identical ZIPs.
6. Large sites need batching, bounded memory, timeouts, progress, cleanup, and actionable partial-failure reports.

## 7. Security and trust boundaries

- Check capabilities and nonces for admin actions; limit access to exported files and remove temporary artifacts.
- Validate ZIP paths, extraction sizes, filenames, symlinks, and all configured relative paths against traversal and escaping allowed roots.
- Importing configuration must not silently install or execute a referenced theme. Theme installation is an explicit trusted operation.
- Restrict renderer fetches to approved local resources and declared external policies; guard against SSRF and unsafe redirects.
- Treat fork PR builds as untrusted code, including changes to theme references. Give them no secrets or deployment permissions and isolate their execution.
- Never put GitHub tokens or provider credentials in the source format.
- Do not claim that installing the plugin disables or secures the rest of WordPress. Studio guardrails are a separate concern.

## 8. Testing and development setup

Create the minimum tooling needed for each milestone:

- Local disposable WordPress environment, initially using a straightforward container setup.
- PHP dependency management/autoloading, coding standards, and unit tests.
- Unit tests for schema validation, route mapping, URL rewriting, and reference mapping.
- WordPress integration tests for import/export and site entities.
- Add tests with the behavior they cover; prefer a few realistic round-trip tests over exhaustive failure simulation.
- Fixture sites: tiny page, small blog, theme overrides, and later Markdown docs.
- End-to-end tests against a static HTTP server with the authoring server unavailable.
- Root-domain and `/project/` deployment cases.
- Round-trip source comparisons and fresh-environment rebuild tests.

Keep one golden source fixture, checked in and extended by each Milestone 2 PR. The core test is: import it into an empty site, export, and expect no diff.

Keep an example source repository/fixture alongside the implementation early. It serves as the format specification in executable form.

## 9. Explicit initial exclusions

- Classic themes, guaranteed plugin compatibility, and runtime PHP on the published site.
- Git sync, import into a non-empty site, merging, conflict detection, adoption, and deletion synchronization.
- Markdown/Gutenberg round-trip editing.
- Authentication, commerce, native WordPress comments, and backend-dependent forms/search.
- Multiple publishing-provider integrations and Studio orchestration.
- Arbitrary custom fields, multilingual plugins, and advanced block data bindings until explicitly supported.

Wiki-like initially means documentation structure and navigation, not collaborative editing on the published static site.

## 10. Coding standards

Coding, testing, and review rules live in [AGENTS.md](AGENTS.md).

## 11. Milestone 0 implementation record

- Shipped: a renderer that fetches published routes over HTTP and validates responses; route discovery and planning with safe output paths; same-site URL rewriting for root and project-prefix destinations; recursive asset collection; a manifest; ZIP packaging; and a nonce- and capability-protected admin download with a small React form.
- Fixture: Twenty Twenty-Five with the default posts homepage, seeded by `npm run env:fixture`. That command has since changed to import the `fixtures/source/` sample site (see §13).
- Validation: PHP lint, PHPCS, PHPUnit, the wp-env export integration test, and a manual run on WordPress 7.1/PHP 8.4. The extracted output served over HTTP at `/` and `/my-project/` with the WordPress container stopped.
- Limit: compatibility is proven only against that fixture, not arbitrary block themes.
- Known gaps: the `local` + localhost heuristic selects the wp-env Docker alias, redirects are not followed, JavaScript-generated dependencies are not detected, and `srcset` values mixing data and local URLs are left unrevised.

## 12. Milestone 1 implementation record

- Shipped: `wp staticberg build` over the shared build service; category/tag archive discovery with pagination; theme-rendered `404.html`; feed and sitemap filtering that references only exported routes; manifest diagnostics for unsupported features (search, previews, author/date archives, custom routes, independent Query Loop pagination); and permalink mapping checked against WordPress builders.
- Validation on WordPress 7.1/PHP 8.4 wp-env: `composer lint`, `composer cs`, `composer test` (44 tests), and `tests/export-integration.php`. Static HTTP checks passed with the WordPress container stopped.
- Known gaps: arbitrary themes, plugins, and dynamic JavaScript dependencies remain unsupported; redirects are not followed; the admin download action has no authenticated HTTP test.
- Fixed afterwards (issue 33): URLs in scripts and styles now map a subdirectory install's path to the destination, in plain and JSON-escaped spellings. Files that code text names (by file extension, under `wp-content` or `wp-includes`) are copied, including from subdirectory installs; one that cannot be fetched is an `unavailable_script_asset` warning, not a failure. Validation: `composer lint`, `composer cs`, and `composer test` pass, and a root-install wp-env build copied the emoji scripts and left no authoring URL in the home page; a real subdirectory install was not built. Still not detected: URLs that code assembles from a directory prefix, root-relative or protocol-relative paths in code, and URLs inside copied `.js` files, which are not rewritten.
- Fixed afterwards (issue 58): a WordPress installed under a path failed every build, because core registers the `/robots.txt` rewrite rule only at the domain root. The build now fetches `?robots=1` there, as it already did with plain permalinks. Verified with a unit test and a CLI build of a WordPress 7.1 install under `/blog`.
- Fixed afterwards (issue 47): with plain permalinks, non-Latin post, page, documentation, category, and tag slugs are decoded before they name output folders, as pretty permalinks already were, and rewritten links are percent-encoded. A unit test and the export integration test cover it.
- Fixed afterwards (issue 41): a plain link to a file under `wp-content` or `wp-includes`, such as an uploaded PDF or a gallery's full-size image, now copies the file; only links with a `download` attribute did before. `wp staticberg build` now validates its output like the admin build and `ci-build`, and exits nonzero on a finding (`--skip-validation` turns that off; `ci-build` uses it because it validates itself). Unit and export integration tests cover both.
- Fixed afterwards (issues 44, 42, 43): the Log in/out link keeps its text (a generic query check had overwritten the admin-link code), year, month, day, and weekly archive links are replaced by their text using the configured permalink structures, and the page numbers of a post split by Page Breaks are removed while the warning stays. An address the build exports is never treated as unsupported. The export integration test covers these. Known gaps: the Archives dropdown and the Log in/out block's login form are still published and do not work (fixed with issues 45 and 46 below).
- Fixed afterwards (issues 45, 46): comment forms, reply links, the comment reply script, login forms, and the Archives dropdown are removed and listed as warnings; existing comments stay. The build's render requests carry an `X-Staticberg-Render` header, for which the plugin leaves password-protected posts out of post queries, previous/next links, the Archives list, and recent comments, and pagination is counted without them. A protected front page fails the build with `protected_front_page`. Unit and export integration tests cover these. Known gaps: category and tag counts still include protected posts, the Calendar block can mark a day or month that only a protected post has (as plain text).
- Fixed afterwards: the Categories block dropdown and the classic Categories widget dropdown are removed with a `category_dropdown_removed` warning, because both need WordPress to open the chosen category; a Categories list keeps working. The classic Archives widget's dropdown now goes with its title, label, and script instead of leaving them behind. Unit and export integration tests cover these.
- Fixed afterwards: rewriting a feed or sitemap kept dropping `&`, so post content holding `&&` (such as a Categories dropdown's script) made `feed.xml` invalid and query strings in feed addresses lost their separators. A unit test covers it.
- Fixed afterwards (issues 49, 48): exported pages no longer carry the REST API, oEmbed, RSD, or pingback head links. Stylesheets and scripts with a `?ver=` query are no longer reported as unsupported routes, and a Query Loop's page links are reported only as independent pagination. A link that will not work is now named in its warning, so the screen lists one problem per address and `ci-build` prints the address. Addresses on the site are written without its origin, because the manifest is published. Unit and export integration tests cover these. Known gap: a page link with a query a static host ignores, such as `?ref=x`, is still reported as unsupported.
- Added with it: only one admin export builds at a time (`ExportLock`, a core database lock that expires after 15 minutes if a process is killed); another attempt is told an export is already running. A single export can still outlast a request time limit (see 5A). CLI builds are not locked. A render failure now names the page and its HTTP status. A request with no response now says the export may still be running. The Playground preview turns off WP-Cron and the admin update checks, on the unconfirmed theory that their outbound calls slow a first export after publishing; 5A needs WP-Cron there again.

## 13. Milestone 2 implementation record

No Milestone 2 work has shipped on `main`. [PR #5](https://github.com/yashjawale/staticberg/pull/5) implemented a broader sync-based design that this plan no longer calls for; reuse its source format, reader, writer, and archive code where they fit. Known defects to avoid when reusing it: password-protected content is exported, several writes omit `wp_slash()`, and a UTC-offset timezone breaks admin export.

### 2A — Content (shipped on `milestone/2a-content`)

- Shipped: source format version 1 (`.staticberg/site.json`, `taxonomies.json`, `media.json`, `content/posts`, `content/pages`, `public/media`) with strict validation, documented in `fixtures/source/README.md`; path-safe directory and ZIP reading and writing; `wp staticberg export --output=<dir|.zip>` and `wp staticberg import --source=<dir|.zip> [--yes]`; published posts and pages with frontmatter and untouched block markup, nested pages, categories and tags with hierarchy, referenced media with portable references, root-relative own-site links, and core settings. Export stages next to the destination and publishes by rename; ZIP extraction rejects traversal, symlinks, case collisions, and oversize archives. Import requires an empty site and deletes sample content only with `--yes` (without it the command stops, changes nothing, and exits nonzero), requires `import` and `unfiltered_html`, and clears stored rewrite rules so the next request regenerates them (flushing in the importing process would omit category/tag archives, because WP-CLI registers taxonomies before the new permalink structure exists).
- Deviation: `phpcs.xml.dist` excludes `WordPress.Security.EscapeOutput.ExceptionNotEscaped` for `src/classes/source/*` because `SourceException` messages are plain-text CLI diagnostics, never HTML.
- Validation (WordPress 7.1/PHP 8.4 wp-env): `composer lint`, `composer cs`, and `composer test` (118 tests) pass. `npm run test:source` passes: seed site A, export, import into an emptied site (new IDs), re-export equal, normalized A and B builds equal, ZIP round trip, drafts/private/scheduled/password-protected content excluded, and diagnostics for non-empty site, missing media, unsupported block reference, path collision, unsupported site entity, a non-administrator, and sample content without confirmation; export and import both succeed with WordPress's automatic navigation menu present (it is ignored, like an empty global styles record); importing under a different site URL reproduces the same source; scaled and rotated photos round-trip with every referenced size present (their sizes are renamed on export, because source keeps the `-scaled` or `-rotated` main file). It also imports the golden fixture and checks that re-exporting reproduces it with no diff. `npm run env:fixture` now imports that fixture (replacing the separate HTML seed scripts), and `npm run test:export` builds the imported site. A manual Git check (extract a changed snapshot over a clean checkout) showed a diff of only the edited and deleted files.
- Known gaps: only published `post` and `page` types, categories, and tags; no menus, templates, patterns, themes, comments, or users (2B/2C). Export fails on, and import refuses, a `wp_navigation` post with any content other than WordPress's automatic page list. Only an upload's main file is exported, so the full-resolution original of a scaled or rotated photo is not kept, and export fails on a reference to a size that is no longer registered. Built-output normalization covers IDs and timestamps for the test content only. CI (`.github/workflows/ci.yml`) runs PHP lint, PHPCS, PHPUnit, admin type and unit checks, the package build, and both wp-env integration tests.
- Also fixed while restoring `npm run test:export`: under plain permalinks `/robots.txt` was redirected (WordPress treats it as the front page) and the generated 404 route returned 200, so builds failed; the build now fetches `/?robots=1` and a missing `?name=` post in that mode. The test now starts from `/blog/%postname%/` permalinks, which its custom-route diagnostics assume.

### 2B — Themes (on `milestone/2b-themes`)

- Shipped: a `theme` key in `site.json` with a `source` of `wordpress.org` (slug, exact version), `git` (slug, GitHub repository, full commit SHA, optional subdirectory), or `local` (slug; files under `themes/<slug>/`); `wp staticberg install-theme --source=<dir|.zip> --yes`, which downloads or copies into a staging directory, validates, renames into place, and activates; `--theme-source`, `--theme-repository`, `--theme-commit`, and `--theme-subdirectory` on export; `install-theme --repository=<url> --commit=<sha>` (optional `--subdirectory`, `--slug`) for GitHub themes; `--replace` to move an untouched GitHub theme to another commit, restoring the old files if the new ones cannot run. Import requires the declared theme to be active (local theme files must be identical; a Git theme must have been compared with its commit by `install-theme` and be unchanged since) and records the declaration, as do theme install and export. Records are stored per theme directory (option `staticberg_themes`), so a theme switch made anywhere changes the next export's declaration and switching back restores it. Export with no record or supplied declaration writes the active theme as WordPress.org, warns, and does not record that assumption. A WordPress.org version follows the installed theme; export fails when a Git theme's files differ from those recorded with its commit.
- Decisions: `slug` is required for every source because the install directory appears in built asset URLs. `theme` is required: a source without it, including one exported by 2A, is rejected. The WordPress.org default is not checked against the directory, to keep export offline. Theme installation is CLI-only; there is no admin UI for it. An installed theme is activated only if it matches (version for WordPress.org, file contents for Git and local). Only `--replace` overwrites one, and only a verified, unchanged GitHub theme without hidden files, `node_modules`, or a symlink, so nothing is lost that GitHub does not hold. Hidden files and `node_modules` are not exported, installed, or compared. WordPress.org and local themes can be installed by any means before import; a Git theme installed another way needs `install-theme`, which compares it without changing it.
- Validation (WordPress 7.1/PHP 8.4 wp-env): `composer lint`, `composer cs`, and `composer test` (145 tests) pass. `npm run test:theme` passes for all three sources: build site A, export, remove the theme, confirm import refuses and nothing installs without confirmation, install, import, re-export equal, and normalized builds equal; also conflicting, wrong-version, classic, incompatible, and failed-download packages, a non-administrator, and a stale pin. It also installs from a repository and checks the next export declares that commit, including after switching away and back, and that import refuses a Git theme that is unchecked or edited, and `test:source` checks the WordPress.org default. Downloads are served from fixture ZIPs. `npm run test:source` and `npm run test:export` pass. The CLI commands were run by hand, including a local-theme export of Twenty Twenty-Five. A manual run against real GitHub repositories also passed: `WordPress/twentytwentyfive` at `62c1082` through install, export, theme removal, site reset, install from source, import, identical re-export, and matching builds; and `WordPress/community-themes` at `324b6d8` installed from the `archivist` subdirectory. `--replace` moved the real Twenty Twenty-Five install to another commit; `test:theme` covers its refusals and the rollback of a commit that cannot run. A real WordPress.org package was downloaded to confirm its URL and layout, but not installed from.
- Known gaps: nothing detects that a newer commit exists (an admin update button would need to store which branch to follow). No child themes, private repositories, or hosts other than GitHub. Export trusts a supplied Git SHA and takes the installed files as that commit; only `install-theme` verifies it, and import accepts nothing less. Git archives over 20,000 entries or the source ZIP size limits are rejected. Theme customizations remain 2C.

### 2C — Design (on `milestone/2c-design`)

- Shipped: customized templates and template parts of the active theme (`.staticberg/templates/<slug>.html`, `.staticberg/parts/<slug>.html`, with titles, descriptions, suggestion flag, and part areas in `.staticberg/templates.json`); user global styles as `.staticberg/global-styles.json` in native `theme.json` shape (only the user's overrides, keys sorted, no `formatVersion`); synced, unsynced, and partially synced patterns with categories (`.staticberg/patterns.json`); navigation menus (`.staticberg/navigation.json`); and the site logo and site icon as `logo` and `icon` in `site.json`. Entities that markup points at are named, not numbered: `pattern:<slug>`, `navigation:<slug>`, `page:<path>`, `post:<slug>`, `category:<slug>`, `tag:<slug>`, written in `core/block` and `core/navigation` `ref`, `core/page-list` `parentPageID`, the `id` of `core/navigation-link` and `core/navigation-submenu`, each `id` in `core/latest-posts` `categories` (and its legacy single-ID string), and in `core/query` `query` the items of `exclude` (posts or pages, by the queried type), `parents` (pages), the legacy `categoryIds` and `tagIds`, and the category and tag lists of `taxQuery` in both its forms. Only the attribute that holds a converted ID is re-encoded, the way WordPress encodes block attributes, so the rest of the markup is kept byte for byte. A gallery saved before WordPress 5.9 lists media paths in `ids` and in each image's `data-id` (taken only when it matches the image's `wp-image-<ID>` class). These work in posts and pages as well, where they used to fail export. Media inside design markup and global styles (including `id` next to `url` in `theme.json`) uses the same `public/media/` references as content. Import creates design records before content (a page may use a custom template, which WordPress checks on insert), then resolves references in a second pass once every entity exists; that pass keeps modified times and makes no revisions. WordPress's own automatic menu is exported only when a template, part, or content points at it, and import deletes an automatic menu before creating source's menus. The site icon is imported with WordPress's cropping sizes and its hidden-from-library context. Export reports (does not export) customized templates, parts, and global styles of inactive themes. A site with any customized design record, or a pattern category, is not empty for import.
- Reuse check: WordPress's `wp_generate_block_templates_export_file()` exports every template merged with the theme's own files into a theme ZIP, and its helpers are private, so records are read through `get_posts()`, taxonomy, and `WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles()` instead; the importer writes through `wp_insert_post()` and `WP_Theme_JSON_Resolver::get_user_global_styles_post_id()`.
- Fonts (the second part of this branch): installed Font Library fonts are `wp_font_family` posts (title, slug, JSON `fontFamily` and `preview`) with child `wp_font_face` posts (JSON face settings in `theme.json` naming, plus `_wp_font_face_file` meta) and files in the fonts directory (`wp_get_font_dir()`, `uploads/fonts/`); an installed font is active when the Site Editor copied its entry into the global styles `settings.typography.fontFamilies.custom`. Source carries both: `.staticberg/fonts.json` lists every installed family and face, `.staticberg/global-styles.json` keeps the active entries, and the files are `public/design/fonts/<file>` (`woff2`, `woff`, `ttf`, `otf`). A font URL inside the fonts directory becomes `public/design/fonts/<file>` as text, converted before media because fonts sit inside the uploads directory; an external URL (for example a CDN fallback in a `src` list) is kept as written. Import copies the files, recreates the posts the way WordPress's own endpoints store them (face title and slug from `WP_Font_Utils::get_font_face_slug()`, one `_wp_font_face_file` entry per local file so deleting a face deletes its files), then converts the URLs in global styles. Existing fonts make a site non-empty. `UnsupportedSiteEntities` is gone because nothing is unsupported at the entity level any more; it is now `DesignRecords`.
- Deviations: (1) Design images live in `public/media/`, not `public/design/` (section 4); `public/design/fonts/` is for fonts. (2) Section 4's file list gains `.staticberg/fonts.json`, because installed-but-inactive fonts and face records have no other home and global styles keep WordPress's own `theme.json` shape. (3) Pattern and menu markup sit inside their JSON files, as section 4 lists, so quotes and backslashes in block attributes appear escaped there. (4) The global styles file, first planned as `.staticberg/theme.json`, is `.staticberg/global-styles.json`, so it is not mistaken for the theme's own `theme.json`; section 4 now uses the new name.
- Also fixed: a `url(...)` written without quotes in custom CSS (global styles) made the build fetch a URL ending in `);`, because inline-style URLs were matched up to the next whitespace; they now stop at `)` and `;`.
- Validation (WordPress 7.1/PHP 8.4 wp-env): `composer lint`, `composer cs`, and `composer test` (208 tests) pass. `npm run test:source` now seeds site A with Font Library fonts (an active family with a local file for each face and an external fallback source, and an installed family that is not active), and a logo, a site icon with cropped sizes, patterns of all three kinds in a category, a menu with page, post, and category links, customized and custom templates and parts that reference them, and global styles with a background image and custom CSS, all with database IDs. Site A also has a page with a latest-posts list filtered by category, Query Loops filtered by category (older `taxQuery` form), by tag (newer form) with an excluded post, and by parent page, and a pre-5.9 gallery; the test checks their references in the export and their new IDs after import. It checks the exported files for portable references and no authoring URL, import into an emptied site, re-export equal to the first export, normalized builds of A and B equal (including feeds), and the golden fixture re-exporting without a diff. It also covers failures that name the file: a reference to an unpublished menu, a menu link to another post type, a template's details without markup, an unknown reference, a database ID, missing media in a pattern, global styles, and the logo, a nested template file, an uppercase template file name, a site that already has a customized template, and a font whose file is gone. A manual Git check (replace the owned paths of a checkout of the fixture export with an export after editing one template and deleting one part) listed exactly those files. `npm run test:theme` and `npm run test:export` pass.
- Fonts validation: the checks above also cover them. The seeded fonts are exported to `fonts.json`, `global-styles.json`, and `public/design/fonts/`; import into an emptied site recreates the posts, the `_wp_font_face_file` meta, and the files, and the activated entry points at the new site's fonts directory; the built sites of A and B contain the same font files and declare the font; the golden fixture, which now has an installed and active family, re-exports without a diff. Failures that name the file: a face whose file is gone (export), a source naming a missing font file in `fonts.json` or in `theme.json`, a `src` that is not an http(s) URL or a `public/design/fonts/` path, an unsafe path, and a font file of a type the Library does not accept. The fixture's font files hold placeholder bytes, not real fonts, so a manual check used a real one: Lora (variable `woff2` from Google Fonts) installed through the Font Library REST endpoints the editor uses, activated in global styles, and used as the site font, then exported, imported into an emptied site, and built. Chrome (Playwright) loaded the file and rendered the post text in Lora on the original site, on the imported site, and on the static build served from another port without WordPress; the exported file was byte-identical to the download; deleting the imported family through the Font Library removed its face and file. Export warns once for each active font family (in `global-styles.json`) that loads a file from another server, naming the hosts; `test:source` checks it for the seeded external fallback, and that the inactive family is not reported.
- Known gaps: Only the active theme's customizations; `origin` metadata of templates is not exported (WordPress infers it for themed templates), nor is the hooked-blocks bookkeeping of menus. Export still fails on references source cannot carry: author filters (`core/latest-posts` `selectedAuthor`, `core/query` `query.author`), Query Loop filters on custom taxonomies or post types (including `exclude` of another post type and `parents` of a type other than pages), and menu links to custom post types. Attachment pages are not exported, so a link to one (such as a legacy gallery's `data-link`) becomes a root-relative link that still holds the authoring site's attachment slug or ID. A font URL written in block markup or custom CSS of a template (not in global styles) is not made portable, so export fails on it as a missing media file. Only export reports an external font: import and the build do not, so a hand-written source is not checked until it is exported again. The fonts of theme style variations and fonts bundled with the theme are not exported, as the theme supplies them. Only the cropped site icon is exported, not the image it was cropped from. Pattern synced/unsynced status is checked by import and export; WordPress's partial-sync behavior is carried as markup and was not exercised in the editor.
- Fixed afterwards (issue 57): export accepts the `[]` that WordPress stores for empty `settings` or `styles`, which a Site Editor save produces; it failed with "The \"settings\" field must be an object" before. A unit test covers the stored shape.
- Fixed afterwards (issue 60): posts carry optional `sticky` and `format` frontmatter, which export writes and import applies; `standard` and `false` are omitted. Unit tests and the source round-trip cover them. A build of source that uses either key needs a plugin version that knows it, so the GitHub Pages workflow template's pin has to move. The dashboard's change list counts sticking or unsticking a post as an edit to it; a post already sticky at the last build made by an earlier version is listed once.
- Afterwards: the workflow template's `STATICBERG_REF` moves to `cfe4d21`, the merge of the Source tab fixes on `main`, so source with `sticky` or `format` and the other fixes since 5A build from the template. Validated by running the workflow's build and HTTP check steps locally with `fixtures/source/` (one post made sticky with the Aside format) and `fixtures/docs-source/`; not run on GitHub Pages.
- Fixed afterwards (issue 62): importing into a WordPress installed below a path adds that folder to root-relative links in posts, pages, templates, parts, patterns, menus, and global styles, and export removes it again, including from links typed by hand. Only tag attributes, `srcset`, `url()`, and URL block attributes change, not quoted paths in text. Unit tests cover the conversion; the source integration test imports under a `/wp` home and reproduces the same source. Checked by hand between two Apache installs, `/blog` to `/wp`: imported links answered 200, the source round-tripped, and the build pointed them at the destination. Known gaps: unquoted HTML attributes, excerpts, and term and media descriptions are not converted; source exported earlier from a subdirectory install can still hold the folder in a hand-typed link.

## 14. Milestone 3 implementation record

### 3A — One-shot build command and validation (on `milestone/3a-ci-build`)

- Shipped: `wp --user=<administrator> staticberg ci-build --source=<dir|.zip> --destination=<url> --output=<dir> --yes`, a thin adapter over `RepositoryBuilder`, which installs and activates the declared theme (`ThemeInstaller`), imports the source (`SourceImporter`, confirming removal of sample content), runs the shared build, and validates the output with `OutputValidator`. `--yes` is required (the command installs theme code and deletes sample content), the destination must be an absolute http(s) URL, and an existing output path is refused before anything is installed or imported. The build runs in a new process (`wp staticberg build`, started with `WP_CLI::runcommand( launch )`) because import changes the permalink structure and category/tag bases, and the importing process has already registered its taxonomies: building there planned archives under `category/` while the site's own links used the imported `topics/` base. The summary is read back from `staticberg-manifest.json`.
- Validation (`OutputValidator`, no WordPress needed) re-reads the output the way a static host would, and reports stable codes: `missing_page` (no `index.html` or `404.html`), `invalid_html`, `invalid_xml`, `broken_link` (anchors, area links, canonical/alternate/next/prev links, sitemap `<loc>`, feed links), `missing_asset` (the shared asset extractor's references and CSS `url()`/`@import`), `outside_base_path` (a root-relative URL that ignores the project prefix), and `authoring_url_present` (the authoring origin, also JSON-escaped, in any text file). A link without a trailing slash is satisfied by a directory index, as on GitHub Pages; query strings and fragments are ignored; external URLs and non-web schemes are not judged; symlinks in the output fail validation. Any finding exits nonzero and keeps the output directory for inspection with a message saying not to publish it. Build warnings (unsupported features) are printed and do not fail the run.
- Log format: one line per diagnostic, translated and with the stable code kept apart; under `GITHUB_ACTIONS=true` each line is a workflow annotation (`::error file=...::`), with `%`, newlines, `:` and `,` escaped so output content cannot forge commands. The first line records the build environment (Staticberg, WordPress, PHP, and `STATICBERG_BUILD_ENVIRONMENT` when set, which 3B will use for the image version).
- Decisions: validation does not treat REST/oEmbed `rel="alternate"` links or Atom `rel="replies"` comment-feed links as broken links, since no visitor follows them. The exporter still advertises those endpoints in page heads and feeds; that is an exporter gap, not hidden by this check.
- Validation performed (WordPress 7.1/PHP 8.4 wp-env): `composer lint`, `composer cs`, and `composer test` (287 tests) pass. `npm run test:ci-build` (new, in CI) passes five scenarios in separate processes: no `--yes` (nonzero, site untouched), an existing output path (nonzero, nothing imported, path untouched), the golden fixture under `https://example.org/project/` (exit 0, `404.html`, feeds, sitemap, `topics/news/world/` archive, no `category/` directory), a fixture with a link to a missing page (nonzero, annotation names `about/index.html` and `/nowhere/`, output kept), and a source with missing media (nonzero, names the file, no output). `npm run test:source`, `test:theme`, and `test:export` also pass.
- Known gaps: no Docker build environment, workflow, or deployment (3B, 3C); no real GitHub Pages check (3D); the output is not yet served over HTTP with WordPress stopped as part of `test:ci-build` (3C will run the M1 route checks against a fresh build); warnings never fail the run (no `--strict`); pagination gaps are not checked beyond links resolving; no separate command validates an existing output directory (for example an unpacked ZIP); the theme is installed from its declared source, so a WordPress.org or GitHub download needs network access in the build environment.

### 3B — Docker build environment (on `milestone/3b-build-environment`)

- Shipped: [`build-environment/`](build-environment/) with a `Dockerfile`, `compose.yaml`, `entrypoint.sh`, and a router for PHP's built-in web server. The image is PHP 8.4 (`php:8.4-cli-bookworm`), WordPress 7.2 and WP-CLI 3.0.1 (both downloaded with pinned SHA checksums), and the production plugin built with `composer install --no-dev`; it has no admin JavaScript. `STATICBERG_BUILD_ENVIRONMENT=docker/php8.4-wp7.2-wpcli3.0.1` identifies it in the `ci-build` log. Compose adds a MariaDB 11.4 service on tmpfs with no published port. The source mounts read-only at `/source`; the entrypoint installs WordPress, activates Staticberg, starts `php -S` (four workers) on `127.0.0.1:8080`, and runs `wp staticberg ci-build` into scratch space, then copies the validated site to `/output`, so a failed build publishes nothing. A non-empty output is refused before WordPress is installed. The container runs as the caller's uid (`STATICBERG_UID`/`STATICBERG_GID`), so output is owned by them.
- Found while building the image: `ci-build` imported in the same process that had just installed and activated the theme, which still held WordPress's earlier cached "theme not found" for its slug, so the import failed with "Invalid page template". Tests passed in wp-env only because that theme was already installed there. `ci-build` now also imports in a new process (`wp staticberg import --yes`), as it already did for the build. The image strips WordPress's bundled themes and plugins so the declared theme always comes from the source (WordPress 7.2 bundles Twenty Twenty-Five 1.6, which conflicts with a source pinned to 1.5); the fixture build in the image is the regression test for the import fix.
- Decisions: the site is installed at `http://localhost:8080` and rendered over loopback with the default (non-`local`) environment type, so the renderer needs no `--request-url`; PHP's built-in server stands in for Apache/Nginx because rendering needs only a request handler, not production serving. Base images are pinned by tag, not digest.
- Validation (Docker Compose v2, Linux): `tests/build-environment.sh` (also `npm run test:build-environment`, and a `build-environment` job in `ci.yml`) builds the image and checks: the fixture under `https://example.org/project/` exits 0 and publishes `index.html`, `404.html`, the manifest, the `topics/news/world/` archive (no `category/`), and feeds with the production URL, with no `http://localhost` URL anywhere; the build log names the image; the source directory is byte-identical afterward; a non-empty output is refused and left untouched; a source with a missing media file exits nonzero and publishes nothing. A cold build of the image took about 2m45s; a build with the cached image about 30s. `composer lint`, `composer cs`, `composer test` (287 tests), and `npm run test:ci-build` pass after the import change. The environment uses WordPress 7.2 while `wp-env` and the plugin baseline stay on 7.1.
- Known gaps: no workflow or deployment yet (3C), no real GitHub Pages check (3D). The build output still contains WordPress's protocol-relative `<link rel="dns-prefetch" href="//localhost">` in page heads, which the authoring-URL check does not catch; it is harmless but names the authoring host (an exporter gap). The image is built from the checkout on every run (no published image). Only Linux with Docker Desktop's file sharing and GitHub-hosted Ubuntu runners were considered; macOS and Windows hosts were not tried. WordPress and WP-CLI downloads need network access at image build time, as does a theme declared as a WordPress.org or GitHub download.

### 3C — Workflows, HTTP serve check, and documentation (on `milestone/3c-workflows`)

- Shipped: [`examples/github-pages/staticberg.yml`](examples/github-pages/staticberg.yml), a workflow users copy into their source repository, and a "Publish to GitHub Pages" README section. One workflow, two triggers. A `pull_request` or push runs the `build` job with `contents: read` and no secrets: it checks out the source and Staticberg (at the commit in `STATICBERG_REF`, which must include `scripts/check-static-site.mjs`), picks the production URL, runs the Docker build environment, runs the HTTP check, and uploads the output with `actions/upload-pages-artifact`. The `deploy` job (`needs: build`, `if: github.event_name == 'push'`, branch `main` by default) is the only one with `pages: write` and `id-token: write` and uses `actions/deploy-pages`. Pull requests use the `pull_request` event, so fork PRs get no secrets, and nothing generated is committed. The production URL is the repository variable `STATICBERG_DESTINATION` when set, else `https://<owner>.github.io/<repository>/` (or the root for `<owner>.github.io`).
- `scripts/check-static-site.mjs` (Node, no dependencies, `node:util` `parseArgs`) serves an output directory like GitHub Pages under the destination's path (directory indexes, redirect of a directory without a trailing slash, `404.html` with status 404 for anything else, a bare 404 outside the project path) and requests every manifest route (GET) and every other same-site link (HEAD), stylesheet, script, image, icon, and canonical/next/prev link in each page (REST, oEmbed, and comment-feed advertisements are not followed, as in `ci-build`), and a missing path. It also checks that each XML route names the production URL and that each `--expect` route is in the manifest. No WordPress is involved.
- `tests/build-environment.sh` now builds the fixture at `https://example.org/project/` and at `https://example.org/`, and serves each with the checker, expecting the archive (`topics/news/world/`), pagination (`blog/page/2/`), feed, sitemap, and `404.html` routes; a deleted page and a site served from the wrong path must fail the checker. `ci.yml` gains a `workflows` job that runs `actionlint` on its own workflow and on the template.
- Added to 3B's environment while testing: the database service outlives a single `docker compose run`, so a second build in the same project found the first build's site and import refused. `build-environment/build.sh <source> <output> <url>` now runs the build as the caller and removes the Compose services afterwards (a fresh database per build); the test, the workflow template, and the README all use it.
- Validation (Docker Compose v2, Linux): the full `tests/build-environment.sh` passes (16 checks, including both HTTP checks and both negative checks, which assert the reason they fail), `actionlint` passes on `ci.yml` and the template, and the checker passes ESLint (`wp-scripts lint-js`). The workflow template has not run on GitHub; 3D covers that.
- Known gaps: the template and the deploy have not run on GitHub (3D); the production URL has no default in `site.json`; the HTTP check and the template do not cover custom 404 behavior of hosts other than GitHub Pages; the checker finds references with a tag regular expression (no `srcset`, `style` attributes, or JavaScript-built URLs; CSS `url()` is covered by `ci-build`); action versions are tags (`v7`, `v5`), not commit SHAs; the image is built on every run; a repository variable may not be available to workflows from forks, in which case the derived `github.io` URL is used for validation only.

### 3D — Real GitHub Pages verification (manual, on `yashjawale/staticberg-pages-test`)

- Setup: a public throwaway repository, <https://github.com/yashjawale/staticberg-pages-test>, holding `fixtures/source/` at its root and the 3C template (`STATICBERG_REF` pinned to a commit of this branch), with Pages Source set to GitHub Actions. This was run manually on 2026-12-13 and is not automated; the repository is a test fixture, not part of the product.
- First push to `main` with no `STATICBERG_DESTINATION` variable: the build job (cold image) passed `ci-build` ("Built and validated 30 routes and 37 assets") and the HTTP check (30 routes, 22 local links at `/staticberg-pages-test/`), and `deploy` published. The live site then returned 200 for all 30 manifest routes and 37 assets under the project prefix, including the `topics/news/world/` archive, `blog/page/2/` pagination, `feed.xml`, and `wp-sitemap.xml`; a missing path returned status 404 with the site's own 404 page.
- Finding: the account's user site has a custom domain, so GitHub served the project at `https://yashjawale.in/staticberg-pages-test/` and redirected the derived `https://yashjawale.github.io/staticberg-pages-test/` to it. The first build therefore named the redirecting `github.io` URL in feeds. Setting the repository variable `STATICBERG_DESTINATION=https://yashjawale.in/staticberg-pages-test/` and pushing again fixed it (the live feed uses the custom domain). The workflow cannot detect this without extra permissions, so the README now tells users to set the variable whenever the account's user site has a custom domain.
- Pull requests: a content edit built, validated, uploaded a `github-pages` artifact, and skipped `deploy`, with a token limited to `Contents: read` and `Metadata: read`. A pull request that removes a media file the content still references failed the build with an annotation naming `.staticberg/media.json` and the file, and skipped `deploy`.
- Not verified: a pull request from a fork (so whether repository variables reach it), a repository named `<owner>.github.io`, a private repository on a plan with private Pages, rollback of a failed deploy, and cache or propagation delay (the site was reachable within the run's own duration).
- Re-run after the simplification review (2026-12-17): the template that uses `build.sh` and the revised checker (pinned to `371a8ac718700ec4504c8aadb7e708bdffb1fc55`) built, passed the HTTP check (30 routes and 10 more local links), and deployed from `main`; the live feed uses `https://yashjawale.in/staticberg-pages-test`.

## 15. Milestone 4 implementation record

### 4A — Markdown sources to pages (on `milestone/4a-markdown`)

- Shipped: an ordered `docs.sections` list (`title`, `directory`) in `site.json`; recursive discovery of `.md` files with `title` and `order` frontmatter; GitHub Flavored Markdown (`league/commonmark`) with heading anchors; `.md` links, images from `public/images/` or a section folder, and root-relative site links; import of each document as native blocks in a hierarchical `staticberg_doc` post type, so any block theme styles it and the site's own pages stay separate; section and sibling order as `menu_order`; generated pages that cannot be edited or deleted in WordPress and are labelled in the admin list; export that skips them, keeps `docs`, and warns that the Markdown folders are not in the snapshot. Markdown is checked while the source is read, so a broken link fails before anything is imported. Example: `fixtures/docs-source/`.
- Decisions: documentation has its own post type because a site may also have pages and posts. It keeps the folder addresses with one rewrite rule per section, uses the theme's page template unless there is a `single-staticberg_doc` one, and needs query and template hooks to be the front page, which WordPress allows only for pages. The home page is chosen only by the existing `homepage` setting, which may name a documentation page (never as the posts page). A section owns its address: a Gutenberg page under it, a post with its name under `/%postname%/`, or a matching category or tag base is refused. Raw HTML is allowed with GitHub Flavored Markdown's tag filter (`script`, `iframe`, `style`, and others show as text); comments are dropped. It is not a sanitizer: import already requires a user who may post unfiltered HTML, so Markdown is trusted like the Gutenberg files. `a[href]` and `img[src]` in HTML are resolved with `WP_HTML_Tag_Processor` under the Markdown link rules. A task list item has GitHub's `task-list-item` class, so its checkbox replaces the bullet. GitHub alerts (`> [!NOTE]` and the other four kinds) are titled quote blocks with GitHub's class names; their colors are a small inline style on `wp-block-quote`, so only pages with a quote carry it. Themes change the colors and border width through `settings.custom.staticberg.alert` in `theme.json`; the default colors are GitHub's mixed with the text color, so they adapt to dark themes. They are found in `league/commonmark`'s parsed quotes, without the young alert packages. Blocks come from `league/commonmark`'s own renderers, each wrapped in block comments, so nested code, tables, and quotes are blocks too. Converter packages were tried and not used: `wp-php-toolkit/markdown` 0.10.2 wrote escaped text as live HTML, broke task lists and relative links, and bundles another CommonMark; `alleyinteractive/wp-block-converter` wrote escaped list text as live HTML; `n5s/block-converter` was too new. SVG images are refused because they can carry scripts. Images are copied to `uploads/staticberg-docs/<source path>` without media library records. The section `title` currently names only a landing page that has no `title` of its own. Markdown images live outside `public/media/`, which export replaces.
- Fixed on the way: WordPress answers `/wp-sitemap.xml` with status 404 on a site without posts, so such a build had no sitemap. The plugin now leaves the status of sitemap requests to WordPress's sitemap renderer.
- Validation (WordPress 7.1/PHP 8.4 wp-env): `composer lint`, `composer cs`, and `composer test` pass. New `npm run test:docs` (in CI) builds the example with `ci-build` under a project path and checks links, images, section order, code samples, the sitemap, read-only pages, export and re-import, the blocks and their styles (also inside a list), links and images written as HTML, an alert and its colors, a site that also has pages and posts, a documentation home page, a `single-staticberg_doc` template, plain permalinks, and broken Markdown and HTML links; `test:source`, `test:theme`, `test:ci-build`, and `test:export` pass. `tests/build-environment.sh` passes, now also building the example with WordPress 7.2 and serving it over HTTP at a project path. All CI jobs passed on GitHub for [PR #27](https://github.com/yashjawale/staticberg/pull/27).
- Known gaps (the menu, its frontmatter, and the theme contract followed in 4B): Page List blocks leave documentation out. Saving Settings → Reading in WordPress would drop a documentation home page, as its list offers only pages. Unrelated to Markdown but relevant to mixed sites: Twenty Twenty-Five's default post template links to the author archive, so a build with posts fails without a customized `single` template. Anchors in links are not checked, and heading anchors can differ from GitHub's (underscores are dropped). No page excerpts, per-document templates, or per-document dates; sitemap modification times are the build time. A section is one folder at the repository root. Unreferenced images are not published. Paths in other HTML attributes, such as `srcset`, are not resolved, and code is not syntax highlighted. Deleting a generated page needs a site reset. The GitHub Pages workflow template still pins a commit without Markdown support.

### 4B — Navigation menu and theme contract (on `milestone/4b-docs-navigation`)

- Shipped: one generated `wp_navigation` menu (`staticberg-docs`) holding the documentation tree, with section titles as top-level labels; `navLabel` and `visibility` (`visible` or `hidden`) frontmatter; the menu read-only and left out of export, while customized templates can point at it as `navigation:staticberg-docs`; a theme or source can give documentation its own `single-staticberg_doc` template; the contract in [`docs/documentation-themes.md`](docs/documentation-themes.md), with a minimal theme fixture in `tests/fixtures/docs-theme/`.
- Decisions: the menu is dated 2000-01-01, so WordPress's "newest menu" default for Navigation blocks still picks a menu the site's owner made. A site without one shows the documentation menu in place of the automatic page list, following section 2's rule that sections determine top-level navigation. A hidden page hides its subtree. The template follows WordPress's naming for the post type, so no theme API or PHP is needed. A source menu with the reserved slug is refused.
- Validation (WordPress 7.1/PHP 8.4 wp-env): `composer lint`, `composer cs`, and `composer test` pass. `test:docs` also checks the menu's order, labels and hidden pages in Twenty Twenty-Five's header, the read-only menu, a template reference to it surviving export and import, and a `ci-build` with the theme fixture: its `single-staticberg_doc` template, sidebar, current page, and open parents. The fixture's sidebar was also viewed in headless Chrome.
- Known gaps: the documentation sidebar theme is a separate project that does not exist yet. A menu shows the whole tree, not only the current section, and theme files cannot choose it over a site's own menu. A mixed site without a menu of its own shows only the documentation menu. There is no previous/next navigation, breadcrumbs, search, or syntax highlighting.

### 4C — GitHub Pages workflow and real deployment (on `milestone/4c-docs-pages`)

- Shipped: the workflow template's `STATICBERG_REF` moves from `371a8ac` (before Markdown support) to `2eb8f211f01497bcf0f5a30d8f9a05bf7833b631`, the merge of 4B on `main`, so a source with `docs` builds from the template as copied. The README no longer says the pinned commit predates Markdown. No plugin code changed.
- Verified manually on 2026-12-22 in `yashjawale/staticberg-pages-test`, the repository from 3D. Its `main` now holds `fixtures/docs-source/` and the updated template unchanged (the 3D source is kept at the tag `fixture-source-3d`); `STATICBERG_DESTINATION` stays `https://yashjawale.in/staticberg-pages-test/`. The push to `main` built and validated 20 routes and 27 assets, passed the HTTP check (20 routes and 6 more local links at `/staticberg-pages-test/`), and deployed. On the live site every manifest route I requested returned 200, as did the example's images under `wp-content/uploads/staticberg-docs/`; the navigation menu lists both sections in configured order with nested pages and the current page marked; code, table, and task list render as blocks; the sitemap lists the documentation pages and the home page under the production URL; a missing path returns the site's own 404 page with status 404. The home page is the References section's page, so `/references/` itself is a 404 and the menu links to `/`.
- Pull requests: an edit to a Markdown page built, validated, kept a `github-pages` artifact, and skipped `deploy`, and the live page stayed unchanged. A Markdown link to a file that does not exist failed the build with an annotation naming `references/configuration.md` and the link, produced no artifact, and skipped `deploy`. Both pull requests were closed afterwards.
- Known gaps: this is a manual check, not part of CI, and nothing yet fails when the template's pin falls behind `main`; the pin is bumped by hand. The example has no GitHub alert, so alerts were not looked at on the live site (`test:docs` covers them). Not verified on Pages: a documentation theme with a sidebar, a pull request from a fork, and a repository named `<owner>.github.io`.

## 16. Milestone 5 implementation record

### 5A — Background builds and readable results (on `milestone/5a-background-builds`)

- Shipped: `BuildService` works in resumable units (`start()`, `advance()` over a serializable `BuildState`); `build()`, used by the CLI, runs the same units in one process. `BackgroundBuild` runs admin builds in 8-second steps through build, validate, and package, saving after each unit, behind a lock shared by WP-Cron and the screen's progress requests. A unit that dies three times fails the build, and a build with no progress for a day is removed.
- REST endpoints under `staticberg/v1/build` (status, start, advance, cancel, download) require `manage_options`; WordPress's cookie authentication requires the REST nonce. The `admin-post` export action is gone, and the screen now shows progress, cancel, problems, and the download.
- A page or asset that fails is recorded and the build continues; the CLI lists every failure and exits nonzero. Admin builds are validated with `OutputValidator`; findings are grouped into must fix, won't work on a static site, and adjusted, with an edit link where the block markup shows the cause. Only the last successful ZIP is kept, under `uploads/staticberg-private-<token>/`; database IDs stay in job state.
- Links to author archives are replaced by their text. **Added beyond the plan:** links to `wp-admin` and `wp-login.php` are replaced the same way, because WordPress's own Sample Page links to the dashboard and a default site would otherwise fail validation.
- The Playground preview keeps WP-Cron off, contrary to the note in section 12: its stand-in for loopback requests only answers GET, so a preview build moves through the progress requests.
- Playground check (preview of PR 36), **not met for large sites**: the first run found that `wp_tempnam()` is not loaded in REST requests (fixed) and that progress requests stall. With the default 8-second steps the preview's 11-page site did not finish in 3 runs; with 1-second steps, set by the preview through the `staticberg/step_seconds` filter (default 8, at most 20), it built in 7 of 7. A site with 40 added posts (61 pages and feeds) built once, in 101 seconds, and stalled on repeat runs. The stall is inside a request that runs PHP subprocesses; its cause is not known, and reading the child's output through a pipe or not waiting for its exit did not remove it. The same builds run in wp-env and CI, outside Playground.
- Validation on WordPress 7.1/PHP 8.4: `composer lint`, `composer cs`, `composer test`, `npm run check:types`, `npm run test:admin`, `npm run build`, the source, theme, ci-build, docs, export, and build-environment suites, and the new `test:dashboard`: permissions and nonce over real HTTP, a second start refused, cancel, one unit per request with the same output as a CLI build, a broken link and a failing page reported together, a footer link as one problem, step and abandonment limits, completion through the cron hook, and uninstall cleanup. A 90-post site was built from the screen in a browser.
- Known gaps: one page or asset request may wait 30 seconds, longer than some proxies allow (the step is then retried); route planning and each taxonomy batch are single units whose time grows with the site; a problem produced by theme PHP or a plugin has no edit link; the `uploads` folder is protected by `.htaccess` only on Apache. Not verified: a host with a persistent object cache, multisite, and Windows.
- Fixed afterwards (issue 56): deleting a directory tree now sweeps it again, up to three times, when something is still inside, so a file written back during uninstall no longer makes it fail. The cause of the one failed `test:dashboard` run was never reproduced (18 further runs passed); a guard file rewritten by another request is the likeliest explanation. A unit test covers a file that reappears.
- Fixed afterwards: a WP-Cron step that finds the build locked now waits 5 seconds before asking for the next, instead of requesting `wp-cron.php` back to back while an open dashboard builds. `test:dashboard` had failed intermittently because WP-Cron in the web container took the lock while the test drove the build; the test now holds core's cron lock. Validation: the new assertion fails against the old scheduler, and `test:dashboard` passed 20 runs in a row.
- Fixed afterwards: a build or import lock taken again after a release read as free, because core leaves the option cached as missing. With a persistent object cache a running import showed as interrupted, and a lock left by a killed process was never taken over. The plugin now drops the cached entry before reading or taking a lock. Validation: `test:dashboard` covers both reads; with Redis, a killed process's lock and a running import's status were checked by hand. Other object caches and multisite were not tried.

### 5B — Overview and settings (on `milestone/5b-overview-settings`)

- Shipped: Overview and Settings tabs. A first run asks only for the address; after that the overview shows building, problems, out of date, or ready. The address is saved (`staticberg_destination_url`), explained as the path links will start with, and used by later builds. Route names, codes, and manifest warnings are under Technical details.
- Out of date: a build records a content fingerprint when it starts (`SiteSnapshot`), so edits made while it runs count as newer. The screen lists posts, pages, documentation, menus, synced patterns, templates, template parts, categories, and tags added, edited, or removed, and changes to styles, theme, plugins, settings, or the address. The menu WordPress creates by itself is ignored.
- Components: `Button`, `TextControl`, `ProgressBar`, and `Spinner` come from WordPress 7.1's `wp-components` (checked in the browser); `@wordpress/ui` 0.24.0 is not a WordPress script and is bundled.
- Validation: the 5A checks, plus unit tests for comparing snapshots and for the settings and out-of-date screens, and `test:dashboard` cases for no change after a build or a no-op save, edited, added, and removed items, menu, style, setting, and address changes, undone edits, and an edit during a build. In a browser, a build was started and the tabs, address, and details used by keyboard alone; the result was announced and received focus, and the saved address survived a reload.
- Known gaps: theme or plugin file changes without a new version number and media files replaced under the same name are not detected; classic menus and widgets are not compared; every load of the screen reads all published content, which will be slow on large sites. No screen reader was run: announcements were checked in the page's live region.

### 5C — Source download and GitHub Pages guide (on `milestone/5c-source-download`)

- Shipped: a Source tab. It exports through `SourceExporter` to a private ZIP (`staticberg-source.zip`), says what source includes and leaves out, and shows counts and warnings. It asks where the theme comes from only when nothing is recorded, or a GitHub theme's files changed. A GitHub Pages checklist shows the workflow file (now packaged with the plugin), with copy and download, and the saved destination for `STATICBERG_DESTINATION`. It does not connect to GitHub. New endpoints: `staticberg/v1/source` and `/source/download`, with the build endpoints' permission and nonce.
- Fixed afterwards (issues 51, 52): the Source tab no longer preselects a theme origin, shows the recorded one with a way to change it, and keeps the last export's counts and warnings beside its ZIP so they survive a reload. The WordPress.org choice is not checked against the theme directory. Admin and dashboard integration tests cover both.
- Fixed afterwards (issues 54, 53): the destination field applies the server's address rules and names what to change, shows that as an icon and red text announced to screen readers, and a server refusal is cleared on editing the address or changing tabs. Admin and unit tests share the cases; not tried with a screen reader.
- Fixed afterwards (issues 55, 61): the screen's full-size buttons wrap their label instead of overflowing a narrow screen, and copying the workflow shows "Workflow copied." for a few seconds. An admin test covers the confirmation; at 320px in Chrome the source download button stays inside its card. The GitHub Pages guide on the Source tab is also collapsed until opened, except when reached through "Set up GitHub Pages instead". Copying uses the older copy command, which also works in WordPress Playground, where the Clipboard API is refused and the button did nothing.
- The workflow template's `STATICBERG_REF` moves to `a86c8057eba342aa826dd4604b31d61d137339e0` on the 5A branch, because an older build fails a default site on its author links. That commit stays reachable only if 5A is merged with a merge commit; after a squash or rebase, the pin must move.
- Validation: the 5B checks, plus UI tests for the theme question, export, and guide, and `test:dashboard` cases for permissions, a refused unpinned commit, a download equal to a CLI export, nonce over HTTP, and keeping one ZIP. Source downloaded from the screen in a browser was built by `build-environment/build.sh` from the pinned commit and passed `check-static-site.mjs` at a project path (38 routes).
- Not verified: an actual GitHub Pages deployment from the dashboard's source (the workflow itself deployed in 3D and 4C). Known gap: the export is one request, so a large site can exceed a server's time limit.

### 5D — Import into an empty site (on `milestone/5d-import`)

- Shipped: on an empty site, the first screen and the Source tab offer **Start from existing source**; a site with content says on the Source tab why it cannot. A source ZIP is uploaded to the private folder and checked without changing the site, then shown with its counts, theme, and the no-rollback warning. Deleting sample content and installing or activating the theme are separate checkboxes. New endpoints `staticberg/v1/import` (state, import), `/import/upload`, and `/import/theme` require `manage_options`, `import`, and the REST nonce, run one at a time, and refuse while a build runs.
- Theme installation and import are separate requests, so the new theme's code is loaded before the import. Both checks of emptiness and consent happen before the theme is installed, so a missing confirmation changes nothing. The dashboard cannot replace an installed theme; that stays in the CLI.
- A failure after the import started changing the site says to reset it.
- Validation: the 5C checks, plus UI tests for the consents, a partial failure, the upload limit, and cancelling, and `test:import`, which uploads over real HTTP: permissions and nonce, a result equal to a CLI import of the golden fixture, and a non-empty site, unsafe ZIP, and each declined confirmation changing nothing, a local theme installed from the ZIP, and a partial failure. In a browser by keyboard, a source declaring Twenty Twenty-Four (deleted first) was uploaded, installed from WordPress.org, and imported.
- Known gaps: the import is one request, so a large site can exceed a proxy's time limit, and the screen then says the site may be partly imported even if PHP finishes it; a ZIP with a wrapping folder, such as GitHub's download, is refused; an upload neither imported nor cancelled stays until the next one or uninstall; a GitHub theme install from the screen was not exercised; multisite and a screen reader were not tried.
- Fixed afterwards (issues 63, 50): import checks every media, documentation image, and font target before it changes the site: a file already in uploads, or a folder that cannot be written to, is refused at upload time. The screen no longer shows server paths, such as the private uploads folder, and names a source file once; WP-CLI keeps full paths. A failed copy now says whether the file exists or the folder cannot be written to. Unit and import integration tests cover these; the read-only folder was also checked on the container's own filesystem, because Docker Desktop's file sharing does not enforce it. Known gap: a full disk or a permission the mode bits do not show still fails partway.
- Fixed afterwards (issues 64, 59): the server records how the last screen import went (`staticberg_import_status`, removed on uninstall). A partial import is reported on the first screen and the Source tab, and upload, theme, and import requests are refused until the site is reset. When the import request gets no answer, the screen asks until the import has ended and reports the real outcome. Unit tests cover the screen; the import integration test drops a real request while the import is slowed down and covers partial, running, and stopped records. Known gaps: the import is still one request, so a host that stops the PHP process leaves a partial import; a process killed without running shutdown handlers shows as running until the 30-minute lock expires; WP-CLI imports are not recorded; not checked in Playground or a browser.


### Pages workflow as a composite action, with the address in the source (on `feat/pages-composite-action`)

- Shipped, the action: the root [`action.yml`](action.yml) is a composite action, `uses: yashjawale/staticberg@v0` (the plugin is version 0.1.0, so the moving tag is `v0`, and `v1` waits for a stable source format). It runs `build-environment/build.sh` and `scripts/check-static-site.mjs` and returns `path` and `url`; the deploy stays in the user's workflow, so one action can feed any host. Inputs: `source` (default `.`), `destination` (an override), and `check` (`false` skips the serve check). The build environment and checker come from the action's own checkout (`github.action_path`), so the version after `@` is the only Staticberg version a workflow records, and `STATICBERG_REF` and its second checkout are gone. Every external action in `.github/workflows/` is on its latest major.
- Shipped, the address in the source: `.staticberg/site.json` takes a top-level `destination` (`http`/`https`, no credentials, query, or fragment; rule in `UrlParser::is_destination()`). Parsing keeps it optional; export always writes it (the saved address, or `--destination`) and fails with `destination_required`/`invalid_destination` before writing anything, and the dashboard disables **Create source download** until an address is saved. `wp staticberg ci-build` resolves the address first (`SourceReader::resolve_destination()`), before installing or importing, and `--destination`, the action's `destination`, and `build.sh`'s optional third argument only override it; an override must pass the same rule. `wp staticberg build` defaults to the saved address. The build manifest records `destination`, so the checker needs no flag. Import saves the recorded address; the dashboard's review step shows it and names the saved address it would replace, and the CLI warns after replacing one.
- Shipped, releases: `.github/workflows/release-tags.yml` runs when a plain `vMAJOR.MINOR.PATCH` tag is pushed and moves `vMAJOR` to it unless a newer release of that major exists. Its shell logic was run against a scratch Git repository (older release skipped, newer release moves the alias, another major creates its own alias, malformed tags refused), and `actionlint` passes. First release (2026-12-26): pushing the annotated tag `v0.1.0` on the merge commit of the action's pull request ran it successfully in 17 seconds, it created `v0` on the same commit, and `yashjawale/staticberg@v0` resolved `action.yml` and the template. Only that first run, which creates the alias, has happened on GitHub: moving an existing alias and skipping an older release have been exercised only in the scratch repository.
- Decisions: the address is never guessed, because a guessed `github.io` address passes every check and is wrong when the account's user site has a custom domain. A repository variable was tried first and rejected: GitHub gives variables to pull requests from the same repository but not from forks. `destination` is top-level beside `theme` and `docs` because it is Staticberg's setting, not a WordPress one. Export refuses without an address rather than warning, because a source with none cannot be built unless told one. No compatibility with the earlier template was kept, as there are no users.
- Fork test (2026-12-26, throwaway pull requests on `yashjawale/staticberg-pages-test`, template pointing at this branch because `v0` does not exist): a same-repository pull request and one from a fork both built 20 routes and 27 assets for the address in `.staticberg/site.json` with no variable or input, passed the HTTP check, and skipped `deploy`. The pull requests were closed and their branches deleted; the temporary fork `fabrstack/staticberg-pages-test` still needs deleting by hand (the token has no `delete_repo` scope).
- Validation: `composer lint`, `composer cs`, `composer test` (430 tests, including the field, the resolver with recorded, overriding, unusable, and missing addresses), `npm run check:types`, the admin tests, and `actionlint` pass. All seven wp-env suites pass (`test:source`, `test:ci-build`, `test:export`, `test:dashboard`, `test:import`, `test:docs`, `test:theme`), including export and import of the address, `ci-build` with and without one, `wp staticberg build` with the saved address, and the address an import replaces. `tests/build-environment.sh` (Docker) builds the fixtures from the recorded address, serves them over HTTP, builds with an override, and refuses a source without an address. The action ran locally with the real Docker build, and the `pages-action` CI job covers a recorded address, an override, and a refusal.
- Known gaps: no `v0` tag exists yet (push `v0.1.0` on the merge commit and `release-tags.yml` creates `v0`; that workflow has only been exercised in a scratch repository, never on GitHub), so the template does not resolve until the first release is tagged; the source records the address saved at export time, so changing it in Settings does not update a repository until the source is downloaded again; an address saved for local testing (such as `http://localhost:8765/`) is exported as it is; `SourceExporter` and `SourceImporter` read the saved address through `BuildStore`, which ties `Staticberg\Source` to the build namespace (passing it in from the CLI and REST adapters would remove that); `languages/staticberg.pot` was not regenerated, because it was already about 750 lines out of date, which belongs in its own change; a fork pull request needing approval from an outside contributor, a private repository, the `deploy` job, Dependabot with `@v0`, and Cloudflare Pages or Netlify were not tried.

### Opt-in static search with Pagefind (on `feat/static-search`)

- Shipped: a **Search** toggle on the Settings tab (option `staticberg_search`, `search` on `staticberg/v1/settings`), recorded as `"search": true` in `.staticberg/site.json`, which export writes and import applies (an import without it turns search off). With it on, a build renders the theme's search template for an empty search into `search/index.html`, replacing the query loop over the main query with a results container that keeps the loop's No Results block for searches that find nothing; points same-site core Search block forms and plain `?s=` links there; marks the Post Content block of posts, pages, and documentation with `data-pagefind-body` (the `<main>` when the template has none), states the title as searchable metadata so excerpts do not repeat it, and tags the post type, which the results script applies as a filter for a Search block limited to one; offers the toggle on the first-run screen as well as under Settings; and runs Pagefind over the output before validation. The results page's script (`src/search/`) uses Pagefind's JavaScript API, not its UI, so the theme styles it; its strings are translated in PHP and passed in the page, and its script and style carry a content hash in their address so browsers do not keep old copies. The script stays JavaScript, copied as written with no compile step, and `npm run check:types` checks it through JSDoc types (it has no unit tests).
- Indexer: the plugin neither bundles nor downloads Pagefind. It runs `STATICBERG_PAGEFIND` (constant or environment variable), else `pagefind_extended` or `pagefind` on the `PATH`, with fixed arguments and no shell. The Docker build environment pins 1.6.0 with SHA-256 checks. A build with search on and no usable Pagefind fails before rendering (`search_indexer_unavailable`); other codes are `search_index_failed` and `search_route_collision`.
- Decisions: downloading a pinned binary when search is enabled was considered and rejected, because the wordpress.org plugin directory does not accept plugins that fetch executables; `aouwal-static-site-export` takes the same install-it-yourself approach there. Unlike it, a missing Pagefind fails the build (section 2: never silently omit). No admin field for the path, which would let an administrator account run any program.
- Validation: PHPUnit covers the markup changes, finding and running the indexer with stand-in scripts (failure and timeout), and the setting's source round-trip; an admin test covers the toggle and the missing-program notice; `tests/build-environment.sh` builds the fixture with search and a Search block, serves it under a project path, and checks the form target, index, results page, and that listings are not indexed. By hand: a build of that fixture was searched in headless Chrome under a project path (results, titles including Japanese, excerpts, no match, empty term), and `wp staticberg build` in wp-env failed without Pagefind and indexed with `STATICBERG_PAGEFIND` set.
- Follow-up validation: a dashboard build in wp-env with and without Pagefind (found on the `PATH`), searched in Chrome under a project path, found template text indexed, the post type ignored, titles repeated in excerpts, and no toggle before the first build; all four are fixed as above, with PHPUnit and admin tests.
- Known gaps: a query word that matches nothing falls back to a shorter indexed word, so unrelated results show; a `?s=` address opened directly shows the home page; Search block query parameters other than the post type are ignored; other search forms and `/search/term/` links are not handled; only Twenty Twenty-Five was tried; multilingual and CJK sites were not tried; a real host and Windows were not tried. `languages/staticberg.pot` was not regenerated (already out of date). Pages built by GitHub Actions need the `v0` action tag to point at a release with this change, since an older one rejects the `search` key.

- Known gaps: the source records the address saved at export time, so changing it in Settings does not update a repository until the source is downloaded again; an address saved for local testing (such as `http://localhost:8765/`) is exported as it is; `SourceExporter` and `SourceImporter` read the saved address through `BuildStore`, which ties `Staticberg\Source` to the build namespace (passing it in from the CLI and REST adapters would remove that); `languages/staticberg.pot` was not regenerated, because it was already about 750 lines out of date, which belongs in its own change; a fork pull request needing approval from an outside contributor, a private repository, the `deploy` job, Dependabot with `@v0`, and Cloudflare Pages or Netlify were not tried.

### Theme tags and dashboard updates (on `feat/theme-updates`, issue 89)

- Shipped: `install-theme --repository=<url> --ref=<tag>`, which looks up the tag's commit through GitHub's REST API and records both; an optional `ref` beside `commit` in the `git` theme declaration; and a notice on the Staticberg screen when the repository has a higher version tag, with an **Update theme** button that confirms, then replaces the theme through the same checks as `--replace` (`staticberg/v1/theme-update`, which needs `install_themes` and `switch_themes`). A replaced theme marks the last build out of date even when its version number is unchanged. Superseded on `feat/source-plugins` by release ZIPs; see that record below.
- Decisions: this replaces the earlier rule that choosing theme commits stays in the CLI, for moving an already tagged theme to a higher tag only; the first install is still CLI or import. Only `commit` is trusted: `ref` takes no part in import's verification. The update takes a commit only if the tag still points to it, because GitHub serves a fork's commits under the parent repository. Tags only, so "newer" has one meaning. No `export --theme-ref` or Source tab field, since those would record a tag for code that was never compared with it.
- Validation: PHPUnit covers the declaration and which tag counts as newer; admin tests cover confirmation, refusal, and the missing permission; `test:theme` covers tag lookup, export, import with a different `ref`, the update endpoints, a moved tag, and the out-of-date build, with GitHub faked. By hand in Chrome on WordPress 7.1, with `OllieWP/ollie` from GitHub: install by tag, the notice, confirm and cancel, refusal of an edited theme, a real update from v1.6.5 to v1.6.6, the out-of-date build, the exported `ref`, GitHub's rate limit, an account that may not install themes, and a 375px width. That pass led to focus moving to the success message, failures being announced, and shorter error messages. Buttons were driven from page script because the browser extension's clicks did not arrive.
- Known gaps: WordPress matches updates by folder name, so a GitHub theme installed with `--commit` alone can still be offered wordpress.org's copy (see below for tagged ones). The notice appears only on the Staticberg screen; a new tag can take 12 hours to show; the check is anonymous, so a shared host can hit GitHub's limit; the new version is checked for requirements but not run first, so a fatal error in its PHP is left to WordPress's recovery mode; answering the Source tab's theme question with another commit drops the tag; pull request previews are issue 91. `languages/staticberg.pot` was not regenerated (already out of date). The `v0` action tag needs a release with this change before a source with `ref` builds there.
- Added: WordPress's own update offers are removed for a GitHub theme that has a `ref` and unchanged files (`site_transient_update_themes`), so neither a click nor an automatic update replaces the pinned code with wordpress.org's theme of the same name. Decisions: limited to tagged themes, since only they get a newer-version notice instead; a changed or unreadable folder keeps WordPress's offers. A fix published only on wordpress.org is not offered. Validation: `test:theme` covers a tagged, edited, symlinked and commit-only theme with an unrelated theme as control, and fails without the filter. By hand on WordPress 7.1 against wordpress.org: offer shown with the plugin off and gone with it on (Themes, theme details, Updates, menu count, `wp theme update`), a real automatic update run that updated the control and left Ollie, the offer returning for an edited, symlinked, commit-only or wordpress.org copy, and the dashboard update afterwards. The comparison takes about 18 ms per lookup for Ollie (218 files), only while wordpress.org has an offer for the theme.

### Pull request previews for source repositories (on `feat/pr-site-previews`, issue 91)

- Shipped: the workflow template gained `preview` and `preview-link` jobs, using two new composite actions (`preview/`, `preview/publish/`). A same-repository pull request gets one comment with two WordPress Playground links: the built site with no WordPress, and WordPress with the source imported and the dashboard signed in.
- Decisions: both of the issue's options, folded into the one workflow users already copy, so there is nothing else to set up. The site is rebuilt for a placeholder address and rewritten to paths, because a Playground address is different in every session. Files are public assets of a `staticberg-previews` prerelease, the one place a workflow can publish without a branch or a second host. Building and publishing are separate jobs, so theme code never runs beside a write token. Forks get no preview, as a single `pull_request` workflow cannot write for them.
- Validation: vitest covers address rewriting, both blueprints, link encoding, and asset cleanup; CI runs the packing action on the documentation fixture. By hand in real Playground with locally packed zips: pages, images, fonts, navigation, search, and the themed 404 in the static preview; theme download, import, the dashboard, and a build in the WordPress preview; and the notice for a source that cannot be imported. On GitHub with a test repository: build, pack, publish, and the comment. In Chrome, with those zips served from a test branch: the static preview, and in the WordPress preview a build, source export, the Documentation list, the block and site editors, installing and activating a plugin, rebuilding, and a reload. That pass led to rewording the search notice.
- Known gaps: release assets reach Playground only through its CORS proxy, which failed for every request in the Chrome used for that pass while a clean Chrome on the same machine loaded both comment links; the cause was not found. In a docs site whose homepage is a Markdown document, the Site Editor opens with a "doesn't exist" notice (the documentation feature saves it as the front page, not specific to previews). Also: public repositories only, no forks; no plugins come with a source; search builds fail in the WordPress preview; feeds, sitemaps, and canonical links in the static preview hold paths, and Pagefind's unused result images keep the placeholder address; large sites have not been tried through Playground's download proxy; a repository with immutable releases turned on would refuse the upload. `@v0` needs a release with these actions before the template works.

### Plugins in source (on `feat/source-plugins`, issue 94)

- Shipped: an optional `plugins` list in `.staticberg/site.json` (WordPress.org slug and version, or a ZIP file of a GitHub release with its SHA-256). Export records the active plugins and reports those it cannot pin. Import requires them to be active; `ci-build` and the Docker environment install and activate them; dashboard import installs them after confirmation; `wp staticberg install-plugin` and a "Plugins" card on the Source tab add one from GitHub; the WordPress preview installs them too.
- Decisions: only what a plugin adds to rendered output is supported, so no settings or plugin data travel, a plugin that needs a server is the owner's choice, and installing one trusts its code. No local plugin source. A GitHub pin is recorded only by Staticberg's installer and trusted afterwards; edits to installed files are not looked for. WordPress's update offers are hidden for those copies.
- The Plugins card opens with a one-line notice that plugins needing a server will not work on the published site. The other limits are in the README.
- GitHub releases only, for themes and plugins (replaces installing a commit, tag, or subdirectory; the `git` source is now `github`, with no reading of the old form because there are no users yet): `--release` and `--asset` replace `--ref`, `--commit`, and `--subdirectory`; updates offer a later release that has a ZIP file. Builds download the attached file, check its hash, and ask GitHub's API nothing. Plugins that need a build step work when their release ZIP is built.
- WordPress's own `Plugin_Upgrader` and `Theme_Upgrader` unpack and install downloaded ZIPs, with Staticberg's checks run on the unpacked files before anything installed is touched. This replaces Staticberg's own staging, swap, and rollback; local themes are still copied.
- Validation: `composer lint`, `composer cs`, `composer test`, type checks, admin tests, the admin build, and the theme, plugin, dashboard, export, import, source, CI-build, and docs integration suites pass on the WordPress 7.1 wp-env. `test:plugin` covers consent, export, output, import, `ci-build`, the dashboard and REST paths, conflicts, updates, and deletion with fixture packages; `test:theme` also covers ZIPs without a folder and with a differently named one. By hand against GitHub on the local site: Two Factor 0.15.0 and Ollie v1.6.5 installed, exported with their hashes, and updated from the dashboard to 0.17.0 and v1.6.6; a SimpleTOC release without an attached ZIP was refused with a message.
- Trust the install record: GitHub themes and plugins are matched by the recorded ZIP hash. File fingerprints, the download-and-compare check, the theme's separate replaced-hash option, and the "files changed" refusals are gone; `deleted_theme` now forgets a theme's record, as for plugins. A copy put on the site by hand is no longer adopted, even when identical. Replacing still refuses a folder with a Git checkout, hidden files, `node_modules`, or a symlink. After this, `composer cs`, `composer test`, type checks, admin tests, and the theme, plugin, dashboard, export, import, source, CI-build, and docs integration suites pass.
- Shared code, with no change in behaviour beyond four error messages now saying "theme or plugin": `GitHubPin` holds the release fields' rules, the `InstallRecords` trait the install records and hiding of WordPress's update offers, `RunsWhileIdle` the REST endpoints' build lock, and `GitHubReleases` the cached update offer and its confirmation. `composer cs`, `composer test`, and the eight integration suites above pass.
- Known gaps: edits to an installed GitHub theme or plugin are not detected, so export leaves them out of rebuilds and an update overwrites them. Releases without an attached ZIP cannot be installed (SimpleTOC and Query Monitor are examples; both are on WordPress.org). Replacing deletes the old folder before moving the new one, so a failed move leaves neither; a plugin the new release newly requires is not checked, and new code is first run by the next request. Downloaded packages no longer have Staticberg's size and entry limits. In earlier by-hand passes on the commit-based version, no build finished in Playground and GitHub downloads failed on its proxy in the automated browser; release downloads were not tried there. Single-file plugins and private repositories are not supported. Where WordPress has never checked for updates, a plugin is assumed to be on WordPress.org and export says so. `languages/staticberg.pot` was regenerated with `npm run i18n:make-pot`, with no warnings. `@v0` needs a release with this change before a source with `plugins` builds there.

### Custom plugins recorded as WordPress.org ones (on `fix/custom-plugin-export`, issue 97)

- Decision: documentation only. The README asks authors of custom plugins to add `Update URI: false`, which already makes export leave the plugin out once WordPress has checked for updates. Reading the header during export was judged not worth another rule: it only adds cover before that check, after a header added since the last one, and over an earlier WordPress.org record.
- Known gaps: a custom plugin without the header, in a folder named like a WordPress.org plugin, is recorded as that plugin with no warning.

### Preview cleanup when a pull request closes (on `feat/preview-cleanup`, issue 95)

- Shipped: the workflow template runs on `closed` too, where a `preview-cleanup` job uses a new `preview/cleanup` action to delete that pull request's preview files and rewrite its comment; `publish` and `cleanup` share the GitHub calls (`preview/release.mjs`) and the removal (`preview/remove.mjs`), so a publish that removes a closed pull request's leftover files rewrites its comment too. The comment is now headed "View Changes", with compact shields.io badges and a one-line footer. `build` is skipped on `closed`, and pull request runs are grouped by number. A workflow copied earlier must be copied again; no release with previews exists yet.
- Decisions: cleanup touches only the closing pull request, and rewrites the comment only once its files are gone; a failed deletion fails the run. Removal on the next publish stays as the fallback; a close does not sweep other pull requests. Gutenberg's approach (artifacts that expire) is not open to users, as Playground proxies artifacts only for a few organizations. `pull_request_target` would cover the missed closes below, but GitHub blocks it by default in public repositories since 2026-12-02, so every user would have to change an Actions policy.
- Validation: vitest runs the cleanup script with GitHub faked (another pull request's files, no preview, a failed deletion, one already deleted); actionlint passes on the template. On `staticberg-pages-test` at commit `d2cd783`: closing removed only that pull request's files and rewrote its comment; reopening published again into the same comment; merging ran cleanup and deployment side by side and both succeeded; closing during a preview build cancelled it and left no files.
- Known gaps: there, closing with `gh pr close` after the base branch had moved started no run at all. The same close ran cleanup once GitHub had been asked for the pull request's mergeability, which its web page normally does (closing in a browser was not tried). Conflicted pull requests get no run either, per GitHub's documentation (not tried). The next preview of any pull request removes such files.

### Codebase cleanup (on `refactor/codebase-cleanup`)

- Shipped: no change in features; the text of command-line findings and warnings changed. REST controllers moved to `src/classes/rest/` and share the `RestEndpoints` trait; the build and import locks share `ProcessLock`; theme and plugin declarations share `PinnedDeclaration`; the published-post queries share `PublishedPosts`. `BuildService` gave its route discovery to `RouteDiscovery` and search output to `SearchOutput`; `BuildStore` gave source and import files to `SourceStore`; the CLI's fresh processes are in `FreshProcess`. Methods that only tests called are gone. The command line now words findings and warnings as the dashboard does, followed by the code, instead of keeping a second set of messages; the overview mockup is deleted. In the admin app, notices, build buttons, GitHub release fields, the import card, and the import state are shared. Category paths and template order come from WordPress (`get_term_parents_list()`, `get_template_hierarchy()`), and the link checks follow a changed REST API prefix.
- Tests: the wp-env scripts moved to `tests/integration/` and share their helpers; the admin tests are split by feature. Removed tests covered only a trait, an exception's getter, or the refusal to overwrite an archive, which belonged to the removed `create_zip()`. `PluginDeclaration` and `RoutePlanner::address()` gained unit tests.
- Decisions: `ThemeInstaller` and `PluginInstaller` stay separate, since they differ in what they protect; `UrlRewriter` was left alone.
- Validation: PHPCS, 469 PHP unit tests, type check, 59 JavaScript tests, the package build, `tests/build-environment.sh`, and all eight wp-env scripts pass; the wp-env scripts also passed on `main` just before. The regenerated `.pot` has the same strings.
- Checked in Chrome on `feat/wordpress-updates`, which only removes the update notices from the admin screen: the first run, the three tabs, both GitHub forms, an error, the import review, and builds that are running, cancelled, ready, out of date, and failed.
- Known gaps: carrying out an import was not tried in a browser; `test:import` and the admin tests cover it.

### GitHub updates on WordPress's own screens (on `feat/wordpress-updates`)

- Shipped: newer releases of GitHub themes and plugins are offered on WordPress's Updates, Plugins, and Themes screens and installed by its updater, through one class (`GitHubUpdates`) that adds the offers, applies the rules of `--replace`, and records the new release. The Staticberg screen's update notices and their endpoints (`theme-update`, `plugin-updates`) are gone. This replaces the dashboard part of issue 89.
- Decisions: these installs are never updated automatically, even on a site that forces automatic updates, because an update changes the code source pins. Inactive ones are offered updates too, as WordPress does for all. The update installs the file the release has at that moment; the earlier check that it is still the file shown (by GitHub's asset ID) is gone, and its hash is recorded as before. GitHub is asked only when WordPress checks for updates, never because something was installed. A failed check is reported to developers only (`WP_DEBUG`), as WordPress does for its own.
- Also handled: updating one item from a link without JavaScript, WordPress starts maintenance mode or deactivates the plugin before the release is checked, and a refusal would have left the site that way.
- Validation: PHPCS, 469 PHP and 54 JavaScript unit tests, the type check, the admin build, `tests/build-environment.sh`, and all eight wp-env scripts pass. `test:plugin` and `test:theme` cover the offers, the details window, refused automatic updates, a Git checkout, releases that cannot run, and recording. By hand over HTTP on WordPress 7.1 with real releases: Two Factor 0.15.0 to 0.17.0 through the Plugins screen's request and Ollie v1.6.5 to v1.6.6 through the Themes screen's link, both listed as not updating automatically and recorded with their new hashes. The offers, the details windows, and "Auto-updates disabled" were also looked at in Chrome.
- Known gaps: when GitHub cannot be reached, the Updates screen may say everything is up to date. A build that starts while an update is replacing files is not stopped, as for WordPress.org updates. The details window of a theme is titled as one for plugins, because WordPress has none for themes.

### Code highlighting and alerts as groups (on `feature/code-highlighting-alert-blocks`)

- Shipped: core code blocks that name a language are highlighted when shown (`tempest/highlight`) and get a copy button, shown with WordPress's icons and an animated tick; Markdown code blocks that name no language are imported as `text`, so every one gets the button, while editor blocks stay opt-in; the Code block has a language control and is colored while edited. Markdown code blocks keep their language on the `pre`, as the editor's do, so they are no longer invalid there, and lose the fence's final newline. Markdown alerts are `core/group` blocks instead of quotes, their styles (colors and an icon per kind from WordPress's icon library) load only where an alert is shown, and the inserter offers the five kinds as group variations. An **Alert** panel changes the kind of an existing one, and its title if that still names the kind.
- Decisions: no custom blocks and no setting, so content stays readable without the plugin. The saved code block is unchanged; the language is a `language-*` class. The highlighter's own `{+ +}`-style markers are neutralised, and a result whose text differs from the sample is discarded. The copy button is added by script, so its label is not indexed by search. The editor marks ranges with the CSS Custom Highlight API, from tokens the same highlighter returns over `POST /staticberg/v1/highlight` (users who can edit posts), so the editable markup is unchanged.
- Validation (WordPress 7.1/PHP 8.4 wp-env): `composer lint`, `composer cs`, `composer test`, `npm run check:types`, `npm run test:admin`, `npm run build`, the source, theme, plugin, ci-build, docs, dashboard, import, and export suites, and `tests/build-environment.sh` pass. In headless Chrome: the copy button, highlighting, the five alert colors, the language control, and inserting an alert, in Twenty Twenty-Five. After the editor highlighting: typing, pasting, formatting, undo, a dark block, a phone-wide page, and an author's account in headless Chrome; duplicating, deleting, the code editor, the mobile preview, and saving in Chrome.
- Known gaps: pages imported before this change keep quote alerts without colors until the source is imported again. Code is not highlighted in feeds. The editor shows no color for code over 100,000 characters, in browsers without the Highlight API, or from theme CSS aimed at `.hl-*`; a 2,000-line block typed about 40 ms slower per key than without a language (262 and 221 ms).


### Custom post types in static builds (on `feature/custom-post-types`)

- Shipped: a build renders each published, unprotected item of every public and publicly queryable post type that plugins and themes register, the archives of those with `has_archive` and their pagination, and their sitemaps, with pretty or plain permalinks. Links to them are rewritten, search indexes their items, the dashboard lists their changes, and a problem on an archive points at its template. Staticberg does not define post types.
- Decisions: the same test as core's sitemaps chooses the types, so there is no setting. Archive pages are counted by a query that runs as the main query, so a plugin's own page size applies. An item without a pretty address is written under `<post type>/<slug>/`, apart from pages of the same name.
- Validation (WordPress 7.1/PHP 8.4 wp-env): `composer lint`, `composer cs`, `composer test`, `npm run check:types`, `npm run test:admin`, and the export, dashboard, source, theme, plugin, ci-build, docs, and import suites pass. By hand, with a fixture plugin (archive, hierarchical, no-rewrite, no-query-variable, empty, and private types): command-line and dashboard builds, the built pages in Chrome under a subpath, a link crawl, the change list, and problem hints. Search was checked only for its markup, with a stand-in for Pagefind.
- Known gaps: post type feeds are not exported.

### Custom taxonomy archives (on `feature/custom-post-types`)

- Shipped: a build renders the archive of every term, empty ones included, of each public and publicly queryable custom taxonomy attached to posts, pages, or exported custom types, with pagination and pretty or plain permalinks. Links to them are rewritten instead of reported, the sitemaps of categories, tags, and custom taxonomies list their non-empty terms, term changes appear in the dashboard's change list, and a problem on a term page points at its template.
- Decisions: no setting, as for post types. Every term archive, categories and tags included, is now counted by a query that runs as its main query, so a plugin's page size or post types apply. A term without a pretty address is written under `<taxonomy>/<slug>/`.
- Validation (WordPress 7.1/PHP 8.4 wp-env): `composer lint`, `composer cs`, `composer test`, and the export, dashboard, source, theme, plugin, ci-build, docs, and import suites pass. By hand, a command-line build of the six-type fixture passed output validation and its term pages were checked in Chrome.
- Known gaps: term feeds are not exported.

### Custom post types in the portable source (on `feature/custom-post-types`)

- Shipped: export writes each published, unprotected item of every public and publicly queryable custom post type to `content/types/<post type>/`, and the terms of public custom taxonomies to `taxonomies.json`, with their assignments (also on posts and pages). Menu links, Query Loop filters, and Terms Query blocks that name an item or term are portable (`type.<post type>:<path>`, `term.<taxonomy>:<slug>`). Import creates them, and refuses with `missing_type`, before changing anything, when a type or taxonomy is not registered. The CLI and dashboard count them.
- Decisions: the types are the ones a build gives pages to, so nothing without a public page reaches a public repository. An empty `title` is now valid in every content file, because untitled items (and untitled posts, which export previously wrote as unimportable files) are normal.
- Validation (WordPress 7.1/PHP 8.4 wp-env): `composer lint`, `composer cs`, `composer test`, `npm run check:types`, `npm run test:admin`, and the integration suites pass. `test:source` now carries a hierarchical type and taxonomy through export, import, re-export, and an identical rebuild. By hand, a command-line round trip with six differently configured types reproduced the source and the list of built files, and in Chrome a dashboard export, import into an emptied site, and rebuild matched the first build's links and sitemaps.
- Known gaps: custom fields are not carried (see the record below for the registered ones), nor are term metadata, non-public taxonomies, or the items of types without public pages. A type registered by a plugin that source cannot pin must be installed by hand before import.

### Registered custom fields in the portable source (on `feature/source-custom-fields`)

- Shipped: export writes the fields of posts, pages, and custom post type items that are registered with `show_in_rest` under `meta` in each file, and import restores them. Media and own-site links in their text are portable. Import refuses an unregistered field (`missing_field`) before changing the site. Export names the fields it leaves out, for posts and pages too, and the carried fields that hold whole numbers.
- Fixes: the text of the Footnotes block, which WordPress keeps in a field, was silently lost in a site rebuilt from source.
- Decisions: registration with `show_in_rest` is the only test, so there is no setting, and a field whose schema hides it from visitors is left out. Numbers are not resolved as IDs, because a registration does not say which are.
- Validation (WordPress 7.1/PHP 8.4 wp-env): `composer lint`, `composer cs`, `composer test`, and the integration suites pass. `test:source` carries fields of each type and footnotes through export, import, re-export, an identical rebuild, and an install in a subfolder.
- Known gaps: most ACF fields, term and user fields, and fields holding database IDs. An unregistered field is reported by the dashboard only after **Import**. A source with `meta` needs a Staticberg release that has this, so the GitHub Actions workflow cannot build it before one is tagged.
