#!/bin/bash

set -e

echo "🚀 Setting up development environment..."

# ── Load environment variables ─────────────────────────────────────────────────
set -a
[ -f .env ] && source .env
set +a

# ── Optional compose files: Centrifugo, Cronicle and Plausible ────────────────
COMPOSE=/workdir/docker-compose.yml

compose_re() {
    printf '^([[:space:]]*)%s-[[:space:]]*(\\./)?%s[[:space:]]*$' "$1" "$2"
}

base_path() {
    printf 'config/docker-compose\\.(%s)\\.yml' "$1"
}

optional_path() {
    printf 'config/%s/docker-compose\\.%s\\.yml' "$1" "$1"
}

included() {
    [ -f "$COMPOSE" ] && grep -Eq "$(compose_re '' "$1")" "$COMPOSE"
}

include_file() {
    local line="config/$1/docker-compose.$1.yml" off_re base_re next
    off_re=$(compose_re '#[[:space:]]*' "$(optional_path "$1")")
    base_re=$(compose_re '' "$(base_path "$2")")
    if grep -Eq "$off_re" "$COMPOSE"; then
        next=$(sed -E "s@$off_re@\\1- $line@" "$COMPOSE")
    else
        next=$(sed -E "s@$base_re@&\\n\\1- $line@" "$COMPOSE")
    fi
    printf '%s\n' "$next" | grep -Eq "$(compose_re '' "$(optional_path "$1")")" || return 1
    printf '%s\n' "$next" > "$COMPOSE"
}

remove_containers() {
    for c in "$@"; do
        if [ -n "$(docker ps -aq --filter "name=^${PROJECT_NAME}_${c}$")" ]; then
            echo "   removing ${PROJECT_NAME}_${c}"
            docker rm -f "${PROJECT_NAME}_${c}" >/dev/null
        fi
    done
}

mkdir -p /uploads/.versions

remove_tribe_git() {
    local repo=/workdir/.git origin own
    [ "${KEEP_GIT:-}" = 1 ] && return 0
    [ -d "$repo" ] && [ -f "$repo/config" ] || return 0
    [ -e "/uploads/.versions/git/${PROJECT_NAME:-tribe}.git" ] && return 0
    origin=$(awk '/^[[:space:]]*\[/ { on = ($0 ~ /\[remote "origin"\]/) } on && $1 == "url" { print $3; exit }' "$repo/config")
    printf '%s' "$origin" | grep -Eiq '[/@]github\.com[:/]+tribe-framework/tribe(\.git)?/?$' || return 0
    if ! command -v git >/dev/null && ! apk add --no-cache git >/dev/null; then
        echo "⚠️  Could not install git to check .git for local commits, so .git was kept"
        return 0
    fi
    if ! own=$(git -c safe.directory='*' --git-dir="$repo" rev-list --max-count=1 HEAD --branches --glob='refs/stash*' --not --remotes=origin 2>/dev/null) || [ -n "$own" ]; then
        echo "⚠️  .git points to Tribe's own repository but holds commits that are not on its remote branches, so it was kept"
        echo "   Set up git in Junction to start a clean history."
        return 0
    fi
    rm -rf "$repo"
    echo "🧹 Removed the .git folder of Tribe's own repository. Set KEEP_GIT=1 in .env to keep it."
}

remove_tribe_git

if [ ! -f /uploads/.versions/centrifugo-migrated ] && [ -f "$COMPOSE" ]; then
    CENTRIFUGO_HOST=$(printf '%s' "${CENTRIFUGO_URL:-}" | sed -E 's@^[A-Za-z]+://@@; s@[/:?#].*@@' | tr 'A-Z' 'a-z')
    case "$CENTRIFUGO_HOST" in
        *.*) [ "$CENTRIFUGO_HOST" = ws.domain.tld ] && CENTRIFUGO_HOST='' ;;
        *) CENTRIFUGO_HOST='' ;;
    esac
    if [ -d /uploads/centrifugo ] && [ -n "$CENTRIFUGO_HOST" ] && ! included "$(optional_path centrifugo)"; then
        if include_file centrifugo 'tribe|thread'; then
            echo "🔌 CENTRIFUGO_URL is set, so Centrifugo stays on: added config/centrifugo/docker-compose.centrifugo.yml to docker-compose.yml."
            echo "   Run docker compose up -d once more to apply it."
        else
            echo "⚠️  Could not add config/centrifugo/docker-compose.centrifugo.yml to docker-compose.yml. Add it under the include paths to keep Centrifugo on."
        fi
    fi
    touch /uploads/.versions/centrifugo-migrated
fi

if [ ! -f /uploads/.versions/plausible-migrated ] && [ -f "$COMPOSE" ]; then
    if included "$(base_path loom)" && [ -d /uploads/plausible/db ] && ! included "$(optional_path plausible)"; then
        if include_file plausible loom; then
            echo "📊 This Loom already runs Plausible, so it stays on: added config/plausible/docker-compose.plausible.yml to docker-compose.yml."
            echo "   Run docker compose up -d once more to apply it."
        else
            echo "⚠️  Could not add config/plausible/docker-compose.plausible.yml to docker-compose.yml. Add it under the include paths to keep Plausible on."
        fi
    fi
    touch /uploads/.versions/plausible-migrated
