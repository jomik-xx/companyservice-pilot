#!/usr/bin/env python3
from datetime import datetime
import os

BACKUP_SH = "backup.sh"
RESTORE_MD = "RESTORE.md"

def main():
    now = datetime.utcnow().strftime("%Y-%m-%d %H:%M:%S UTC")

    # backup.sh (scaffold only, no execution)
    sh = []
    sh.append("#!/usr/bin/env bash")
    sh.append("set -euo pipefail")
    sh.append("")
    sh.append("# backup.sh — SCAFFOLD ONLY (do not run blindly)")
    sh.append(f"# Generated: {now}")
    sh.append("# This script describes the intended backup steps for Drupal stacks.")
    sh.append("# It intentionally does NOT execute DB dumps automatically.")
    sh.append("")
    sh.append('TS="$(date +%F_%H%M)"')
    sh.append('BASE="/root/snapshots/${TS}"')
    sh.append('mkdir -p "$BASE"')
    sh.append("")
    sh.append('echo "Backup scaffold created at: $BASE"')
    sh.append("")
    sh.append("# 1) Capture docker-compose snapshots (files only)")
    sh.append('mkdir -p "$BASE/compose"')
    sh.append('cp -a /opt/drupal-stacks/no        "$BASE/compose/" 2>/dev/null || true')
    sh.append('cp -a /opt/drupal-stacks/fo        "$BASE/compose/" 2>/dev/null || true')
    sh.append('cp -a /opt/drupal-stacks/myshop7   "$BASE/compose/" 2>/dev/null || true')
    sh.append('cp -a /opt/drupal-stacks/companyservice "$BASE/compose/" 2>/dev/null || true')
    sh.append('cp -a /opt/traefik-v6pilot         "$BASE/compose/" 2>/dev/null || true')
    sh.append('cp -a /opt/kestra                  "$BASE/compose/" 2>/dev/null || true')
    sh.append('cp -a /opt/plandex                 "$BASE/compose/" 2>/dev/null || true')
    sh.append("")
    sh.append("# 2) DB dumps (DESCRIBE ONLY)")
    sh.append("# For each stack DB container, run mysqldump into $BASE/db/")
    sh.append('mkdir -p "$BASE/db"')
    sh.append("# Examples (DO NOT RUN without verifying credentials & container names):")
    sh.append("# docker exec -i no-db mariadb-dump -u<USER> -p<PASS> <DBNAME> > \"$BASE/db/no.sql\"")
    sh.append("# docker exec -i fo-db mariadb-dump -u<USER> -p<PASS> <DBNAME> > \"$BASE/db/fo.sql\"")
    sh.append("# docker exec -i myshop7-db mariadb-dump -u<USER> -p<PASS> <DBNAME> > \"$BASE/db/myshop7.sql\"")
    sh.append("")
    sh.append("# 3) Drupal public/private files backup (DESCRIBE ONLY)")
    sh.append("# If stacks use bind-mounts under /var/www/clients/... then snapshot those dirs.")
    sh.append('mkdir -p "$BASE/files"')
    sh.append("# Examples (adjust paths):")
    sh.append("# rsync -a /var/www/clients/client1/web1/web/sites/default/files/ \"$BASE/files/no-public/\"")
    sh.append("# rsync -a /var/www/clients/client1/web4/web/sites/default/files/ \"$BASE/files/fo-public/\"")
    sh.append("")
    sh.append("# 4) Optional: create a manifest")
    sh.append('echo "TS=$TS" > "$BASE/MANIFEST.txt"')
    sh.append('docker ps --format "table {{.Names}}\\t{{.Image}}\\t{{.Status}}\\t{{.Ports}}" > "$BASE/docker-ps.txt" || true')
    sh.append('echo "DONE (scaffold). Review and customize before real backups."')
    sh.append("")

    with open(BACKUP_SH, "w", encoding="utf-8") as f:
        f.write("\n".join(sh))

    os.chmod(BACKUP_SH, 0o755)

    # RESTORE.md
    md = []
    md.append("# RESTORE")
    md.append("")
    md.append(f"- Updated: {now}")
    md.append("")
    md.append("## Prinzip")
    md.append("- Restore ist immer: **compose/config** + **DB dump** + **files** + **sanity checks**.")
    md.append("- Dieses Dokument ist ein Scaffold; führe nichts blind aus.")
    md.append("")
    md.append("## Schritte (Scaffold)")
    md.append("1. Wähle Snapshot-Ordner: `/root/snapshots/YYYY-MM-DD_HHMM/`")
    md.append("2. Stoppe betroffenen Stack (Beispiel):")
    md.append("   ```bash")
    md.append("   cd /opt/drupal-stacks/no && docker compose down")
    md.append("   ```")
    md.append("3. Restore DB (Beispiel-Logik):")
    md.append("   - Starte nur DB Container")
    md.append("   - Importiere SQL Dump in leere DB")
    md.append("   ```bash")
    md.append("   # Beispiel: cat /root/snapshots/.../db/no.sql | docker exec -i no-db mariadb -u<USER> -p<PASS> <DBNAME>")
    md.append("   ```")
    md.append("4. Restore Files (wenn bind-mounted):")
    md.append("   ```bash")
    md.append("   # Beispiel: rsync -a /root/snapshots/.../files/no-public/ /var/www/clients/client1/web1/web/sites/default/files/")
    md.append("   ```")
    md.append("5. Starte Stack wieder:")
    md.append("   ```bash")
    md.append("   cd /opt/drupal-stacks/no && docker compose up -d")
    md.append("   ```")
    md.append("6. Checks:")
    md.append("   - `docker compose ps`")
    md.append("   - HTTP Smoke Test (localhost port)")
    md.append("   - Drupal: Cache rebuild / update.php (nur wenn nötig)")
    md.append("")
    md.append("## NICHT GEFUNDEN / To Verify")
    md.append("- Exakte DB Namen/User/Pass: stehen in den jeweiligen `.env` / compose env.")
    md.append("- Exakte Files-Pfade: hängen davon ab, ob ihr bind-mount oder volumes nutzt.")
    md.append("")

    with open(RESTORE_MD, "w", encoding="utf-8") as f:
        f.write("\n".join(md).rstrip() + "\n")

    print("OK: wrote backup.sh and RESTORE.md")

if __name__ == "__main__":
    main()
