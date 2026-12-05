#!/bin/sh
#
# tools/test-notes.sh
#
# Copyright (c) 2026 Silicondust USA Inc.
# Released under the MIT License - see LICENSE

# Writes the release notes for a test build - ui/release_notes/<version>.md, the changes
# since the last release, one line per commit - when VERSION is a test version
# (x.y.z-rc). With a release version it does nothing (a release has its own notes).
# The notes aren't committed (see ui/release_notes/.gitignore).
#
# Used by the test builds (.github/workflows/build-image.yml), and before a local build
# so its release notes match - from the repo root:
#   sh tools/test-notes.sh && docker compose -f deploy/docker-compose.yml up -d --build
#
# Needs the release tags (git fetch --tags).
set -e
cd "$(dirname "$0")/.."

version=$(tr -d '[:space:]' < VERSION)
if ! echo "$version" | grep -Eq '^[0-9]+(\.[0-9]+){2}-rc$'; then
	echo "VERSION is $version, not a test version (x.y.z-rc) - no notes to write"
	exit 0
fi

notes="ui/release_notes/$version.md"
last=$(git tag --list 'v[0-9]*' --sort=-version:refname | grep -v -- '-' | head -n 1)
since="${last#v}"
range="${last:+$last..}HEAD"
built="\`$(git rev-parse --short HEAD)\`"
# a local build with changes not yet committed
if [ -n "$(git status --porcelain --untracked-files=no -- . ':(exclude)VERSION' ':(exclude)ui/vars.php')" ]; then
	built="$built and changes not yet committed"
fi

{
	echo "## Test build"
	echo "This is a **test build** of the next release, built from $built on $(date -u +%Y-%m-%d). It's for trying out the changes before they are released - if something isn't right, please report it in [Issues](https://github.com/Silicondust/HDHR-DVR-docker/issues)."
	echo
	echo "## Changes since ${since:-the first release}"
	git log --no-merges --format='- %s' "$range" -- . ':(exclude)VERSION' ':(exclude)tools' \
		| sed 's/[[:space:]]*$//'
} > "$notes"

echo "Wrote $notes:"
cat "$notes"
