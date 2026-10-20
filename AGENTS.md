# Project guidance

- Use WordPress internationalization for all user-facing text. In PHP, use WordPress translation functions with the `staticberg` text domain. In JavaScript/TypeScript, import translation functions from `@wordpress/i18n` and provide the `staticberg` text domain; use `_x` or `_n` when context or pluralization is needed.
- Prefer suitable components and layout primitives from `@wordpress/ui`. Use `@wordpress/components` only when `@wordpress/ui` does not provide an appropriate component, and avoid mixing equivalent primitives from both packages.
- Every lint-rule suppression (including `phpcs:ignore`, `eslint-disable`, and TypeScript suppression directives) must include its concise justification on the same comment line. Do not rely on nearby comments to explain a suppression, and avoid broad suppressions when a specific rule can be named.
