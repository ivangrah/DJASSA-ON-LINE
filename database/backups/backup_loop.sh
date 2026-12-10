#!/bin/sh
# Sauvegarde logique quotidienne des 5 bases Djassa (service compose `db-backup`).
#
# - pg_dump custom (compressé, --no-owner) de chaque base vers /backups (volume nommé pgbackups) ;
# - écriture atomique : dump en `.tmp`, vérifié par `pg_restore --list`, puis renommé ;
# - attente DNS bornée (getent ×30/2s) avant le 1er dump + retry par base (3×5s) ;
# - état : fichier daté backup_state_<horodatage>.txt dans le volume (OK/ECHEC par base) ;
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

# Attente DNS bornée (30 tentatives × 2 s) AVANT le premier dump.
# Cause prouvée 2026-12-10 : au (re)démarrage du conteneur, le DNS embarqué
# Docker répond temporairement « Try again » (EAI_AGAIN) à « postgres »,
# absent de depends_on pourtant sain ; sans attente, les 5 dumps échouaient.
wait_for_dns() {
  DNS_HOST="${PGHOST:-postgres}"
  TRY=0
  while [ "$TRY" -lt 30 ]; do
    if getent hosts "$DNS_HOST" >/dev/null 2>&1; then
      log "DNS OK: ${DNS_HOST} résolu (tentative $((TRY + 1))/30)"
      return 0
    fi
    TRY=$((TRY + 1))
    log "DNS pas encore prêt pour ${DNS_HOST} (tentative ${TRY}/30), attente 2s"
    sleep 2
  done
  log "ECHEC DNS: ${DNS_HOST} non résolu après 30 tentatives"
  return 1
}

cycle() {
  STAMP="$(date -u +%Y%m%d-%H%M%S)"
  OK=0
  KO=0
  # Fichier d'état daté du cycle (succès/échec par base, aucun secret) :
  # lisible par `ls`/`cat` dans le volume pgbackups après le cycle.
  STATE_FILE="${BACKUP_DIR}/backup_state_${STAMP}.txt"
  {
    echo "# db-backup cycle ${STAMP}"
    echo "# rétention=${RETENTION_DAYS}j"
  } > "$STATE_FILE"

  if wait_for_dns; then
    DNS_OK=1
  else
    DNS_OK=0
    echo "DNS ECHEC ${PGHOST:-postgres} non résolu après 30 tentatives" >> "$STATE_FILE"
  fi

  for DB in $DATABASES; do
    OUT="${BACKUP_DIR}/${DB}_${STAMP}.dump"
    DUMP_OK=0
    if [ "$DNS_OK" = "1" ]; then
      # Retry par base : 3 tentatives espacées de 5 s (DNS froid, PG saturé...).
      ATTEMPT=1
      while [ "$ATTEMPT" -le 3 ]; do
        if pg_dump --format=custom --no-owner --file="${OUT}.tmp" "$DB" \
           && pg_restore --list "${OUT}.tmp" >/dev/null 2>&1; then
          mv "${OUT}.tmp" "$OUT"
          SIZE="$(wc -c < "$OUT")"
          log "OK    ${DB} -> $(basename "$OUT") (${SIZE} octets)"
          echo "OK    ${DB} $(basename "$OUT") ${SIZE} octets" >> "$STATE_FILE"
          OK=$((OK + 1))
          DUMP_OK=1
          break
        fi
        rm -f "${OUT}.tmp"
        if [ "$ATTEMPT" -lt 3 ]; then
          log "ECHEC ${DB} tentative ${ATTEMPT}/3, nouvel essai dans 5s"
          sleep 5
        fi
        ATTEMPT=$((ATTEMPT + 1))
      done
    fi
    if [ "$DUMP_OK" != "1" ]; then
      log "ECHEC ${DB} : dump non conservé après 3 tentatives (voir fichier d'état)"
      echo "ECHEC ${DB} dump non conservé après 3 tentatives" >> "$STATE_FILE"
      KO=$((KO + 1))
    fi
  done

  N=0
  for F in $(find "$BACKUP_DIR" \( -name 'djassa_*.dump' -o -name 'backup_state_*.txt' \) -type f -mtime "+${RETENTION_DAYS}" 2>/dev/null); do
    rm -f "$F"
    log "rétention: supprimé $(basename "$F") (plus de ${RETENTION_DAYS} jours)"
    N=$((N + 1))
  done
  echo "cycle terminé: ${OK} OK, ${KO} ECHEC, ${N} ancien(s) purgé(s)" >> "$STATE_FILE"
  log "cycle terminé: ${OK} dump(s) OK, ${KO} échec(s), ${N} ancien(s) purgé(s), rétention=${RETENTION_DAYS}j, état=$(basename "$STATE_FILE")"
  [ "$KO" -eq 0 ]
}

mkdir -p "$BACKUP_DIR"

if [ "${1:-}" = "--once" ]; then
  log "mode --once : un seul cycle"
  # set -e : un cycle en échec (KO > 0) fait sortir avec un code non nul.
  cycle
  exit 0
fi

log "démarrage: hôte=${PGHOST:-localhost} dossier=${BACKUP_DIR} rétention=${RETENTION_DAYS}j intervalle=${INTERVAL_SECONDS}s"
while :; do
  # Un cycle en échec ne tue pas la boucle : il est journalisé (état + logs).
  cycle || log "cycle en échec (voir fichier d'état), la boucle continue"
  log "prochain cycle dans ${INTERVAL_SECONDS}s"
  sleep "$INTERVAL_SECONDS"
done
