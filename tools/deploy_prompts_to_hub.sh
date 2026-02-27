#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"

CONTAINER_NAME="${1:-t24-hub-php}"
LIVE_PROMPT_DIR="/var/www/html/modules/custom/myshop_pipeline/prompts"
LIVE_MARKER_FILE="/var/www/html/modules/custom/myshop_pipeline/.deploy_marker_sot1"
SRC_PROMPT_DIR="${REPO_ROOT}/modules/custom/myshop_pipeline/prompts"

if [[ ! -d "${SRC_PROMPT_DIR}" ]]; then
  echo "Missing source prompt dir: ${SRC_PROMPT_DIR}" >&2
  exit 1
fi

for f in fo_generate.txt no_generate.txt tone_remediation.txt finish_rules.txt README.md; do
  if [[ ! -f "${SRC_PROMPT_DIR}/${f}" ]]; then
    echo "Missing source file: ${SRC_PROMPT_DIR}/${f}" >&2
    exit 1
  fi
done

REPO_COMMIT="$(cd "${REPO_ROOT}" && git rev-parse HEAD)"
DEPLOYED_AT_UTC="$(date -u '+%Y-%m-%dT%H:%M:%SZ')"

docker exec -i "${CONTAINER_NAME}" sh -lc "mkdir -p '${LIVE_PROMPT_DIR}'"
docker cp "${SRC_PROMPT_DIR}/." "${CONTAINER_NAME}:${LIVE_PROMPT_DIR}/"

tmp_marker="$(mktemp)"
cat > "${tmp_marker}" <<EOF
source_repo=/root/projects/drupal11
source_commit=${REPO_COMMIT}
deployed_at_utc=${DEPLOYED_AT_UTC}
deployer_script=tools/deploy_prompts_to_hub.sh
container=${CONTAINER_NAME}
live_prompt_dir=${LIVE_PROMPT_DIR}
EOF

docker cp "${tmp_marker}" "${CONTAINER_NAME}:${LIVE_MARKER_FILE}"
rm -f "${tmp_marker}"

echo "Deployed prompts to ${CONTAINER_NAME}:${LIVE_PROMPT_DIR}"
echo "Marker written: ${LIVE_MARKER_FILE}"
echo "Source commit: ${REPO_COMMIT}"
