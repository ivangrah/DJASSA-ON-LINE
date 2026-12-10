#!/usr/bin/env bash
# Prépare les dossiers de journaux des 5 services sous /var/log/djassa.
# À exécuter une fois sur le serveur, en root, avant le premier démarrage.
# Idempotent : peut être relancé sans danger, il réapplique propriétaire et mode.
set -euo pipefail

# Garde root : aucune écriture n'est tentée avant ce contrôle.
if [[ "${EUID}" -ne 0 ]]; then
  echo "Erreur : ce script est à lancer en root sur le serveur." >&2
  exit 1
fi

GROUP_NAME="djassa-logs"
OWNER="10001:djassa-logs"
MODE="2750"
BASE_DIR="/var/log/djassa"
SERVICES=(
  "auth-subscription-service"
  "catalog-boutique-service"
  "escrow-payment-service"
  "notification-chat-service"
  "troc-engine-service"
)

# Crée le groupe seulement s'il est absent.
if ! getent group "${GROUP_NAME}" >/dev/null; then
  groupadd "${GROUP_NAME}"
fi

# Crée chaque dossier et (ré)applique propriétaire et mode 2750
# (setgid : les fichiers créés héritent du groupe djassa-logs).
DIRS=()
for service in "${SERVICES[@]}"; do
  dir="${BASE_DIR}/${service}"
  mkdir -p "${dir}"
  chown "${OWNER}" "${dir}"
  chmod "${MODE}" "${dir}"
  DIRS+=("${dir}")
done

# Vérification affichée : les 5 dossiers doivent être en 10001:djassa-logs, mode 2750.
ls -ld "${DIRS[@]}"
