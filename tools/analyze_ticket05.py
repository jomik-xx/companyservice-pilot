#!/usr/bin/env python3
import os, re
from datetime import datetime

try:
    import yaml
except Exception:
    yaml = None

EVID = "evidence"
OUT  = "outputs/DIAGNOSE_TICKET05.md"

def read_text(path):
    with open(path, "r", encoding="utf-8", errors="replace") as f:
        return f.read()

def list_files():
    out = []
    for root, _, files in os.walk(EVID):
        for fn in files:
            out.append(os.path.join(root, fn))
    return sorted(out)

def load_yaml(path):
    if yaml is None:
        return None, "PyYAML NICHT GEFUNDEN"
    try:
        with open(path, "r", encoding="utf-8", errors="replace") as f:
            return yaml.safe_load(f), None
    except Exception as e:
        return None, f"YAML parse error: {e}"

def md_escape(s):
    return s.replace("`", "\\`")

def extract_compose(compose_path):
    data, err = load_yaml(compose_path)
    facts = {
        "file": compose_path,
        "parse_error": err,
        "services": {},
    }
    if not isinstance(data, dict):
        return facts
    services = data.get("services")
    if not isinstance(services, dict):
        return facts

    for sname, scfg in services.items():
        if not isinstance(scfg, dict):
            continue
        labels = scfg.get("labels")
        labels_list = []
        if isinstance(labels, dict):
            for k, v in labels.items():
                labels_list.append(f"{k}={v}")
        elif isinstance(labels, list):
            labels_list = [str(x) for x in labels]
        else:
            labels_list = "NICHT GEFUNDEN"

        facts["services"][sname] = {
            "image": scfg.get("image", "NICHT GEFUNDEN"),
            "container_name": scfg.get("container_name", "NICHT GEFUNDEN"),
            "ports": scfg.get("ports", "NICHT GEFUNDEN"),
            "volumes": scfg.get("volumes", "NICHT GEFUNDEN"),
            "labels": labels_list,
        }
    return facts

def extract_nginx(nginx_path):
    txt = read_text(nginx_path)
    out = {
        "file": nginx_path,
        "server_names": [],
        "listens": [],
        "has_default_server": ("default_server" in txt),
        "has_files_path": bool(re.search(r"/sites/default/files", txt)),
        "has_styles_path": bool(re.search(r"/sites/default/files/styles", txt)),
        "has_php_location": bool(re.search(r"location\s+~\s*\\\.php", txt)),
    }
    for m in re.finditer(r"(?m)^\s*server_name\s+([^;]+);", txt):
        out["server_names"].append(m.group(1).strip())
    for m in re.finditer(r"(?m)^\s*listen\s+([^;]+);", txt):
        out["listens"].append(m.group(1).strip())
    return out

def traefik_indicators(compose_facts):
    lines = []
    for cf in compose_facts:
        for sname, scfg in cf.get("services", {}).items():
            labels = scfg.get("labels")
            if labels == "NICHT GEFUNDEN":
                continue
            for lab in labels:
                s = str(lab)
                if ".rule=" in s or "Host(" in s or "HostRegexp(" in s or ".priority=" in s or ".middlewares=" in s:
                    lines.append(f"- `{os.path.basename(cf['file'])}` service `{sname}`: `{md_escape(s)}`")
    return lines

def ro_mounts(compose_facts):
    out = []
    for cf in compose_facts:
        for sname, scfg in cf.get("services", {}).items():
            vols = scfg.get("volumes")
            if not isinstance(vols, list):
                continue
            ro = [v for v in vols if isinstance(v, str) and v.endswith(":ro")]
            if ro:
                out.append(f"- `{os.path.basename(cf['file'])}` service `{sname}` read-only mounts: {ro}")
    return out

def main():
    now = datetime.utcnow().strftime("%Y-%m-%d %H:%M:%S UTC")

    files = list_files()
    compose_files = [f for f in files if f.endswith(".compose.yml") or f.endswith(".compose.yaml")]
    nginx_files   = [f for f in files if f.endswith(".nginx.conf")]

    compose_facts = [extract_compose(f) for f in compose_files]
    nginx_facts   = [extract_nginx(f) for f in nginx_files]

    dom_lines = traefik_indicators(compose_facts)
    for nf in nginx_facts:
        if nf["has_default_server"]:
            dom_lines.append(f"- `{os.path.basename(nf['file'])}`: enthält `default_server` (Indikator).")

    img_lines = []
    for nf in nginx_facts:
        img_lines.append(
            f"- `{os.path.basename(nf['file'])}`: "
            f"server_name={nf['server_names'] or 'NICHT GEFUNDEN'}, "
            f"listen={nf['listens'] or 'NICHT GEFUNDEN'}, "
            f"files_ref={'JA' if nf['has_files_path'] else 'NEIN'}, "
            f"styles_ref={'JA' if nf['has_styles_path'] else 'NEIN'}, "
            f"php_location={'JA' if nf['has_php_location'] else 'NEIN'}"
        )

    mounts_lines = ro_mounts(compose_facts)

    md = []
    md += ["# DIAGNOSE — Ticket 05 (Domain-Mix & Missing Images)", ""]
    md += [f"- Generated: {now}", "- Quelle: `evidence/` (nur Fakten)", ""]
    md += ["## Evidence Dateien (gefunden)", ""]
    md += ["### Compose"]
    md += [f"- `{md_escape(p)}`" for p in compose_files] if compose_files else ["- NICHT GEFUNDEN"]
    md += ["", "### Nginx"]
    md += [f"- `{md_escape(p)}`" for p in nginx_files] if nginx_files else ["- NICHT GEFUNDEN"]
    md += ["", "## 1) Domain-Mix — Fakten/Indikatoren"]
    md += dom_lines if dom_lines else ["- NICHT GEFUNDEN (keine Traefik rule/host Labels gefunden; kein default_server Hinweis)"]
    md += ["", "## 2) Missing Images / Image Styles — Fakten/Indikatoren"]
    md += img_lines if img_lines else ["- NICHT GEFUNDEN (keine nginx.conf evidence)"]
    md += ["", "### Volume/Mount Hinweise (read-only)"]
    md += mounts_lines if mounts_lines else ["- NICHT GEFUNDEN"]
    md += ["", "## 3) Next Evidence Needed (falls noch unklar)"]
    md += [
        "- Traefik dynamic config (falls Router nicht über Labels kommt): z.B. `dynamic/*.yml` oder mounted config files.",
        "- Falls Domain-Mix weiter passiert: `docker inspect` der Traefik Container Labels (später, wenn wir dürfen).",
        "- Für Images: Drupal `sites/default/files` Pfad + Permissions (später).",
    ]
    md.append("")

    os.makedirs(os.path.dirname(OUT), exist_ok=True)
    with open(OUT, "w", encoding="utf-8") as f:
        f.write("\n".join(md))

    print("OK:", OUT)

if __name__ == "__main__":
    main()
