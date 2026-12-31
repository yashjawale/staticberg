# Project guidance

- Use WordPress internationalization for all user-facing text. In PHP, use WordPress translation functions with the `staticberg` text domain. In JavaScript/TypeScript, import translation functions from `@wordpress/i18n` and provide the `staticberg` text domain; use `_x` or `_n` when context or pluralization is needed.
- Every lint-rule suppression (including `phpcs:ignore`, `eslint-disable`, and TypeScript suppression directives) must include its concise justification on the same comment line. Do not rely on nearby comments to explain a suppression, and avoid broad suppressions when a specific rule can be named.
- Add concise comments for non-obvious control flow, implementation choices, and rationale so developers can follow the plugin's behavior. Avoid narrating obvious code or over-commenting; add comments as part of the implementation rather than as a separate afterthought.
- When implementing or completing milestone scope, update the corresponding implementation record in `PLAN.md` with what actually shipped, validation performed, and material known gaps. Keep the record concise and do not describe planned behavior as implemented.

# Coding standards and contribution rules

These rules apply from milestone 0. Add the corresponding tooling as part of scaffolding; this section does not mean those tools already exist.

### PHP and WordPress conventions

- Follow WordPress Coding Standards, enforced with PHP_CodeSniffer and `wp-coding-standards/wpcs` through a committed `phpcs.xml.dist`. Use the `WordPress` ruleset; document narrowly scoped exceptions rather than disabling checks project-wide.
- Use the `Staticberg` PHP namespace for classes in `src/classes/` and Composer classmap autoloading. Name class files `class-<lowercase-class-name>.php` and trait files `trait-<lowercase-trait-name>.php`, matching the WordPress filename sniff. Put shared traits in `src/traits/`. Keep the root `staticberg.php` plugin bootstrap small.
- Keep the entry points (`Plugin`, `Admin`, `Cli`) directly in `src/classes/`, the REST controllers and their presenter in `src/classes/rest/` (both `Staticberg`), the static-build pipeline in `src/classes/build/` (`Staticberg\Build`), and portable source in `src/classes/source/` (`Staticberg\Source`), and the block additions that apply to any page in `src/classes/blocks/` (`Staticberg`), with their front-end script and plain CSS in `src/frontend/` and editor script and SCSS in `src/editor/`. Inside those, group classes into subdirectories by area (for example `build/routes/`, `source/fonts/`) without adding sub-namespaces; mirror the split in `tests/blocks/`, `tests/build/`, and `tests/source/`.
- Use Composer's generated `vendor/autoload.php` from the plugin bootstrap. Do not implement a custom autoloader or manually require individual class files. Composer's classmap must include `src/classes/` and `src/traits/`.
- Prefix global functions, hook names, options, transients, and other shared identifiers with `staticberg_` (or `staticberg/` for deliberately namespaced hook names). Namespace classes rather than prefixing every class name.
- Use WordPress-style method/variable naming and explicit visibility. Add parameter, property, and return types where accurate; document structured array shapes and non-obvious contracts with PHPDoc. Avoid `mixed` and untyped data where a clear contract is available.
- All authored code files, classes, traits, functions, and methods must have docblock comments, including non-public methods and constructors. Use PHPDoc for PHP and JSDoc for JavaScript; add an appropriate file-header block comment to SCSS. Document purpose, parameters, return values, and thrown exceptions where applicable. Generated/vendor files and data/content files such as JSON, Markdown documents, and Gutenberg markup are exempt; never insert comments into JSON.
- Target the agreed PHP baseline. Do not add dependencies or syntax that require a newer version, or compatibility shims for older versions that are outside the support scope.
- Prefer supported WordPress APIs over direct database access or private core internals. Use prepared queries if a documented need for custom SQL arises.
- Keep business logic out of hook callbacks, admin views, and CLI commands. Those adapters validate input, call shared services, and present results.
- Use plain classes by default. The shared `Singleton` trait is for services that register hooks once and for stateless services shared across the plugin; keep per-operation state out of them.
- Avoid a custom dependency-injection framework or elaborate abstractions without a demonstrated need. Keep collaborating services and their contracts explicit and testable.

### Security, errors, and user-facing behavior

- Validate and normalize input at boundaries; escape output at the point of use and for the correct HTML/URL/attribute context. Do not blindly sanitize Gutenberg markup in a way that corrupts content; respect WordPress's content permissions and rendering rules.
- Check capabilities as well as nonces on state-changing admin actions. A nonce is not authorization. Apply the same permission discipline to any future REST endpoints.
- Apply the path, archive, network, dependency-trust, and public-data restrictions in sections 4 and 7 to every entry point, not just the admin UI.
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
