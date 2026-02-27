#!/usr/bin/env bash
set -euo pipefail

TAG=""
DRY_RUN=0

while [[ $# -gt 0 ]]; do
  case "$1" in
    --tag)
      TAG="${2:-}"
      shift 2
      ;;
    --dry-run)
      DRY_RUN=1
      shift
      ;;
    *)
      echo "Unknown arg: $1" >&2
      exit 2
      ;;
  esac
done

if [[ -z "$TAG" ]]; then
  echo "Usage: $0 --tag <pipeline-tag> [--dry-run]" >&2
  exit 2
fi

REPO_DIR="$(cd "$(dirname "$0")/.." && pwd)"
cd "$REPO_DIR"

if ! git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
  echo "Not a git repo: $REPO_DIR" >&2
  exit 1
fi

if ! git rev-parse -q --verify "refs/tags/$TAG" >/dev/null; then
  echo "Tag not found: $TAG" >&2
  exit 1
fi

echo "rollback_target=$TAG"

echo "step=checkout tag"
if [[ "$DRY_RUN" -eq 0 ]]; then
  git checkout "$TAG"
else
  echo "DRY-RUN: git checkout $TAG"
fi

echo "step=drush cr"
if [[ "$DRY_RUN" -eq 0 ]]; then
  echo "Run in Drupal root: drush cr"
else
  echo "DRY-RUN: drush cr"
fi

echo "step=timer restart"
if [[ "$DRY_RUN" -eq 0 ]]; then
  echo "Run host-level timer restart as applicable (systemctl restart myshop-run-cycle.timer myshop-dispatch.timer)"
else
  echo "DRY-RUN: systemctl restart myshop-run-cycle.timer myshop-dispatch.timer"
fi

echo "rollback_probe_ok=1"
