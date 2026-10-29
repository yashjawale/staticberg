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

- Use one static export engine for WordPress downloads and automated builds.
- Support FSE/block themes only.
- Baseline: WordPress 7.1, PHP 8.4 or newer, and Twenty Twenty-Five (`twentytwentyfive`). PHP 8.4 is the minimum supported development/runtime version; test against it and the selected current PHP release. Use current stable patch releases within these lines and the current stable Twenty Twenty-Five release at initial setup, then pin exact versions/commits for development and CI; never use floating `latest` for repeatable builds. Broader/older PHP support is not an initial requirement.
- Theme PHP may run at build time; published sites must not require PHP or WordPress.
- Fail builds for broken required output; warn for unsupported functionality. Never silently omit content. Escalate an unsupported feature to an error if it prevents faithful export of required content.
- Export supported site routes and their local dependencies only. Preserve external links and external asset URLs; do not crawl external pages, mirror external assets, or test arbitrary third-party endpoints. Report external dependencies.
- Start with manual source import/export. Direct GitHub connection and PR creation are later features.
- The repository is the authoritative published source; WordPress is an editing workspace. Changes in WordPress become authoritative only after source is exported and accepted into the repository.
- Begin with empty-site imports; never automatically merge or overwrite conflicting workspace changes.
- Keep generated HTML out of the source repository. GitHub Actions publishes a Pages artifact.
- Store configuration and optional theme overrides in `.staticberg/`.
- Store Gutenberg content and Markdown documents outside `.staticberg/`.
- Store committed media and other public files in `public/`.
- Reference the base theme by Git repository and pin its resolved commit.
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
  → direct GitHub collaboration
  → Studio
```

Do not begin with a custom theme, generic deployment-provider framework, or Git synchronization. Use an existing block theme as the reference fixture.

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

Basic feed/sitemap discovery already shipped in milestone 0 (see section 15). Milestone 1 completes the contract and validates its integration with archive/pagination routes; this reordering does not imply those existing features are new or already fully validated.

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

Goal: export editable source and reconstruct it in another WordPress installation.

Implement:

- Versioned source schema, validation, and a small documented fixture repository.
- Source ZIP export and source-directory/ZIP import.
- Stable Staticberg IDs independent of WordPress database IDs.
- Published posts/pages with frontmatter and native block markup.
- Media copying and portable references.
- Site settings, selected theme, global styles, templates, template parts, and a narrowly supported navigation format.
- Dependency records for the WordPress version, theme commit, and supported plugins.
- Preserve taxonomy assignments/hierarchy, permalink structure, homepage/posts-page selection, and pagination settings so a reconstructed site produces the same supported archive and pagination routes.
- Preflight validation before writes; staging and recovery behavior for partial imports.

Initially import into a new/empty site. Reject conflicting existing content unless the user explicitly chooses a supported replacement operation. Do not imply automatic merging or deletion synchronization.

Workspace behavior: importing a source must not claim or overwrite unrelated existing WordPress content. Existing pages/posts can be explicitly adopted into source by assigning stable IDs and exporting them. In a workspace linked to a source, newly created published pages/posts are included by default; drafts, private, password-protected, and explicitly excluded content remain out of portable export. Track the imported source and last-imported baseline so a later source snapshot (including a different Git branch) can identify conflicting local and incoming edits. Do not infer source identity from a branch name. Reimports may update Staticberg-managed records by stable ID, but source removals do not delete local content automatically; any replacement/removal operation is explicit and limited to records Staticberg tracks as managed. Git branch detection and Git-specific conflict UI are out of scope.

Acceptance:

- Export fixture site A; import into fresh site B; build B successfully.
- Different database IDs and authoring URLs do not change public links or break blocks.
- Repeated imports do not duplicate content or media.
- Export → import → export produces equivalent normalized source.
- The reconstructed fixture has equivalent supported archive/pagination routes and feed/sitemap URLs when built for the same destination.
- Unsupported block attributes or site entities cause actionable diagnostics, not silent data loss.

### Milestone 3 — Repository-backed MVP and GitHub Pages

Goal: build and publish solely from committed source.

Implement:

- Repeatable build bootstrap: provision WordPress, install pinned dependencies, import source, invoke the shared exporter.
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

Goal: contributors maintain documentation using Markdown without needing WordPress.

Implement:

- Configured documentation sections and recursive Markdown discovery.
- Frontmatter validation, nested routes, directory landing pages, navigation ordering, and sidebar generation.
- Markdown parsing with a defined safe HTML/link policy.
- Local Markdown link and image resolution, including `.md` links becoming published URLs.
- A documented theme contract for document layouts and sidebars; one compatible reference theme.
- Build-time transformation into content WordPress can render through the chosen theme.

Acceptance:

- A repository containing configuration, Markdown folders, and optional public assets builds without committed Gutenberg templates.
- Section order controls top-level navigation.
- Nested documents, code blocks, images, and relative links work under a GitHub project path.
- Original Markdown remains the source of truth; generated WordPress content is not exported back as replacement HTML.

Markdown documents are initially read-only in the WordPress editor and marked as generated from files. Mixed Markdown/Gutenberg sites are supported when this milestone lands. Do not promise lossless Markdown ↔ Gutenberg conversion.

### Later milestones

- GitHub repository connection, branch creation, source diff review, and PR submission.
- Conflict detection before any automatic synchronization.
- Additional publishing providers, search, forms, comments, and other static-compatible integrations.
- Broader block-theme compatibility and supported plugin catalog.
- Staticberg Studio: Dockerized multisite, curated dependencies, per-site repositories, and publishing configuration.

## 4. Proposed source format

### Gutenberg site

```text
.staticberg/
  site.json
  dependencies.lock.json
  theme.json
  templates/
    single.html
  parts/
    header.html
content/
  posts/
    hello-world.html
  pages/
    about.html
public/
  images/
    profile.webp
```

Only include theme overrides that exist. The base theme comes from its declared dependency, not a duplicate copy of its files. The examples above show content/layout files; the complete metadata-file inventory and proposed entity representations are in section 13. Validate these representations in the portability spike before freezing the schema.

Content example:

```html
---
id: "a-stable-staticberg-id"
title: "Hello world"
slug: "hello-world"
date: "2026-10-18T10:00:00Z"
status: "published"
---

<!-- wp:paragraph -->
<p>Hello from Staticberg.</p>
<!-- /wp:paragraph -->
```

Use a real YAML/frontmatter parser with a restricted data schema. Define date/timezone semantics explicitly. Private/draft content is excluded from published output and should not be included in source export by default.

### Markdown documentation site

```text
.staticberg/
  site.json
  dependencies.lock.json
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
    "repository": "https://github.com/example/docs-theme",
    "ref": "<tag-or-commit>"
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
- Lock files resolve requested dependency references to exact versions/commits.
- Credentials, local authoring URLs, and WordPress database IDs do not belong in portable source.

