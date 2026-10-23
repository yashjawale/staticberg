# Project guidance

- Use WordPress internationalization for all user-facing text. In PHP, use WordPress translation functions with the `staticberg` text domain. In JavaScript/TypeScript, import translation functions from `@wordpress/i18n` and provide the `staticberg` text domain; use `_x` or `_n` when context or pluralization is needed.
- Every lint-rule suppression (including `phpcs:ignore`, `eslint-disable`, and TypeScript suppression directives) must include its concise justification on the same comment line. Do not rely on nearby comments to explain a suppression, and avoid broad suppressions when a specific rule can be named.
- Add concise comments for non-obvious control flow, implementation choices, and rationale so developers can follow the plugin's behavior. Avoid narrating obvious code or over-commenting; add comments as part of the implementation rather than as a separate afterthought.
- When implementing or completing milestone scope, update the corresponding implementation record in `PLAN.md` with what actually shipped, validation performed, and material known gaps. Keep the record concise and do not describe planned behavior as implemented.
