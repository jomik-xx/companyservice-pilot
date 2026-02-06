# RUNBOOK.md – Betrieb / Änderungen / Rollback

## Grundprinzip
1) Backup (mindestens DB + files)
2) Änderung (klein, klarer Scope)
3) Smoke Tests
4) Commit/Tag (oder Snapshot)
5) Erst dann nächster Schritt

## tmux (damit Tasks weiterlaufen)
- Session starten: tmux new -s codex
- Detach: Ctrl+b dann d
- Wieder rein: tmux attach -t codex
- Sessions: tmux ls

## Notfall-Stopp (schnell)
- Betroffene Container stoppen (im richtigen Stack-Ordner):
  docker compose stop
- Logs prüfen:
  docker logs --tail=200 <container>
- Rollback:
  - Wenn Git: git reset --hard <commit>
  - Danach: docker compose up -d

## Was nachts erlaubt ist
- Doku & Inventar
- Backup-Skripte erstellen
- Diagnoseberichte & Fix-Plan
- KEINE riskanten Deploys ohne menschliches Go

