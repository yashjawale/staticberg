# Source format fixture (format version 1)

This directory is the golden fixture for the portable source format. Importing it into an empty site and exporting again must reproduce it byte for byte; `tests/SourceReaderTest.php` reads it, and `npm run test:source` exercises the round trip in WordPress. Do not hand-format it: change it, import, export, and commit the exported result so it stays canonical.

## Layout

| Path | Contents |
| --- | --- |
| `.staticberg/site.json` | Core settings under `site`: `title`, `tagline`, `language` (`en-US`), `timezone` (name or `+05:30` offset), `postsPerPage`, `permalinks` (`structure`, `categoryBase`, `tagBase`), `homepage` (`show` of `posts` or `page`, plus `page` and `postsPage` page paths), and the media paths of the site `logo` and site `icon`. The required `theme` key declares the theme and the optional `plugins` key the plugins; see below. The optional `destination` key is the public address the site is published at, an `http` or `https` URL with any project path (`"https://owner.github.io/project/"`) and no credentials, query, or fragment; export always writes the address saved in Staticberg's settings (or the one given to `wp staticberg export --destination`), import saves it again, and `ci-build` and the GitHub Pages action build for it unless a `--destination` or `destination` input overrides it. A hand-written source may leave it out, but then every build must be given one. The optional `docs` key lists Markdown documentation sections, shown in [`../docs-source/`](../docs-source/) and described in the main [README](../../README.md#markdown-documentation). |
| `.staticberg/taxonomies.json` | `categories`, `tags`, and `taxonomies` (the terms of public custom taxonomies, by taxonomy name), each term `{slug, name, description, parent}`. Tags have no parents. Terms are sorted by slug. |
| `.staticberg/media.json` | Optional `alt`, `caption`, and `description` per media path. Omitted when no upload has metadata. |
| `content/posts/<slug>.html` | A published post. |
| `content/pages/<path>.html` | A published page; the path mirrors the hierarchy, so `docs/install.html` is the child `install` of `docs`, which also needs `docs.html`. |
| `content/types/<post type>/<path>.html` | A published item of a public custom post type. The path is the slug, or mirrors the hierarchy for a hierarchical type, like pages. The plugin or theme registering the type must be active to import it. |
| `.staticberg/templates.json` | Details of customized templates (`templates`) and template parts (`parts`): each `{slug, title, description, ...}`, a template with `suggestion: true` when WordPress offered it as a suggestion, a part with its `area` (`header`, `footer`, or another registered area; empty means uncategorized). Sorted by slug. |
| `.staticberg/templates/<slug>.html`, `.staticberg/parts/<slug>.html` | The block markup of a customized template or part. Slugs use lowercase letters, numbers, hyphens, and underscores. A file without an entry in `templates.json` takes its slug as title. |
| `.staticberg/global-styles.json` | The Site Editor's global styles changes, in WordPress's native `theme.json` shape (`version`, `settings`, `styles`) and only what was changed, not a copy of the theme's file. Keys are sorted. It has no `formatVersion`; a `$schema` key is accepted and dropped. |
| `.staticberg/patterns.json` | `categories` (`{slug, name, description}`) and `patterns` (`{slug, title, description, sync, categories, content}`). `sync` is `synced` or `unsynced`; a partially synced pattern is a synced one whose markup marks overridable blocks. `content` is exact block markup. |
| `.staticberg/navigation.json` | `menus`, each `{slug, title, content}` with exact block markup. |
| `.staticberg/fonts.json` | `families` of Font Library fonts, each `{slug, name, fontFamily, preview, faces}`. A face holds the settings WordPress stores for it, named as in `theme.json` (`fontFamily`, `fontStyle`, `fontWeight`, `src`, and the optional `fontDisplay`, `unicodeRange`, and similar). Each `src` is a `public/design/fonts/<file>` path or an external URL. Which fonts are active is in `.staticberg/global-styles.json`. |
| `themes/<slug>/` | Files of a `local` theme. Absent for other theme sources. |
| `public/design/fonts/<file>` | Font files of the Library fonts that are installed or active, stored as they are in WordPress's fonts directory. Only `woff2`, `woff`, `ttf`, and `otf` files are accepted. |
| `public/media/<year>/<month>/<file>` | Uploads referenced by content. Only the main file is stored (for a large or sideways photo, the `-scaled` or `-rotated` copy); WordPress regenerates sizes, named after that file. |

Every JSON file except `.staticberg/global-styles.json` has `"formatVersion": 1`. Unknown keys and unknown files under `.staticberg/` are rejected rather than ignored.

## Theme declaration

`theme` in `site.json` has one of three shapes. `slug` is always the directory the theme is installed into.

```json
{ "source": "wordpress.org", "slug": "twentytwentyfive", "version": "1.5" }
{ "source": "github", "slug": "docs", "repository": "https://github.com/owner/name", "release": "v1.2.0", "asset": "name.zip", "sha256": "<64-character SHA-256>" }
{ "source": "local", "slug": "my-theme" }
```

