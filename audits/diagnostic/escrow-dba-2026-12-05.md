# Diagnostic DBA — escrow-payment-service (lecture seule)

- **Date** : 2026-12-05
- **Mode** : diagnostic lecture seule. Aucune modification, aucune écriture SQL (ni DML, ni DDL,
  ni `migrate:fresh`, ni rollback) pendant l'audit. Seuls `\d`, `information_schema`,
  `pg_constraint`/`pg_index`/`pg_tables`/`pg_roles`, comptages de lignes et calculs d'objets
  ont été lus via `docker compose exec -T postgres psql -U postgres -d djassa_escrow_db`.
  Aucune valeur sensible n'a été lue : la base contient 0 ligne métier (voir §2), et aucune
  colonne de type PIN n'a été sélectionnée au-delà de sa structure.
- **Skills chargés** : `postgres-integrity` (projet), `formation-db`, `sql-pro`.
- **Périmètre lu** :
  - `services/escrow-payment-service/database/migrations/` — 16 migrations.
  - `database/schemas/djassa_escrow_db.sql`, `database/migrations/README.md`,
    `database/init/01-create-databases.sql`.
  - `services/escrow-payment-service/app/Models/` — 5 modèles.
  - État réel de `djassa_escrow_db` via le conteneur `postgres` (structure, contraintes,
    index, volumes, batches, rôles/grants).
  - Points d'appui applicatifs cités uniquement pour l'audit index/colonnes :
    `TransactionConsultationService.php`, `InternalController.php`,
    `VerifierDelaisEscrow.php`, `ReconcilierEscrow.php`, `AppServiceProvider.php`,
    `EscrowService.php` (verrous et compensation), `docker-compose.yml` (PgBouncer, rôles).
- **Hors périmètre** : revue métier complète du séquestre, des webhooks et du PIN
  (autre agent), tests fonctionnels. Aucun correctif proposé ici n'a été appliqué.

---

## 1. Synthèse

Le schéma **appliqué** (16 migrations, base réelle interrogée) est globalement sain :
montants en `NUMERIC(12,2)`, UUID partout, domaines d'état en `CHECK`, unicités
d'idempotence et de références sur les trois tables financières, FK intra-base en
`RESTRICT`, tous les `down()` présents, ordre lexicographique créateur < consommateur
respecté. Tous les index réels sont `indisvalid = true` et toutes les contraintes sont
`convalidated = true` au moment de l'audit.

Trois sujets sortent du lot :

1. **L'isolation par rôle PostgreSQL n'est pas effective à l'exécution** : le service se
   connecte en `postgres` (super-utilisateur du cluster), les tables appartiennent à
   `postgres`, et le rôle dédié `djassa_escrow` n'a **aucun** privilège sur ses tables
   (`has_table_privilege('djassa_escrow', 'transactions', 'SELECT') = false`). Le rôle
   créé par `database/init/01-create-databases.sql` est donc décoratif aujourd'hui.
2. **Le schéma racine `database/schemas/djassa_escrow_db.sql` est divergent et cassé**
   (table `pins_remise` inexistante en réel, index sur une colonne inexistante dans le
   même fichier, domaines `type`/`statut` contraires aux migrations). Il n'a pas été
   appliqué à la base réelle — heureusement — mais il reste une source de vérité
   trompeuse pour toute rejouabilité « base neuve » par ce chemin.
3. **L'intégrité financière en base est partielle** : les *bornes* sont en `CHECK`, mais
   les *équations* entre montants (parts, cumul remboursé, commission encaissée) et la
   cohérence statut ↔ horodatages / présence du hash PIN ne sont pas garanties par la
   base — uniquement par le code applicatif.

---

## 2. État réel observé (base `djassa_escrow_db`, lecture seule)

```text
Tables (10) : cache, cache_locks, failed_jobs, jobs, migrations,
              reconciliations, remboursements, reversements,
              transactions, webhooks_logs        (toutes owner = postgres)

transactions     : 0 ligne
remboursements   : 0 ligne
reversements     : 0 ligne
webhooks_logs    : 0 ligne
reconciliations  : 0 ligne

Migrations appliquées (table `migrations`) : les 16 fichiers du dépôt, batches 1→9.
  ⚠️ Ordre d'application réel ≠ ordre lexicographique sur un point :
     2026_12_05_000010_add_transaction_fk (batch 7) puis
     2026_12_05_000007_add_wallet (batch 8), puis 000011 (batch 9).
     L'état final est conforme (cf. \d), mais cette base n'a pas été construite
     par un seul `migrate:fresh` lexicographique : elle prouve l'état final,
     pas la rejouabilité complète sur base vide.

Contraintes NOT VALID : 0   (pg_constraint.convalidated = false → aucune)
Index invalides       : 0   (pg_index.indisvalid = false → aucun, sur les 4 tables cœur)
max_connections       : 100
```