## 5. Internal architecture

Start with modules inside one WordPress plugin, not separately published packages.

| Module | Responsibility |
| --- | --- |
| Source schema | Parse, validate, normalize, and version portable source. |
| WordPress adapter | Map source entities and IDs to WordPress state and back. |
| Route planner | Enumerate supported output URLs and detect collisions. |
| Renderer | Render routes through WordPress's normal request lifecycle. |
| Asset collector/rewriter | Collect supported dependencies and rewrite links for the target URL. |
| Build service | Coordinate a build and report results independently of its caller. |
| Output packaging | Write directory output and ZIP downloads. |
| Admin/CLI adapters | Permissions, progress, arguments, and presentation. |
| CI bootstrap | Provision dependencies and invoke the same plugin commands. |

The exporter starts from the current WordPress site. Import is an optional preceding step, not something required for every admin download.

Keep deployment outside the renderer. Initially GitHub Actions handles uploading and publishing the completed directory.

### Automated build environment

- Start with a conventional workflow and a Docker Compose build environment; package a reusable GitHub Action only after the underlying flow works.
- A build container supplies PHP, WordPress, WP-CLI, Staticberg, and a local HTTP server. A separate disposable database service is acceptable; an all-in-one image is not required.
- Mount the checked-out source read-only where practical and use separate temporary workspace/output directories.
- Bootstrap WordPress, install trusted pinned dependencies, import source, then invoke the plugin's WP-CLI build command. Do not directly execute an arbitrary plugin PHP file.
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
- Importing configuration must not silently install or execute a referenced theme/plugin. Dependency installation is an explicit trusted operation.
- Restrict renderer fetches to approved local resources and declared external policies; guard against SSRF and unsafe redirects.
- Treat fork PR builds as untrusted code, including changes to theme references. Give them no secrets or deployment permissions and isolate their execution.
- Never put GitHub tokens or provider credentials in the source format.
- Do not claim that installing the plugin disables or secures the rest of WordPress. Studio guardrails are a separate concern.

## 8. Testing and development setup

Create the minimum tooling needed for each milestone:

- Local disposable WordPress environment, initially using a straightforward container setup.
- PHP dependency management/autoloading, coding standards, and unit tests.
- Unit tests for schema validation, route mapping, URL rewriting, and ID mapping.
- WordPress integration tests for import/export and site entities.
- Fixture sites: tiny page, small blog, theme overrides, and later Markdown docs.
- End-to-end tests against a static HTTP server with the authoring server unavailable.
- Root-domain and `/project/` deployment cases.
- Round-trip source comparisons and fresh-environment rebuild tests.

Keep an example source repository/fixture alongside the implementation early. It serves as the format specification in executable form.

## 9. Explicit initial exclusions

- Classic themes, arbitrary plugin compatibility, and runtime PHP on the published site.
- Automatic bidirectional Git sync or automatic conflict resolution.
- Markdown/Gutenberg round-trip editing.
- Authentication, commerce, native WordPress comments, and backend-dependent forms/search.
- Multiple publishing-provider integrations and Studio orchestration.
- Custom post types, arbitrary custom fields, multilingual plugins, and advanced block data bindings until explicitly supported.

Wiki-like initially means documentation structure and navigation, not collaborative editing on the published static site.

## 10. Immediate next work

1. Create the plugin scaffold and a disposable WordPress development environment.
2. Pin stable patch releases of WordPress 7.1 and PHP 8.4 plus a stable Twenty Twenty-Five version/commit, and create the tiny fixture site. If a dependency is unavailable or incompatible, report the blocker rather than changing the baseline silently.
3. Implement one-page rendering, local assets, target URL rewriting, and ZIP packaging.
4. Test the ZIP independently at root and project paths.
5. Write down compatibility findings before expanding to multiple pages.

Do not wait for the final source schema, Markdown support, GitHub API integration, or Studio to deliver this first working slice.

## 11. Approved portable-data inventory

This scope has been reviewed and accepted, but is not a requirement to implement everything in milestone 0. Milestones 2–3 introduce the approved core data; Markdown support arrives in milestone 4. Exact representations should be validated against the reference fixtures before freezing the schema.

| Data | Proposed handling | Timing / limits |
| --- | --- | --- |
| Published posts and pages | Export title, stable Staticberg ID, slug, dates, excerpt, content, parent reference, template assignment, and supported ordering fields. | Milestone 2. Exclude revisions, autosaves, trash, drafts, private, scheduled, and password-protected content by default. |
| Categories and tags | Export names, slugs, descriptions, category hierarchy, and content assignments using portable references. | Source round-trip in milestone 2. Category/tag archive rendering and pagination belong to milestone 1; repository-backed deployment is validated in milestone 3. |
| Authors | Export only explicitly approved public display name, public slug, optional public bio, and content attribution; represent authors separately from login accounts. | Proposed for milestone 2. No emails, login names, password hashes, roles, or account creation. Warn if a theme needs unsupported author-account data. Author archives are deferred. |
| Media | Export public files needed by included content/design, with alt text, captions, descriptions, and portable content references. Preserve required responsive variants or regenerate them deterministically. | Milestone 2. Do not dump the entire media library or private/unreferenced uploads. Embedded metadata in original files may still need privacy review. |
| Core site settings | Allowlist title, tagline, language, timezone, permalink structure, homepage/posts-page assignments, and supported pagination settings. | Milestone 2. No general database-options dump. Production destination URL is a build input, separate from the local authoring URL. |
| Site identity assets | Export selected public logo/icon and their local assets. | Milestone 2. Normalize underlying attachment references. |
| Theme dependency | Record repository, optional theme subdirectory, requested ref, and resolved commit. | Milestone 2. Reference baseline is Twenty Twenty-Five. Dependency installation requires trust. |
| Templates and template parts | Export site-created/customized block markup and portable metadata, not unchanged base-theme files. | Milestone 2. Preserve assignments and rewrite supported references. |
| Global styles | Export site-level `theme.json`-compatible overrides, including supported style-variation selections. | Milestone 2. Resolve into a portable representation, not a raw database row. |
| Navigation | Export supported ordered links, labels, nested items, and portable content references. | Milestone 2. Preserve external URLs without crawling them. No classic-menu compatibility promise. |
| Local fonts and design assets | Include files required by the selected theme/overrides, including supported locally installed fonts and backgrounds. | Milestone 2. External fonts remain external dependencies. Report unsupported font-library state. |
| Synced and unsynced patterns/reusable blocks | Store pattern UUID, slug/title, sync status, and native block markup in `.staticberg/patterns.json`; rewrite `core/block` references with `staticberg-pattern://<UUID>` tokens. | Added to milestone 2 pattern scope. Imported as `wp_block` records with baseline conflict checks and rollback. Missing references and direct self-references are rejected. |
| Markdown documents and section navigation | Preserve original Markdown/frontmatter and configured directory structure. Generate WordPress content for rendering only. | Milestone 4. Never overwrite Markdown with generated block HTML on source export. |
| Runtime/build dependencies | Record exact WordPress, theme, supported plugin, and Staticberg/build-tool versions. | Milestones 2–3. No arbitrary active-plugin directory export. |
| Custom post types, custom taxonomies, arbitrary metadata, plugin tables/options, and block bindings | Unsupported until an explicit adapter/schema is added. Detect relevant use and report it. | Deferred. Never export all postmeta/options by default. |
| Comments, accounts, credentials, sessions, analytics, caches, logs, and revision history | Exclude. | Not portable site source. |

