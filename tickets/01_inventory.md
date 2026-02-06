# Ticket 01 – INVENTORY (nur Fakten, keine Annahmen)

## Ziel
Erstelle outputs/INVENTORY.md basierend auf den YAML/Compose-Dateien.

## Input
- evidence/ (Compose/YAML Snapshots)
- /opt/drupal-stacks/{no,fo,myshop7} (nur lesen, falls erlaubt)
- /opt/traefik-v6pilot (nur lesen, falls erlaubt)

## DoD (Definition of Done)
- outputs/INVENTORY.md enthält pro Stack:
  - compose file(s)
  - services + container_name
  - ports
  - volumes + mount paths
  - networks
  - traefik labels/router rules/hostnames (falls vorhanden)
- Keine Annahmen (wenn etwas fehlt: “nicht gefunden”).
