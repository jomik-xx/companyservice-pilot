# SYSTEM.md – Control Repo für Drupal11 / Pipeline

## Ziel
Stabiler Publishing-Stack (Drupal 11) + Pipeline (Raw -> Ready -> Publish) für mehrere Domains.
Keine Domain-Vermischung.

## Wichtige Pfade (Server)
- Control Repo (Docs/Runbook/Backups): /root/projects/drupal11
- Drupal Stacks (Docker Compose): /opt/drupal-stacks/
  - NO: /opt/drupal-stacks/no
  - FO: /opt/drupal-stacks/fo
  - MyShop7: /opt/drupal-stacks/myshop7
- Traefik: /opt/traefik-v6pilot (ggf. /opt/v6hub-pilot)
- Kestra: /opt/kestra
- Plandex: /opt/plandex
- ISPConfig Webroots: /var/www/clients/client1/...

## Domains (bitte prüfen/ergänzen)
- newsonline24.com (+ www, ggf. api)
- fairsonline.org (+ www)
Wichtig: Jede Domain muss auf den richtigen Stack/Router zeigen.

## Sicherheitsregeln (für Codex)
- Keine Secrets ausgeben (Keys/Passwörter maskieren).
- Keine destruktiven Commands ohne Rückfrage:
  rm -rf, apt dist-upgrade, ufw/ssh Änderungen, DB drops.
- Änderungen möglichst in kleinen, reviewbaren Schritten.
- Für Nachtläufe: keine risky Deploys, nur Analyse/Doku/Backup-Scaffold.

## Standard Smoke Tests (wenn exec erlaubt ist)
- docker ps --format 'table {{.Names}}\t{{.Status}}\t{{.Ports}}'
- docker compose ps (im jeweiligen Stack-Ordner)
- curl -I https://newsonline24.com
- curl -I https://fairsonline.org
- Traefik logs (tail):
  docker logs --tail=200 <traefik_container>
- Drupal (falls drush vorhanden, im passenden Container):
  drush status
  drush cr
