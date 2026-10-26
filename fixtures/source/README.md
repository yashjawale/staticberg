# Portable source fixture

This is the initial Milestone 2 source-format fixture. It demonstrates the versioned configuration contract in [`schemas/site.schema.json`](../../schemas/site.schema.json); it is not yet a complete export/import fixture.

`.staticberg/site.json` declares the format version, public site settings, and a theme dependency. A theme can be requested by a WordPress.org directory slug or by a Git repository and ref; these forms are mutually exclusive. A directory slug does not trigger automatic installation. Dependency resolution must record an exact version/commit in the lock file before a source package is considered reproducible. Do not put WordPress database IDs, authoring URLs, secrets, or generated HTML in this source tree.

The current validator accepts only `formatVersion: 1`, requires a site title, language, timezone, and HTTP(S) theme repository plus a requested reference, and rejects unknown fields rather than silently discarding them. Content, entities, media, dependency locking, and import/export behavior are added in subsequent Milestone 2 slices.
