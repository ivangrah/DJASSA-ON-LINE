# Sauvegardes PostgreSQL Djassa

## Service `db-backup` (sauvegarde quotidienne automatique)

Le service compose `db-backup` (image dédiée `djassa-db-backup:16`, construite depuis `docker/backup/Dockerfile`) sauvegarde les 5 bases
(`djassa_auth_db`, `djassa_catalog_db`, `djassa_troc_db`, `djassa_escrow_db`,
`djassa_chat_db`) une fois au démarrage puis toutes les 24 h, sans dépendre d'un cron hôte.

| Élément | Valeur |
|---|---|
| Script | `database/backups/backup_loop.sh` **baké dans l'image** `djassa-db-backup:16` (`docker/backup/Dockerfile`) : plus aucun bind-mount de l'hôte en prod. Après modification du script : `docker compose build db-backup` |
| Dumps | volume nommé **`pgbackups`** monté sur `/backups` (dev : `djassa_pgbackups`, prod : `djassa-prod_pgbackups`) |
| Format | `pg_dump --format=custom --no-owner`, écrit en `.tmp` puis vérifié (`pg_restore --list`) puis renommé |
| Rétention | 7 jours par défaut (`BACKUP_RETENTION_DAYS`) : les dumps de plus de 7 jours sont purgés au cycle suivant |
| Intervalle | 86400 s par défaut (`BACKUP_INTERVAL_SECONDS`) |
| Pré-vol DNS | attente `getent hosts $PGHOST` bornée (30 tentatives × 2 s) avant le 1er dump ; retry par base (3 tentatives × 5 s) |
| État de cycle | fichier daté `backup_state_<horodatage>.txt` dans le volume (OK/ECHEC par base, aucun secret) : `docker exec djassa-db-backup-1 cat /backups/backup_state_<horodatage>.txt` |
| Logs | `docker logs djassa-db-backup-1` (une ligne par base et par cycle) |
| Reprise | `restart: unless-stopped` |

Une passe manuelle immédiate (sans attendre 24 h) :

```bash
docker exec djassa-db-backup-1 sh /usr/local/bin/backup_loop.sh --once
```

Lire ou copier les dumps (le volume appartient à root dans le conteneur) :

```bash
docker exec djassa-db-backup-1 ls -l /backups
docker cp djassa-db-backup-1:/backups/djassa_auth_db_<horodatage>.dump ./mon-dump.dump
```

Le script manuel historique reste utilisable pour un dump ponctuel hors conteneur :
`database/backups/backup.sh` (dumps horodatés vers `database/backups/dumps`).

## Restauration d'un dump

Toujours restaurer dans une base **scratch** (jamais une base existante), comparer,
puis supprimer. Exemple pour `djassa_auth_db` :

```bash
docker cp djassa-db-backup-1:/backups/djassa_auth_db_<horodatage>.dump /tmp/auth.dump
docker cp /tmp/auth.dump djassa-postgres-1:/tmp/auth.dump
docker exec djassa-postgres-1 psql -U postgres -c 'CREATE DATABASE djassa_auth_db_restore_test TEMPLATE template0;'
docker exec djassa-postgres-1 pg_restore --exit-on-error --no-owner -U postgres -d djassa_auth_db_restore_test /tmp/auth.dump
# comparaison (count + md5 du contenu complet, table par table)
docker exec djassa-postgres-1 psql -U postgres -d djassa_auth_db_restore_test -At -c "SELECT count(*) FROM users;"
docker exec djassa-postgres-1 psql -U postgres -c 'DROP DATABASE djassa_auth_db_restore_test WITH (FORCE);'
```

Le drill automatisé `database/scripts/backup_restore_test.sh` fait ce cycle pour une base
(comparaison des comptages, suppression de la base temporaire, verdict PASS/FAIL).

## Ce qui reste à faire (non couvert aujourd'hui)

- **Copie hors site chiffrée** : les dumps vivent sur le même hôte que PostgreSQL ;
  un sinistre disque emporte base *et* sauvegardes. En attente d'une décision de stockage
  (dépôt externe) et de la clé de chiffrement.
- **PITR / archivage WAL** : `archive_mode=off` aujourd'hui. Avec `pg_dump` seul, le RPO
  est l'intervalle entre deux dumps (24 h) et tout incident entre deux dumps perd les
  écritures intermédiaires ; pas de retour à un instant t après erreur humaine. Un
  archivage WAL (`archive_mode=on` + stockage externe, ou pgBackRest/WAL-G) ramènerait
  le RPO à quelques minutes.
- **Surveillance** : aucun contrôle automatique ne vérifie la présence/validité des dumps
  récents ; brancher le drill hebdomadaire et une alerte si le dernier dump a plus de 26 h.
