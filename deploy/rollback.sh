#!/usr/bin/env bash
# Roll a surface back to its previous release (code only).
#
#   rollback.sh <api|admin> [root]
#
# Database migrations are NOT reversed automatically: every migration in this
# project is additive, so the previous release runs against the newer schema.
# If a release ever ships a destructive migration, restore from the pre-deploy
# database snapshot instead (see docs/DEPLOYMENT.md §Backups).
set -euo pipefail

SURFACE="${1:?usage: rollback.sh <api|admin> [root]}"
ROOT="${2:-/var/www/apps/uec/${SURFACE}}"

# Release names are UTC timestamps, so name order is deploy order.
CURRENT="$(readlink -e "${ROOT}/current" 2>/dev/null || true)"
RELEASES="$(find "${ROOT}/releases" -mindepth 1 -maxdepth 1 -type d | sort)"
if [[ -n "${CURRENT}" ]]; then
  PREVIOUS="$(printf '%s\n' "${RELEASES}" | awk -v c="${CURRENT}" '$0 < c' | tail -n 1)"
else
  PREVIOUS="$(printf '%s\n' "${RELEASES}" | tail -n 1)"   # current is broken: use the newest release
fi
[[ -n "${PREVIOUS}" ]] || { echo "no previous release to roll back to" >&2; exit 1; }

echo "Rolling ${SURFACE} back: $(basename "${CURRENT}") -> $(basename "${PREVIOUS}")"
ln -sfn "${PREVIOUS}" "${ROOT}/current.tmp"
mv -Tf "${ROOT}/current.tmp" "${ROOT}/current"

cd "${ROOT}/current"
php artisan optimize
sudo -n systemctl reload php8.5-fpm || echo "warning: could not reload php8.5-fpm" >&2
[[ "$SURFACE" == "api" ]] && php artisan queue:restart

echo "Rolled back. Investigate ${CURRENT} before redeploying."