Conséquence méthodologique : les volumes étant nuls, aucun `EXPLAIN (ANALYZE, BUFFERS)`
n'a de signification ici, et l'absence de lignes hors-domaine au moment de l'ajout des
`CHECK`/`FK`/`UNIQUE` (migrations 000008/000009/000010) n'est prouvée **que pour cette
base dev vide** — pas pour une base réelle. C'est le point « pré-vol » de `formation-db` :
une base de test vide ne prouve pas la compatibilité aux données réelles.

---

## 3. Matrice d'ordre des migrations (créateur < consommateur)

Tri lexicographique = ordre d'exécution Laravel. Vérification fichier par fichier :

| Migration (tri) | Crée / modifie | Dépend de | Verdict |
|---|---|---|---|
| `2026_11_22_000000` | `transactions` + 4 CHECK + 3 index | — | base |
| `2026_11_22_000001` | `webhooks_logs` + 2 uniques | — | indépendante |
| `2026_11_22_000002` | `transactions.idempotency_key` | `..._000000` | ✓ |
| `2026_11_24_000000` | CHECK `escrow_status` (+ `disputed`) | `..._000000` | ✓ |
| `2026_12_05_000000` | champs financiers `transactions` + CHECK + index `livreur_id` | `..._000000` | ✓ |
| `2026_12_05_000001` | `statut_remboursement` | `..._000000` | ✓ |
| `2026_12_05_000002` | `remboursements`, `reversements` (sans FK) | — | ✓ |
| `2026_12_05_000003` | `reconciliations` | — | ✓ |
| `2026_12_05_000004` | `remise_requise`, `remise_confirmee_at` + index partiel dessus | `..._000000` | ✓ |
| `2026_12_05_000005` | `disputed_at`, `motif_litige` + index `held` utilisant `remise_confirmee_at` | `..._000004` (< `_000005`) | ✓ |
| `2026_12_05_000006` | `cache`, `cache_locks` | — | ✓ |
| `2026_12_05_000007` | colonnes wallet `reversements`, élargit son CHECK, 3 index | `..._000002` | ✓ |
| `2026_12_05_000008` | 8 CHECK financiers `transactions` | `..._000000` (05) | ✓ |
| `2026_12_05_000009` | index unique partiel `geniuspay_refund_ref` | `..._000002` | ✓ |
| `2026_12_05_000010` | FK `remboursements`/`reversements` → `transactions` | `..._000002`, `..._000000` | ✓ |
| `2026_12_05_000011` | `jobs`, `failed_jobs` | — | ✓ (mais voir m-7) |

Aucune dépendance inversée. Les `down()` sont présents dans les 16 migrations
(vérifié par lecture complète). Deux `down()` dépendent des données et peuvent échouer
sur base peuplée — voir M-5.

---

## 4. Constats BLOQUANT

### B-1 — Le rôle PostgreSQL dédié n'autorisera jamais le service en l'état ; le service tourne en super-utilisateur

**Preuves**

- Intention (`database/init/01-create-databases.sql:13,25,34`) : rôle `djassa_escrow`,
  base `djassa_escrow_db OWNER djassa_escrow`, `REVOKE ALL ... FROM PUBLIC`.
- Réel (`pg_database.datacl`) : `{djassa_escrow=CTc/djassa_escrow}` — seul l'owner a des
  droits au niveau base, PUBLIC n'y figure plus. Le rôle existe
  (`pg_roles` : `djassa_escrow|f|t`).
- Réel (`pg_tables`) : les 10 tables sont `tableowner = postgres`.
- Réel : `has_table_privilege('djassa_escrow','public.transactions','SELECT') = false`.
  Le rôle dédié ne peut **rien** lire ni écrire sur ses propres tables : aucun `GRANT`,
  aucun transfert de propriété, aucun `ALTER DEFAULT PRIVILEGES` dans le dépôt.
- Exécution : `docker-compose.yml:140-144` (service `escrow-payment-service`) —
  `DB_HOST: pgbouncer`, `DB_DATABASE: djassa_escrow_db`, `DB_USERNAME: postgres` ;
  `config/database.php:11` — valeur par défaut `postgres` ;
  `.env.example:11` — `DB_USERNAME=postgres`.

**Impact.** L'isolation Database-per-Service repose aujourd'hui uniquement sur
`DB_DATABASE` (convention applicative), pas sur les privilèges PostgreSQL. Le service
escrow — celui qui détient le PIN et l'argent — se connecte en super-utilisateur du
cluster : une compromission ou un bug de ce seul service peut lire/écrire/supprimer les
cinq bases. Symétriquement, basculer demain sur `djassa_escrow` sans chantier de grants
casserait le service (`permission denied` partout).

**Correctif recommandé (non appliqué).** Décider le modèle cible puis l'appliquer
avec autorisation, hors PgBouncer si migration/DDL : soit (a) transférer la propriété
des tables du service à `djassa_escrow` et brancher `DB_USERNAME` dessus, soit
(b) garder un rôle propriétaire migrations distinct du rôle runtime et émettre des
`GRANT` minimaux (`SELECT/INSERT/UPDATE`, pas `DELETE` sur les tables financières) +
`ALTER DEFAULT PRIVILEGES` pour les objets futurs. Vérifier ensuite la connexion réelle
du service et un refus explicite sur une autre base (`djassa_auth_db`). Tant que ce
point n'est pas tranché, considérer B-1 comme **bloquant pour la production** (en dev
local, l'impact est limité au poste de développement).

