#!/usr/bin/env bash
# Génère les secrets du service séquestre (PIN, webhook GeniusPay, API interne).
# N'écrase JAMAIS un .env existant : dans ce cas, le script s'arrête et affiche la marche à suivre.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SERVICE_DIR="${ROOT_DIR}/services/escrow-payment-service"
ENV_FILE="${SERVICE_DIR}/.env"
ENV_EXAMPLE="${SERVICE_DIR}/.env.example"

if [[ ! -f "${ENV_EXAMPLE}" ]]; then
  echo "Modèle introuvable : ${ENV_EXAMPLE}" >&2
  exit 1
fi

if [[ -f "${ENV_FILE}" ]]; then
  echo "Le fichier ${ENV_FILE} existe déjà : rien n'a été écrasé." >&2
  echo "Pour renouveler un secret, modifiez-le à la main dans ce fichier." >&2
  echo "Variables concernées : PIN_PEPPER, GENIUSPAY_WEBHOOK_SECRET, DJASSA_INTERNAL_SIGNING_KEY." >&2
  exit 1
fi

if ! command -v openssl >/dev/null 2>&1; then
  echo "openssl est requis pour générer les secrets." >&2
  exit 1
fi

generer_secret() {
  openssl rand -hex 32
}

PIN_PEPPER="$(generer_secret)"
GENIUSPAY_WEBHOOK_SECRET="$(generer_secret)"
DJASSA_INTERNAL_SIGNING_KEY="$(generer_secret)"

cp "${ENV_EXAMPLE}" "${ENV_FILE}"

remplacer_valeur() {
  local nom="$1"
  local valeur="$2"

  if grep -q "^${nom}=" "${ENV_FILE}"; then
    sed -i "s|^${nom}=.*|${nom}=${valeur}|" "${ENV_FILE}"
  else
    printf '\n%s=%s\n' "${nom}" "${valeur}" >> "${ENV_FILE}"
  fi
}

remplacer_valeur PIN_PEPPER "${PIN_PEPPER}"
remplacer_valeur GENIUSPAY_WEBHOOK_SECRET "${GENIUSPAY_WEBHOOK_SECRET}"
remplacer_valeur DJASSA_INTERNAL_SIGNING_KEY "${DJASSA_INTERNAL_SIGNING_KEY}"

chmod 600 "${ENV_FILE}"

cat <<EOF
Fichier ${ENV_FILE} créé (droits 600) avec trois secrets aléatoires de 32 octets :
  - PIN_PEPPER
  - GENIUSPAY_WEBHOOK_SECRET
  - DJASSA_INTERNAL_SIGNING_KEY

Étapes suivantes :
  1. Générer APP_KEY : cd services/escrow-payment-service && php artisan key:generate
  2. Renseigner GENIUSPAY_API_KEY et GENIUSPAY_API_SECRET fournis par GeniusPay.
  3. Ne jamais committer .env (déjà ignoré par git).
EOF