A `github` theme is a ZIP file attached to a release: `release` is the tag, `asset` the file's name, and `sha256` the hash of the file, all required. A file that no longer matches the hash is refused. `latest`, version ranges, and a tag in place of a WordPress.org `version` are rejected. A source without `theme` is rejected.

## Plugin declarations

`plugins` in `site.json` is an optional list, in slug order, of two shapes. `slug` is the plugin's directory under `wp-content/plugins`.

```json
{ "source": "wordpress.org", "slug": "simpletoc", "version": "7.4.4" }
{ "source": "github", "slug": "my-blocks", "repository": "https://github.com/owner/name", "release": "v1.2.0", "asset": "name.zip", "sha256": "<64-character SHA-256>" }
```

The rules are the theme's, without a `local` shape. See [Plugins](../../README.md#plugins) for what is left out. This fixture declares none; `npm run test:plugin` covers them.

## Content files

A content file is YAML frontmatter followed by the exact Gutenberg markup:

```
---
title: 'Welcome'
date: '2026-10-18T10:00:00Z'      # UTC, quoted
excerpt: 'Optional.'
categories: [news, world]         # not pages; slugs from taxonomies.json
tags: [php]                       # not pages
terms: { genre: [sci-fi] }        # optional: terms of custom taxonomies
featuredImage: public/media/2026/10/photo.png
template: ''                      # optional
menuOrder: 0                      # optional
sticky: true                      # posts only, optional: kept at the top of the posts page
format: aside                     # not pages, optional: aside, audio, chat, gallery, image, link, quote, status, or video
meta:                             # optional: registered custom fields, see below
  price: 12.5
---

<!-- wp:paragraph -->…
```

`title` is required and may be empty (`title: ''`). The slug comes from the filename, never from a database ID. Block markup is kept as text, not parsed and re-serialized, so quotes, backslashes, and escaped attributes survive unchanged.

`meta` holds the custom fields that are registered with `show_in_rest`, by name; a field registered with several values per item holds a list. Import refuses a name that is not registered (`missing_field`) and a value that does not match the registered type, so quote text that YAML would read as a number, date, or boolean. Media and own-site links in any text are written as in content, including inside JSON stored as text (footnotes), which is then written without escaped slashes. Numbers are never treated as database IDs.

## Portable references

- Media in content is written as `public/media/<path>` in URLs, in a block's `"id"` attribute, and in `wp-image-<id>` classes; import turns them back into the new site's upload URLs and IDs.
- Links to the site itself are root-relative and count from the site's home (`/about/`), so neither the authoring URL nor the folder WordPress is installed in matters. Importing into a WordPress below a path such as `/blog/` adds that folder to link attributes, CSS `url()` values, and URL block attributes, and export removes it. Quoted paths in text are left as written.
- Other entities are named, never numbered, as `kind:key`: `pattern:<slug>` and `navigation:<slug>` (a `core/block` or `core/navigation` block's `"ref"`), `page:<path>`, `post:<slug>`, `category:<slug>`, `tag:<slug>`, `type.<post type>:<path>`, `term.<taxonomy>:<slug>` (a menu link's `"id"`, and `core/page-list`'s `"parentPageID"`). Lists hold them too: each `"id"` in `core/latest-posts` `"categories"`, and in a `core/query` block's `"query"` the items of `"exclude"`, `"parents"`, `"categoryIds"`, `"tagIds"`, and the term lists of `"taxQuery"`, such as `{"taxQuery":{"include":{"category":["category:news"]}}}`. Import resolves them to the new site's IDs once everything exists. Validation rejects a reference to something that is not in source, and a plain database ID.
- Media in templates, parts, patterns, menus, and global styles uses the same `public/media/<path>` form as in content, including `"id"` next to a `"url"` in `global-styles.json`, and a gallery saved before WordPress 5.9, whose `"ids"` and each image's `data-id` list media paths. The logo and the site icon are media files too. Design images are ordinary media-library files, so they live in `public/media/`, not `public/design/`.
- Font Library font files are written as `public/design/fonts/<file>` in `.staticberg/fonts.json` (the installed families and faces) and in `.staticberg/global-styles.json` (the fonts that are active, under `settings.typography.fontFamilies.custom`); import copies them into the site's fonts directory and turns them back into URLs. A font that is hosted elsewhere keeps its URL. The two `.woff2` files here hold placeholder bytes, which is enough to test copying and building but not a usable font.

## What this fixture covers

The design: a customized single-post template and a custom `landing` page template (used by the home page), a header part with a menu and a sidebar part, a synced, an unsynced, and a partially synced pattern in a category, a menu linking to pages, a child page, a category, and a post, global styles with a palette, a background image, and an active font, a logo and site icon, and an installed Font Library family with a local file per face and an external fallback.

Nested pages with the same slug under different parents (`docs/install`, `guides/install`); a front page and posts page; a category hierarchy with a custom category base and an HTML-entity description; non-ASCII slugs (`日本語`); a post with escaped block attributes, quotes, and backslashes; a cover block, images, and a featured image that use a media file; and a WordPress.org theme declaration. The other two theme sources are exercised by `npm run test:theme`.