### Compatibility diagnostics

- Error examples: a required local image is missing, two sources map to the same route, a required block reference cannot be reconstructed, a required page fails to render, or a supported internal link points to a missing exported target.
- Warning examples: a search/form/comments feature requires a backend, an external font remains remotely hosted, or an unused installed plugin is outside the supported set.
- Never claim a warning-only feature works statically. Reports must identify affected pages/blocks and suggest removing the feature or using a static-compatible alternative.
- UI/CLI should distinguish unsupported data from intentionally excluded private data, without exposing private content in public CI logs.

## 12. Implementation handoff

- Begin with milestone 0 only; this document is not an instruction to implement all milestones at once.
- Keep plugin modules simple and extend them as fixtures demonstrate the need. Avoid premature packages, provider abstractions, or Git APIs.
- Implement the approved portable-data scope incrementally. Validate the proposed storage mapping below with round-trip fixtures before declaring the source schema stable.
- Keep a short record of completed acceptance checks, known limitations, and any deviations from this plan.
- Ask before changing agreed product constraints or substituting unavailable dependency targets.

## 13. Proposed storage mapping — clear ownership and reviewable media

Use shared JSON files for collection-level metadata and per-asset sidecars for media that needs human-reviewable descriptive metadata. Do not create sidecars for ordinary public files that have no portable media identity or metadata.

```text
.staticberg/
  site.json                 # Human-maintained configuration and dependency requests
  taxonomies.json           # Shared category/tag records; omit if empty
  dependencies.lock.json    # Exact resolved build/dependency versions
  theme.json                # Optional native global-style overrides
  templates/
    single.html             # One file per customized template
  parts/
    header.html             # One file per customized template part
content/
  posts/
    hello-world.html        # Frontmatter + native Gutenberg block markup
  pages/
    about.html
references/
  index.md                  # Original Markdown + frontmatter
public/
  images/
    profile.webp
    profile.webp.asset.json     # Portable ID and descriptive metadata
  fonts/
    example.woff2
```

For a minimal Markdown-only site, `site.json` and `dependencies.lock.json` can be the only files inside `.staticberg/`. Directly linked public files need no entity record unless they carry portable metadata or are referenced by entity ID. Existing theme templates provide the layout unless overridden.

| Data part | Stored where | Representation / ownership |
| --- | --- | --- |
| Schema version and site settings | `.staticberg/site.json` | `formatVersion`, `site`, and an allowlisted routing/content configuration. Homepage/posts-page assignments use portable content references. |
| Theme request | `.staticberg/site.json` | `theme`: repository, optional subdirectory, requested tag/commit. Do not bundle unchanged theme files. |
| Supported plugin requests | `.staticberg/site.json` | A dependency list with source and requested version. No credentials or exported plugin directories. |
| Resolved runtime/dependency versions | `.staticberg/dependencies.lock.json` | Exact WordPress/PHP patch versions, theme commit, plugin versions, Staticberg version, and versioned build-environment identity; integrity information where available. Tool-generated, committed, and changed only on explicit resolution/update. |
| Posts and pages | `content/posts/*.html`, `content/pages/*.html` | One file per item, frontmatter plus native block markup. Frontmatter holds stable ID, title, timestamps, excerpt, parent, template, authors, terms, featured media, and supported ordering fields. Filename supplies slug; published status is implied. |
| Markdown content | Configured folders outside `.staticberg/`, e.g. `references/**/*.md` | Original Markdown/frontmatter; file path determines route. Do not duplicate generated content under `content/`. |
| Documentation sections/navigation rules | `.staticberg/site.json` | Ordered `docs.sections` array, homepage choice, and supported sidebar rules. Document-specific label/order/visibility belongs in document frontmatter. Generated navigation is not committed separately. |
| Categories and tags | `.staticberg/taxonomies.json` | Grouped `categories` and `tags` records with stable IDs, slugs, descriptions, and parent references where applicable. Content frontmatter references their stable IDs. |
| Public authors | `.staticberg/authors.json` | `authors` records with stable IDs and approved public profile fields only. Content references these records; no account credentials or login metadata. |
| Navigation | `.staticberg/navigation.json` | `navigation` records containing ordered, nested block-compatible items and supported presentation attributes. Internal targets use portable references; external targets retain URLs. Template block references resolve to these records. |
| Media metadata | `public/<asset-path>.asset.json` | One adjacent sidecar per portable media asset, holding its stable UUID and optional alt text, caption, and description. The media path is inferred from the sidecar filename. |
| Media and other public files | `public/` | Actual images, fonts, downloads, and other included local assets. Preserve sensible paths; normalize imported upload references. Referenced files form the minimum export set. |
| Logo and site icon selection | `.staticberg/site.json` | Portable media references under site identity settings; corresponding metadata lives in each asset's sidecar and bytes in `public/`. |
| Customized template markup | `.staticberg/templates/<slug>.html` | Native Gutenberg template markup only. No separate per-template JSON file. |
| Customized template-part markup | `.staticberg/parts/<slug>.html` | Native Gutenberg block markup only. |
| Template/part metadata | `.staticberg/templates.json` | Small `templates` and `templateParts` catalogs keyed by slug; hold required title, supported post types, area, and other approved metadata. Paths follow the directory convention rather than duplicating markup. |
| Global styles and supported variation selection | `.staticberg/theme.json` | Export resolved site-level overrides in native `theme.json` shape. Do not maintain a second competing copy in `site.json` or `taxonomies.json`. |
| Local fonts and design registrations | `.staticberg/theme.json` and `public/` | Supported declarations/URLs in theme settings/styles, bytes in `public/`. Unchanged assets provided by the pinned theme are not duplicated. |
| Synced and unsynced patterns | `.staticberg/patterns.json` | Versioned list of stable UUIDs, slugs, titles, `syncStatus` (`synced`, `unsynced`, or `partial`), and block markup. Pattern and content `core/block` references use `staticberg-pattern://<UUID>`; WordPress database IDs remain local. |
| WordPress ID mappings, sync state, import journals | WordPress-local state or disposable build workspace | Never portable source. Reconstructed from stable source IDs as needed. |
| Destination URL, logs, manifests, generated HTML/ZIP | Build inputs and output/workspace directories | Not committed site source. Keep private diagnostics out of public output artifacts. |

### File-count and consistency rules