fi

if [ -f "$COMPOSE" ] && ! included "$(optional_path centrifugo)"; then
    remove_containers centrifugo
fi

if [ -f "$COMPOSE" ] && ! included "$(optional_path cronicle)"; then
    remove_containers cronicle
fi

if included "$(base_path loom)" && ! included "$(optional_path plausible)"; then
    remove_containers caddy_plausible plausible plausible_db plausible_events_db
fi

# ── File permissions ───────────────────────────────────────────────────────────
# Run early so all subsequent directory creation inherits correct ownership.
#
# UIDs in use:
#   33   — www-data  (php-fpm inside tribeframework/tribe-core)
#   999  — mysql     (mysql:9)
#   1000 — typesense (typesense/typesense:30.1)
#   0    — root      (caddy, cronicle, centrifugo — no special perms needed)
#
# Verify with: docker exec <container> id
# If any UID differs on your host, adjust the values below.

echo "🔐 Setting file permissions..."

# Create all expected upload subdirectories up front so chowns below never fail
mkdir -p \
    /uploads/mysql \
    /uploads/threads \
    /uploads/sites/dist \
    /uploads/sites/dist-php \
    /uploads/cronicle/data \
    /uploads/cronicle/logs \
    /uploads/cronicle/plugins \
    /uploads/plausible/data/tmp \
    /uploads/.versions/applications \
    /uploads/.versions/git

mkdir -p /logs

# Default: www-data owns everything (php-fpm needs read/write across uploads)
chown -R 33:33 /uploads
chown -R 33:33 /logs
chown -R 999:65534 /uploads/plausible/data

# MySQL data dir — mysql user (UID 999) must own it exclusively.
# MySQL refuses to start if this dir is owned by anyone else or perms are too open.
chown -R 999:999 /uploads/mysql
chmod -R 750 /uploads/mysql

# Typesense data dir — typesense user (UID 1000)
chown -R 1000:1000 /uploads/typesense 2>/dev/null || true

# Directories that root-based services write to — leave www-data ownership,
# root can always write regardless. No change needed for:
#   /uploads/cronicle, /uploads/centrifugo

# General permissions for www-data-owned dirs:
#   directories: 775 — owner+group rwx, others rx
#   files:       664 — owner+group rw, others r
find /uploads -type d \
    -not -path "/uploads/mysql*" \
    -not -path "/uploads/.versions*" \
    -exec chmod 775 {} +

find /uploads -type f \
    -not -path "/uploads/mysql*" \
    -not -path "/uploads/.versions*" \
    -exec chmod 664 {} +

mkdir -p /config/junction/dist /workdir/applications/custom /workdir/applications/junction

if [ ! -f /config/junction/dist/index.php ]; then
    JUNCTION_TMP=$(mktemp -d)
    JUNCTION_TAG=""
    if [ -f /loom-junction/dist.zip ] && [ -f /loom-junction/dist.json ]; then
        echo "📦 Installing the Loom's custom Junction..."
        cp /loom-junction/dist.zip "$JUNCTION_TMP/dist.zip"
        JUNCTION_TAG=$(sed -n 's/.*"version": *"\([^"]*\)".*/\1/p' /loom-junction/dist.json | head -n 1)
        JUNCTION_SOURCE=loom
    else
        echo "📦 Installing latest Junction..."
        if curl -fsSL -o "$JUNCTION_TMP/dist.zip" https://github.com/tribe-framework/junction/raw/refs/heads/master/dist.zip; then
            JUNCTION_TAG=$(sha256sum "$JUNCTION_TMP/dist.zip" | cut -c1-12)
            JUNCTION_SOURCE=github
        fi
    fi
    if [ -z "$JUNCTION_TAG" ]; then
        echo "⚠️  Could not get Junction's dist.zip, skipping"
    elif unzip -q "$JUNCTION_TMP/dist.zip" -d "$JUNCTION_TMP/extracted"; then
        JUNCTION_ROOT="$JUNCTION_TMP/extracted"
        [ -f "$JUNCTION_ROOT/index.php" ] || JUNCTION_ROOT="$JUNCTION_TMP/extracted/dist"
        if [ -f "$JUNCTION_ROOT/index.php" ]; then
            cp -a "$JUNCTION_ROOT/." /config/junction/dist/
            mkdir -p /uploads/.versions/junction
            printf '{"tag":"%s","source":"%s","installed_at":%s}\n' "$JUNCTION_TAG" "$JUNCTION_SOURCE" "$(date +%s)" > /uploads/.versions/junction/installed.json
            echo "✅ Junction $JUNCTION_TAG installed!"
        else
            echo "⚠️  Junction's dist.zip has no index.php, skipping"
        fi
    else
        echo "⚠️  Could not unpack Junction's dist.zip, skipping"
    fi
    rm -rf "$JUNCTION_TMP"
