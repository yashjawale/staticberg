# WordPress fixture files

Fixture data lives in ordinary files under `fixtures/`; adding content does not require changing the setup runner.

- `posts/<post-slug>.html` is the complete Gutenberg content for that post. Existing posts keep their WordPress title but their content is set from this file; missing posts are created with a title inferred from the first H1 or filename.
- `pages/<page-slug>.html` is the complete Gutenberg content for a published page. Its first H1 supplies the page title (otherwise the filename is title-cased). Existing pages created by the fixture are updated from the file; an existing non-fixture page with the same slug is never overwritten.
- `assets/` contains local files referenced by fixture block markup.

The active block templates and template parts come directly from the installed Twenty Twenty-Five theme; they are intentionally not copied into the fixture. Add or edit one `.html` file per post or page; no append fragments, marker comments, or metadata manifests are needed.

`fixtures/source/` is a separate golden *source* fixture in the portable source format (see its README). It is what `wp staticberg import` reads and what an export of the imported site reproduces byte for byte; it is not seeded by `npm run env:fixture`.
