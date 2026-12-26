#!/usr/bin/env bash
# Builds a Staticberg source into a new site directory using the Docker build environment.
#
# Usage: build-environment/build.sh <source-dir> <empty-output-dir> [<public-site-url>]
#
# The site is built for the "destination" in the source's .staticberg/site.json. A public site URL given here
# overrides it.
#
# Each run gets its own database: the Compose services are removed afterwards, so a second build never sees the first.
set -euo pipefail

{ [ "$#" -eq 2 ] || [ "$#" -eq 3 ]; } || { echo "Usage: $0 <source-dir> <empty-output-dir> [<public-site-url>]" >&2; exit 2; }

STATICBERG_SOURCE="$(realpath "$1")"
STATICBERG_OUTPUT="$(realpath "$2")"
# Empty means: use the address the source records.
STATICBERG_DESTINATION="${3:-}"
# The container writes the output as the caller, so the files stay theirs.
STATICBERG_UID="$(id -u)"
STATICBERG_GID="$(id -g)"
export STATICBERG_SOURCE STATICBERG_OUTPUT STATICBERG_DESTINATION STATICBERG_UID STATICBERG_GID

compose=(docker compose -f "$(dirname "${BASH_SOURCE[0]}")/compose.yaml")
trap '"${compose[@]}" down >/dev/null 2>&1' EXIT

"${compose[@]}" run --rm --build build