- Use `site.json` for configuration, `taxonomies.json` for taxonomy collections, adjacent sidecars for portable media metadata, and the lock file for resolved dependencies. Avoid sidecars for assets without portable media metadata.
- Each shared JSON file includes its format version. Omit empty optional files and collections; do not generate placeholder directories.
- Use stable keys and deterministic formatting/order to keep Git diffs small. Preserve semantic list order for navigation, section order, and other ordered data.
- Define each datum in one authoritative place. For example, content stores author references, not duplicated author profiles.
- Keep Gutenberg block-reference rewriting in the adapter. Never expose local WordPress numeric IDs as portable entity identifiers.
- Portable media references use source paths/IDs and are rewritten during import/build; do not bake the editing environment's domain into source.
- Portable pattern references use `staticberg-pattern://<UUID>`; their JSON contract is published in `schemas/patterns.schema.json`.

### Milestone 2 pattern support implementation record

- Shipped `.staticberg/patterns.json` validation, deterministic writing, ZIP allowlisting, synced/unsynced/partial `wp_block` import, stable UUID mapping, content/template/navigation reference rewriting, pattern category and description round-tripping, explicit adoption of existing published patterns, three-way conflict detection, rollback, and export merge behavior.
- Validation performed: PHP lint, PHPCS, PHPUnit (111 tests), and the wp-env source-import integration (including nested pattern references, sync status, categories/descriptions, adoption groups, round-trip reference conversion, export, and rollback).
- Known limits: source removals do not delete mapped patterns automatically. Missing IDs and direct self-reference are rejected; longer cross-reference cycles are not explicitly rejected.

### Font handling

- A dashboard font selection does not by itself determine whether a font is local or remote. Inspect the resulting registration and URLs.
- Externally hosted fonts, including Google Fonts stylesheets/font URLs, stay external. Preserve their URLs without downloading them, and report the published site's network dependency.
- Fonts installed locally through the WordPress Font Library, including Google Fonts downloaded by that library, are local assets. Export required font files under `public/` and their supported declarations in `.staticberg/theme.json`; rewrite URLs during import/build.
- Fonts bundled with the pinned theme come from that dependency and are collected into static output as needed. Do not duplicate unchanged theme assets in source `public/`.
- `.staticberg/theme.json` is a single optional file, not a directory: it uses WordPress's native schema and contains site-level overrides, not a copy of the base theme.

### Baseline reference

Official PHP compatibility matrix consulted for the baseline: https://make.wordpress.org/core/handbook/references/php-compatibility-and-wordpress-versions/ (WordPress 7.1 supports the selected PHP baseline).

## 14. Coding standards and contribution rules

These rules apply from milestone 0. Add the corresponding tooling as part of scaffolding; this section does not mean those tools already exist.

### PHP and WordPress conventions

- Follow WordPress Coding Standards, enforced with PHP_CodeSniffer and `wp-coding-standards/wpcs` through a committed `phpcs.xml.dist`. Use the `WordPress` ruleset; document narrowly scoped exceptions rather than disabling checks project-wide.
- Organize PHP classes in responsibility-based `src/<Domain>/` directories and matching `Staticberg\<Domain>` sub-namespaces. Keep WordPress-compatible `class-<lowercase-class-name>.php` filenames and `trait-<lowercase-trait-name>.php` trait filenames. Put shared traits in `src/traits/`. Keep the root `staticberg.php` plugin bootstrap small.
- Use Composer's generated `vendor/autoload.php` from the plugin bootstrap. Do not implement a custom autoloader or manually require individual class files. Composer's classmap must include `src/` so all domain sub-namespaces and shared traits are discovered.
- Prefix global functions, hook names, options, transients, and other shared identifiers with `staticberg_` (or `staticberg/` for deliberately namespaced hook names). Namespace classes rather than prefixing every class name.
- Use WordPress-style method/variable naming and explicit visibility. Add parameter, property, and return types where accurate; document structured array shapes and non-obvious contracts with PHPDoc. Avoid `mixed` and untyped data where a clear contract is available.
- All authored code files, classes, traits, functions, and methods must have docblock comments, including non-public methods and constructors. Use PHPDoc for PHP and JSDoc for JavaScript; add an appropriate file-header block comment to SCSS. Document purpose, parameters, return values, and thrown exceptions where applicable. Generated/vendor files and data/content files such as JSON, Markdown documents, and Gutenberg markup are exempt; never insert comments into JSON.
- Target the agreed PHP baseline. Do not add dependencies or syntax that require a newer version, or compatibility shims for older versions that are outside the support scope.
- Prefer supported WordPress APIs over direct database access or private core internals. Use prepared queries if a documented need for custom SQL arises.
- Keep business logic out of hook callbacks, admin views, and CLI commands. Those adapters validate input, call shared services, and present results.
- Use the singleton pattern for plugin-owned service/controller classes through one shared, documented `Singleton` trait, rather than repeating singleton boilerplate. Expose a consistent `get_instance()` accessor, restrict direct construction, and prevent cloning/unserialization of singleton instances. Register hooks once per instance and avoid order-dependent setup or implicit work when a class file is autoloaded.
- Keep singleton services free of per-build mutable state: pass build inputs explicitly and keep temporary results, paths, and diagnostics scoped to each operation. Test repeated builds in one process for state leakage. Ordinary value objects, exception classes, and third-party/WordPress classes are not singleton services; ask before introducing a different lifecycle for plugin services.
- Avoid a custom dependency-injection framework or elaborate abstractions without a demonstrated need. Keep collaborating services and their contracts explicit and testable despite singleton access.

### Security, errors, and user-facing behavior

- Validate and normalize input at boundaries; escape output at the point of use and for the correct HTML/URL/attribute context. Do not blindly sanitize Gutenberg markup in a way that corrupts content; respect WordPress's content permissions and rendering rules.
- Check capabilities as well as nonces on state-changing admin actions. A nonce is not authorization. Apply the same permission discipline to any future REST endpoints.
- Apply the path, archive, network, dependency-trust, and public-data restrictions in sections 7 and 11 to every entry point, not just the admin UI.
- Internal service failures should use typed exceptions with stable machine-readable error codes and useful context. Catch them at admin/CLI/job boundaries and convert them into safe, actionable diagnostics; translate `WP_Error` results from WordPress APIs rather than ignoring them.
- A failed build must not look successful: CLI returns nonzero on errors; admin displays failed status. Warnings remain distinguishable from errors. Never suppress failures with `@` or catch-and-ignore blocks.
- Use `try`/`finally` or equivalent lifecycle handling for temporary files, locks, and partial output. Do not expose incomplete output as a completed artifact.
- Make user-facing plugin strings translatable with the `staticberg` text domain. Escape translated output appropriately; keep diagnostic codes stable and independent of translated text.
- Use `@wordpress/ui` and `@wordpress/components` for plugin UI components rather than a separate UI framework or custom replacements for available controls. Preserve accessible labels, keyboard behavior, notices, and progress states. Verify the selected package exports and compatibility with the pinned WordPress release before use; do not silently replace the agreed libraries.

