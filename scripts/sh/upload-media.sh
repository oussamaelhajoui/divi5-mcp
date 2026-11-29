#!/usr/bin/env bash
# Uploads the files of a manifest to the WordPress media library through a one-time upload link (get_upload_link).
#
# Usage: upload-media.sh --upload-url URL --token TOKEN --manifest manifest.csv [--dry-run]
#        (the token may also be given in the environment variable DIVI5_UPLOAD_TOKEN, which keeps it out of the process list)
#
# Requires: bash, curl and python3 (python3 only parses the CSV, which handles quoted fields, commas, doubled quotes and a
# last row without a trailing newline; plain bash cannot parse CSV reliably).
#
# Manifest: UTF-8 CSV with the header file,filename,alt[,title][,max_width]; paths are relative to the manifest's folder or
# absolute. One line per file is printed; upload-results.csv (all fields quoted) is written next to the manifest. Stops when
# the token is rejected or no uploads remain. No credentials are stored.
#
# Security: no manifest value and no token is put on a curl command line. For every upload a curl config file is written
# (mktemp, mode 600, removed on exit) and curl is started as  curl -sS -K <file>.  Backslash and double quote in values are
# escaped for the config file; a value with a line break is refused.  --dry-run prints the config (token masked) and
# contacts nothing.
set -u

url=""; token="${DIVI5_UPLOAD_TOKEN:-}"; manifest=""; dry=0
while [ $# -gt 0 ]; do
  case "$1" in
    --upload-url|-u) url="${2:-}"; shift 2 ;;
    --token|-t) token="${2:-}"; shift 2 ;;
    --manifest|-m) manifest="${2:-}"; shift 2 ;;
    --dry-run) dry=1; shift ;;
    *) echo "unknown argument: $1" >&2; exit 2 ;;
  esac
done
usage() { echo "usage: $0 --upload-url URL --token TOKEN --manifest manifest.csv [--dry-run]" >&2; exit 2; }
[ -n "$url" ] && [ -n "$token" ] && [ -f "$manifest" ] || usage
case "$url" in http://*|https://*) ;; *) echo "the upload url must start with http:// or https://" >&2; exit 2 ;; esac
case "$url" in *[[:space:]\"\\]*) echo "the upload url must not contain spaces, quotes or backslashes" >&2; exit 2 ;; esac
case "$token" in ''|*[!0-9A-Za-z._~-]*) echo "the token has unexpected characters; use it exactly as get_upload_link returned it" >&2; exit 2 ;; esac
command -v curl >/dev/null || { echo "curl is required" >&2; exit 2; }
# python3, or python where that is Python 3 (Windows often has only "python"; its "python3" can be a stub that does nothing).
py=""
for candidate in python3 python; do
  if "$candidate" -I -c 'import sys; sys.exit(0 if sys.version_info[0] == 3 else 1)' >/dev/null 2>&1; then py="$candidate"; break; fi
done
[ -n "$py" ] || { echo "python3 is required to parse the CSV manifest" >&2; exit 2; }

folder="$(cd "$(dirname "$manifest")" && pwd)"
results="$folder/upload-results.csv"

cfg=""; parsed=""
cleanup() { [ -n "$cfg" ] && rm -f "$cfg"; [ -n "$parsed" ] && rm -f "$parsed"; }
trap cleanup EXIT
trap 'exit 130' INT TERM
umask 077
cfg="$(mktemp "${TMPDIR:-/tmp}/divi5-upload.XXXXXX")" || { echo "could not create a temporary file" >&2; exit 2; }
chmod 600 "$cfg"
parsed="$(mktemp "${TMPDIR:-/tmp}/divi5-manifest.XXXXXX")" || { echo "could not create a temporary file" >&2; exit 2; }
chmod 600 "$parsed"

# CSV -> NUL-separated records (file, filename, alt, title, max_width), five fields per row.
"$py" -I -c '
import csv, sys
with open(sys.argv[1], newline="", encoding="utf-8-sig") as fh:
    header = None
    for row in csv.reader(fh):
        if header is None:
            header = [h.strip().lower() for h in row]
            continue
        rec = dict(zip(header, row))
        out = [rec.get(k, "") or "" for k in ("file", "filename", "alt", "title", "max_width")]
        if not out[0].strip():
            continue
        sys.stdout.write("\0".join(out) + "\0")
' "$manifest" > "$parsed" || { echo "the manifest could not be parsed as CSV" >&2; exit 2; }

# Escapes backslash and double quote for use inside "..." in a curl config file.
cfg_escape() { local v="$1"; v="${v//\\/\\\\}"; v="${v//\"/\\\"}"; printf '%s' "$v"; }
# Refuses a value with a line break (it could end the config line).
has_break() { case "$1" in *$'\n'*|*$'\r'*) return 0 ;; esac; return 1; }
# A CSV field, always quoted.
csv_q() { local v="$1"; printf '"%s"' "${v//\"/\"\"}"; }
json_get() { # json_get key < json : very small extractor for flat string/number values
  sed -n "s/.*\"$1\":[[:space:]]*\"\{0,1\}\([^\",}]*\)\"\{0,1\}.*/\1/p" | head -n1
}

