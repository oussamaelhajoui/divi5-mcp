#!/bin/sh
# Publishes the current version: builds the zip and the release file, pushes the branch and a tag, and creates a
# GitHub release with both files attached. Installed sites then see the update under Plugins.
# Needs: gh (signed in) and push access to the repository. Before running: raise the version in divi5-mcp.php
# (header and DIVI5_MCP_VERSION), in readme.md (Stable tag and a changelog entry) and in CHANGELOG.md, and commit.
# Usage:  ./scripts/sh/release.sh [--repo OWNER/REPO]
. "$(dirname "$0")/lib.sh"
REPO="oussamaelhajoui/divi5-mcp"
while [ $# -gt 0 ]; do
  case "$1" in
    --repo) shift; REPO="$1" ;;
    *) echo "unknown option: $1" >&2; exit 2 ;;
  esac
  shift
done
cd "$ROOT" || exit 1

if [ -n "$(git status --porcelain)" ]; then echo 'There are uncommitted changes: commit them first.' >&2; exit 1; fi

sh "$ROOT/scripts/sh/build.sh" --base-url "https://github.com/$REPO/releases/latest/download" || exit 1

VERSION="$(plugin_version)"
TAG="v$VERSION"
if [ -n "$(git tag --list "$TAG")" ]; then echo "Tag $TAG already exists: raise the version first." >&2; exit 1; fi

git push -u origin HEAD || exit 1
git tag "$TAG" || exit 1
git push origin "$TAG" || exit 1

# The notes of this version, taken from the release file.
NOTES="$ROOT/build/release-notes.txt"
docker run --rm -v "$(host_path "$ROOT"):/app" -w /app php:7.4-cli php -r 'echo json_decode(file_get_contents("build/divi5-mcp.json"), true)["changelog"];' > "$NOTES" || exit 1
gh release create "$TAG" "$ROOT/build/divi5-mcp.zip" "$ROOT/build/divi5-mcp.json" --repo "$REPO" --title "Divi 5 MCP $VERSION" --notes-file "$NOTES" --latest \
  || { echo 'gh release create failed' >&2; exit 1; }
echo "Release $TAG is online: https://github.com/$REPO/releases/tag/$TAG"
