#!/usr/bin/env bash
# Zero-downtime release for one surface of the UEC platform.
#
#   deploy.sh <api|admin> <git-ref> [app-root]
#
# Layout (per surface):
#   <root>/releases/<timestamp>/   immutable release
#   <root>/shared/.env             surface-specific environment (never in git)
#   <root>/shared/storage/         logs, local uploads, framework cache (persists across releases)
#   <root>/current -> releases/…   atomic symlink switch
#
# Migrations run ONLY on the api surface so the two deployments never race.
set -euo pipefail
# Never fail silently: name the line and command that stopped the deploy.
trap 'echo "deploy.sh failed at line ${LINENO}: ${BASH_COMMAND}" >&2' ERR

SURFACE="${1:?usage: deploy.sh <api|admin> <git-ref> [root]}"
REF="${2:?git ref (tag or commit) required}"
ROOT="${3:-/var/www/apps/uec/${SURFACE}}"
REPO="${UEC_REPO:-git@github.com:uecdev/uec-backend-api.git}"
KEEP="${UEC_KEEP_RELEASES:-5}"
RELEASE="${ROOT}/releases/$(date -u +%Y%m%d%H%M%S)"

log() { printf '\033[1;32m==>\033[0m %s\n' "$*"; }

[[ "$SURFACE" == "api" || "$SURFACE" == "admin" ]] || { echo "surface must be api or admin" >&2; exit 1; }
[[ -f "${ROOT}/shared/.env" ]] || { echo "missing ${ROOT}/shared/.env" >&2; exit 1; }
grep -q "^UEC_SURFACE=${SURFACE}$" "${ROOT}/shared/.env" || { echo "shared/.env must set UEC_SURFACE=${SURFACE}" >&2; exit 1; }
grep -q '^APP_DEBUG=false$' "${ROOT}/shared/.env" || { echo "refusing to deploy with APP_DEBUG enabled" >&2; exit 1; }

log "Fetching ${REF} into ${RELEASE}"
mkdir -p "${ROOT}/releases" "${ROOT}/shared/storage"
# Shallow fetch works for a branch, a tag or a full commit SHA.
git init --quiet "${RELEASE}"
git -C "${RELEASE}" remote add origin "${REPO}"
git -C "${RELEASE}" fetch --quiet --depth 1 origin "${REF}"
git -C "${RELEASE}" checkout --quiet FETCH_HEAD

log "Linking shared state"
rm -rf "${RELEASE}/storage"
ln -s "${ROOT}/shared/storage" "${RELEASE}/storage"
ln -s "${ROOT}/shared/.env" "${RELEASE}/.env"
mkdir -p "${ROOT}/shared/storage"/{app/public,app/private,credentials,framework/{cache,sessions,views},logs}
chmod 750 "${ROOT}/shared/storage/credentials"   # service-account keys (firebase.json): never world-readable

cd "${RELEASE}"
log "Installing PHP dependencies"
composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader --classmap-authoritative

if [[ "$SURFACE" == "admin" ]]; then
  log "Building admin assets"
  npm ci --no-audit --no-fund
  npm run typecheck
  npm run build
  rm -rf node_modules
fi

log "Validating configuration"
php artisan about --only=environment >/dev/null

if [[ "$SURFACE" == "api" ]]; then
  log "Running migrations"
  php artisan migrate --force --no-interaction
  php artisan db:seed --class=Database\\Seeders\\RolesAndPermissionsSeeder --force
  php artisan db:seed --class=Database\\Seeders\\ReferenceDataSeeder --force
fi

log "Caching config, routes, views and events"
php artisan storage:link >/dev/null 2>&1 || true
php artisan optimize

# Only a real, existing release counts as "previous" (none on the first deploy).
PREVIOUS=""
if [[ -L "${ROOT}/current" ]]; then
  PREVIOUS="$(readlink -e "${ROOT}/current" 2>/dev/null || true)"
  [[ "${PREVIOUS}" == "${ROOT}/releases/"* ]] || PREVIOUS=""
fi

switch_to() {
  ln -sfn "$1" "${ROOT}/current.tmp"
  mv -Tf "${ROOT}/current.tmp" "${ROOT}/current"
  sudo -n systemctl reload php8.5-fpm \
    || echo "warning: could not reload php8.5-fpm (add the sudoers rule from docs/DEPLOYMENT.md)" >&2
  if [[ "$SURFACE" == "api" ]]; then
    php "${ROOT}/current/artisan" queue:restart
  fi
}

log "Switching current -> ${RELEASE}"
switch_to "${RELEASE}"

# Checks this server's nginx → PHP-FPM → app, not public DNS: the APP_URL host is pinned to
# 127.0.0.1 and the certificate is not verified (it may not be issued yet). Override the URL
# with UEC_HEALTH_URL in shared/.env if needed.
# A missing key yields "" (grep exits 1 on no match, which pipefail would turn into a silent exit).
env_value() { { grep -E "^$1=" "${ROOT}/shared/.env" || true; } | tail -n1 | cut -d= -f2- | sed -E 's/^"(.*)"$/\1/; s/^'"'"'(.*)'"'"'$/\1/'; }
HEALTH_URL="$(env_value UEC_HEALTH_URL)"
if [[ -z "${HEALTH_URL}" ]]; then
  APP_URL="$(env_value APP_URL)"
  HEALTH_URL="${APP_URL%/}/up"
fi
HEALTH_HOST="$(printf '%s' "${HEALTH_URL}" | sed -E 's#^[a-z]+://([^/:]+).*#\1#')"

log "Health check (${HEALTH_URL} via 127.0.0.1)"
healthy=false
for attempt in 1 2 3 4 5; do
  sleep 2
  if curl -fsS -k -L --max-time 10 \
      --resolve "${HEALTH_HOST}:443:127.0.0.1" --resolve "${HEALTH_HOST}:80:127.0.0.1" \
      "${HEALTH_URL}" >/dev/null; then
    healthy=true
    break
  fi
  echo "  attempt ${attempt} failed" >&2
done

if [[ "${healthy}" != true ]]; then
  if [[ -n "${PREVIOUS}" ]]; then
    echo "health check failed — switching back to $(basename "${PREVIOUS}")" >&2
    switch_to "${PREVIOUS}"
    rm -rf "${RELEASE}"
  else
    echo "health check failed on the first release; leaving it in place (nothing to switch back to)." >&2
    echo "Check nginx (server_name must be ${HEALTH_HOST}) and ${ROOT}/shared/storage/logs." >&2
  fi
  exit 1
fi

log "Pruning old releases (keeping ${KEEP})"
ls -1dt "${ROOT}"/releases/* | tail -n +$((KEEP + 1)) | xargs -r rm -rf

log "Deployed ${REF} to ${SURFACE}"
