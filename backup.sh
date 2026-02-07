#!/usr/bin/env bash
set -euo pipefail

# backup.sh — SCAFFOLD ONLY (do not run blindly)
# Generated: 2026-02-07 04:16:57 UTC
# This script describes the intended backup steps for Drupal stacks.
# It intentionally does NOT execute DB dumps automatically.

TS="$(date +%F_%H%M)"
BASE="/root/snapshots/${TS}"
mkdir -p "$BASE"

echo "Backup scaffold created at: $BASE"

# 1) Capture docker-compose snapshots (files only)
mkdir -p "$BASE/compose"
cp -a /opt/drupal-stacks/no        "$BASE/compose/" 2>/dev/null || true
cp -a /opt/drupal-stacks/fo        "$BASE/compose/" 2>/dev/null || true
cp -a /opt/drupal-stacks/myshop7   "$BASE/compose/" 2>/dev/null || true
cp -a /opt/drupal-stacks/companyservice "$BASE/compose/" 2>/dev/null || true
cp -a /opt/traefik-v6pilot         "$BASE/compose/" 2>/dev/null || true
cp -a /opt/kestra                  "$BASE/compose/" 2>/dev/null || true
cp -a /opt/plandex                 "$BASE/compose/" 2>/dev/null || true

# 2) DB dumps (DESCRIBE ONLY)
# For each stack DB container, run mysqldump into $BASE/db/
mkdir -p "$BASE/db"
# Examples (DO NOT RUN without verifying credentials & container names):
# docker exec -i no-db mariadb-dump -u<USER> -p<PASS> <DBNAME> > "$BASE/db/no.sql"
# docker exec -i fo-db mariadb-dump -u<USER> -p<PASS> <DBNAME> > "$BASE/db/fo.sql"
# docker exec -i myshop7-db mariadb-dump -u<USER> -p<PASS> <DBNAME> > "$BASE/db/myshop7.sql"

# 3) Drupal public/private files backup (DESCRIBE ONLY)
# If stacks use bind-mounts under /var/www/clients/... then snapshot those dirs.
mkdir -p "$BASE/files"
# Examples (adjust paths):
# rsync -a /var/www/clients/client1/web1/web/sites/default/files/ "$BASE/files/no-public/"
# rsync -a /var/www/clients/client1/web4/web/sites/default/files/ "$BASE/files/fo-public/"

# 4) Optional: create a manifest
echo "TS=$TS" > "$BASE/MANIFEST.txt"
docker ps --format "table {{.Names}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}" > "$BASE/docker-ps.txt" || true
echo "DONE (scaffold). Review and customize before real backups."