# Writes the config for one upload to $cfg. $1 = token text to write (the real one, or a mask), $2 path, then the fields.
write_config() {
  local shown="$1" path="$2" filename="$3" alt="$4" title="$5" max_width="$6"
  # The file reference is @"path" with backslash and double quote escaped for curl's form parser; cfg_escape then
  # escapes the whole value once more for the config file.
  local p="${path//\\/\\\\}"
  p="${p//\"/\\\"}"
  local formfile="@\"$p\""
  {
    printf 'url = "%s"\n' "$(cfg_escape "$url")"
    printf 'header = "X-Divi5-Upload-Token: %s"\n' "$(cfg_escape "$shown")"
    printf 'write-out = "\\n%%{http_code}"\n'
    printf 'form = "file=%s"\n' "$(cfg_escape "$formfile")"
    printf 'form-string = "filename=%s"\n' "$(cfg_escape "$filename")"
    printf 'form-string = "alt=%s"\n' "$(cfg_escape "$alt")"
    [ -n "$title" ] && printf 'form-string = "title=%s"\n' "$(cfg_escape "$title")"
    [ -n "$max_width" ] && printf 'form-string = "max_width=%s"\n' "$(cfg_escape "$max_width")"
  } > "$cfg"
}

[ "$dry" = 1 ] || printf '"file","attachment_id","url","status","error"\n' > "$results"
record() { [ "$dry" = 1 ] || printf '%s,%s,%s,%s,%s\n' "$(csv_q "$1")" "$(csv_q "$2")" "$(csv_q "$3")" "$(csv_q "$4")" "$(csv_q "$5")" >> "$results"; }

stop=0
while IFS= read -r -d '' file && IFS= read -r -d '' filename && IFS= read -r -d '' alt && IFS= read -r -d '' title && IFS= read -r -d '' max_width; do
  [ "$stop" = 1 ] && break
  case "$file" in /*|[A-Za-z]:[\\/]*) path="$file" ;; *) path="$folder/$file" ;; esac
  for v in "$file" "$filename" "$alt" "$title" "$max_width"; do
    if has_break "$v"; then
      echo "skip   $file: a value contains a line break"; record "$file" "" "" skipped "a value contains a line break"; continue 2
    fi
  done
  if [ -n "$max_width" ]; then
    case "$max_width" in *[!0-9]*|??????*) echo "skip   $file: max_width must be a whole number"; record "$file" "" "" skipped "max_width must be a whole number"; continue ;; esac
  fi
  if [ "$dry" = 1 ]; then
    write_config "********" "$path" "$filename" "$alt" "$title" "$max_width"
    echo "--- curl config for $file (token masked; curl -sS -K <this file>) ---"
    cat "$cfg"
    continue
  fi
  if [ ! -f "$path" ]; then
    echo "skip   $file: file not found"; record "$file" "" "" skipped "file not found"; continue
  fi
  write_config "$token" "$path" "$filename" "$alt" "$title" "$max_width"
  raw="$(curl -sS -K "$cfg")"
  : > "$cfg"
  code="${raw##*$'\n'}"; body="${raw%$'\n'*}"
  id="$(printf '%s' "$body" | json_get attachment_id)"
  if [ "${code:-0}" -ge 200 ] 2>/dev/null && [ "$code" -lt 300 ] && [ -n "$id" ]; then
    fileurl="$(printf '%s' "$body" | sed -n 's/.*"url":[[:space:]]*"\([^"]*\)".*/\1/p' | sed 's#\\/#/#g')"
    left="$(printf '%s' "$body" | json_get remaining)"
    echo "ok     $file: attachment $id $fileurl (${left:-?} left)"
    record "$file" "$id" "$fileurl" ok ""
    if [ "${left:-1}" -le 0 ] 2>/dev/null; then echo "No uploads remain on this link; stopping."; stop=1; fi
  else
    msg="$(printf '%s' "$body" | sed -n 's/.*"error":[[:space:]]*"\([^"]*\)".*/\1/p')"
    [ -z "$msg" ] && msg="$(printf '%s' "$body" | sed -n 's/.*"message":[[:space:]]*"\([^"]*\)".*/\1/p')"
    [ -z "$msg" ] && msg="HTTP $code"
    echo "error  $file: $msg"
    record "$file" "" "" error "$msg"
    case "$code" in 401|403) echo "The upload link was rejected (expired, used up or not allowed); stopping."; stop=1 ;; esac
  fi
done < "$parsed"

if [ "$dry" = 1 ]; then
  echo "Dry run: nothing was uploaded and no results file was written."
else
  echo "Results written to $results"
fi
