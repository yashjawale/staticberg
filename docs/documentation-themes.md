# Themes for Markdown documentation

What a block theme can rely on when a source has [Markdown documentation](../README.md#markdown-documentation).
Any block theme renders the pages; this describes how to add a documentation layout with a sidebar. No theme
PHP, JavaScript, or plugin API is needed. [`tests/fixtures/docs-theme/`](../tests/fixtures/docs-theme/) is the
smallest theme that follows it.

## The navigation menu

Import creates one navigation menu with the slug `staticberg-docs`:

- Sections come first level, in the order of `docs.sections`, labelled by their section title.
- Pages nest below them as the folders do, ordered by `order`, then filename.
- A page's `navLabel` replaces its title as the label. `visibility: hidden` leaves out the page and everything below it.
- A page with visible pages below it is a `core/navigation-submenu`, otherwise a `core/navigation-link`.

Show it with a Navigation block that names no menu. For a sidebar that keeps the whole tree open:

```html
<!-- wp:navigation {"overlayMenu":"never","submenuVisibility":"always","showSubmenuIcon":false,"layout":{"type":"flex","orientation":"vertical"}} /-->
```

WordPress marks the current page's item with `current-menu-item` and its link with `aria-current="page"`, and the
items above it with `current-menu-ancestor`. It does not style the current page noticeably by itself, so style one
of these.

A theme file cannot ask for a menu by name. A Navigation block without a menu shows the newest one, and the
generated menu is dated so that any menu made by the site's owner is newer:

- A site with no other menu shows the documentation menu everywhere a block names none, including the header. Gutenberg pages are not in it.
- A site with its own menu keeps that as the default. Choose "Documentation" for the sidebar block in the Site Editor; export saves the choice as `navigation:staticberg-docs`.
- Every such block shows the same tree, so a header that also names no menu repeats the sidebar.

## The documentation template

Documentation pages are a post type of their own, `staticberg_doc`, so they are not in the site's Pages list or
Page List blocks. A theme gives them their layout with `templates/single-staticberg_doc.html`, WordPress's usual
template name for one item of a post type. Without it they use the theme's page template. No `theme.json`
declaration is needed.

A site using another theme can instead commit a customized template of that name as
`.staticberg/templates/single-staticberg_doc.html`, with its title in `.staticberg/templates.json`.

## Page content

The template must show the title (`core/post-title`), because a first `#` heading that repeats it is removed. The
content (`core/post-content`) is native blocks, so a theme styles them as it styles the same blocks anywhere else:

- `core/heading` (with `id` attributes), `core/paragraph`, `core/list` and `core/list-item`, `core/quote`,
  `core/separator`, and `core/table` in its usual `figure`.
- A GitHub alert is a `core/group` with the classes `markdown-alert` and `markdown-alert-<kind>` (`note`, `tip`,
  `important`, `warning`, or `caution`), and a `p.markdown-alert-title`. The plugin pads it and colors its start
  border and title with GitHub's colors; set `--staticberg-alert` on those classes to change one. An icon is drawn
  before the title; set `--staticberg-alert-icon` to another `url()` to change it, or `content: none` on
  `.markdown-alert-title::before` to remove it.
- `core/code`, as `pre > code`, with a `language-*` class on the `pre`: the fence's language, or `language-text` when it names none. The `pre` then
  also has the class `staticberg-code`, the copy button is `.staticberg-code__copy` (with `is-copied` or
  `is-failed` for two seconds after a click), and highlighted tokens are `span.hl-*`. The editor has no such
  spans, so set colors in `theme.json` for them to show there too.
- `core/image` for an image on its own line. An image inside a sentence, list item, or table cell stays a plain
  `img`, limited to the width of what holds it.
- `core/html` for HTML written as a block in Markdown, kept as written apart from GitHub's tag filter.

Blocks nest as the Markdown does, so code inside a list item is a `core/code` block there. Task lists have
disabled checkboxes.

## Using a theme

A source declares a theme like any other, for example a theme kept in its own GitHub repository:

```json
"theme": {
    "source": "github",
    "slug": "my-docs-theme",
    "repository": "https://github.com/owner/my-docs-theme",
    "release": "v1.0.0",
    "asset": "my-docs-theme.zip",
    "sha256": "<64-character SHA-256>"
}
```
