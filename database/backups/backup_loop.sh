#!/bin/sh
# Sauvegarde logique quotidienne des 5 bases Djassa (service compose `db-backup`).
#
# - pg_dump custom (compressé, --no-owner) de chaque base vers /backups (volume nommé pgbackups) ;
# - écriture atomique : dump en `.tmp`, vérifié par `pg_restore --list`, puis renommé ;
# - rétention : suppression des dumps de plus de BACKUP_RETENTION_DAYS jours (défaut 7) ;
# - boucle : un cycle au démarrage puis toutes les BACKUP_INTERVAL_SECONDS (défaut 86400 = 24 h) ;
# - `--once` : exécute un seul cycle et sort (tests / rétention).
#
# Variables : PGHOST, PGUSER, PGPASSWORD (connexion), BACKUP_RETENTION_DAYS,
#              BACKUP_INTERVAL_SECONDS, BACKUP_DATABASES (liste séparée par espaces).
set -eu

BACKUP_DIR="${BACKUP_DIR:-/backups}"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-7}"
INTERVAL_SECONDS="${BACKUP_INTERVAL_SECONDS:-86400}"
DATABASES="${BACKUP_DATABASES:-djassa_auth_db djassa_catalog_db djassa_troc_db djassa_escrow_db djassa_chat_db}"

log() { echo "[$(date -u +%Y-%m-%dT%H:%M:%SZ)] db-backup: $*"; }

cycle() {
  STAMP="$(date -u +%Y%m%d-%H%M%S)"
  OK=0
  KO=0
  for DB in $DATABASES; do
    OUT="${BACKUP_DIR}/${DB}_${STAMP}.dump"
    if pg_dump --format=custom --no-owner --file="${OUT}.tmp" "$DB" \
       && pg_restore --list "${OUT}.tmp" >/dev/null 2>&1; then
      mv "${OUT}.tmp" "$OUT"
      log "OK    ${DB} -> $(basename "$OUT") ($(wc -c < "$OUT") octets)"
      OK=$((OK + 1))
    else
      rm -f "${OUT}.tmp"
      log "ECHEC ${DB} : dump non conservé (base absente ou erreur pg_dump)"
      KO=$((KO + 1))
    fi
  done

  N=0
  for F in $(find "$BACKUP_DIR" -name 'djassa_*.dump' -type f -mtime "+${RETENTION_DAYS}" 2>/dev/null); do
    rm -f "$F"
    log "rétention: supprimé $(basename "$F") (plus de ${RETENTION_DAYS} jours)"
    N=$((N + 1))
  done
  log "cycle terminé: ${OK} dump(s) OK, ${KO} échec(s), ${N} ancien(s) purgé(s), rétention=${RETENTION_DAYS}j"
}

mkdir -p "$BACKUP_DIR"

if [ "${1:-}" = "--once" ]; then
  log "mode --once : un seul cycle"
  cycle
  exit 0
fi

log "démarrage: hôte=${PGHOST:-localhost} dossier=${BACKUP_DIR} rétention=${RETENTION_DAYS}j intervalle=${INTERVAL_SECONDS}s"
while :; do
  cycle
  log "prochain cycle dans ${INTERVAL_SECONDS}s"
  sleep "$INTERVAL_SECONDS"
done
