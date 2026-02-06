# Ticket 03 – Backup Scaffold (noch nicht ausführen)

## Ziel
Erstelle outputs/BACKUP_PLAN.md + ein Script backup.sh im Repo.

## DoD
- backup.sh legt /root/snapshots/YYYY-MM-DD_HHMM an
- beschreibt Schritte für:
  - DB dump pro Stack (no/fo/myshop7)
  - Drupal files backup (sites/default/files oder volume)
  - compose config snapshot (docker compose config)
- Script NICHT automatisch ausführen.
- Keine Secrets ausgeben.
