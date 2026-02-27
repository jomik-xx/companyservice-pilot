#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"

CONTAINER_NAME="${1:-t24-hub-php}"
REPO_MODULE_DIR="${REPO_ROOT}/modules/custom/myshop_pipeline"
LIVE_MODULE_DIR="/var/www/html/modules/custom/myshop_pipeline"
LIVE_MARKER_FILE="${LIVE_MODULE_DIR}/.deploy_marker_sot3"

if [[ ! -d "${REPO_MODULE_DIR}" ]]; then
  echo "Missing module dir: ${REPO_MODULE_DIR}" >&2
  exit 1
fi

REPO_COMMIT="$(cd "${REPO_ROOT}" && git rev-parse HEAD)"
DEPLOYED_AT_UTC="$(date -u '+%Y-%m-%dT%H:%M:%SZ')"

MODULE_SHA="$(
  cd "${REPO_MODULE_DIR}" &&
  find . -type f \
    ! -name '.deploy_marker_sot1' \
    ! -name '.deploy_marker_sot3' \
    -print0 |
  sort -z |
  xargs -0 sha256sum |
  sha256sum |
  awk '{print $1}'
)"

docker exec -i "${CONTAINER_NAME}" sh -lc "rm -rf '${LIVE_MODULE_DIR}' && mkdir -p '${LIVE_MODULE_DIR}'"

tar -C "${REPO_MODULE_DIR}" \
  --exclude='.git' \
  --exclude='.deploy_marker_sot1' \
  --exclude='.deploy_marker_sot3' \
  -cf - . | docker exec -i "${CONTAINER_NAME}" sh -lc "tar -C '${LIVE_MODULE_DIR}' -xf -"

tmp_marker="$(mktemp)"
cat > "${tmp_marker}" <<EOF
source_repo=/root/projects/drupal11
source_commit=${REPO_COMMIT}
module_sha=${MODULE_SHA}
deployed_at_utc=${DEPLOYED_AT_UTC}
deployer_script=tools/deploy_myshop_pipeline_module_to_hub.sh
container=${CONTAINER_NAME}
live_module_dir=${LIVE_MODULE_DIR}
EOF

docker cp "${tmp_marker}" "${CONTAINER_NAME}:${LIVE_MARKER_FILE}"
rm -f "${tmp_marker}"

docker exec -i "${CONTAINER_NAME}" sh -lc "cd /var/www/html && php -d memory_limit=1024M vendor/bin/drush.php --uri=https://myshop7.com cr -y"

echo "Deployed module to ${CONTAINER_NAME}:${LIVE_MODULE_DIR}"
echo "Marker written: ${LIVE_MARKER_FILE}"
echo "Source commit: ${REPO_COMMIT}"
echo "Module sha: ${MODULE_SHA}"
