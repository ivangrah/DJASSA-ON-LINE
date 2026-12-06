# Remédiation déploiement round 1 — boucle autonome (2026-12-05)

- **Source** : `audits/diagnostic/deploiement-cloud-ia-2026-12-05.md` (verdict NON prod-ready).
- **Périmètre respecté** : seuls fichiers créés = `.github/workflows/ci.yml`,
  `scripts/cron-backup.example` (absent avant création, vérifié), ce rapport,
  plus l'entrée glossaire via CLI. **Aucun** `docker-compose*.yml` modifié
  (mtimes inchangées : base 2026-11-22, prod 2026-12-05 02:16), aucun conteneur
  redémarré, aucun commit/push, aucun secret réel (placeholders factices uniquement).
- **Glossaire avant** : `search "remediation CI sauvegarde diagnostic deploiement"`
  (domaine `deploiement`) → **Aucun résultat** (exit 0). Add après livraison (§6).

## 1. Corrections round 1

### 1a. CI minimale réelle — `.github/workflows/ci.yml`
Quatre jobs, déclencheurs `push(main)` / `pull_request` / `workflow_dispatch`,
`permissions: contents: read`, annulation des runs concurrents même ref,
**aucun secret requis** :

| Job | Timeout | Contenu |
|---|---|---|
| `compose-config` (ajouté boucle 2) | 10 min | `docker compose config --quiet` (dev) ; prod **sans** variables → échec exigé (le job échoue s'il passe) ; prod **avec** variables factices `ci-validation-only` → doit passer |
| `backend` (matrice 5 services) | 25 min | service `postgres:16-alpine` dédié au job, base `djassa_*_test` créée en PDO (extension `pdo_pgsql` de setup-php, pas de dépendance à `psql` du runner), `shivammathie/setup-php@v2` PHP 8.4, cache Composer vendor par service clé sur `**/composer.lock`, `composer install` (avec dev pour phpunit), `./vendor/bin/phpunit` ; `fail-fast: false` |
| `frontend` | 15 min | Node 22 (requis par vite ^8 du `package.json`), `actions/setup-node@v4` cache npm sur le lockfile, `npm ci` → `lint` → `build` → **`npm run smoke`** (script réel `scripts/smoke.mjs` : vite preview + contrôles charte) |
| `security` (**informatif**) | 20 min, `continue-on-error: true` | `./security/scripts/run-security-audit.sh` tel quel ; documenté en commentaire du workflow : le script est non bloquant **par conception actuelle** (`composer/npm audit \|\| true`, semgrep absent = simple warn). Le rendre bloquant = **décision séparée** (§3, D7) |

Actions épinglées par versions majeures réelles connues, aucun SHA inventé :
`actions/checkout@v5` ×4, `actions/cache@v4`, `actions/setup-node@v4` ×2,
`shivammathie/setup-php@v2` ×2. Le mot de passe PostgreSQL du job backend
(« postgres », aligné sur les `phpunit.xml`) est un compte **éphémère du
conteneur CI jetable**, commenté comme tel dans le workflow — pas un secret.
Les noms de bases de test des 5 lignes de matrice ont été vérifiés présents
dans les `phpunit.xml` correspondants.

### 1b. Sauvegardes planifiées — `scripts/cron-backup.example`
Vérifié avant création : `database/scripts/backup_restore_test.sh` **n'existe
pas** (pas de dossier `database/scripts/`). Le rapport DBA
(`audits/diagnostic/dba-2026-12-05.md:102-112`) confirme : seul
`database/backups/backup.sh` existe, aucune planification, aucun dump,
**aucune restauration** (`pg_restore` absent), PITR absent (`archive_mode=off`).
Le fichier créé est donc un exemple **100 % commenté (0 ligne active)**,
en français, qui référence le script réel et balise le placeholder DBA :

- dump quotidien 02:15 des 5 bases via `./database/backups/backup.sh`
  (sortie `database/backups/dumps/`, `PG_DJASSA_URL` documenté, mot de passe
  via `PGPASSWORD`/`~/.pgpass` — jamais en clair dans le fichier) ;
- alerte sur échec : `backup.sh` sort en ≠0 au premier échec (`set -euo
  pipefail`), la ligne cron journalise l'échec horodaté (+ `MAILTO=` documenté) ;
- rétention : purge `find -mtime +14 -delete` hebdomadaire, **à n'activer
  qu'après un premier test de restauration réussi** ;
- test de restauration mensuel : ligne commentée + `TODO (lot DBA)` explicite
  vers le futur `database/scripts/backup_restore_test.sh` (absent au 2026-12-05) ;
- intégrité hebdomadaire lecture seule : `pg_restore --list` sur chaque archive.

### 1c. Timeouts des appels externes — aucun manquant, aucune correction code
Re-vérification par scan des `Http::` de `services/*/app` (hors vendor/tests) :
21 appels réels, **tous avec `connectTimeout()`/`timeout()` dans l'énoncé**
(les 2 occurrences initialement « sans timeout » sont des commentaires
docblock de `AdminBoutiqueController.php:12,37`, l'appel réel `Http::pool`
l.43-50 a bien `connectTimeout(3)->timeout(8)`). Aucun timeout « évidemment
manquant » : **aucun fichier applicatif touché ce round**. Résiduel documenté
en §3 (D8) : `GeniusPayService` init/release et `BrevoNotificationService`
sont à 15 s au lieu du standard 3 s/8 s constaté partout ailleurs — décision
métier/provider, pas un oubli mécanique.

## 2. Boucles de diagnostic (résiduel corrigé dans le périmètre)

- **Boucle 1 — création** : CI (jobs backend/frontend/security) + cron-backup.
- **Boucle 2 — nouveau diagnostic** : YAML parsé OK (3 jobs), matrices pointent
  vers des dossiers/lockfiles réels, bases `_test` présentes dans les
  `phpunit.xml`, scripts frontend `lint/build/smoke` existants, script de
  sécurité exécutable, références du cron vérifiées (`backup.sh` existe,
  `backup_restore_test.sh` absent et tracé comme placeholder).
  **Résiduel corrigeable trouvé et corrigé dans `ci.yml`** :
  (1) aucun job ne validait les composes — ajout du job `compose-config`
  (dev valide / prod sans variables refusée / prod factices acceptée) ;
  (2) création de la base de test via `psql` non garanti sur le runner —
  remplacée par PDO PHP (extension `pdo_pgsql` installée par setup-php) ;
  (3) clé de cache `hashFiles(format(...))` fragiles — simplifiée en
  `hashFiles('**/composer.lock')` + nom de service dans la clé.
- **Boucle 3 — re-diagnostic** : YAML re-parsé (4 jobs, timeouts 10/25/15/20,
  security `continue-on-error: true`), étapes du job `compose-config`
  **simulées localement avec succès** (dev exit 0 ; prod sans variables
  refusée ; prod factices exit 0), 0 occurrence de défaut dev
  (`djassa_dev`/`dev-signing-key`) dans `ci.yml`, composes intacts
  (`git status` : seuls les 2 fichiers créés + ce rapport). Aucun résiduel
  corrigeable restant dans le périmètre — les points restants sont les
  différés du §3 (décisions/lots séparés).

## 3. Plan différé chiffré (propositions, rien implémenté ce round)

Estimations indicatives en jours-personne, **à valider en lot dédié** —
pas des engagements. Ordre global : D1 (runtime) débloque D2 ; D3/D4 peuvent
suivre en parallèle ; D5 est documentaire ; D6/D7 sont des décisions.

| # | Chantier | Bénéfice | Risque principal | Ordre / dépendances | Effort estimé |
|---|---|---|---|---|---|
| D1 | **php-fpm multi-stage par service** : stage Composer `--no-dev`, runtime `php:8.4-fpm-alpine` + nginx latéral (ou intégré), racine `public/`, `artisan optimize` au build, `.dockerignore` par service | runtime de prod réel, workers parallèles, fin des bind-mounts de code | routage gateway à rebrancher (proxy HTTP `:8080` actuel → FastCGI) : lot `reseau` ; uploads catalogue sur volume nommé : lot `dba` ; `env()` interdit hors `config/` après `config:cache` | **1er**, après arbitrage chef ; pilote = 1 service (catalog) puis généralisation | 3–5 j (5 Dockerfiles + compose prod + gateway + tests) |
| D2 | **Images sans dev-deps ni root** : incluses dans D1 (runtime sans phpunit/var-dump, `USER` non-root) ; variante transitoire = reconstruire `djassa-php` allégée sans `PHPIZE_DEPS` | surface d'attaque et taille réduites (854 Mo actuels) | rupture si un job dev supposait composer/root dans le conteneur (`test/run-all.sh` passe par exec phpunit) | avec D1 ; la variante seule ne résout ni FPM ni bind-mounts | inclus D1 ; variante 1–2 j |
| D3 | **Monitoring + logs centralisés** : Prometheus/Alertmanager + exporters (postgres/redis/nginx), alertes sur symptômes (`for:`, sévérité, runbook), logs Laravel en `daily` borné + rotation Docker partout, purge des corps fournisseurs journalisés | panne détectée avant le symptôme utilisateur ; métasurveillance | cardinalité/RAM sur hôte unique ; endpoints metrics à garder internes | après D1 (métriques FPM), indépendant du reste | 2–3 j |
| D4 | **TLS** : reverse proxy en amont du gateway (terminaison, redirection HTTP→HTTPS, certificat ACME/manuel) | seul point d'entrée 8080 actuellement en HTTP clair | certificat/exposition DNS hors dépôt ; coordination `reseau` | peut précéder ou suivre D1 ; **avant** toute exposition publique | 1–2 j + ops certificats |
| D5 | **Ports DB publiés = dev uniquement, documenté** : l'override prod les ferme déjà (`ports: !override []`) ; à documenter dans un runbook d'exploitation (dev : `5433/6380/6432` locaux assumés ; prod : réseau interne seul) | lève l'ambiguïté « ports ouverts » vue en dev | faible : risque = déployer le compose dev par erreur (le job `compose-config` de cette CI le détecterait partiellement) | documentaire, avec D1 ou avant | 0,5 j (runbook) |
| D6 | **Scheduler + workers dans la stack** : service `schedule:run`, workers queue/consommateurs Redis, healthchecks dédiés ; script DBA `backup_restore_test.sh` + activation du cron §1b | délais escrow/jobs réellement exécutés ; sauvegardes prouvées | ordre/doublons d'exécution si l'ancien lancement manuel subsiste ; foundations DBA (restauration) | lot compose dédié (hors round 1) + lot DBA pour le script de restauration | 2–3 j + 1 j DBA |
| D7 | **Sécurité bloquante en CI** : retirer les `\|\| true` de `run-security-audit.sh`, exiger semgrep, seuils d'audit dépendances | un échec sécurité casse le merge au lieu d'être ignoré | triage des findings préexistants avant activation | décision chef séparée, après premier run informatif de cette CI | 0,5–1 j + triage |
| D8 | **Alignement timeouts 15 s → 3/8 s** (GeniusPay init/release, Brevo escrow) + retries bornés arbitrés par appel | cohérence avec la règle 3 s/8 s observée partout ailleurs | latence fournisseur inconnue : abaisser sans mesure peut créer des échecs | après mesure en staging (D3 métriques) | 0,5 j code + validation |

## 4. Validation effectuée (preuves)

- YAML : `yaml.safe_load` OK — jobs `compose-config, backend, frontend,
  security` ; déclencheurs `push/pull_request/workflow_dispatch` ;
  timeouts présents sur les 4 jobs ; matrice backend = les 5 services réels.
- Cohérence : dossiers + `composer.lock` présents pour les 5 services ;
  noms `djassa_*_test` présents dans chaque `phpunit.xml` ; scripts
  frontend `lint/build/smoke` présents dans `package.json` + lockfile présent ;
  `security/scripts/run-security-audit.sh` exécutable.
- Simulation locale des étapes `compose-config` : dev `exit=0` ;
  prod sans variables **refusée** ; prod avec factices `exit=0`.
- Timeouts : scan `Http::` → 21 appels réels tous avec timeout dans l'énoncé.
- Cron : 0 ligne active non commentée ; références vérifiées sur disque
  (`backup.sh` présent, `backup_restore_test.sh` absent documenté en placeholder).
- Git : seuls `.github/workflows/ci.yml`, `scripts/cron-backup.example` et ce
  rapport sont nouveaux ; composes inchangés (mtimes d'origine).

## 5. Limites

- **CI non exécutée sur GitHub ici** : premier run = vraie vérification
  (points à observer : versions majeures d'actions encore acceptées,
  `hashFiles('**/composer.lock')`, création de base en PDO, port du smoke
  frontend 41739, disponibilité de Docker Compose sur le runner).
- Le cron est un **exemple non installé** (100 % commenté) : activation =
  décision d'exploitation (chemins absolus, `PGPASSWORD`/`~/.pgpass`,
  `MAILTO`, rétention après test de restauration DBA).
- Aucun job CI ne démarre la stack ni ne déploie : `compose-config` valide
  la configuration, il ne prouve pas le runtime (php-fpm reste D1).
- Le job sécurité reste volontairement informatif ce round (D7).

## 6. Glossaire

Add `deploiement/fonctionnalite` après livraison (ce rapport, ligne du verdict
§1) — hash rapporté au chef avec le retour concis.
