#!/usr/bin/env bash
# Installs the official restic release to /usr/local/bin, or updates the one
# that is already there. Runs as root on `server` and on `local`.
set -euo pipefail

VERSION=0.19.1
TARGET=/usr/local/bin/restic

if [ -x "$TARGET" ]; then
  "$TARGET" self-update && exit 0
  INSTALLED=$("$TARGET" version | awk '{print $2}')
  if [ "$(printf '%s\n' "$VERSION" "$INSTALLED" | sort -V | tail -n 1)" = "$INSTALLED" ]; then
    echo "restic $INSTALLED could not update itself and was kept." >&2
    exit 1
  fi
fi

case "$(uname -m)" in
  x86_64) ARCH=amd64 SUM=f415415624dcc452f2a02b8c33641791a8c6d6d3b65bbb3543fcf9a25151585c ;;
  aarch64) ARCH=arm64 SUM=a5f64aaab53d51e311fa3829124c5b703f2d14cf187d8640b6be3b2b49376465 ;;
  *) echo "Install restic by hand for $(uname -m): https://github.com/restic/restic/releases" >&2 ; exit 1 ;;
esac

command -v bunzip2 >/dev/null || { echo "bunzip2 is missing. Run: sudo apt install bzip2" >&2 ; exit 1 ; }

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
curl -fsSL -o "$WORK/restic.bz2" \
  "https://github.com/restic/restic/releases/download/v${VERSION}/restic_${VERSION}_linux_${ARCH}.bz2"
echo "$SUM  $WORK/restic.bz2" | sha256sum -c --quiet
bunzip2 "$WORK/restic.bz2"
install -m755 "$WORK/restic" "$TARGET"
"$TARGET" version
