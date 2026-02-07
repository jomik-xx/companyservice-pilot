#!/usr/bin/env python3
import os, glob
from datetime import datetime

try:
    import yaml
except ImportError:
    raise SystemExit("PyYAML fehlt. Installiere es mit: apt-get update && apt-get install -y python3-yaml")

EVIDENCE_DIR = "/root/projects/drupal11/evidence"
OUT_FILE = "/root/projects/drupal11/outputs/INVENTORY.md"

def nf(v):
    return v if v not in (None, "", [], {}) else "NICHT GEFUNDEN"

def only_env_keys(env):
    # docker-compose allows list or dict
    if env is None:
        return "NICHT GEFUNDEN"
    if isinstance(env, dict):
        return sorted(list(env.keys())) or "NICHT GEFUNDEN"
    if isinstance(env, list):
        keys = []
        for item in env:
            # item can be KEY=VAL or KEY
            if isinstance(item, str):
                keys.append(item.split("=", 1)[0].strip())
        keys = [k for k in keys if k]
        return sorted(list(dict.fromkeys(keys))) or "NICHT GEFUNDEN"
    return "NICHT GEFUNDEN"

def fmt_list(val):
    if val in ("NICHT GEFUNDEN", None):
        return "NICHT GEFUNDEN"
    if isinstance(val, list):
        return val if val else "NICHT GEFUNDEN"
    return "NICHT GEFUNDEN"

def fmt_dict(val):
    if val is None or val == {}:
        return "NICHT GEFUNDEN"
    if isinstance(val, dict):
        return val
    return "NICHT GEFUNDEN"

def main():
    files = sorted(glob.glob(os.path.join(EVIDENCE_DIR, "*.yml")) + glob.glob(os.path.join(EVIDENCE_DIR, "*.yaml")))
    if not files:
        raise SystemExit(f"Keine YAMLs gefunden unter {EVIDENCE_DIR}")

    lines = []
    lines.append("# INVENTORY")
    lines.append("")
    lines.append(f"- Generated: {datetime.utcnow().strftime('%Y-%m-%d %H:%M:%S')} UTC")
    lines.append(f"- Source: `{EVIDENCE_DIR}` (nur Fakten aus YAML)")
    lines.append("")

    for fp in files:
        fname = os.path.basename(fp)
        lines.append(f"## Datei: {fname}")
        lines.append(f"Pfad: `{fp}`")
        lines.append("")

        with open(fp, "r", encoding="utf-8") as f:
            try:
                data = yaml.safe_load(f)
            except Exception as e:
                lines.append(f"**Parse-Fehler:** {e}")
                lines.append("")
                continue

        if not isinstance(data, dict):
            lines.append("**NICHT GEFUNDEN:** Keine Top-Level Map (ungültiges Compose/YAML).")
            lines.append("")
            continue

        version = data.get("version", None)
        services = data.get("services", None)
        networks = data.get("networks", None)
        volumes = data.get("volumes", None)

        lines.append(f"- version: `{nf(version)}`")
        lines.append(f"- services: `{('vorhanden' if isinstance(services, dict) else 'NICHT GEFUNDEN')}`")
        lines.append(f"- networks (top-level): `{('vorhanden' if isinstance(networks, dict) else 'NICHT GEFUNDEN')}`")
        lines.append(f"- volumes (top-level): `{('vorhanden' if isinstance(volumes, dict) else 'NICHT GEFUNDEN')}`")
        lines.append("")

        if not isinstance(services, dict) or not services:
            lines.append("### Services")
            lines.append("NICHT GEFUNDEN")
            lines.append("")
            continue

        lines.append("### Services")
        for s_name, s_cfg in services.items():
            lines.append(f"#### Service: `{s_name}`")
            if not isinstance(s_cfg, dict):
                lines.append("- NICHT GEFUNDEN: Service config ist keine Map")
                lines.append("")
                continue

            image = s_cfg.get("image")
            container_name = s_cfg.get("container_name")
            depends_on = s_cfg.get("depends_on")
            ports = s_cfg.get("ports")
            volumes_m = s_cfg.get("volumes")
            networks_m = s_cfg.get("networks")
            labels = s_cfg.get("labels")
            restart = s_cfg.get("restart")
            healthcheck = s_cfg.get("healthcheck")
            environment = s_cfg.get("environment")

            lines.append(f"- image: `{nf(image)}`")
            lines.append(f"- container_name: `{nf(container_name)}`")
            lines.append(f"- restart: `{nf(restart)}`")

            # depends_on can be list or map
            if isinstance(depends_on, dict):
                lines.append(f"- depends_on: {list(depends_on.keys()) if depends_on else 'NICHT GEFUNDEN'}")
            else:
                lines.append(f"- depends_on: {nf(depends_on)}")

            lines.append(f"- ports: {fmt_list(ports)}")
            lines.append(f"- volumes: {fmt_list(volumes_m)}")

            # networks can be list or map
            if isinstance(networks_m, dict):
                lines.append(f"- networks: {list(networks_m.keys()) if networks_m else 'NICHT GEFUNDEN'}")
            else:
                lines.append(f"- networks: {fmt_list(networks_m)}")

            # labels can be list or dict
            if isinstance(labels, dict):
                lines.append(f"- labels: {labels if labels else 'NICHT GEFUNDEN'}")
            elif isinstance(labels, list):
                lines.append(f"- labels: {labels if labels else 'NICHT GEFUNDEN'}")
            else:
                lines.append(f"- labels: NICHT GEFUNDEN")

            lines.append(f"- environment (keys only): {only_env_keys(environment)}")

            lines.append(f"- healthcheck: {fmt_dict(healthcheck)}")
            lines.append("")

        lines.append("---")
        lines.append("")

    with open(OUT_FILE, "w", encoding="utf-8") as out:
        out.write("\n".join(lines).rstrip() + "\n")

    print(f"OK: wrote {OUT_FILE}")

if __name__ == "__main__":
    main()