---

## 5. Constats MAJEUR

### M-1 — Intégrité financière : les bornes sont en base, les équations ne le sont pas

**Preuves (\d `transactions`, vérifié en réel ; migrations `..._000000:33-36`,
`2026_12_05_000000:32-36`, `2026_12_05_000008:21-28`)**

- `montant >= 0` (`..._000000_create_transactions_table.php:33`) : une transaction à
  0 FCFA est acceptée en base (le skill projet impose `> 0` pour une transaction).
- `montant_total >= montant` seulement si non NULL (`2026_12_05_000000...:36`) : aucune
  équation `montant_total = montant + frais_escrow` ni `= prix + part_livraison + frais`
  (formule SPEC, `documents/SPEC-SEQUESTRE-PIN.md:111`).
- Aucun `CHECK` sur : `rembourse <= montant` (cumul remboursé), `commission_encaissee
  <= commission`, `part_vendeur = prix_produit − commission − part_livraison_vendeur`
  (formule en commentaire `2026_12_05_000000...:25`), `commission <= prix_produit`,
  somme des parts `<= montant_total`. Seules les bornes `>= 0` existent
  (`2026_12_05_000008...:22-28`).
- `statut_remboursement ∈ (partiel, total, tresorerie)` est contraint
  (`2026_12_05_000001...:30`), mais sa cohérence avec `rembourse` et `montant`
  (total ⇔ `rembourse = montant`, partiel ⇔ `0 < rembourse < montant`) ne l'est pas.

**Impact.** Tout chemin d'écriture hors de l'`EscrowService` (autre service interne,
script, correction manuelle, bug futur) peut créer des états financiers impossibles que
la base acceptera silencieusement. La défense en profondeur attendue sur l'argent
(`CHECK` en base *en plus* de la validation applicative) n'existe que pour les signes.

**Correctif recommandé.** Pré-vol lecture seule sur chaque base cible (comptages
hors-domaine), puis `CHECK` additifs en `NOT VALID` + `VALIDATE CONSTRAINT` en étape
séparée, dans l'ordre : `montant > 0` (après arbitrage trot pur à 0 — voir M-2 note),
`rembourse <= montant`, `commission_encaissee IS NULL OR ... <= commission`, et les
équations seulement si le pré-vol prouve que les lignes existantes les respectent
(sinon release expand/contract : backfill puis contrainte).

### M-2 — Domaines d'état conformes, mais transitions et cohérence temporelle/PIN non garanties en base

**Preuves**

- Domaine conforme SPEC : 6 états (`transactions_escrow_status_check`, réel ;
  `2026_11_24_000000...:19,24-27` ; SPEC `...PIN.md:27`) et transitions applicatives
  `initiated→held|failed`, `held→released|refunded|disputed`,
  `disputed→released|refunded`, terminaux sans sortie
  (`app/Models/Transaction.php:62-69`).
- Mais un `CHECK` PostgreSQL ne peut pas interdire une transition : un `UPDATE` direct
  `initiated → released` passe le `CHECK`. La protection réelle est applicative
  (`TRANSITIONS` + `lockForUpdate` dans `EscrowService.php:120,156,191,401`).
- Aucune cohérence statut↔horodatages : `held_at`, `released_at`, `refunded_at`,
  `disputed_at` sont nullable sans `CHECK` (ex. `released` sans `held_at` accepté).
  Le schéma racine avait un `release_apres_held` (`djassa_escrow_db.sql:21`) que les
  migrations n'ont **pas** repris.
- PIN : `pin_hash VARCHAR(255) NULL` (`..._000000:25`, réel) sans `CHECK` de format
  ni de présence selon le statut. Le hash n'est posé qu'à `held`
  (`EscrowService.php:74`) et vérifié à la libération (`EscrowService.php:222`),
  mais la base accepte `held`/`released` avec `pin_hash IS NULL`. Le format bcrypt
  (~60 caractères) n'est pas contraint.
- `pin_attempts` : borne haute `<= 5` (`..._000000:35`) + borne basse `>= 0`
  (`2026_12_05_000008...:23`) — l'intervalle complet [0,5] est donc bien couvert
  (en deux contraintes, voir m-6).

