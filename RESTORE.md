# RESTORE

- Updated: 2026-02-07 04:16:57 UTC

## Prinzip
- Restore ist immer: **compose/config** + **DB dump** + **files** + **sanity checks**.
- Dieses Dokument ist ein Scaffold; führe nichts blind aus.

## Schritte (Scaffold)
1. Wähle Snapshot-Ordner: `/root/snapshots/YYYY-MM-DD_HHMM/`
2. Stoppe betroffenen Stack (Beispiel):
   ```bash
   cd /opt/drupal-stacks/no && docker compose down
   ```
3. Restore DB (Beispiel-Logik):
   - Starte nur DB Container
   - Importiere SQL Dump in leere DB
   ```bash
   # Beispiel: cat /root/snapshots/.../db/no.sql | docker exec -i no-db mariadb -u<USER> -p<PASS> <DBNAME>
   ```
4. Restore Files (wenn bind-mounted):
   ```bash
   # Beispiel: rsync -a /root/snapshots/.../files/no-public/ /var/www/clients/client1/web1/web/sites/default/files/
   ```
5. Starte Stack wieder:
   ```bash
   cd /opt/drupal-stacks/no && docker compose up -d
   ```
6. Checks:
   - `docker compose ps`
   - HTTP Smoke Test (localhost port)
   - Drupal: Cache rebuild / update.php (nur wenn nötig)

## NICHT GEFUNDEN / To Verify
- Exakte DB Namen/User/Pass: stehen in den jeweiligen `.env` / compose env.
- Exakte Files-Pfade: hängen davon ab, ob ihr bind-mount oder volumes nutzt.
