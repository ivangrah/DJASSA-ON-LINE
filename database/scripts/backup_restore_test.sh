#!/usr/bin/env bash
# Test de sauvegarde/restauration prouvé — Djassa Online (lot DBA, lecture métier nulle).
#
# Dump custom d'une base DEV choisie (défaut : djassa_troc_db, la plus petite au
# diagnostic du 2026-12-05) via le conteneur PostgreSQL, restauration dans une base
# TEMPORAIRE nommée <base>_restore_test, comparaison des comptages de lignes de
# toutes les tables métier (hors migrations) source vs restaurée, suppression de la
# base temporaire, verdict PASS/FAIL chiffré.
#
# Garde-fous : source limitée à la liste blanche des 5 bases dev ; la restauration
# et le DROP ne visent QUE le suffixe _restore_test ; aucune écriture sur la source.
# Usage : bash database/scripts/backup_restore_test.sh [base_dev]
set -euo pipefail

BASE="${1:-djassa_troc_db}"
CONTAINER="${PG_CONTAINER:-djassa-postgres-1}"
DATE_STAMP="$(date +%Y%m%d-%H%M%S)"
mkdir -p /tmp/opencode
DUMP_HOST="/tmp/opencode/backup-test-${BASE}-${DATE_STAMP}.dump"
CONTAINER_DUMP="/tmp/$(basename "${DUMP_HOST}")"
TEMP_DB="${BASE}_restore_test"

psql_db() { # psql_db <base> <sql>
  docker exec "${CONTAINER}" psql -U postgres -d "$1" -v ON_ERROR_STOP=1 -At -c "$2"
}

nettoyage() {
  # Ne supprime QUE la base temporaire (garde-fou suffixe + nom exact attendu).
  case "${TEMP_DB}" in
    *_restore_test)
      docker exec "${CONTAINER}" psql -U postgres -d postgres -At \
        -c "DROP DATABASE IF EXISTS \"${TEMP_DB}\" WITH (FORCE);" >/dev/null 2>&1 || true
      ;;
  esac
  docker exec "${CONTAINER}" rm -f "${CONTAINER_DUMP}" >/dev/null 2>&1 || true
}
trap nettoyage EXIT

# --- 0. Gardes : source dev en liste blanche, cible temporaire suffixée ---
case "${BASE}" in
  djassa_auth_db|djassa_catalog_db|djassa_escrow_db|djassa_troc_db|djassa_chat_db) ;;
  *)
    echo "FAIL: base source non autorisée (liste blanche dev uniquement) : ${BASE}" >&2
    exit 2
    ;;
esac
case "${TEMP_DB}" in
  *_restore_test) ;;
  *)
    echo "FAIL: nom de base temporaire invalide : ${TEMP_DB}" >&2
    exit 2
    ;;
esac
[ "${TEMP_DB}" != "${BASE}" ] || { echo "FAIL: cible = source, interdit." >&2; exit 2; }

echo "== Test sauvegarde/restauration =="
echo "Base source (dev, lecture seule) : ${BASE}"
echo "Base temporaire (restauration)   : ${TEMP_DB}"
echo "Dump local                       : ${DUMP_HOST}"

EXISTE="$(psql_db postgres "SELECT count(*) FROM pg_database WHERE datname='${BASE}';")"
[ "${EXISTE}" = "1" ] || { echo "FAIL: base source introuvable : ${BASE}" >&2; exit 1; }

# --- 1. Dump custom via le conteneur PostgreSQL ---
docker exec "${CONTAINER}" pg_dump -U postgres --format=custom --no-owner \
  --file="${CONTAINER_DUMP}" "${BASE}"
docker cp "${CONTAINER}:${CONTAINER_DUMP}" "${DUMP_HOST}"
docker exec "${CONTAINER}" rm -f "${CONTAINER_DUMP}"
[ -s "${DUMP_HOST}" ] || { echo "FAIL: dump vide ou absent : ${DUMP_HOST}" >&2; exit 1; }
echo "Dump OK : $(stat -c %s "${DUMP_HOST}") octets"

# --- 2. Base temporaire neuve (template0) puis restauration ---
psql_db postgres "DROP DATABASE IF EXISTS \"${TEMP_DB}\" WITH (FORCE);"
psql_db postgres "CREATE DATABASE \"${TEMP_DB}\" TEMPLATE template0;"
docker cp "${DUMP_HOST}" "${CONTAINER}:${CONTAINER_DUMP}"
set +e
docker exec "${CONTAINER}" pg_restore --exit-on-error --clean --if-exists --no-owner \
  -U postgres -d "${TEMP_DB}" "${CONTAINER_DUMP}"
RC_RESTORE=$?
set -e
docker exec "${CONTAINER}" rm -f "${CONTAINER_DUMP}"
echo "pg_restore exit=${RC_RESTORE}"
if [ "${RC_RESTORE}" -ne 0 ]; then
  echo "VERDICT: FAIL — restauration en erreur (exit ${RC_RESTORE}), base temporaire supprimée par le piège de nettoyage."
  exit 1
fi

# --- 3. Comparaison des comptages (tables métier hors migrations) ---
ECARTS=0
NB_TABLES=0
for TABLE in $(psql_db "${BASE}" "SELECT tablename FROM pg_tables WHERE schemaname='public' AND tablename<>'migrations' ORDER BY tablename;"); do
  if ! [[ "${TABLE}" =~ ^[a-z_][a-z0-9_]*$ ]]; then
    echo "FAIL: nom de table inattendu, comparaison interrompue : ${TABLE}" >&2
    exit 1
  fi
  NB_TABLES=$((NB_TABLES + 1))
  N_SOURCE="$(psql_db "${BASE}" "SELECT count(*) FROM ${TABLE};")"
  N_RESTO="$(psql_db "${TEMP_DB}" "SELECT count(*) FROM ${TABLE};")"
  if [ "${N_SOURCE}" = "${N_RESTO}" ]; then
    echo "  ${TABLE}: source=${N_SOURCE} restaurée=${N_RESTO} OK"
  else
    echo "  ${TABLE}: source=${N_SOURCE} restaurée=${N_RESTO} ÉCART"
    ECARTS=$((ECARTS + 1))
  fi
done

# --- 4. Verdict (la base temporaire est supprimée par le piège EXIT) ---
if [ "${ECARTS}" -eq 0 ] && [ "${NB_TABLES}" -gt 0 ]; then
  echo "VERDICT: PASS — ${NB_TABLES} table(s) comparée(s), 0 écart, restauration exit=0. Base temporaire ${TEMP_DB} supprimée au nettoyage."
  exit 0
fi
echo "VERDICT: FAIL — ${ECARTS} écart(s) sur ${NB_TABLES} table(s) comparée(s)."
exit 1
