# Diagnostic déploiement / exploitation — Djassa Online (2026-12-05, lecture seule)

- **Méthode** : lecture des configurations du dépôt + probes fraîches en lecture
  (`docker ps`, `docker inspect`, `command -v` en exec lecture seule,
  `docker compose config`) le 2026-12-05. Aucun fichier existant ni conteneur
  modifié ; seul ce rapport est créé (+ entrée glossaire via CLI).
- **Glossaire d'abord** : `search --requete "diagnostic déploiement production
  exploitation" --domaine deploiement` → **Aucun résultat** (exit 0), 20:03 UTC.
- **Références internes lues** : `audits/vegapunk-arcane/SECURITY_MODEL.md`
  (N1/N2/N3, jamais de secret en clair, append-only), `INSTALLATION.md`,
  apprentissages Lot 6 (`docker-compose.prod.yml:29-50`, skill
  `formation-deploiement`).

## Verdict : NON prod-ready

La stack qui tourne est une stack de **développement** (serveur intégré PHP,
code monté depuis l'hôte, secrets par défaut de dev) fonctionnelle en local.
L'override prod durcit réellement les variables, les ports et les healthchecks
décrits, mais **ne change pas le runtime** : il conserve le serveur intégré
mono-worker, les bind-mounts de code et de `.env.docker`, et l'exécution en
root. S'y ajoutent l'absence de CI, d'observabilité, de planification des
tâches (scheduler escrow, workers, sauvegardes) : aucun de ces manques n'est
comblé par l'override. Déployer cet override en l'état exposerait un
runtime de dev avec des secrets forts — ce n'est pas une production.

## 1. Dev vs prod — preuves fraîches

| Point | Dev (`docker-compose.yml`) | Override prod (`docker-compose.prod.yml`) | Preuve |
|---|---|---|---|
| Runtime | `php artisan serve --port=8080` ×5 (l. 69…91…) | `php -S 0.0.0.0:8080 -t public public/index.php` ×5 (l. 113…) | `ps` conteneur : PID1 `artisan serve`, enfant `php -S …/resources/server.php` ; l'override admet lui-même (l. 30-36) : même serveur intégré, « PAS un serveur de production », **php-fpm absent** |
| php-fpm / nginx dans l'image des services | absent | absent (inchangé) | exec : `php-fpm:ABSENT nginx:ABSENT curl:/usr/bin/curl composer:ABSENT`, PHP 8.4.27 CLI |
| Variables requises | défauts dev (`:-djassa_dev`, clé de signature de dev, l. 13, 37, 82…) | 30 occurrences `${VAR:?}`, 14 noms réels distincts (l. 14-25) | frais : sans variables `config` → **exit 1** (« required variable … is missing ») ; avec factices jetables → **exit 0**, 0 défaut dev dans le JSON déployé |
| Versement des secrets | variables d'env + `.env.docker` monté | variables d'env forcées, mais `.env.docker` **toujours monté** (héritage assumé l. 37-43) | JSON prod déployé : 13 volumes hôte dont **5 montages `.env.*`** |
| Ports publiés | postgres 5433, redis 6380, pgbouncer 6432, gateway 8080 (tous `0.0.0.0`) | seul gateway **8080** publié ; DB/Redis/PgBouncer fermés (l. 62, 73, 86) | JSON prod : `ports={'api-gateway': ['8080']}` ; orage : aucun `listen …ssl`/certificat dans `backend/gateway/nginx.conf` → HTTP seul, pas de TLS |
| Healthchecks | 1 seul (postgres, l. 21-24) ; gateway dépend des services « started » (l. 60) | 9/9 définis (l. 65-210), outils présents dans les images (`curl`, `wget`, `redis-cli`, `pg_isready` vérifiés) | `docker ps` + inspect : dev = seul postgres `(healthy)`, les 8 autres services **sans état de santé** (`healthstate=none`) |
| Logs Docker / restart | aucun `logging:` (0 occurrence), restart sauf pgbouncer | `json-file 10m×3` + `unless-stopped` ×9 (l. 52-56) | grep frais ; inspect : driver `json-file` par défaut en dev (non borné) |

Points réellement améliorés par l'override (à ne pas perdre) : refus des
secrets par défaut, ports internes fermés, healthchecks écrits avec les bons
outils, bornes de logs Docker, `APP_ENV=production`/`APP_DEBUG=false`.

## 2. Images

- **Aucun `build:`** dans les deux composes (grep : 0) ; les services utilisent
  l'image préconstruite `djassa-php:8.4` (**854 Mo**, 2 semaines) déclarée
  `php:8.4-cli-alpine` — environnement `PHPIZE_DEPS` = chaîne de compilation
  complète embarquée dans l'image de runtime.
- **Pas de multi-stage applicatif** : le seul Dockerfile du dépôt,
  `services/Dockerfile`, est un scaffold mono-stage (`php:8.4.27-cli-alpine`,
  `COPY health.php`, `php -S`) **non utilisé par le compose**. Confirmation
  par les images orphelines `djassa-<service>:latest` (157 Mo, 13 jours,
  `Cmd=["php","-S",…,"/app/public"]`, aucun healthcheck) présentes sur la
  machine mais jamais référencées par un compose : deux familles d'images
  coexistent sans lien avec le déploiement réel.
- **Exécution root** : `User=` vide sur les 5 services PHP et le gateway
  (maître nginx), `id -u` = 0 dans le conteneur auth ; compose déployé :
  **0 service avec `user:`**. Seul pgbouncer déclare `User=postgres`.
- **Dépendances de dev embarquées par le mount** : pas de `--no-dev` possible
  sans build ; le `vendor/` monté depuis l'hôte contient `vendor/bin/phpunit`
  et `var-dump-server` (vérifié en exec), donc outillage de dev accessible en
  conteneur — y compris dans l'hypothèse d'un déploiement de l'override.
- **Aucun `.dockerignore`** dans le dépôt (find : 0) ; images épinglées
  partiellement (`postgres:16-alpine`, `nginx:1.27-alpine`) mais
  `edoburu/pgbouncer:latest` non épinglé dans les deux composes.

## 3. Exploitation

### Logs — deux canaux non bornés/non centralisés en dev
- Docker : driver `json-file` par défaut, **aucune limite** dans le compose de
  dev (l'override borne à 10 Mo × 3, mais n'est pas déployé).
- Laravel : canal par défaut `stack → single` (`config/logging.php:21,55-57`),
  fichier unique sans rotation : tailles relevées `storage/logs/laravel.log`
  = 802 Ko (auth), **3,8 Mo** (catalog), 918 Ko (escrow), 192 Ko (notification).
- **Aucun fichier** prometheus/grafana/loki/alertmanager/otel dans le dépôt
  (find : 0) ; les items « monitoring et alertes » et rotation sont **décochés**
  dans `docs/CHECKLIST-MISE-EN-LIGNE.md:19,25` et
  `security/checklists/OWASP_TOP10_DJASSA.md:44`. Aucun runbook déploiement/
  exploitation trouvé (`find *deploy*/*runbook*/*exploitation*` : 0).
- Risque contenu : plusieurs services journalisent le **corps de réponse**
  des fournisseurs en échec (ex. `GeniusPayService.php:104,447`,
  `BrevoNotificationService.php:61`) — à purger/format structuré avant prod.

### Métriques / alertes
Aucune métrique exposée relevée dans les configs, aucun exporter
(Prometheus/Redis/Postgres), aucune règle d'alerte : l'exploitation repose
sur `docker ps` manuel. Seul postgres est `healthy` ; une panne d'un
microservice n'est visible que par symptôme utilisateur.

### Sauvegardes
- Script présent : `database/backups/backup.sh` — `pg_dump --format=custom`
  des 5 bases vers `./database/backups/dumps/`.
- **0 dump produit** (`dumps/` absent, `find *.dump` = 0) ; **aucune
  planification** : crontab hôte = 0 ligne backup/pg_dump, seul timer
  « backup » du système = `dpkg-db-backup.timer` (hors Djassa) ;
  l'URL du script suppose un accès `localhost:5433` sans mot de passe
  documenté dans le script.
- **Restauration jamais testée** : seule mention = item décoché
  « restaurée testée » (`CHECKLIST-MISE-EN-LIGNE.md:19`, OWASP:44) ; aucun
  `pg_restore` dans les scripts/docs parcourus.

### Rotation des secrets
Aucune procédure de rotation documentée (grep `rotation` dans scripts/
sécurité/docs : 0 résultat). Seul amorce : `scripts/gen-env.sh` génère les
secrets escrow (droits 600, jamais d'écrasement) et indique « pour renouveler
un secret, modifiez-le à la main » — manuel, sans coordination entre les
5 services ni les `.env.docker` montés.

### Tâches planifiées et workers — absents de la stack
- Le scheduler escrow est **défini** (`bootstrap/app.php:31`,
  `escrow:delais --appliquer` horaire, passage en litige) mais **jamais
  exécuté** : aucun processus cron/scheduler dans les conteneurs
  (`ps` = serve seul ; binaire `crond` présent dans l'image alpine mais
  aucun crond tournant), crontab hôte = 0 ligne artisan, aucun
  `schedule:run|queue:work|horizon` dans les composes.
- Consommateurs d'événements et jobs existants en code
  (`ConsumeAuthEvents`, `ConsumeChatEvents`, `ConsumeTrocEvents`,
  `WorkNotifications`, `SendEmailOtp`…) : aucun service worker dans les
  composes, aucun processus correspondant dans les conteneurs sondés.
  Conséquence exploitation : délais du séquestre, e-mails/OTP par job et
  flux d'événements Redis dépendent d'un lancement manuel non documenté
  dans la stack.

## 4. CI/CD

- **Aucune CI** : `.github/` absent (0 fichier) ; aucune alternative
  (`.gitlab-ci.yml`, `Jenkinsfile`, azure/bitbucket : absents).
  Tests, audit de dépendances et scan ne tournent que **localement** :
  - `test/run-all.sh` : **masque les échecs** — chaque suite en
    `|| echo "ÉCHEC: …"` sous `set -uo pipefail` (pas `-e`), script terminé
    par un `log` : le code de sortie reste 0 même en échec ; il contient en
    outre un mot de passe de dev en dur (masqué ici).
  - `security/scripts/run-security-audit.sh` : `composer audit || true`,
    `npm audit || true`, semgrep en `warn`/skip si absent — un audit absent
    ou en échec ne fait pas échouer le script.
- **Déploiement** : aucun workflow, aucun environnement staging/production,
  aucune image taguée par SHA publiée par un pipeline ; la seule
  « procédure » = les commentaires d'usage de l'override
  (`docker-compose.prod.yml:3-6`, manuel, après autorisation). Pas de
  rollback formalisé au-delà de « redéployer l'ancien compose ».

## 5. Services externes et comportement en panne

| Dépendance | Timeouts relevés | Panne : comportement observé dans le code |
|---|---|---|
| Google OAuth (`GoogleTokenVerifier.php:14-24`) | connect 3 s / timeout 8 s | réponse en échec → `null` (jeton rejeté) ; exception transport → `RuntimeException('Google OAuth indisponible.', 503)` — dégradé explicite, pas d'auth par défaut |
| Brevo (notification `BrevoService.php:12-26,32-42` ; auth `SendEmailOtp.php:44-45`) | 3 s / 8 s | non configuré → retour `false` + log debug/warning, **non bloquant** mais silencieux (perte d'e-mail/SMS sans alerte) |
| Brevo (escrow `BrevoNotificationService.php:48,89`) | **15 s** (pas de connect timeout vu) | échec journalisé en erreur, corps de réponse loggé |
| GeniusPay (escrow `GeniusPayService.php:86,197,236-237,275-276,344-345`) | mélange **15 s** (init/release) et 3 s/8 s (consultations) | init : exception propagée (« momentanément indisponible ») — mapping HTTP final non vérifié dans ce diagnostic configs ; release : `return false`, transaction **reste `held`** (retentable) ; consultation : statut « indisponible/non vérifiable », jamais de faux succès |
| Appels internes (`InternalApiClient` ×3 services) | 3 s / 8 s systématiques | pas de `retry` applicatif relevé (grep `->retry` : les seuls résultats sont le cache framework) — un incident transitoire devient un échec immédiat côté appelant |

À noter côté positif : la règle « timeouts stricts » est respectée sur
presque tous les appels ; les retries sont absents mais les états dégradés
transactionnels (held, non-vérifiable) évitent les faux succès financiers.

## 6. Manques priorisés (prouvés ci-dessus)

### P0 — bloquants avant tout déploiement réel
1. **Runtime prod inexistant** : `php -S`/`artisan serve` partout, php-fpm
   absent confirmé en exec ; l'override prod ne le remplace pas (l. 30-36).
2. **Code et `.env.docker` montés depuis l'hôte en prod** (13 volumes hôte,
   5 `.env.docker` dans le JSON prod) : secrets de dev présents dans les
   conteneurs malgré les `${VAR:?}`.
3. **Aucune image applicative construite** (0 `build:` ; Dockerfile scaffold
   inutilisé ; `vendor/` dev monté avec phpunit) et **exécution root**
   (0 `user:`).
4. **Scheduler escrow + workers/consumers jamais démarrés** par la stack
   (délais séquestre, jobs e-mail/OTP, événements Redis) : l'exploitation
   actuelle ne les exécute pas.

### P1 — exploitation fragile
5. **Aucune CI** ; scripts locaux qui masquent les échecs (exit 0 malgré
   échecs) et audits tolérés/ignorés s'ils sont absents.
6. **Sauvegardes non planifiées et jamais restaurées** (0 dump, item
   checklist décoché) ; rotation des secrets manuelle et non coordonnée.
7. **Observabilité nulle** : pas de métriques/alertes, healthchecks dev
   absents (1/9), logs Laravel mono-fichier non bornés + logs Docker dev
   non bornés, corps de réponses fournisseurs journalisés.
8. **Réseau dev ouvert** : bases/redis/pgbouncer publiés sur `0.0.0.0` ;
   en prod override le gateway resterait en HTTP sans TLS ; clé de
   signature de dev active en dev pour les appels internes.

### P2 — durcissement
9. Image `djassa-php:8.4` de 854 Mo avec chaîne de compilation ; images
   `djassa-<service>:latest` orphelines (157 Mo) sources de confusion ;
   `pgbouncer:latest` non épinglé ; aucun `.dockerignore` ; aucune limite
   de ressources CPU/RAM ; incohérence de timeouts GeniusPay (15 s vs 3/8 s) ;
   absence de retries sur incidents transitoires (à arbitrer par appel).

## 7. Robustesses prioritaires recommandées (ordre)

1. **Vraies images FPM multi-stage** par service (runtime php-fpm + nginx,
   `--no-dev`, non-root, `.dockerignore`), suppression des bind-mounts de
   code/`.env.*` en prod, secrets via `/run/secrets` — c'est le chantier P1
   php-fpm déjà proposé dans `audits/formation/deploiement-cloud-ia-2026-12-05.md`.
2. **Ajouter les processus d'exploitation à la stack** : service
   `scheduler` (`schedule:run` en boucle ou cron) pour escrow, workers
   queue/consommateurs Redis, avec healthchecks dédiés.
3. **CI bloquante** : matrice 5 services, `config` prod sans variables en
   échec exigé, audits en échec bloquant (retirer les `|| true`), cache en
   lecture seule sur PR, déploiement gaté par environnement.
4. **Sauvegardes planifiées + restauration testée** (dump quotidien des 5
   bases, `pg_restore` de répétition daté, rétention documentée) et
   procédure de rotation des secrets coordonnée entre services.
5. **Observabilité minimale** : healthchecks dev alignés sur la prod,
   logs Laravel en rotation quotidienne + Docker bornés partout,
   métriques/alertes sur symptômes (5xx gateway, webhooks en échec,
   file Redis), purge des corps de réponses fournisseurs dans les logs.

## 8. Limites de ce diagnostic

- Lecture seule : aucun test de restauration, aucune charge, aucune
  invocation des endpoints (les `/up` n'ont pas été re-tappés), aucun
  déploiement de l'override prod (validé par `config` uniquement).
- Le mapping HTTP final des exceptions GeniusPay et le comportement des
  contrôleurs en panne Brevo/OAuth n'ont pas été épuisés (périmètre
  configs/exploitation) : les constats « dégradé vs 500 » décrivent la
  couche service lue, pas chaque réponse HTTP.
- Les 3 conteneurs `infra-*` (postgres/redis/mailpit, Up 6 h, healthy)
  appartiennent à un autre compose hors dépôt
  (`/home/aizen/Documents/Anitche/infra/`, vu par labels) : non diagnostiqués.
- Valeurs factices de validation utilisées puis retirées, jamais consignées ;
  aucun secret lu ni reproduit (les `.env.docker` n'ont été ouverts que par
  leurs noms de variables lors des lots précédents).
