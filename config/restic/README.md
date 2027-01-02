# restic-tribe

Restic-based volume backups for the `tribe` stack. Tailscale is not needed.

- On a Loom, the Backup page in Junction saves to a folder on the server, such
  as a second disk. `backup.cjs` is the part of loomd behind that page.
- `local` pulls from `server` over SSH. The rest of this file describes that.

Companion doc: https://tribe-framework.org/backup (the
in-app manual page — copy it into the tribe app's templates directory).

## Layout

```
config/restic/
├── backup.cjs                # the Backup page of a Loom, loaded by loomd
├── install-restic.sh         # installs or updates the official restic release
├── restic-backup.sh          # runs on `server`, dumps mysql then runs restic
├── mysqldump-all.sh          # runs on `server`, dumps every mysql/mariadb container
├── restic-prune.sh           # runs on `local`, forget + prune + check
├── exclude.txt               # restic exclude patterns, installed to /etc/restic/exclude.txt on `server`
├── install-server.sh         # installs restic + scripts + exclude file on `server`
├── install-local.sh          # installs rest-server units + prune script on `local`
└── systemd/
    ├── rest-server.service
    ├── restic-backup@.service
    ├── restic-backup@.timer
    ├── restic-prune@.service
    └── restic-prune@.timer
```

## Volumes are named by path

Every script and every unit identifies a volume by its absolute path, and the
default everywhere is `/mnt/postcode`. The repository name is derived from the
last path component, so `/mnt/postcode` backs up into `postcode-backup`.

systemd instances use the `systemd-escape` form of the path, so the timer for
`/mnt/postcode` is `restic-backup@-mnt-postcode.timer`. Always let the shell
build the name rather than typing it:

```
sudo systemctl start "restic-backup@$(systemd-escape /mnt/postcode).service"
```

## Architecture

- **`server`** (source of the data): `restic-backup.sh` calls `mysqldump-all.sh`
  first, writing fresh gzip'd dumps into `<volume>/backup` (so `/mnt/postcode/backup`
  by default), then runs `restic backup`. The dumps therefore always land inside
  the volume being snapshotted, and are never more than minutes old. Runs when
  triggered by `local` over SSH.
- **`local`** (holds the repository): owns the systemd timers, `rest-server`,
  pruning, and restores. The schedule lives here because this is the machine
  that's not guaranteed to always be on — `Persistent=true` on the timers
  means a missed run fires on next boot instead of being skipped.
- **Transport**: `local` opens the SSH connection, and `ssh -R` lends its
  `rest-server` to `server` as `127.0.0.1:18000` until the backup ends. `local`
  needs no public address and no open port. `rest-server` is append-only, so
  `server` cannot delete old snapshots. Pruning works on the disk directly.

Backups run daily at 02:00 IST; prune runs Sundays at 08:00 IST.

Sources on `server`: `/mnt/postcode` (default), optionally `/mnt/volume`.
Repositories on `local`: `/media/cityowl/WD-Internal/restic/`.

## Setup order

1. On `local`, tell root where `server` is, in `/root/.ssh/config`:
   ```
   Host server
     HostName server.domain.tld
   ```
   A Tailscale name also works here, if `server` has no public SSH port.
2. On `local`: install the `rest-server` binary to `/usr/local/bin/rest-server`
   from https://github.com/restic/rest-server/releases, run `install-local.sh`,
   confirm `rest-server` is up.
3. On `server`: run `install-server.sh`.
4. Put a shared key at `/etc/restic/password` (mode 600) on **both**
   machines. Keep a copy somewhere else, because no snapshot opens without it.
5. Give root on `local` a passwordless SSH key into `server`
   (`ssh-copy-id root@server`).
6. Enable the timers on `local`:
   ```
   sudo systemctl enable --now "restic-backup@$(systemd-escape /mnt/postcode).timer"
   sudo systemctl enable --now "restic-prune@$(systemd-escape /mnt/postcode).timer"
   # sudo systemctl enable --now "restic-backup@$(systemd-escape /mnt/volume).timer"
   # sudo systemctl enable --now "restic-prune@$(systemd-escape /mnt/volume).timer"
   ```

Full day-to-day operation, troubleshooting, retention, and migration
instructions are in `https://tribe-framework.org/backup`.

To move an older Tailscale setup to this one, run `install-server.sh` on
`server` first, then `install-local.sh` on `local`. The repositories stay.