**Correctif recommandé.** `CHECK` de cohérence d'état (ex. `escrow_status='released'
⇒ held_at IS NOT NULL AND released_at IS NOT NULL AND released_at >= held_at`,
`held`/`released`/`disputed ⇒ pin_hash IS NOT NULL`, `pin_hash IS NULL OR
char_length(pin_hash) >= 59`) après pré-vol ; pour les transitions elles-mêmes, soit
un trigger `BEFORE UPDATE` de garde, soit l'acceptation documentée que seule la couche
service (verrou + `TRANSITIONS`) les garantit — à faire trancher explicitement.

### M-3 — Verrous longs : aucun `CONCURRENTLY`, `NOT VALID` ni `lock_timeout` dans les 16 migrations

**Preuves.** Recherche exhaustive dans `database/migrations/` : 0 occurrence de
`CONCURRENTLY`, `NOT VALID`, `VALIDATE CONSTRAINT`, `lock_timeout`.

- Les `CREATE INDEX` (`..._000000:37-39`, `2026_12_05_000007...:35-37`,
  `..._000009:19`, etc.) sont pris en mode classique : `SHARE` bloquant les écritures
  pendant la construction, dans la transaction de migration Laravel
  (`CONCURRENTLY` y est de toute façon interdit).
- `2026_12_05_000008...:21-28` ajoute 8 `CHECK` : chacun prend un `ACCESS EXCLUSIVE`
  (bref) mais scanne la table pour valider les lignes existantes.
- `2026_12_05_000010...:19-20` ajoute deux FK : `SHARE ROW EXCLUSIVE` sur les deux
  tables + scan anti-orphelins.
- Sur la base auditée (0 ligne) l'impact est nul. Sur une base réelle peuplée, chaque
  migration devient une fenêtre d'indisponibilité en écriture, sans borne de temps.

**Correctif recommandé.** Pour toute future migration sur `transactions` peuplée :
index en `CREATE INDEX CONCURRENTLY` hors transaction (étape de déploiement dédiée,
contrôle `pg_index.indisvalid`, `DROP` + retry si échec), contraintes en
`ADD ... NOT VALID` puis `VALIDATE CONSTRAINT`, session DDL dédiée en connexion
directe PostgreSQL (jamais via PgBouncer transaction) avec `SET lock_timeout` court
(1–3 s) + retry. Pré-vol chiffré (`pg_total_relation_size`) avant de choisir.

### M-4 — `database/schemas/djassa_escrow_db.sql` est divergent et inapplicable tel quel

**Preuves (`database/schemas/djassa_escrow_db.sql`)**

- `:8` — `type CHECK ('achat','soulte','abonnement')` contre
  `('achat','troc_mixte')` en réel (`2026_12_05_000008...:21`).
- `:10-11` — `statut` avec `pending` contre `escrow_status` à 6 états en réel.
- `:9` — colonne `montant_fcfa` absente en réel (qui a `montant` + 13 colonnes
  financières `2026_12_05_000000...:17-29`).
- `:36-45` — table `pins_remise` (PIN séparé, `ON DELETE CASCADE`) absente de la base
  réelle (`\dt` : 10 tables, pas de `pins_remise`) ; le design réel porte `pin_hash`
  sur `transactions`.
- `:49` — `CREATE INDEX ... idx_transactions_escrow_status ON transactions
  (escrow_status)` : la colonne `escrow_status` n'existe pas dans le `CREATE TABLE`
  du même fichier → le script échoue s'il est exécuté sur base neuve.
- `:23` — même nom d'index `idx_transactions_statut` qu'en migration : collision si
  les deux sources étaient rejouées.

La base réelle prouve que ce fichier n'a **pas** construit `djassa_escrow_db`
(structure = migrations). Il est monté dans le volume d'init du conteneur
(`docker-compose.yml:20`) mais la structure en sous-dossier n'est pas traitée par
l'entrypoint — d'où sa survie silencieuse. Reste le risque humain : un opérateur qui
le rejoue « pour reconstruire » obtient un schéma faux ou cassé.

**Correctif recommandé.** Source de vérité unique = les migrations du service.
Soit régénérer ce `.sql` depuis le schéma réel (`pg_dump --schema-only` sur base de
référence, en masquant tout secret), soit le supprimer/renommer en `.sql.archive`
avec en-tête « historique, ne pas exécuter ». Ne pas corriger à la main ligne à ligne :
une régénération évite la re-divergence.

### M-5 — `down()` présents partout, mais deux d'entre eux sont dépendants des données

**Preuves**

- Tous les `down()` existent (lecture complète des 16 fichiers) — point conforme.
- `2026_11_24_000000...:30-37` (`down` disputed) : ré-ajoute le `CHECK` sans
  `disputed` → échoue dès qu'une ligne `disputed` existe.
- `2026_12_05_000007...:40-50` (`down` wallet) : ré-ajoute le `CHECK` statuts sans
  `compense` (`:46`) → échoue si une ligne `compense` existe ; supprime ensuite les
  colonnes wallet (perte des horodatages de saga).
- Les `down()` des créations (`..._000000:42`, `..._000002:71-75`, etc.) font des
  `DROP TABLE` : destructifs et irréversibles sur les données financières — conforme
  à l'usage Laravel, mais à ne jamais exécuter sur autre chose qu'une base de test
  jetable prouvée (`current_database()` = `*_test`) avec autorisation.

**Correctif recommandé.** Documenter dans chaque migration à `down` « étroit » la
condition de données qui l'empêche, et exiger avant tout rollback : `SELECT
migration,batch`, comptage des lignes concernées, séquence `--path`/`--step` par
fichier avec assertions `pg_constraint`. Sur base peuplée, préférer un correctif
*forward* à un rollback.

### M-6 — Index manquants ou inadaptés pour trois requêtes réelles (à volume)

À 0 ligne, tout est rapide ; les constats ci-dessous ne mordront qu'à volume, mais les
requêtes existent déjà dans le code :

1. **Liste admin/utilisateur triée par date.** `TransactionConsultationService.php:29-42`
   filtre sur `escrow_status`/`acheteur_id`/`vendeur_id` (indexés ✓) puis
   `latest()->paginate()` trie sur `created_at DESC` — **aucun index sur `created_at`**
   dans les migrations (le schéma racine l'avait `:50`, pas repris). Tri + pagination
   sur le résultat filtré à chaque page.
2. **Réconciliation par statut + fenêtre de dates.**
   `ReconcilierEscrow.php:113-115` filtre `escrow_status IN (...) AND created_at >= ?`
   puis `chunkById` : pas d'index composite `(escrow_status, created_at)`.
   Idem remboursements en attente `ReconcilierEscrow.php:271-272` filtrés sur `statut`
   seul, alors que le seul index est `(source, statut)`
   (`2026_12_05_000002...:55`) — colonne de tête différente, inutilisable pour un
   filtre `statut` seul. (Les reversements ont bien `(statut, created_at)`,
   `..._000007:37` — le pattern existe, il manque aux remboursements.)
3. **Balayage des délais.** `VerifierDelaisEscrow.php:137-148` combine trois branches
   en `OR` dont deux sur `COALESCE(held_at, created_at) <= ?` — une expression
   `COALESCE` et un `OR` ne peuvent pas utiliser l'index partiel
   `(held_at, remise_confirmee_at) WHERE held` (`2026_12_05_000005...:22`) tel quel ;
   au mieux il sert de filtre préalable sur le sous-ensemble `held`.

**Correctif recommandé.** Sur copie de base à volume représentatif (jamais en dev
vide) : `EXPLAIN (ANALYZE, BUFFERS)` de ces trois requêtes, puis index ciblés en
`CONCURRENTLY` — candidats : `(escrow_status, created_at DESC)`,
`remboursements(statut, created_at)`, et reformulation de la requête délais
(`UNION` de branches indexables ou index expression sur `COALESCE`). Ne pas créer
les index à l'aveugle depuis ce rapport.

### M-7 — Idempotence transaction : la clé est nullable en base, régénérée côté app si absente

**Preuves**

- `2026_11_22_000002...:13` : `idempotency_key VARCHAR(64) NULL UNIQUE` — en
  PostgreSQL, plusieurs `NULL` coexistent dans un unique : la base n'interdit donc
  pas les doublons sans clé.
- `PaymentController.php:29-32` : si l'en-tête `Idempotency-Key` est absent, le
  contrôleur génère un UUID aléatoire neuf à chaque appel → la déduplication
  (`:33`) ne peut plus jamais matcher un rejeu du même clic sans en-tête.
- Contraste conforme : `remboursements.idempotency_key` et `reversements.idempotency_key`
  sont `NOT NULL UNIQUE` (`2026_12_05_000002...:26,44` en réel).
- Même réserve pour `geniuspay_ref NULL UNIQUE` (`..._000000:23`) : les lignes
  `initiated` sans référence ne sont pas désambiguïsées en base (comportement assumé
  jusqu'au webhook, à documenter).

**Correctif recommandé.** Trancher : soit rendre `idempotency_key` `NOT NULL` (après
pré-vol des `NULL` existants) et refuser l'appel sans en-tête (422/400), soit assumer
explicitement que l'idempotence checkout repose sur le client. Ne pas conserver les
deux moitiés : clé nullable + régénération silencieuse = garantie ni en base ni en app.

---

## 6. Constats MINEUR

| # | Constat | Preuves |
|---|---|---|
| m-1 | **Devise absente** : aucune colonne devise sur les 3 tables financières (mono-FCFA implicite). Conforme à la SPEC (`...PIN.md:106,127` « en FCFA ») et à `models/schemas/README.md:16`, mais un futur multi-devise n'aura aucun garde-fou. Décision à documenter ou colonne `devise CHAR(3) NOT NULL DEFAULT 'XOF'` + `CHECK` en expand/contract. | `information_schema` : 0 colonne `devise`/`currency` ; `SELECT` numeric (§7.1) |
| m-2 | **`operateur` sans domaine en base** : `transactions.operateur VARCHAR(20) NULL` et `reversements.operateur VARCHAR(20) NOT NULL`, aucun `CHECK` alors que `config/services.php` maintient une liste fermée d'opérateurs. Une faute de frappe devient une donnée silencieuse. | `2026_12_05_000000...:20` ; `..._000002...:40` ; `\d` réel |
| m-3 | **Index redondant** `webhooks_logs_reference_idx (reference)` : préfixe gauche de l'unique `(reference, payload_hash)` (`..._000001...:22-24`, réel). Coût d'écriture sans bénéfice de lecture. Candidat `DROP INDEX` (après vérification `pg_stat_user_indexes` sur base réelle). | `\d webhooks_logs` réel |
| m-4 | **`reconciliations.entite_id` sans FK** : UUID logique polymorphe (3 entités, `2026_12_05_000003...:25,38`). Choix défendable (pas de FK possible sur cible variable), mais l'orphelinage n'est détectable que par requête métier. À documenter comme tel. | `\d reconciliations` réel |
| m-5 | **Domaine DB plus large que le modèle** : `reversements.statut` autorise `compense` (`..._000007...:34`), mais `Reversement.php:20-23` ne déclare pas la constante et `EscrowService.php:852-873` maintient `echoue` + `wallet_compense_at` (jamais `compense` écrit à ce jour). Cohérence à aligner (constante + commentaire d'intention, ou retrait du domaine — à arbitrer). | migration vs modèle |
| m-6 | **Cosmétique contraintes** : `pin_attempts` borné par deux `CHECK` séparées (`<=5` puis `>=0`) au lieu d'un `BETWEEN`. Fonctionnellement identique. | `..._000000:35` + `..._000008...:23` |
| m-7 | **Migration `2026_12_05_000011` non versionnée au moment de l'audit** (`git status` : fichier untracked, alors que la base réelle l'a déjà appliqué en batch 9). Un clone frais n'aurait ni `jobs` ni `failed_jobs`, risque de divergence dev/install. À committer avec son lot. (Arbre de travail globalement sale : ne pas y mélanger d'autres lots.) | `SELECT migration,batch` réel ; `git status --porcelain` |
| m-8 | **`SELECT *` résiduel via Eloquent** : `findOrFail`/`first()` sans `select` explicite (ex. `InternalController.php:76,151`, verrous `EscrowService.php`) génèrent un `SELECT *` incluant `pin_hash` (masqué en sortie par `Transaction.php:25 $hidden`, mais bien lu en mémoire). Les chemins de consultation sont exemplaires (`select(self::COLONNES)`, `TransactionConsultationService.php:18-22,29,48` ; stats ciblées `InternalController.php:120`). Règle 20 partiellement appliquée. | grep `findOrFail` / `select` dans `app/` |
| m-9 | **Agrégation stats en mémoire** : `InternalController.php:120-126` charge toutes les lignes filtrées (`->get()`) puis somme en PHP avec casts `(float)`. Correct en dev vide ; à remplacer par des `SUM(...)` SQL groupés à volume (d'autant que le service interdit les flottants pour l'argent — la base, elle, reste en `NUMERIC`). | `InternalController.php:116-134` |
| m-10 | **Tables d'infrastructure hors conventions** : `jobs.id BIGINT` auto-incrémenté (`..._000011...:18`, exception à « UUID partout » mais standard Laravel file database) et `failed_jobs.failed_at TIMESTAMP` sans fuseau (`:34`). Acceptable pour des tables techniques, à exclure explicitement des conventions domaine. Précision temporelle `timestamptz(0)` (secondes) sur tout le schéma réel : les tris `latest()`/`chunkById` s'appuient implicitement sur l'`id` en départage — déjà le cas via `chunkById`. | `\d jobs` réel ; `..._000011...:18,34` |
| m-11 | **Couche PHP en flottants (hors migrations)** : les modèles castent bien en `decimal:2` (`Transaction.php:30-35`, `Remboursement.php:33`, `Reversement.php:35`), mais les services convertissent massivement en `(float)` (`EscrowService`, `GeniusPayService.php:47-67`, `FraisService.php:32-75`…) — en tension avec « francs entiers, aucun flottant » (SPEC `:127`). Hors périmètre DDL de cet audit ; signalé pour le lot backend. La base, elle, ne contient aucun type flottant (§7.1). | grep `(float)` dans `app/Services` |

---

## 7. Points CONFORME vérifié (avec preuves)

### 7.1 Montants et types

- **14 colonnes `NUMERIC(12,2)`**, 0 flottant : requête `information_schema.columns`
  — `data_type IN ('double precision','real','float')` → **0 ligne** ; les 14 colonnes
  `numeric` du schéma `public` ont toutes `precision=12, scale=2`
  (`transactions` : `montant`, `frais_escrow`, `prix_produit`, `montant_total`,
  `frais_operateur`, `commission`, `part_livraison_acheteur`, `part_livraison_vendeur`,
  `part_vendeur`, `part_livreur`, `commission_encaissee`, `rembourse` ;
  `remboursements.montant` ; `reversements.montant`). Confirmé par `\d`.
- Sources migrations : `..._000000:21-22`, `2026_12_05_000000...:17-29`,
  `..._000002:22,39`.
- Casts Eloquent `decimal:2` sur tous les montants des modèles
  (`Transaction.php:30-35`, `Remboursement.php:33`, `Reversement.php:35`).

### 7.2 Identifiants et temps

- PK `UUID DEFAULT gen_random_uuid()` sur les 5 tables domaine
  (`..._000000:14`, `..._000001:14`, `..._000002:20,35`, `..._000003:20`) ; modèles en
  `HasUuids` (les 5 fichiers `app/Models/`).
- `TIMESTAMPTZ` partout sur le domaine (`timestampTz`/`timestampsTz` dans toutes les
  migrations domaine) — précisé `timestamp(0) with time zone` en réel (m-10).

### 7.3 Contraintes d'état et bornes financières (domaine)

- `escrow_status` : 6 états SPEC, `transactions_escrow_status_check` validée en réel.
- `type ∈ (achat, troc_mixte)` (`..._000008:21`) = constantes modèle
  (`Transaction.php:43-44`).
- `statut_remboursement ∈ (partiel, total, tresorerie)` (`..._000001:30`) =
  constantes modèle (`Transaction.php:53-55`).
- `remboursements/reversements.montant > 0` (`..._000002:50,57`) ;
  `source`, `statut`, `imputabilite`, `role_beneficiaire` contraints
  (`..._000002:51-53,58-59`) = constantes des modèles.
- `reconciliations` : `mode`, `entite`, `classification`, `gravite` contraints
  (`..._000003:37-40`).
- `acheteur_id <> vendeur_id` (`..._000000:36`) ; toutes les bornes `>= 0` des champs
  ajoutés en Lot 7 (`..._000008:22-28`) ; `pin_attempts ∈ [0,5]` (deux `CHECK`
  complémentaires, m-6).

### 7.4 Unicités et clés métier

- `transactions.geniuspay_ref` unique (`..._000000:23`), `idempotency_key` unique
  (`..._000002:13`, sous la réserve M-7 sur le `NULL`).
- `remboursements.idempotency_key` `NOT NULL UNIQUE` + index unique partiel
  `uniq_remboursements_geniuspay_refund_ref` (`..._000009:19`).
- `reversements.idempotency_key` `NOT NULL UNIQUE` + uniques partiels
  `uniq_reversements_payout_ref` et `uniq_reversements_compensation`
  (`..._000007:35-36`) + unique partiel anti-double-versement-actif
  `uniq_reversements_actifs (transaction_id, role_beneficiaire) WHERE statut IN
  (demande, reussi, inconnu)` (`..._000002:65-68`).
- `webhooks_logs` : double unicité `(fournisseur, reference, event_id)` et
  `(reference, payload_hash)` (`..._000001:22-23`) — un même événement ne peut pas
  produire deux effets, cohérent avec `WebhookController.php:86` (`insertOrIgnore`).

### 7.5 Clés étrangères et isolation Database-per-Service (structurel)

- FK **intra-base uniquement** : `remboursements_transaction_fk` et
  `reversements_transaction_fk → transactions(id) ON DELETE RESTRICT`
  (`2026_12_05_000010...:19-20`, réelles et validées). L'historique financier ne peut
  pas disparaître par suppression de la transaction parente.
- Aucune FK cross-service : `acheteur_id`, `vendeur_id`, `article_id`, `offre_troc_id`,
  `boutique_id`, `livreur_id`, `acteur_id`, `beneficiaire_id`, `wallet_entry_ref` sont
  des UUID logiques documentés comme tels (`2026_12_05_000000...:27`,
  `..._000007...:12`, `..._000002...:13`). Relations Eloquent limitées au domaine
  (`Transaction.php:77-85` `hasMany`, `Remboursement.php:38-41` /
  `Reversement.php:41-44` `belongsTo`).
- Base dédiée `djassa_escrow_db`, `REVOKE ALL FROM PUBLIC` au niveau base
  (`01-create-databases.sql:34`, confirmé par `datacl`). La réserve B-1 porte sur
  l'exécution (rôle utilisé et grants), pas sur la structure.

### 7.6 Index (existants et valides)

- FK logiques : `acheteur_id`, `vendeur_id`, `livreur_id` (`idx_transactions_*`),
  `remboursements.transaction_id`, `reversements.transaction_id` +
  `beneficiaire_id`, `reversements (statut, created_at)`,
  `remboursements (source, statut)`.
- Filtres métier : `escrow_status`, `source+statut`, `reconciliations` (`run_id`,
  `(entite, entite_id)`, `classification`, `executee_le`), `webhooks_logs.reference`.
- Partiels bien pensés : `idx_transactions_remise_en_attente` (`..._000004:22`),
  `idx_transactions_held_delais` (`..._000005:22`), uniques partiels §7.4.
- État réel : 26 index sur les 4 tables cœur, **tous `indisvalid = true`**, uniques
  comprises (requête `pg_index`). Aucune contrainte `NOT VALID` résiduelle.

### 7.7 Divers vérifiés

- `pin_hash` : colonne seule, `VARCHAR(255) NULL` (réel), `$hidden` dans le modèle
  (`Transaction.php:25`) ; aucune valeur lue pendant l'audit (0 ligne). Aucune colonne
  « PIN en clair » n'existe dans le schéma.
- `Model::preventLazyLoading(! app()->isProduction())` actif en dev
  (`AppServiceProvider.php:39`) — règle 21 couverte côté provider.
- PgBouncer : `pool_mode=transaction`, `PGBOUNCER_DATABASE="*"` avec pools par couple
  (utilisateur, base) — `docker-compose.yml:42-46`. Budget actuel : un seul
  utilisateur runtime (`postgres`, voir B-1) × 5 bases × `default_pool_size=13` = 65
  connexions max côté PostgreSQL < `max_connections=100` (vérifié par `SHOW`).
  **Conforme aujourd'hui, fragile** : passer aux rôles par service ne change pas le
  nombre de paires (5), mais toute augmentation de `default_pool_size` ou de bases
  doit être re-sommée avant montée en instances. Les migrations/DDL ne doivent pas
  transiter par ce pooler en mode transaction (`SET`, verrous de session, `PREPARE`
  y sont incompatibles) — connexion directe pour tout DDL futur.
- Tables `cache`/`cache_locks` (`..._000006`) et `jobs`/`failed_jobs`
  (`..._000011`) présentes en réel : cohérent avec `CACHE_STORE=database` par défaut
  et le fallback file database requis par `RefreshDatabase`.

---

## 8. Correctifs recommandés (non appliqués — ordre proposé)

Aucune migration n'est proposée comme exécutée. Chaque lot : autorisation explicite,
pré-vol lecture seule sur la base cible, `lock_timeout` court en session directe,
preuve par comptage d'objet avant/après, `down` testé sur base `*_test` jetable
(`current_database()` vérifié).

1. **B-1 (décision d'abord)** : choisir le modèle de rôles (propriétaire transfert vs
   rôle runtime + grants minimaux), l'appliquer base par base, prouver un refus
   inter-bases et un accès nominal du service. Mettre à jour
   `config/database.php` (défaut), `.env.example` et le compose dans le même lot.
2. **M-4** : régénérer ou archiver `database/schemas/djassa_escrow_db.sql`
   (`pg_dump --schema-only` depuis une base de référence migrée). Un seul fichier,
   sans secret.
3. **M-1 + M-2** : pré-vol (comptages hors-domaine : `montant=0`, `rembourse>montant`,
   `commission_encaissee>commission`, statuts sans horodatage, `pin_hash IS NULL` sur
   `held/released`), arbitrage trot pur à 0, puis `CHECK ... NOT VALID` +
   `VALIDATE CONSTRAINT` par incrément. Trigger de transitions : décider oui/non
   explicitement.
4. **M-7** : trancher la clé d'idempotence transaction (`NOT NULL` + refus sans
   en-tête, ou abandon documenté de la garantie base).
5. **M-6** : mesures `EXPLAIN (ANALYZE, BUFFERS)` sur copie à volume, puis index en
   `CONCURRENTLY` hors transaction + contrôle `indisvalid`. Ne créer aucun index
   depuis ce seul rapport.
6. **M-3 (processus)** : gabarit de migration DDL pour tables peuplées =
   pré-vol → `NOT VALID`/`CONCURRENTLY` → validation → preuve. Rappel dans
   `database/migrations/README.md` (aujourd'hui orienté monolithe `backend-laravel/`,
   `:3` — à actualiser vers `services/*/database/migrations/`).
7. **M-5** : documenter les conditions de données des `down` étroits (disputed,
   wallet) dans les migrations concernées ; interdire tout rollback sans
   `SELECT migration,batch` préalable.
8. **Mineurs groupés** : domaine `operateur` (m-2), décision devise (m-1), alignement
   `compense` modèle↔DB (m-5), commit de `..._000011` (m-7), `DROP INDEX` redondant
   après preuve d'inutilisation (m-3), `BETWEEN` pin (m-6, cosmétique, opportuniste).

---

## 9. Limites du diagnostic

- Base auditée **vide** (0 ligne métier) : aucune preuve de compatibilité des
  `CHECK`/`FK`/uniques aux données réelles, aucun plan d'exécution significatif,
  aucune volumétrie. Tout correctif M-1/M-2/M-6 exige un pré-vol sur la base cible réelle.
- Aucun `migrate:fresh` n'a été exécuté (écriture interdite par la mission) : la
  rejouabilité base neuve est établie par lecture (matrice §3) et par l'état final
  réel, pas par une reconstruction exécutée. La preuve `migrate:fresh` sur base
  jetable reste à produire (avec autorisation).
- L'administration PgBouncer (`SHOW POOLS`) n'a pas pu être lue (auth exigée, aucun
  secret tenté ni affiché) : la configuration pool est citée depuis
  `docker-compose.yml:42-46`, le budget est calculé, pas observé en session admin.
- L'usage réel des index (`pg_stat_user_indexes.idx_scan`) n'est pas exploitable sur
  base vide ; les constats m-3/M-6 reposent sur la lecture des requêtes du code.
- Les conversions flottantes PHP (m-11) et la sémantique métier des transitions sont
  du ressort de l'audit backend/escrow ; ce rapport les signale à sa frontière.
