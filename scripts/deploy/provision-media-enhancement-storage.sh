#!/usr/bin/env bash
set -euo pipefail

private="${1:-/var/www/backend}/storage/app/private"
test -d "$private" && test "$(realpath "$private")" = "$private" || exit 1
for target in "$private/studio" "$private/studio/media-enhancements"; do
  if [ -L "$target" ]; then
    echo 'Private enhancement storage must not be a symlink.' >&2
    exit 1
  fi
  if [ ! -e "$target" ]; then
    mkdir -m 0700 "$target"
    chgrp www-data "$target"
    chmod 2770 "$target"
  fi
  test -d "$target" && test -x "$target" || exit 1
done
if [ "$(stat -c '%G %a' "$target")" != 'www-data 2770' ] || [ ! -w "$target" ]; then
  echo 'Private enhancement storage must be writable by the shared service group with mode 2770.' >&2
  exit 1
fi