fi

chown -R 33:33 /uploads/.versions
chown 33:33 /config/tribe/app
if [ -d /config/tribe/app/vendor ]; then
    chown -R 33:33 /config/tribe/app/vendor
fi
if [ -f /config/tribe/app/composer.lock ]; then
    chown 33:33 /config/tribe/app/composer.lock
fi
if [ -d /config/junction/dist ]; then
    find /config/junction/dist -path /config/junction/dist/uploads -prune -o -exec chown 33:33 {} +
fi

find /workdir \( -path /workdir/applications -o -path /workdir/uploads -o -path /workdir/logs -o -path /workdir/.git -o -path /workdir/config/junction/dist -o -path /workdir/config/tribe/app/vendor \) -prune \
    -o -type d -exec chgrp 33 {} + -exec chmod g+w {} + 2>/dev/null || true

find /workdir/applications ! -type l ! -group 33 -exec chgrp 33 {} + 2>/dev/null || true
find /workdir/applications ! -type l ! -perm -020 -exec chmod g+w {} + 2>/dev/null || true
find /workdir/applications -type d ! -perm -2000 -exec chmod g+s {} + 2>/dev/null || true

echo "✅ File permissions set!"

# ── Validate database connection ───────────────────────────────────────────────
echo "🔍 Testing MySQL connection..."

if ! docker ps --format '{{.Names}}' | grep -q "^${DB_HOST}$"; then
    echo "⚠️  ${DB_HOST} container is not running"
    echo "   Please start tribe-server first: docker compose up -d"
    exit 1
fi

echo "⏳ Waiting for MySQL to be ready..."
timeout=60
count=0
until docker exec ${DB_HOST} mysqladmin ping -u root -p"${DB_ROOT_PASSWORD}" --silent 2>/dev/null; do
    sleep 2
    count=$((count + 2))
    if [ $count -ge $timeout ]; then
        echo "⚠️  MySQL did not become ready within ${timeout} seconds"
        docker logs ${DB_HOST} | tail -10
        exit 1
    fi
done

echo "✅ MySQL is ready!"

# ── Database setup ─────────────────────────────────────────────────────────────
echo "🔍 Checking if database ${DB_NAME} exists..."

DB_EXISTS=$(docker exec ${DB_HOST} mysql -u root -p"$DB_ROOT_PASSWORD" -sN -e \
    "SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME='${DB_NAME}';")

if [ "$DB_EXISTS" -eq 0 ]; then
    echo "📦 Database ${DB_NAME} does not exist. Creating..."

    docker exec ${DB_HOST} mysql -u root -p"$DB_ROOT_PASSWORD" -e \
        "CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" \
        || { echo "⚠️  Failed to create database ${DB_NAME}"; exit 1; }
    echo "✅ Database ${DB_NAME} created!"

    echo "👤 Creating database user ${DB_USER}..."
    docker exec ${DB_HOST} mysql -u root -p"$DB_ROOT_PASSWORD" -e \
        "CREATE USER IF NOT EXISTS '${DB_USER}'@'%' IDENTIFIED BY '${DB_PASS}';" \
        || { echo "⚠️  Failed to create user ${DB_USER}"; exit 1; }
    echo "✅ User ${DB_USER} created!"

    echo "🔑 Granting privileges to ${DB_USER}..."
    docker exec ${DB_HOST} mysql -u root -p"$DB_ROOT_PASSWORD" -e \
        "GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'%'; FLUSH PRIVILEGES;"
    echo "✅ Privileges granted!"

    if [ -f "/config/mysql/install.sql" ]; then
        echo "📥 Importing database schema..."
        docker exec -i ${DB_HOST} mysql -u root -p"$DB_ROOT_PASSWORD" "$DB_NAME" \
            < /config/mysql/install.sql \
            || { echo "⚠️  Failed to import schema"; exit 1; }
        echo "✅ Schema imported!"
    else
        echo "⚠️  install.sql not found, skipping schema import"
    fi

else
    echo "✅ Database ${DB_NAME} already exists, skipping creation."
fi

# ── Static site defaults ───────────────────────────────────────────────────────
if [ ! -f "/uploads/sites/dist/index.html" ] && [ ! -f "/uploads/sites/dist/index.php" ]; then
    echo "📄 Creating default static site..."
    echo "Hello, world!" > /uploads/sites/dist/index.html
    chown 33:33 /uploads/sites/dist/index.html
    chmod 664 /uploads/sites/dist/index.html
    echo "✅ Default static site created!"
fi

if [ ! -f "/uploads/sites/dist-php/index.php" ] && [ ! -f "/uploads/sites/dist-php/index.html" ]; then
    echo "📄 Creating default PHP site..."
    cat > /uploads/sites/dist-php/index.php << 'PHPEOF'
<?php
echo "Hello, PHP world @ " . time();
PHPEOF
    chown 33:33 /uploads/sites/dist-php/index.php
    chmod 664 /uploads/sites/dist-php/index.php
    echo "✅ Default PHP site created!"
fi

echo ""
echo "✅ Setup complete!"