### JavaScript, SCSS, and dependencies

- Introduce the JavaScript/SCSS pipeline when the first plugin UI needs it, using `@wordpress/scripts` or equivalent official lint configuration. Keep the UI small and use `@wordpress/ui` and `@wordpress/components`; do not build a separate design system.
- Author plugin styles in SCSS and compile them to CSS for enqueueing. Do not enqueue raw `.scss` files or hand-edit compiled CSS. Keep styles scoped to Staticberg screens/components and prefer WordPress design tokens and supported component styling APIs over overriding package internals.
- Reuse WordPress-provided packages instead of bundling duplicate React or editor runtimes. Use dependency extraction/generated asset metadata for enqueue dependencies and versions. Do not assume every `@wordpress/*` npm package has a matching runtime script handle in the selected WordPress release; bundle missing packages and their required styles through the supported build tooling where necessary.
- Add third-party packages only for a concrete need. Prefer maintained, license-compatible libraries for YAML, Markdown, and structured parsing over handwritten parsers.
- Commit application lockfiles, including `composer.lock` and the chosen JS package manager's lockfile if applicable. Keep development-only dependencies out of distribution artifacts.
- Do not commit `vendor/`, `node_modules/`, credentials, local databases, generated sites, or temporary build artifacts. Runtime dependencies must still be included in a usable release ZIP; users should not need Composer to activate the released plugin.

### Tests and automated checks

- Provide documented Composer scripts for PHP linting, coding-standard checks, and tests, so contributors and CI run the same commands. Establish PHPUnit integration using versions compatible with the agreed PHP/WordPress baseline.
- Test pure parsing/routing/rewriting logic without booting WordPress where practical. Use WordPress integration tests for hooks, persistence, rendering, and entity mapping.
- Add a regression test for each fixed bug. Test failures, malformed input, unsafe paths/URLs, and cleanup behavior alongside happy paths.
- Keep tests deterministic: controlled clocks/IDs where relevant, fixed fixtures, and no live Google Fonts/GitHub/other third-party calls. Dependency downloads during explicit environment bootstrap are separate from tests.
- Add end-to-end checks incrementally with milestones: static serving at root/project paths, authoring server unavailable, source round-trip, and clean-environment rebuild. Normalize volatile values before comparing generated artifacts.
- Run syntax checks, PHPCS, unit tests, and available integration/end-to-end checks in CI. A check that has not been implemented must be reported as missing, not claimed as passing.
- Require tests for supported behavior, not an arbitrary coverage percentage. Do not weaken checks merely to get a branch green.

### Branches, reviews, and definition of done

- Keep `PLAN.md` version-controlled. Use sequential milestone branches such as `milestone/0-static-export`; merge each stable slice before depending on it in the next milestone.
- Keep changes focused on the active milestone. Do not mix unrelated refactoring, dependency upgrades, or future Git/Studio functionality into it.
- A milestone is ready to merge when its acceptance checks pass, added behavior has appropriate tests, automated checks pass, and setup/usage documentation is sufficient to reproduce it.
- Record completed checks, known limitations, and agreed deviations in the plan or linked documentation. Do not mark deferred support as implemented.
- Explain non-obvious decisions and public contracts in comments/docblocks; avoid narrating obvious code. Use small decision notes for significant architectural changes rather than burying them in implementation comments.
- Never silently change agreed constraints or overwrite unrelated work. Ask when a compatibility finding requires changing the baseline, source format, or product scope.

## 15. Milestone 0 implementation record

- Implemented a renderer that fetches published routes through WordPress's HTTP lifecycle, validates response status and media type, and rejects empty or oversized responses. In local wp-env, it routes through the Docker `wordpress` alias while preserving the configured site Host header.
- Implemented route discovery for the homepage, published pages and posts, the configured posts page, `robots.txt`, core sitemap indexes/children, and site-level RSS/RDF/Atom feeds. Published objects are queried in batches of 100; sitemap routes are expanded during the build. Missing optional feeds/sitemaps are skipped and recorded as manifest warnings.
- Implemented route planning with safe output paths and collision checks, same-site URL rewriting for root and project-prefix destinations, and static directory-index output. The build writes a manifest and cleans up its private staging directory if a build fails.
- Implemented recursive same-site asset collection for HTML/XML references, downloadable links, CSS `url()`/`@import` dependencies, and web-manifest icons/screenshots. Unsafe paths, failed required local requests, and oversized responses fail the build; external assets are not fetched. Copied stylesheets and relevant HTML/XML references are rewritten for the destination.
- Implemented ZIP packaging and a `manage_options` admin download action protected by a nonce. The React admin form validates the destination, prevents duplicate submissions, downloads the ZIP, and presents allowlisted actionable errors. The build service remains independent of the admin and ZIP adapters.
- Admin styles are authored in `src/admin/style.scss` and compiled to CSS by `@wordpress/scripts` for enqueueing.
- The fixture uses WordPress's bundled Twenty Twenty-Five theme and the default posts homepage. `npm run env:fixture` activates the theme, restores posts-front-page mode, seeds the complete Hello world! content from a direct file (retaining the starter paragraph and adding one local SVG), and removes only the previously seeded Staticberg homepage if present.
- Fixture content uses one complete Gutenberg HTML file per post/page under `fixtures/posts/` and `fixtures/pages/`. Filenames identify targets; fixture-owned pages are tracked in local post meta so reruns update them without overwriting unrelated pages. Twenty Twenty-Five's templates remain in the installed theme rather than being copied into the fixture.
- Manual acceptance verified with the running WordPress 7.1/PHP 8.4 wp-env fixture: the admin action returned a ZIP containing `index.html`, the fixture SVG, Twenty Twenty-Five styles/fonts, and local WordPress CSS/JS. The extracted output served over plain HTTP at `/` and `/my-project/`; page, stylesheet, font, and image requests returned 200 while the WordPress web container was stopped, and the page contained no authoring-server URL. The web container was restarted afterward; its database was left intact.
- Automated checks: PHP lint, PHPCS, and PHPUnit pass. PHPUnit covers route planning, asset/reference extraction, URL rewriting, sitemap processing, renderer errors, and admin diagnostics. The wp-env export integration test exercises root and project-prefix builds, optional-feed 404 handling, response-size limits, and generated output.
- Deliberate limit: compatibility is proven only against the default Twenty Twenty-Five posts homepage with the fixture image appended to its starter post. This is not a claim of arbitrary block-theme support; custom/dynamic assets and backend-dependent behavior still require explicit detection/diagnostics before broad compatibility is advertised.

### Known gaps to address before broad Milestone 1 compatibility claims

