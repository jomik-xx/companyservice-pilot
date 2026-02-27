# Changelog

## pipeline-2026.02.28-01
Date: 2026-02-28

### Fixed
- Dateline validator stability: deterministic dateline enforcement/reposition in publish finish to prevent late/missed dateline contract breaks.
- Dateline quality gate now normalizes BOM/NBSP/whitespace before regex match to avoid hidden-character false negatives.
- Dateline gate now validates against normalized body text (instead of a short prefix window), eliminating prefix-cut false negatives.

## pipeline-2026.02.26-01
Date: 2026-02-26

### Added
- T10: Preflight taxonomy sync before dispatch (exact-name lookup/create) with reporting and feature flag.
- T11: Editorial review queue and review state transition commands (`myshop:review-queue`, `myshop:review-mark-ready`).
- T12: Quality gates command (`myshop:quality-check`) and gate enforcement before `ready_to_publish`.
- T13: Remote review UX support via dispatch-mapped metadata fields (`field_pipeline_source`, `field_review_codes`, `field_review_note`) for FO/NO queue views.
- T14: Manual-only publish command (`myshop:publish-remote`) with strict preflight and `--dry-run`.
- T16: Optional release safe mode (`MYSHOP_PIPELINE_SAFE_MODE` / `state myshop_pipeline.safe_mode`) that blocks dispatch and publish actions.

### Changed
- Dispatch logic is idempotent-first and uses create/update mode reporting.
- Review and quality checks are deterministic and machine-filterable through reason codes.
- Pipeline now has reproducible release and rollback procedures (Git-first).

### Notes (Tickets 1-9)
- Earlier stabilization tracks covered generation auth/secrets hardening, dispatch ordering, idempotency, draft-only policy, guardrails, timers/observability, dedup, recovery state machine, and taxonomy sync groundwork.
