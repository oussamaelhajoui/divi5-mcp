#!/bin/sh
# Shared helpers of the shell scripts (macOS, Linux, Git Bash on Windows). Source it; do not run it.
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
export MSYS_NO_PATHCONV=1   # Git Bash on Windows must not rewrite /app-style paths

# A path as Docker wants it for a volume: unchanged on macOS and Linux, a Windows path under Git Bash.
host_path() {
  if command -v cygpath >/dev/null 2>&1; then cygpath -w "$1"; else printf '%s' "$1"; fi
}

# sha256 of a file, lower case, digest only.
sha256_of() {
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | cut -d' ' -f1
  else shasum -a 256 "$1" | cut -d' ' -f1
  fi
}

# make_zip <zip file> <folder that holds divi5-mcp/>: a real zip with forward slashes.
make_zip() {
  rm -f "$1"
  if command -v zip >/dev/null 2>&1; then
    (cd "$2" && zip -r -q -X "$(host_path "$1")" divi5-mcp)
  elif tar --version 2>/dev/null | grep -qi bsdtar; then
    tar -a -c -f "$1" -C "$2" divi5-mcp
  elif [ -x /c/Windows/System32/tar.exe ]; then
    /c/Windows/System32/tar.exe -a -c -f "$(host_path "$1")" -C "$(host_path "$2")" divi5-mcp
  else
    echo 'No zip tool found: install "zip" (or bsdtar).' >&2
    return 1
  fi
}

# The version in the plugin header.
plugin_version() {
  sed -n 's/^ \* Version:[[:space:]]*\([0-9.]*\).*$/\1/p' "$ROOT/divi5-mcp/divi5-mcp.php" | head -n 1
}