- The renderer's `local` + localhost heuristic selects wp-env's Docker `wordpress` alias. Other local WordPress environments may also use `WP_ENVIRONMENT_TYPE=local`; those environments should pass an explicit reachable request URL until wp-env detection is made more specific.
- Renderer and asset requests disable redirects. Canonical redirects can therefore fail a build; any redirect support must validate the destination to avoid following local asset requests to unrelated hosts.
- JavaScript is not parsed for arbitrary runtime-generated dependencies, and not every URL-bearing HTML/XML context is supported. Runtime-generated assets and backend-dependent features may still depend on WordPress.
- Source-set parsing is deliberately conservative around data URLs: the rewriter preserves such an entire `srcset`, while the collector skips collecting candidates from any source-set attribute containing a data URL. A complete parser is needed to preserve and rewrite mixed data/local candidates correctly.
- The wp-env integration test does not replace broader compatibility testing across themes, plugins, custom permalink configurations, or unusual asset formats. Admin capability/nonce/download behavior and ZIP integrity also warrant dedicated automated coverage.
- Cleanup traversal is duplicated between the admin adapter and build service.

## 16. Milestone 1 implementation record

### Implementation record

- Added `wp staticberg build` as a WP-CLI adapter over the shared build service. It accepts a destination URL and new output directory, optionally an explicit reachable renderer endpoint, and reports build failures through WP-CLI. The admin ZIP adapter and CLI share the same build service.
- Added category/tag archive discovery, including nested categories, empty terms rendered successfully by WordPress, and in-range pagination for the posts homepage/posts page and term archives. Query-style page/post/category/tag routes map to static paths. Unsupported search, preview, author/date, admin/REST, custom route, independent Query Loop pagination, and multipage-content links/features produce manifest diagnostics.
- Added theme-rendered `404.html`; core feed and sitemap filtering/rewriting so indexes and entries reference only exported public routes, with authoring origins removed and unavailable optional endpoints reported. Builds create output directories exclusively, clean partial output on required-route failures, write route/asset manifests, and ZIP package completed output.
- Expanded wp-env integration coverage around root and project-prefix builds, homepage/configured-posts-page and archive pagination, bounds and rewritten links, nested/populated/empty archives, draft/password exclusions, optional feed/sitemap absence, XML validity and route filtering, diagnostics, 404, manifest consistency, ZIP contents, output collisions and failure cleanup, and pretty/query-style routes. Permalink mapping is checked against WordPress builders for static-front, date, `index.php`, post-ID, and plain structures; CLI invocation is tested. PHPUnit covers route mapping, feed/RDF filtering, XML sitemap filtering, and URL rewriting.
- Review follow-up: independent-pagination warnings now target block-specific `query-*-page` parameters instead of every Query Loop pagination wrapper; unexported post links are removed and diagnosed; author, custom taxonomy, and custom post-type rewrite bases include configured permalink fronts; nonpositive posts-per-page values do not create pagination routes; category/tag discovery uses bounded term batches while retaining empty archives; the 404 probe uses a unique slug. Plain-permalink shortlinks to a configured front page map to the homepage. HTML link diagnostics are isolated in `RouteLinkDiagnostics`, and route-path aggregation is centralized in `BuildService`. Warning codes and CLI strings are documented/extracted in the POT. Integration compares the normalized contents of the admin-equivalent service ZIP with a CLI build.
- Validation on WordPress 7.1/PHP 8.4 wp-env: `composer lint`, `composer cs`, `composer test` (44 tests, 101 assertions), and `tests/export-integration.php` passed. A CLI build's manifest-listed routes/assets existed; generated XML parsed and contained no tested private fixture strings or authoring origins. With the WordPress web container stopped, static HTTP checks returned 200 for home, post, category, 404, feed, sitemap, and a local theme stylesheet; the container was restarted afterward. Root and project-prefix rewriting are integration-tested; the offline HTTP smoke check used the project-prefix build's output at its package root.
- Known gaps: arbitrary themes/plugins and dynamic JavaScript dependencies remain unsupported; redirects are not followed; `srcset` values mixing data and local URLs are conservatively left unrevised; broader theme/plugin and permalink compatibility is not established. The integration test exercises the shared admin build/package path, but does not send an authenticated HTTP request through the admin download action. This is not a general WordPress compatibility guarantee.

## 17. Milestone 2 implementation record

### Implementation record

