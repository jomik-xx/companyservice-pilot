#!/usr/bin/env python3
from datetime import datetime
import os

INV = "outputs/INVENTORY.md"
SYSTEM = "SYSTEM.md"
RUNBOOK = "RUNBOOK.md"

KNOWN_PATHS = [
  "/opt/drupal-stacks/no",
  "/opt/drupal-stacks/fo",
  "/opt/drupal-stacks/myshop7",
  "/opt/drupal-stacks/companyservice",
  "/opt/traefik-v6pilot",
  "/opt/kestra",
  "/opt/plandex",
]

def exists(p): return "vorhanden" if os.path.exists(p) else "NICHT GEFUNDEN"

def main():
    now = datetime.utcnow().strftime("%Y-%m-%d %H:%M:%S UTC")

    # SYSTEM.md
    sys_lines = []
    sys_lines += ["# SYSTEM", "", f"- Updated: {now}", ""]
    sys_lines += ["## Host-Pfade (Fakten)", ""]
    for p in KNOWN_PATHS:
        sys_lines.append(f"- `{p}` → {exists(p)}")
    sys_lines += ["", "## Evidence / Inventory", ""]
    sys_lines.append(f"- `{INV}` → {exists(INV)}")
    sys_lines += ["", "## Domain-Zuordnung", ""]
    sys_lines += [
        "- NICHT GEFUNDEN in Evidence-YAMLs (Domains stehen typischerweise in Traefik-Rules/Labels oder Webserver-VHosts).",
        "- Ziel: kein Domain-Mix; pro Domain/Stack klare Zuordnung in Traefik/VHost.",
        ""
    ]
    with open(SYSTEM, "w", encoding="utf-8") as f:
        f.write("\n".join(sys_lines).rstrip() + "\n")

    # RUNBOOK.md
    run = []
    run += ["# RUNBOOK", "", f"- Updated: {now}", ""]
    run += ["## Zweck", ""]
    run += [
        "- Betriebsanleitung für Docker-Stacks (Start/Stop/Logs/Checks).",
        "- Fakten zu Services/Ports/Volumes: siehe `outputs/INVENTORY.md`.",
        ""
    ]
    run += ["## Quick Checks (Prozedur)", ""]
    run += ["### Container-Status", "```bash",
            "docker ps --format 'table {{.Names}}\\t{{.Status}}\\t{{.Ports}}'",
            "```", ""]
    run += ["### Stack starten/stoppen (Beispiel)", "```bash",
            "cd /opt/drupal-stacks/no && docker compose up -d",
            "cd /opt/drupal-stacks/no && docker compose down",
            "```", ""]
    run += ["### Logs", "```bash",
            "cd /opt/drupal-stacks/no && docker compose logs --tail=200 -f",
            "```", ""]
    run += ["### Drupal: Cache-Rebuild (wenn Drush vorhanden)", "```bash",
            "# Beispiel (Containername siehe INVENTORY):",
            "# docker exec -it no-php sh -lc 'cd /var/www/html && ./vendor/bin/drush cr'",
            "```", ""]
    run += ["## Routing-Mode", ""]
    run += ["- Aktueller Mode: `ports` (Stacks auf 127.0.0.1 Ports; Routing/Proxy separat).", ""]
    run += ["## Referenzen", ""]
    run += ["- `outputs/INVENTORY.md`", "- `SYSTEM.md`", ""]

    with open(RUNBOOK, "w", encoding="utf-8") as f:
        f.write("\n".join(run).rstrip() + "\n")

    print("OK: wrote SYSTEM.md and RUNBOOK.md")

if __name__ == "__main__":
    main()
