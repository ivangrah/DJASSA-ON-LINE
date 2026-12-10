#!/usr/bin/env bash
# Smoke test sécurité Djassa : prouve qu'une requête suspecte est journalisée
# dans le journal de sécurité du service, avec LE MÊME request_id que la réponse.
#
# Usage : ops/security-smoke.sh <url_base> <service>
# Variables optionnelles : SMOKE_LOG_DIR (défaut /var/log/djassa/<service>),
#                          SMOKE_TIMEOUT_SECONDS (défaut 10).
# Aucun sudo dans ce script.
set -euo pipefail

if [ "$#" -ne 2 ]; then
  echo "Usage: $0 <url_base> <service>" >&2
  exit 2
fi

URL_BASE="${1%/}"
SERVICE="$2"
LOG_DIR="${SMOKE_LOG_DIR:-/var/log/djassa/${SERVICE}}"
DELAI="${SMOKE_TIMEOUT_SECONDS:-10}"

command -v curl >/dev/null 2>&1 || { echo "ECHEC: curl requis" >&2; exit 1; }

entetes="$(mktemp)"
trap 'rm -f "${entetes}"' EXIT

code_http="$(curl -sS -D "${entetes}" -o /dev/null -w '%{http_code}' --max-time 5 "${URL_BASE}/up?q=../etc/passwd" || true)"
request_id="$(grep -i '^x-request-id:' "${entetes}" | head -1 | tr -d '\r' | awk '{print $2}' || true)"

if [ -z "${request_id}" ]; then
  echo "ECHEC: aucun X-Request-Id reçu (HTTP ${code_http:-?}) depuis ${URL_BASE}" >&2
  echo "Causes probables: service injoignable, SecurityTelemetry non enregistrée en premier, URL incorrecte." >&2
  exit 1
fi

echo "HTTP ${code_http} - X-Request-Id=${request_id}"
echo "Attente de input.suspicious dans ${LOG_DIR}/security-*.log (max ${DELAI}s)..."

if [ ! -d "${LOG_DIR}" ]; then
  echo "ECHEC: dossier absent: ${LOG_DIR}" >&2
  echo "Causes probables: montage absent (/var/log/djassa/${SERVICE} non monté dans le conteneur), service mal nommé." >&2
  exit 1
fi
if ! compgen -G "${LOG_DIR}/security-*.log" >/dev/null; then
  echo "ECHEC: aucun security-*.log dans ${LOG_DIR}" >&2
  echo "Causes probables: montage absent, ou canal security sans événement." >&2
  exit 1
fi
premier_log="$(compgen -G "${LOG_DIR}/security-*.log" | head -1)"
if [ ! -r "${premier_log}" ]; then
  echo "ECHEC: journal illisible: ${premier_log}" >&2
  echo "Droits requis: appartenir au groupe djassa-logs (ou au propriétaire du dossier)." >&2
  echo "Relance avec: newgrp djassa-logs   (ou: sg djassa-logs -c '$0 $1 $2')" >&2
  echo "Diagnostic: ls -la ${LOG_DIR}" >&2
  exit 1
fi

debut=$(date +%s)
while :; do
  if grep -h "\"request_id\":\"${request_id}\"" "${LOG_DIR}"/security-*.log 2>/dev/null | grep -q '"event":"input.suspicious"'; then
    echo "OK: input.suspicious journalisé pour request_id=${request_id}"
    exit 0
  fi
  if [ $(( $(date +%s) - debut )) -ge "${DELAI}" ]; then
    echo "ECHEC: pas de input.suspicious avec request_id=${request_id} après ${DELAI}s" >&2
    echo "Causes probables:" >&2
    echo " - UID PHP-FPM (conteneur) différent du propriétaire de ${LOG_DIR}" >&2
    echo " - montage /var/log/djassa/${SERVICE} absent dans le conteneur" >&2
    echo " - permissions: groupe djassa-logs manquant" >&2
    echo "Diagnostic: docker compose top ${SERVICE}; id; ls -la ${LOG_DIR}" >&2
    exit 1
  fi
  sleep 1
done
