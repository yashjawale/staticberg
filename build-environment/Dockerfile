# syntax=docker/dockerfile:1
# Staticberg build environment: pinned PHP, WordPress, and WP-CLI plus the production plugin.
#
# The image holds no site and no database. build-environment/compose.yaml adds a disposable MariaDB service,
# mounts the source read-only, and runs entrypoint.sh, which installs WordPress and runs `wp staticberg ci-build`.
#
# Bump a version here, change STATICBERG_BUILD_ENVIRONMENT to match, and update the checksum beside it.
FROM php:8.4-cli-bookworm AS base

ARG WORDPRESS_VERSION=7.2
# SHA-1 published at https://wordpress.org/wordpress-7.2.tar.gz.sha1.
ARG WORDPRESS_SHA1=c637150bf7f49be7027514ba96cc3ff5389caf40
ARG PAGEFIND_VERSION=1.6.0
# SHA-256 digests GitHub publishes for the pagefind_extended release archives.
ARG PAGEFIND_SHA256_AMD64=20a992fd64af2ee4fbf39b99245a1135303b6813f79af7ac72a5e27247919b07
ARG PAGEFIND_SHA256_ARM64=46bc248d9b9fa361044d90d7adce4e7fb42156da5256c16da3c7ca6fbc15c9eb
ARG WP_CLI_VERSION=3.0.1
# SHA-512 published beside the WP-CLI release asset.
ARG WP_CLI_SHA512=1483f4d6e463633adf961044b8dee3d231e74a5b44351cc37705ae42d48314262bd8f026218347211fab8b515d270f678d9665b97359de90c050403c70b6b66d

# Extensions WordPress and the plugin need beyond the base image (dom and xmlreader are built in).
RUN apt-get update \
	&& apt-get install -y --no-install-recommends curl ca-certificates unzip libzip-dev libpng-dev libjpeg-dev libwebp-dev libfreetype-dev libicu-dev \
	&& docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
	&& docker-php-ext-install -j"$(nproc)" mysqli zip gd exif bcmath intl \
	&& rm -rf /var/lib/apt/lists/*

RUN printf 'memory_limit=512M\nupload_max_filesize=64M\npost_max_size=64M\n' > "$PHP_INI_DIR/conf.d/staticberg.ini"

# Indexes sites that turn search on.
RUN case "$(uname -m)" in \
		x86_64) sha="${PAGEFIND_SHA256_AMD64}" ;; \
		aarch64) sha="${PAGEFIND_SHA256_ARM64}" ;; \
		*) echo "No pinned Pagefind for $(uname -m)." >&2; exit 1 ;; \
	esac \
	&& curl -fsSL -o /tmp/pagefind.tar.gz "https://github.com/Pagefind/pagefind/releases/download/v${PAGEFIND_VERSION}/pagefind_extended-v${PAGEFIND_VERSION}-$(uname -m)-unknown-linux-musl.tar.gz" \
	&& echo "${sha}  /tmp/pagefind.tar.gz" | sha256sum -c - \
	&& tar -xzf /tmp/pagefind.tar.gz -C /usr/local/bin pagefind_extended \
	&& rm /tmp/pagefind.tar.gz

RUN curl -fsSL -o /usr/local/bin/wp "https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar" \
	&& echo "${WP_CLI_SHA512}  /usr/local/bin/wp" | sha512sum -c - \
	&& chmod +x /usr/local/bin/wp

RUN curl -fsSL -o /tmp/wordpress.tar.gz "https://downloads.wordpress.org/release/wordpress-${WORDPRESS_VERSION}.tar.gz" \
	&& echo "${WORDPRESS_SHA1}  /tmp/wordpress.tar.gz" | sha1sum -c - \
	&& mkdir -p /var/www/html \
	&& tar -xzf /tmp/wordpress.tar.gz --strip-components=1 -C /var/www/html \
	&& rm /tmp/wordpress.tar.gz \
	# Bundled themes and plugins would shadow the declared theme: WordPress 7.2 ships Twenty Twenty-Five 1.6,
	# so a source pinned to 1.5 would conflict. The declared theme is installed from the source instead.
	&& find /var/www/html/wp-content/themes -mindepth 1 -maxdepth 1 -type d -exec rm -rf {} + \
	&& find /var/www/html/wp-content/plugins -mindepth 1 -maxdepth 1 ! -name index.php -exec rm -rf {} +

FROM base AS plugin
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /plugin
# Composer's classmap is built from src/, so the classes must exist before the install.
COPY composer.json composer.lock staticberg.php uninstall.php README.md ./
COPY src/classes ./src/classes
COPY src/traits ./src/traits
COPY src/search ./src/search
COPY src/frontend ./src/frontend
COPY languages ./languages
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress \
	&& rm composer.json composer.lock

# The two stages below are used only by the pull request preview (preview/action.yml), which builds the
# "playground-plugin" target: the plugin with its dashboard and editor script, as scripts/build.mjs assembles it, to install in
# WordPress Playground. A plain build of this file does not reach them, so it never downloads Node.
# Keep the version in step with .nvmrc.
FROM node:24.18.0-bookworm-slim AS admin
WORKDIR /admin
# No browser is needed to compile the dashboard, and some development dependencies would download one.
ENV PUPPETEER_SKIP_DOWNLOAD=true PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=true
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY tsconfig.json ./
COPY src/admin ./src/admin
COPY src/editor ./src/editor
RUN npm run build:admin && npm run build:editor

FROM scratch AS playground-plugin
COPY --from=plugin /plugin /staticberg
COPY --from=admin /admin/build/admin /staticberg/assets/admin
COPY --from=admin /admin/build/editor /staticberg/assets/editor
COPY examples/github-pages /staticberg/examples/github-pages

FROM base
LABEL org.opencontainers.image.title="Staticberg build environment"

# Identifies this image in ci-build diagnostics; keep it in step with the versions above.
ENV STATICBERG_BUILD_ENVIRONMENT=docker/php8.4-wp7.2-wpcli3.0.1-pagefind1.6.0 \
	STATICBERG_PAGEFIND=/usr/local/bin/pagefind_extended \
	HOME=/workspace \
	WP_CLI_CACHE_DIR=/workspace/.wp-cli-cache

COPY --from=plugin /plugin /var/www/html/wp-content/plugins/staticberg
COPY build-environment/entrypoint.sh /usr/local/bin/staticberg-build
COPY build-environment/router.php /usr/local/share/staticberg/router.php

# The container runs as the host user's uid (see compose.yaml) so the mounted output stays owned by them.
# That uid has no account here, so WordPress and the scratch directory are writable by any user.
RUN chmod +x /usr/local/bin/staticberg-build \
	&& mkdir -p /workspace \
	&& chmod -R a+rwX /var/www/html /workspace

WORKDIR /var/www/html
ENTRYPOINT ["staticberg-build"]
