# Proposition compose (NON appliquée) — PgBouncer pool + bindings localhost (round 2, 2026-12-05)

> **Texte de proposition uniquement — aucun diff n'a été appliqué.**
> `docker-compose.yml` est en cours d'édition par le backend (round 1, workers) :
> au relevé du 2026-12-05T20:22Z on y voyait déjà `auth-worker` (l. 157,
> `queue:work redis`) et `escrow-worker` (l. 182, `schedule:work`).
> Les numéros de ligne ci-dessous datent ce relevé : **re-grep avant application**.

## Diff proposé (texte)

```diff
--- docker-compose.yml (état lu le 2026-12-05T20:22Z)
+++ docker-compose.yml (proposition, après livraison backend R1)
@@ services.postgres (l. 9-16) @@
     ports:
-      - "5433:5432"          # 5432 déjà occupé sur l'hôte
+      - "127.0.0.1:5433:5432"   # localhost uniquement (était publié sur 0.0.0.0)
@@ services.redis (l. 26-29) @@
     ports:
-      - "6380:6379"          # 6379 déjà occupé sur l'hôte
+      - "127.0.0.1:6380:6379"   # localhost uniquement (était publié sur 0.0.0.0)
@@ services.pgbouncer (l. 33-48) @@
       PGBOUNCER_MAX_CLIENT_CONN: 200
-      PGBOUNCER_DEFAULT_POOL_SIZE: 20
+      PGBOUNCER_DEFAULT_POOL_SIZE: 13
     ports:
-      - "6432:6432"
+      - "127.0.0.1:6432:6432"   # localhost uniquement (était publié sur 0.0.0.0)
```

## Emplacements exacts (d'après le compose lu en lecture seule)

| Changement | Service | Ligne actuelle | Ancien → nouveau |
|---|---|---|---|
| Pool PgBouncer | `pgbouncer` | **l. 46** (`PGBOUNCER_DEFAULT_POOL_SIZE: 20`, bloc `environment` l. 35-46) | `20` → **`13`** |
| Binding PostgreSQL | `postgres` | **l. 16** (`ports`, bloc l. 15-16) | `"5433:5432"` → `"127.0.0.1:5433:5432"` |
| Binding Redis | `redis` | **l. 29** (`ports`, bloc l. 28-29) | `"6380:6379"` → `"127.0.0.1:6380:6379"` |
| Binding PgBouncer | `pgbouncer` | **l. 48** (`ports`, bloc l. 47-48) | `"6432:6432"` → `"127.0.0.1:6432:6432"` |

Explicitement **non touchés** par cette proposition : gateway `8080`
(reste publié, c'est le point d'entrée dev voulu), `expose: 8081` interne,
les services applicatifs et les workers du backend.

## Justification et impacts

- **Pool PgBouncer 13** (décision chef, calcul DBA) : 5 services × 13 = **65
  sessions** serveur maxi via le pooler, soit **32 de marge** sous le
  `max_connections` effectif mesuré — contre 5 × 20 = 100 aujourd'hui
  (plafond atteint sans marge dès la montée en instances/workers).
  Impact : au-delà de 13 connexions simultanées par couple (utilisateur,
  base), les requêtes attendent dans PgBouncer au lieu d'ouvrir des
  sessions PG supplémentaires — comportement voulu en dev, à surveiller
  (`pg_stat_activity`) si latence anormale. Rollback trivial : remettre `20`.
- **Bindings `127.0.0.1:`** : l'accès depuis l'**hôte en localhost est
  intégralement conservé** (psql local, `backup.sh` sur
  `localhost:5433`, outils dev, tests conteneur-à-conteneur inchangés car
  les services utilisent les noms internes `postgres`/`pgbouncer`/`redis`
  du réseau Compose, pas les ports publiés). Seul l'accès depuis le
  **réseau externe (LAN/autres machines) est coupé** — voulu : ces ports
  n'ont aucune raison d'être exposés hors de la machine de dev, et
  l'override prod ferme déjà ces publications (`ports: !override []`).
- **Redémarrages induits** : les variables PgBouncer et les bindings ne
  prennent effet qu'à la recréation des conteneurs `pgbouncer`,
  `postgres` et `redis`. Les volumes nommés (`pgdata`, `redisdata`)
  préservent les données ; les services applicatifs ne sont pas recréés
  (les sessions pooler sont ré-établies à la demande).

## Ordre d'application recommandé

1. **Attendre la livraison du backend R1** (workers dans le même fichier) —
   ne pas éditer `docker-compose.yml` pendant son édition (conflit de
   fichiers). À la reprise : re-grep des 4 emplacements ci-dessus
   (`grep -nE 'PGBOUNCER_DEFAULT_POOL_SIZE|"5433:|"6380:|"6432:' docker-compose.yml`)
   et confirmer que les numéros de ligne n'ont pas dérivé.
2. Appliquer le diff ci-dessus (2 fichiers touchés en un seul lot :
   pool + 3 bindings, rien d'autre).
3. Valider sans démarrer : `docker compose config --quiet` (doit sortir 0),
   puis contrôle du JSON déployé : pool = 13, bindings publiés =
   `127.0.0.1:5433`, `127.0.0.1:6380`, `127.0.0.1:6432`, gateway inchangé.
4. Recréer dans l'ordre : `pgbouncer` d'abord
   (`docker compose up -d --force-recreate pgbouncer`), vérifier
   (`docker compose ps pgbouncer`, logs sans erreur de démarrage,
   `pg_isready` sur le port publié) ; puis `postgres` et `redis`
   (`--force-recreate`), attendre le healthcheck postgres
   (`docker compose ps` → postgres `healthy`), `redis-cli ping` via le
   port publié en localhost, et un smoke gateway (`/healthz`).
5. Rollback si anomalie : restaurer les 4 lignes d'origine (pool `20`,
   ports sans préfixe) et recréer les mêmes trois services.

## Vérifications de ce round (lecture seule)

- `docker compose config --quiet` → **exit 0** au 2026-12-05T20:23Z :
  le compose actuel (avec les workers du backend déjà présents) est valide
  et **aucune modification n'a été appliquée** par ce round.
- `scripts/cron-backup.example` aligné sur l'interface réelle de
  `database/scripts/backup_restore_test.sh` (voir § preuves du retour chef) ;
  toujours 100 % commenté, aucun cron installé, aucun secret.
