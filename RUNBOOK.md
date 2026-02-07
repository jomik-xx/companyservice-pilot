# RUNBOOK

- Updated: 2026-02-07 04:14:48 UTC

## Zweck

- Betriebsanleitung für Docker-Stacks (Start/Stop/Logs/Checks).
- Fakten zu Services/Ports/Volumes: siehe `outputs/INVENTORY.md`.

## Quick Checks (Prozedur)

### Container-Status
```bash
docker ps --format 'table {{.Names}}\t{{.Status}}\t{{.Ports}}'
```

### Stack starten/stoppen (Beispiel)
```bash
cd /opt/drupal-stacks/no && docker compose up -d
cd /opt/drupal-stacks/no && docker compose down
```

### Logs
```bash
cd /opt/drupal-stacks/no && docker compose logs --tail=200 -f
```

### Drupal: Cache-Rebuild (wenn Drush vorhanden)
```bash
# Beispiel (Containername siehe INVENTORY):
# docker exec -it no-php sh -lc 'cd /var/www/html && ./vendor/bin/drush cr'
```

## Routing-Mode

- Aktueller Mode: `ports` (Stacks auf 127.0.0.1 Ports; Routing/Proxy separat).

## Referenzen

- `outputs/INVENTORY.md`
- `SYSTEM.md`
