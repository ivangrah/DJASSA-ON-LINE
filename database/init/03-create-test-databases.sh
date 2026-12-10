#!/usr/bin/env bash
# Crée les bases de test isolées (*_test) pour la suite ./test/run-all.sh.
#
# Pourquoi ce script existe : database/init/01-create-databases.sql ne crée que
# les bases de DÉVELOPPEMENT (djassa_*_db). Or test/run-all.sh force
# DB_DATABASE=<service>_test : sans ces bases, les 5 suites PHPUnit échouent
# toutes en erreur de connexion (donc « 55 tests / 0 assertion » — un échec
# d'infrastructure, pas un défaut applicatif).
#
# Les bases de test sont clones des bases de dev (schéma + tables, sans les
# données de production). Elles appartiennent au rôle postgres (utilisé par
# PHPUnit) et ne sont JAMAIS utilisées par les services en fonctionnement :
# chaque service pointe sur djassa_<domain>_db via son .env.
#
# Le mot de passe superuser est lu dans le .env racine (POSTGRES_PASSWORD).
# Usage : ./database/init/03-create-test-databases.sh
set -uo pipefail

RACINE="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_ROOT="$RACINE/.env"

if [[ ! -f "$ENV_ROOT" ]]; then
  echo "! $ENV_ROOT introuvable — impossible de lire POSTGRES_PASSWORD." >&2
  exit 1
fi

# Lecture de la valeur SANS l'afficher (jamais de secret dans les logs).
export PGPASSWORD="$(grep -E '^POSTGRES_PASSWORD=' "$ENV_ROOT" | head -1 | cut -d= -f2- | tr -d '"'"'"'')"
if [[ -z "$PGPASSWORD" ]]; then
  echo "! POSTGRES_PASSWORD absent de $ENV_ROOT." >&2
  exit 1
fi

PGHOST="${PGHOST:-postgres}"
PGPORT="${PGPORT:-5432}"
PGUSER="${PGUSER:-postgres}"
export PGHOST PGPORT PGUSER

PSQL=(psql -d postgres -v ON_ERROR_STOP=1 -tAc)

echo "=== Initialisation des bases de test ==="

PAIRS=(
  "djassa_auth_db:djassa_auth_test"
  "djassa_catalog_db:djassa_catalog_test"
  "djassa_escrow_db:djassa_escrow_test"
  "djassa_chat_db:djassa_chat_test"
  "djassa_troc_db:djassa_troc_test"
)

for pair in "${PAIRS[@]}"; do
  dev="${pair%%:*}"
  test="${pair##*:}"

  if [[ "$("${PSQL[@]}" "SELECT 1 FROM pg_database WHERE datname='${test}'")" == "1" ]]; then
    echo "  · ${test} existe déjà — conservée"
    continue
  fi

  if [[ "$("${PSQL[@]}" "SELECT 1 FROM pg_database WHERE datname='${dev}'")" != "1" ]]; then
    echo "  ! ${dev} absente — ${test} non créée (base dev manquante)"
    continue
  fi

  # CREATE DATABASE ... TEMPLATE exige qu'aucune session ne soit ouverte sur
  # la base modèle : on tente le clone, on retombe sur une base vide sinon
  # (les migrations PHPUnit reconstruisent le schéma).
  if "${PSQL[@]}" "SELECT format('CREATE DATABASE %I WITH TEMPLATE %I', '${test}', '${dev}') WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = '${test}')" >/dev/null 2>&1 \
     || "${PSQL[@]}" "CREATE DATABASE ${test}" >/dev/null 2>&1; then
    echo "  ✓ ${test} créée"
  else
    echo "  ! ${test} non créée"
  fi
done

echo "=== Terminé ==="
