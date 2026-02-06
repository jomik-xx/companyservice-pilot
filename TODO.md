# TODO – Sprint Pakete (Reihenfolge)

## Paket 0 (heute Nacht – safe)
1) SYSTEM.md / RUNBOOK.md (Kontext & Regeln)
2) INVENTORY.md (Compose/Traefik/Router/Ports/Volumes)
3) backup.sh + RESTORE.md (Scaffold, morgen aktivieren)
4) Diagnose: Domain-Mix Risiko + Missing Images (Fix-Plan, kein Deploy)

## Paket 1 (morgen – echte Fixes mit Tests)
1) Domain-Mix fix (Traefik router rules / middleware / vhost)
2) Missing images fix (files volume, permissions, base URL, redirects, hotlink)
3) Smoke tests + Rollback-Tag + Snapshot

## Paket 2 (Pipeline Stabilisierung)
1) myshop_pipeline Commands/Prompts prüfen (wordcount/JSON-only/Taxonomie)
2) Kestra flows + SMTP alerting (Shadow Mode)
3) Publish-Workflow: 20 Artikel/Tag manuell -> dann automatisieren