- Began the portable-source contract with `.staticberg/site.json` format version 1 validation and a documented fixture under `fixtures/source/`. The validator requires site identity settings and one supported theme declaration, and rejects unknown keys to prevent silent data loss. Dependency lock generation and full source export/entity support are not implemented yet.
- Added `schemas/site.schema.json` (JSON Schema 2020-12) for the current version-1 site configuration. The strict schema and runtime validator cover a stable source UUID in `site.source_id`, title/language/timezone, and mutually exclusive theme WordPress.org slug, repository/reference/subdirectory, or source-root-relative theme path; a test checks key alignment and validates the fixture through the runtime validator. Future source-format sections must be added to both together.
- Added a site-local UUID mapper for published WordPress posts/pages, including stable repeated lookup, reverse lookup, and collision rejection; added a wp-env integration script as `npm run test:source`.
- Expanded the theme dependency declaration to allow a checked-in theme directory path relative to the source root, mutually exclusive with the WordPress.org slug and Git repository forms. Path validation rejects absolute paths, traversal segments, and backslashes.
- Added source-directory preflight: it reads and validates `.staticberg/site.json`, resolves a local theme only through in-root non-symlink directories, rejects symlinks/special files inside that theme, and requires a block theme's `style.css` and `templates/index.html`.
- Added `PortableContentDocument` using Symfony YAML to parse and serialize post/page frontmatter while preserving Gutenberg body markup verbatim. The initial contract supports stable UUIDs, title/slug, RFC 3339 dates, published status, and allowlisted optional metadata; unknown fields and non-published statuses fail validation. Added a page fixture and round-trip/invalid-input tests.
- Added `PortableSourceReader` to assemble a deterministic source snapshot from `content/posts/*.html` and `content/pages/*.html`. It rejects unknown collections, symlinks, non-HTML entries, filenames that disagree with frontmatter slugs, and duplicate portable IDs before any WordPress writes.
- Added `PortableSourceWriter` to validate snapshots, stage config/content/theme files in a private sibling directory, re-read the staged result, then publish it by same-filesystem rename. Duplicate IDs/slugs are rejected before output creation, and failures clean up staging.
- Added `PortableSourceArchive` for source ZIP creation from normalized source data and extraction through manual path-safe streaming, never `ZipArchive::extractTo()`. It rejects traversal, absolute/backslash paths, duplicate/case-colliding entries, symlinks/special files, unsupported paths, archives over 25,000 entries, entries over 100 MiB, or total expanded data over 512 MiB. Added wp-env round-trip and malicious traversal/symlink integration checks.
- Added a strict `taxonomies.json` schema and `PortableEntityDocument` format for stable category/tag IDs, safe slugs, descriptions, and category parent references with cycle detection. The source reader/writer and ZIP allowlist preserve and validate this optional file; content `termIds` must resolve to a listed taxonomy. The fixture demonstrates category/tag IDs in content metadata.
- Added `dependencies.lock.json` schema/runtime validation for exact WordPress, PHP, Staticberg, build-environment, theme, and plugin versions. Source directory/ZIP readers and writers preserve the lock deterministically and reject ranges, duplicates, unknown fields, and malformed commits. `wp staticberg source resolve --source=... --build-environment=...` prints a lock from the current exact WordPress/PHP/Staticberg versions and active dependencies; Git theme refs resolve through GitHub's API to a full commit SHA. The separate, confirmed `wp staticberg source install` installs missing locked WordPress.org packages and GitHub themes only after exact core/toolchain checks; it never replaces or activates packages, and source-local themes are not installed. GitHub theme archives are pinned to the lock SHA, reject unsafe paths/symlinks/oversized archives, honor the declared subdirectory, and must match the locked theme slug/version. Newly created package directories are rolled back if a later install in the same command fails; imports remain non-installing.
- Added an explicit source representation and strict reader/writer/archive validation for global-style JSON, customized block template/template-part markup, and a versioned navigation manifest under `.staticberg/`. Imports and exports three-way synchronize global styles and templates/template parts only when their declared theme is already active; uninstalled themes are never installed, and divergent local edits conflict. Export does not implicitly adopt unlinked Site Editor customizations. Imported template parts use WordPress's `uncategorized` area because the current portable part record has no area field.
- Added a strict navigation menu record (`id`, `slug`, `title`, and block `content`) and three-way import/export synchronization with rollback using WordPress `wp_navigation` posts. Source-linked menu edits export; unlinked local navigation is not automatically adopted.
- Navigation-link block `id` attributes for source pages now use `staticberg-content://<UUID>` in source and resolve to local WordPress page IDs on import; unknown portable page IDs are rejected.
- Added validated portable media entity metadata (`id`, safe `public/`-relative path, alt text, caption, and description), featured-media reference checks, and source directory/ZIP preservation of regular public files. Symlinks and special files remain rejected.
- Added `PortableMediaImporter` to copy validated public media into WordPress uploads, create attachments with portable metadata and stable media-ID mappings, and three-way merge changed file bytes and alt/caption/description only when local state is unchanged or converged with source. Existing attachment changes are backed up and restored on failed-import rollback. Import/export resolves featured-image references through stable IDs and includes the reference in content baselines. Export copies locally modified bytes for already-mapped media into the new source output and rejects divergent source/local byte edits. `staticberg-media://<UUID>` tokens round-trip references in content markup through mapped attachment URLs, including registered image-size URLs; URL matching also discovers attachment assets referenced from CSS declarations and script strings. Newly uploaded referenced attachments, pattern-only media, and selected site identity media receive stable source IDs and are included in the exported public tree; unrelated unreferenced uploads are not adopted. Local font files and other upload-backed files referenced in portable theme customizations are copied to `public/design/`, represented by `staticberg-public://fonts/<path>` or `staticberg-public://uploads/<path>`, and restored into the target workspace on import with conflict checks and import rollback. Theme-bundled files remain part of the theme dependency and are not duplicated.
- Added a stable UUID v4 `site.source_id` to the strict schema, runtime validation, fixture, and tests so source identity remains independent of WordPress IDs, site title/domain changes, and Git branches.
- Expanded the `site.json` contract with an allowlisted tagline and routing/pagination settings (`permalinkStructure`, `showOnFront`, portable front/posts page IDs, and `postsPerPage`). `PortableSiteSettingsSync` three-way imports/exports those settings with core title, language, and timezone; front-page selection uses `page_on_front`, page selections resolve through stable page UUIDs, and settings writes participate in import rollback.
- Added `PortableSourceImporter` for the currently supported post/page fields. It preflights all records and unrelated slug collisions, links the workspace to one source UUID, creates or updates by stable ID, keeps per-record baselines for three-way local/incoming conflict detection, preserves local-only changes, rejects unsupported metadata references, and rolls back writes on failure. Added `wp staticberg source import` for source directories and safe source ZIPs.
- Added portable page-parent UUID and active-theme page-template synchronization. Parent references are validated against the complete source page set, parent cycles are rejected, and WordPress relationships are applied after page IDs are mapped only for source-applied records and fields present in source; both fields participate in import/export baselines and never serialize database IDs.
- Added explicit portable author UUID mappings to existing WordPress users with `wp staticberg source author-map --author=<uuid> --user=<id>`. Source import/export resolves and baselines one mapped author per content record; imports never create users or infer mappings, and WordPress's single-author limit is validated.
- Added `PortableTermMapper` and `PortableTaxonomyImporter` for stable category/tag UUID mappings, slug-collision preflight, parent-first category creation, content term assignment, three-way term baselines, and rollback with the associated content import. Export now includes assigned terms and category ancestors, serializes their stable IDs, and merges local term edits without overwriting divergent source edits.
- Added `PortableSourceExporter` to merge managed workspace edits into a new validated source directory with a three-way comparison against source/import baselines. Existing unlinked content is excluded; `wp staticberg source adopt --ids=...` explicitly adopts published posts/pages, while newly published posts/pages in a linked workspace receive stable IDs automatically. Export preserves untracked source records and never edits the checkout in place.
- Export normalizes absolute URLs belonging to the current WordPress home/site origins into relative URLs in content and navigation block markup, preventing the workspace's authoring host from becoming part of exported source. External URLs remain unchanged.
- Added `wp staticberg source export --source=... --output=...` for new source directories or ZIP archives. `wp staticberg source exclude/include --ids=...` provides explicit per-record export control without title conventions. Reimport recognizes converged exported content and establishes baselines without duplicating or overwriting it.
- Added `wp staticberg source remove --source=... --ids=... --yes` for explicit permanent removal of source-absent managed WordPress records. It preflights source identity, absence, stable mappings, unchanged import baselines, and homepage/posts-page references before deleting; unrelated or locally edited records are refused.
- Added the opt-in `wp staticberg source import --replace --yes` operation for intentional replacement of locally divergent records that already have stable source mappings. The normal import remains conflict-rejecting; replacement never matches by slug or touches unrelated records, and existing transaction rollback still restores prior records on failure.
- Added capability- and nonce-protected admin source ZIP import/download actions. Imported validated snapshots are retained outside the document root (override with `STATICBERG_PRIVATE_DIR`) and source download automatically merges against that snapshot. When no source identity is linked, the first download bootstraps supported published posts/pages, site settings, and a source-local active block theme when it contains the required files; generated content is re-imported to establish merge baselines.
- Added shared `PortableSourceStorage` for admin and CLI. CLI `source import` and `source export` default to the retained active snapshot when `--source` is omitted; explicit CLI imports refresh the retained snapshot, and an explicit `--source` continues to override it.
- Follow-up review fixes: explicit CLI import now treats snapshot refresh as best-effort after the successful workspace import; admin import validates/stores before linking; successful default CLI and admin exports refresh the retained snapshot. Storage permission hardening is best-effort on hosts without `chmod`. Media import preserves local-only byte/metadata edits, regenerates image metadata on byte updates, and restores attachment MIME/metadata during rollback. Export no longer lets referenced-local byte overrides defeat source-side media edits and now exports local metadata changes with three-way conflict checks.
- Further review fixes: `source remove` defaults to the retained source, removes selected IDs there, and refreshes storage; retained snapshot rotations are serialized with an exclusive lock. Workspace-only unadopted pattern references now cause template/navigation changes to be skipped rather than failing import/export. Bootstrap uses WordPress's effective locale and the admin explains/asks confirmation before its first export links and adopts supported content. Page relationship imports clear omitted parent/template values. Media rollback bytes use a temporary-file backup instead of an in-memory copy. Integration coverage now exercises snapshot publication/rotation and media byte/metadata three-way behavior.
- Added admin UI source ZIP upload/download controls and translated status/error messaging. Bootstrap does not claim to preserve arbitrary unsupported WordPress data or package themes that are not supported source-local block themes.
- Admin source import is disabled in linked workspaces, with matching server-side rejection, until a safe source-switch workflow is implemented. Importing a different source into an already linked workspace is intentionally not supported in this milestone.
- Review follow-up coverage: `tests/source-import-integration.php` checks default CLI import/export from the retained snapshot, concurrent snapshot publication via independent workers, media byte/MIME/metadata rollback, and successful French locale synchronization. `npm run test:source-import` installs the French core language pack before running so locale coverage is not skipped. Media rollback and concurrency checks live in focused helper files; fixture cleanup uses explicit post/term ownership metadata, and test slugs are unique. `npm run test:admin-source-http` sends authenticated HTTP uploads/downloads through admin-post and verifies the returned ZIP; its temporary private directory and cleanup endpoint are isolated and removed after the request. Source child pages without a portable parent are documented as flattening in `README.md`. Validation completed: source-import and admin HTTP integrations, PHPCS in wp-env, PHP lint, TypeScript check, all 7 admin unit tests, and PHPUnit in the wp-env PHP 8.4 container (112 tests, 201 assertions) passed. Host PHP lacks `dom` and `xmlwriter`, so run PHP validation through wp-env.
- Validation for source storage/admin/CLI integration: `composer lint`, PHPCS, PHPUnit (112 tests, 201 assertions), `npm run test:admin` (6 tests), `npm run check:types`, and `npm run test:source-import` passed. Admin ZIP upload/download was not exercised through a logged-in browser request.
- Development workflow follow-up: added `npm run dev` to build once, then run the admin asset watcher and installable-plugin watcher together. The package watcher skips redundant admin builds in this mode and debounces source changes; `npm run watch` and `npm run start:admin` remain available individually. Node syntax/format checks and watcher startup/shutdown smoke check passed; full package build could not run because host PHP lacks DOM and ZIP extensions.
- Dev startup resilience: if the initial Composer/package build fails for missing host extensions, `npm run dev` now warns and still starts both watchers. The installable package will rebuild after the next source change once PHP DOM/ZIP support is available.
- Content format cleanup: post/page slugs now derive from filenames and publication status is implied as `published`; both redundant fields are omitted from frontmatter and rejected if supplied. Internal records still carry the derived slug/status for existing import/export behavior.
- Media metadata now uses adjacent `<asset>.asset.json` sidecars; `.staticberg/taxonomies.json` stores taxonomy records only. Reader/writer, ZIP round-trip, schemas, and tests preserve sidecar metadata while deriving each asset path from its neighbor filename.
- Admin source ZIP export now creates an exact dependency lock from the active theme/plugins when one is absent. Admin ZIP import explicitly confirms, installs missing locked WordPress.org plugins and supported themes, activates them, then imports; CLI import retains a safe default and opts in with `--setup-dependencies --build-environment=<id> --yes`. UI dependency setup verifies WordPress/PHP/Staticberg versions but cannot independently compare the build-environment label; only WordPress.org plugins are installable, and failed setup/import may leave installed packages or activation side effects in place.
- Validation for dependency setup: `composer lint`, PHPCS, TypeScript checks, admin JS tests (7), PHPUnit (115 tests, 209 assertions), authenticated admin source HTTP, source archive, and source import integrations passed. The admin HTTP fixture includes a dependency lock and exercises the confirmed install/activation path; source-import integration verifies automatic lock generation for admin-style exports.
- Expanded wp-env integration coverage to import 13 categorized posts plus pages, exercising archive-sized source collections and pagination settings, then verify normalized export→import→export equivalence keyed by portable IDs. The fixture's explicit exclusion/re-inclusion check runs after equivalence so the expected snapshot is unchanged.
- Known gaps: CLI behavior is covered through the command adapter methods but not through a separate WP-CLI process invocation. Design assets not referenced by supported portable theme customizations or managed content are not discovered or adopted; arbitrary unreferenced Font Library state is not exported.
- Review follow-up: fixed destructive page-relationship writes, rollback restoration of raw page parents and `_wp_page_template` metadata, source re-addition of cleared term/featured-media references, pattern-reference normalization for template/navigation conflict hashes, locale option persistence and destructive-command `--yes` handling. Removed the unused attachment-reference method, centralized post rollback snapshot capture and portable content hashing/reference mapping, and extracted the relationship-rollback regression check into a focused helper. Exported child pages omit unavailable parent UUIDs. Media references are resolved by direct URL-to-attachment lookups, with the full generated-size index built lazily only when local upload URLs cannot be resolved; pattern-only and selected logo/icon media are exported. Navigation links use parsed Gutenberg blocks; URL normalization respects subdirectory boundaries and www/protocol-relative aliases. Unicode media paths are accepted and collision-checked with Unicode-aware normalization when available. Integration cleanup deletes only fixture-linked patterns (without re-running import preflight on patterns intentionally removed from source) and flushes restored rewrite rules so subsequent build checks use the original routes.
- Validation: `composer lint`, PHP_CodeSniffer, and PHPUnit passed (112 tests, 201 assertions). Source-ID, source-archive, source-import/export, and static export wp-env integrations passed directly in the existing WP-CLI container. Source-import coverage includes normalized export→import→re-export equivalence over 13 categorized posts plus pages, media byte/alt-text updates, pattern-only media export, non-English locale persistence/rejection when the locale pack is unavailable, URL normalization boundaries, cleared terms/featured image, local-only page relationships, and rollback after a forced post-relationship failure. It also builds the reconstructed site and verifies routes, category page-2 pagination, feed, and sitemap. Static export integration verifies built files and archive/feed/sitemap routes for root and project destinations. The build fixture temporarily disables thumbnail-generating use of its arbitrary `.png` bytes and restores test content, settings, and rewrite rules afterward.
