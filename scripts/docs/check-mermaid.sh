#!/usr/bin/env bash
# Task 12: render every Mermaid block of README.md and docs/**/*.md with the real renderer (mermaid-cli) and fail
# when one does not render. README.md must contain at least one block (the architecture diagram).
#
# Renderer, first match wins (all pinned to MERMAID_CLI_VERSION, which exists as an npm package and a ghcr image):
#   MMDC="path/to/mmdc"   an explicit mmdc binary (the puppeteer config below is passed to it)
#   docker                ghcr.io/mermaid-js/mermaid-cli/mermaid-cli:$MERMAID_CLI_VERSION (default on dev hosts and CI)
#   npx                   @mermaid-js/mermaid-cli@$MERMAID_CLI_VERSION (downloads Chromium through puppeteer)
#
# Usage: scripts/docs/check-mermaid.sh [file.md ...]      (make docs-mermaid, CI job docs)
set -euo pipefail

MERMAID_CLI_VERSION="${MERMAID_CLI_VERSION:-12.0.1}"
MERMAID_IMAGE="${MERMAID_IMAGE:-ghcr.io/mermaid-js/mermaid-cli/mermaid-cli:${MERMAID_CLI_VERSION}}"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
puppeteer_config="$root/scripts/docs/puppeteer-config.json"
cd "$root"

files=("$@")
if [ "${#files[@]}" -eq 0 ]; then
  mapfile -t files < <({ echo README.md; find docs -type f -name '*.md'; } | sort -u)
fi

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
chmod 0777 "$work" # the container user may differ from the host user

# One .mmd file per block and a .src file with "file:line" for the error message.
awk -v out="$work" '
  FNR == 1 {
    if (inblock) { printf "%s: unterminated mermaid block\n", previous > "/dev/stderr"; bad = 1 }
    inblock = 0; previous = FILENAME
  }
  !inblock && /^[[:space:]]*```[[:space:]]*mermaid[[:space:]]*$/ {
    inblock = 1; n++
    name = sprintf("%s/block-%03d", out, n)
    printf "%s:%d\n", FILENAME, FNR > (name ".src"); close(name ".src")
    next
  }
  inblock && /^[[:space:]]*```[[:space:]]*$/ { inblock = 0; close(name ".mmd"); next }
  inblock { print > (name ".mmd") }
  END {
    if (inblock) { printf "%s: unterminated mermaid block\n", previous > "/dev/stderr"; bad = 1 }
    exit bad
  }
' "${files[@]}"

shopt -s nullglob
blocks=("$work"/block-*.mmd)
if ! grep -qs '^README.md:' "$work"/*.src; then
  echo "check-mermaid: README.md has no mermaid block (the architecture diagram is required)" >&2
  exit 1
fi

if [ -n "${MMDC:-}" ]; then
  runner="mmdc (${MMDC})"
elif command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
  runner="docker ${MERMAID_IMAGE}"
elif command -v npx >/dev/null 2>&1; then
  runner="npx @mermaid-js/mermaid-cli@${MERMAID_CLI_VERSION}"
else
  echo "check-mermaid: no renderer: install Docker or Node (npx), or set MMDC" >&2
  exit 2
fi

render() { # $1 = block path without extension
  local base
  base="$(basename "$1")"
  if [ -n "${MMDC:-}" ]; then
    "$MMDC" --quiet -p "$puppeteer_config" -i "$1.mmd" -o "$1.svg"
  elif [[ "$runner" == docker* ]]; then
    docker run --rm -u "$(id -u):$(id -g)" -v "$work:/data" "$MERMAID_IMAGE" --quiet -i "/data/$base.mmd" -o "/data/$base.svg"
  else
    npx --yes "@mermaid-js/mermaid-cli@${MERMAID_CLI_VERSION}" --quiet -p "$puppeteer_config" -i "$1.mmd" -o "$1.svg"
  fi
}

failed=0
for block in "${blocks[@]}"; do
  stem="${block%.mmd}"
  where="$(cat "$stem.src")"
  if ! render "$stem" >"$stem.log" 2>&1; then
    echo "check-mermaid: $where does not render:" >&2
    sed 's/^/  /' "$stem.log" >&2
    failed=1
  elif [ ! -s "$stem.svg" ] || grep -qiE 'aria-roledescription="error"|Syntax error in text' "$stem.svg"; then
    echo "check-mermaid: $where rendered an error diagram" >&2
    failed=1
  else
    echo "check-mermaid: ok $where"
  fi
done

if [ "$failed" -ne 0 ]; then
  exit 1
fi
echo "check-mermaid: ${#blocks[@]} diagram(s) rendered with ${runner}"
