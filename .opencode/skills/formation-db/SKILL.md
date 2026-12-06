---
name: formation-db
description: Checklist DBA Djassa pour migrations sûres PostgreSQL 16 (ordre lexicographique et base neuve, pré-vol de données, lock_timeout, NOT VALID/CONCURRENTLY, expand/contract, PgBouncer transaction, PITR) — à charger avant toute migration, tout index ou toute revue de schéma.
---

# formation-db — Migrations PostgreSQL sûres (Djassa)

Checklist issue de la formation DBA du 2026-12-05 (docs officielles PostgreSQL 16, PgBouncer, retours des lots 7). Paraphrase opérationnelle, sans copie de documentation.

## Avant d'écrire

1. **Inventaire + suffixe libre** : lister `database/migrations/` du service ; ne jamais réutiliser un numéro (les agents parallèles peuvent ajouter des fichiers entre deux lectures — wallet escrow/auth en lot 7).
2. **Ordre lexicographique = ordre d'exécution** : construire la matrice créateur < consommateur (toute table/colonne/index/contrainte référencé doit être créé par un fichier qui trie avant). Ex. catalogue : `000000_create_publicites` doit précéder tout `000001_*` qui touche `publicites`.
3. **Pré-vol SELECT-only sur chaque base cible** (comptages, jamais de lignes sensibles) : hors-domaine CHECK, orphelins FK (`LEFT JOIN … IS NULL`), doublons visés par unique/partiel, volumétrie par table touchée (`pg_total_relation_size`). Une base de test vide ne prouve rien sur dev/prod.

## Pendant

4. **Expand/contract** : ajout additif nullable → code compatible ancien+nouveau → backfill par lots → bascule lectures → contract en release séparée. Jamais de rename/drop dans le même lot que le code qui l'utilise.
5. **Contraintes sur grosse table** : `ADD CONSTRAINT … NOT VALID` (appliqué aux nouvelles écritures, pas de scan) puis `VALIDATE CONSTRAINT` en étape séparée (verrou faible `SHARE UPDATE EXCLUSIVE`). Le scan plein sous `ACCESS EXCLUSIVE`/`SHARE ROW EXCLUSIVE` est le mode par défaut — à réserver aux petites tables.
6. **Index** : `CREATE INDEX CONCURRENTLY` est interdit dans un bloc transactionnel (migrations Laravel transactionnelles) ; le planifier hors migration, en étape de déploiement dédiée, puis vérifier `pg_index.indisvalid` (un échec laisse un index `INVALID` coûteux en écriture : DROP puis réessayer).
7. **Session DDL dédiée** : `SET lock_timeout = '2s'` (+ retry applicatif), connexion directe PostgreSQL — jamais via PgBouncer en mode transaction (`SET`, advisory locks session, `PREPARE` SQL et `LISTEN` y sont incompatibles ; après DDL, un plan caché peut exiger `RECONNECT`).

## Validation (base de test uniquement)

8. **Base neuve d'abord** : `migrate:fresh` complet sur base jetable/`*_test` vide, puis up→down→up par fichier. Un `--path` sur base pré-migrée ne valide ni l'ordre ni l'absence de dépendance cachée.
9. **Isolation avant tout destructif** : prouver `current_database()` = `*_test` (« db:show » ou `SELECT current_database()`), lire `SELECT migration,batch` avant rollback ; sur base partagée avec un agent parallèle, une seule séquence atomique up/down/up avec assertions `pg_constraint`/`pg_indexes` dans la même invocation.
10. **Preuves complètes** : pas de sortie tronquée sans `pipefail` ni code retour ; exiger `DONE` artisan + comptage d'objet avant/après chaque étape (0 → 1). Dev jamais migrée sans autorisation explicite.

## Performance et exploitation

11. **EXPLAIN (ANALYZE, BUFFERS)** exécute vraiment : DML en `BEGIN`/`ROLLBACK`, comparer lignes estimées/réelles, `Buffers` hit/read, `Planning Time` ; coût ≠ millisecondes.
12. **PgBouncer** : budget = `default_pool_size` × paires (user, base) ≤ `max_connections` PG (vérifier `SHOW max_connections`) avant toute montée en instances.
13. **PITR** : base backup + WAL archivé en continu (`wal_level >= replica`, `archive_command` fiable, sinon `pg_wal` gonfle jusqu'au disque plein) ; `pg_dump` logique ≠ base PITR ; restauration testée régulièrement sur base jetable.
