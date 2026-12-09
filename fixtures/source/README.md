# Source format fixture (format version 1)

This directory is the golden fixture for the portable source format. Importing it into an empty site and exporting again must reproduce it byte for byte; `tests/SourceReaderTest.php` reads it, and `npm run test:source` exercises the round trip in WordPress. Do not hand-format it: change it, import, export, and commit the exported result so it stays canonical.

## Layout

| Path | Contents |
| --- | --- |
| `.staticberg/site.json` | Core settings under `site`: `title`, `tagline`, `language` (`en-US`), `timezone` (name or `+05:30` offset), `postsPerPage`, `permalinks` (`structure`, `categoryBase`, `tagBase`), `homepage` (`show` of `posts` or `page`, plus `page` and `postsPage` page paths). The required `theme` key declares the theme; see below. |
| `.staticberg/taxonomies.json` | `categories` and `tags`, each term `{slug, name, description, parent}`. Only categories have parents. Terms are sorted by slug. |
| `.staticberg/media.json` | Optional `alt`, `caption`, and `description` per media path. Omitted when no upload has metadata. |
| `content/posts/<slug>.html` | A published post. |
| `content/pages/<path>.html` | A published page; the path mirrors the hierarchy, so `docs/install.html` is the child `install` of `docs`, which also needs `docs.html`. |
| `themes/<slug>/` | Files of a `local` theme. Absent for other theme sources. |
| `public/media/<year>/<month>/<file>` | Uploads referenced by content. Only the main file is stored (for a large or sideways photo, the `-scaled` or `-rotated` copy); WordPress regenerates sizes, named after that file. |

Every JSON file has `"formatVersion": 1`. Unknown keys and unknown files under `.staticberg/` are rejected rather than ignored.

## Theme declaration

`theme` in `site.json` has one of three shapes. `slug` is always the directory the theme is installed into.

```json
{ "source": "wordpress.org", "slug": "twentytwentyfive", "version": "1.5" }
{ "source": "git", "slug": "docs", "repository": "https://github.com/owner/name", "commit": "<40-character SHA>", "subdirectory": "theme" }
{ "source": "local", "slug": "my-theme" }
```

`subdirectory` is optional. `latest`, version ranges, branches, tags, and short SHAs are rejected. A source without `theme` is rejected.

## Content files

A content file is YAML frontmatter followed by the exact Gutenberg markup:

```
---
title: 'Welcome'
date: '2026-10-18T10:00:00Z'      # UTC, quoted
excerpt: 'Optional.'
categories: [news, world]         # posts only; slugs from taxonomies.json
tags: [php]                       # posts only
featuredImage: public/media/2026/10/photo.png
template: ''                      # pages only, optional
menuOrder: 0                      # optional
---

<!-- wp:paragraph -->…
```

The slug comes from the filename, never from a database ID. Block markup is kept as text, not parsed and re-serialized, so quotes, backslashes, and escaped attributes survive unchanged.

## Portable references

- Media in content is written as `public/media/<path>` in URLs, in a block's `"id"` attribute, and in `wp-image-<id>` classes; import turns them back into the new site's upload URLs and IDs.
- Links to the site itself are root-relative (`/about/`), so the authoring URL does not matter.

## What this fixture covers

Nested pages with the same slug under different parents (`docs/install`, `guides/install`); a front page and posts page; a category hierarchy with a custom category base and an HTML-entity description; non-ASCII slugs (`日本語`); a post with escaped block attributes, quotes, and backslashes; a cover block, images, and a featured image that use a media file; and a WordPress.org theme declaration. The other two theme sources are exercised by `npm run test:theme`.
