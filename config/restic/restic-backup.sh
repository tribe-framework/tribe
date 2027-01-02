#!/usr/bin/env bash
# Runs on `server`, started by `local` over SSH or by loomd.
#   restic-backup.sh [volume] [repository base]
#   restic-backup.sh /mnt/postcode rest:http://127.0.0.1:18000   # SSH tunnel
#   restic-backup.sh /mnt/postcode /mnt/backup                   # folder
# The repository name is derived from the last path component, so
# /mnt/postcode -> postcode-backup.
set -euo pipefail

SOURCE="${1:-/mnt/postcode}"
BASE="${2:-rest:http://local:8000}"
HERE="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd)"

case "$SOURCE" in
  /*) ;;
  *) echo "volume must be an absolute path, got: $SOURCE" >&2 ; exit 64 ;;
esac

SOURCE="${SOURCE%/}"
REPO="$(basename "$SOURCE")-backup"

if ! mountpoint -q "$SOURCE" && ! compgen -G "$SOURCE/*/docker-compose.yml" >/dev/null; then
  echo "$SOURCE is not mounted and holds no project, nothing was backed up" >&2
  exit 1
fi

EXCLUDE="$HERE/exclude.txt"
[ -f "$EXCLUDE" ] || EXCLUDE=/etc/restic/exclude.txt

export RESTIC_REPOSITORY="${BASE%/}/${REPO}/"
export RESTIC_PASSWORD_FILE=/etc/restic/password
export RESTIC_CACHE_DIR=/var/cache/restic

# Two runs must not write the same dump files at the same time.
exec 9>/run/lock/restic-backup.lock
flock 9

# Exit code 10 means that the repository does not exist. Any other failure,
# such as a closed tunnel or a wrong password, must not lead to an init.
code=0
restic cat config >/dev/null || code=$?
case "$code" in
  0) ;;
  10) restic init ;;
  *) exit "$code" ;;
esac

# Refresh the mysql dumps inside this volume first, so the snapshot always
# captures a dump taken minutes ago rather than one from the previous day.
# Failing to dump must not silently produce a dump-less backup.
bash "$HERE/mysqldump-all.sh" "${SOURCE}/backup"

code=0
restic backup "$SOURCE" \
  --one-file-system \
  --exclude-file="$EXCLUDE" \
  --exclude-caches \
  --retry-lock 30m \
  --cleanup-cache \
  -o rest.connections=10 \
  --verbose || code=$?

# loomd shows this on the Backup page. Exit code 3 is a snapshot that misses
# files which could not be read.
case "$BASE:$code" in
  rest:*:0|rest:*:3)
    mkdir -p /var/lib/restic
    echo "$(date +%s) $code $SOURCE" > "/var/lib/restic/${REPO}.pulled"
    ;;
esac

exit "$code"
