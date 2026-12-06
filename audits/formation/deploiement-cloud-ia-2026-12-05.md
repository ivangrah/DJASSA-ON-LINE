# Formation 2026-12-05 — Déploiement, cloud & IA (agent `deploiement-cloud-ia`)

- **Périmètre de cette formation** : documentation officielle en ligne, section
  d'apprentissages dans `.opencode/agents/deploiement-cloud-ia.md`, un skill local
  court, et ce rapport. **Aucun** `docker-compose*.yml` modifié, aucun autre agent
  touché, aucune config globale OpenCode modifiée, aucun commit/push.
- **Aucun secret envoyé en ligne** : recherches web limitées à des requêtes
  génériques de documentation (aucun code du dépôt, aucune donnée client, aucune clé).
- **Choix des sources** : documentation officielle des éditeurs/projets d'abord.
  Les blogs et contenus marketing ont été écartés comme preuve. Transparence :
  la page « guide Laravel production » de docs.docker.com renvoyée par la
  recherche a répondu **404** au `webfetch` direct ; elle n'est donc pas citée
  comme source — remplacée par la doc Laravel officielle + les best practices Docker.

## 1. Sources officielles consultées (URLs)

### Docker / Laravel (images, FPM, healthchecks, secrets)
- Best practices de build (multi-stage, base images de confiance, `.dockerignore`) :
  https://docs.docker.com/build/building/best-practices
- Multi-stage builds (`COPY --from`, stages nommés, `--target`) :
  https://docs.docker.com/build/building/multi-stage
- Secrets Compose (`/run/secrets/<nom>`, accord explicite par service, convention `*_FILE`) :
  https://docs.docker.com/compose/use-secrets/ et
  https://docs.docker.com/reference/compose-file/secrets/
- Healthcheck Compose (`test`, `interval`, `timeout`, `retries`, `start_period`,
  `depends_on: service_healthy`) :
  https://docs.docker.com/reference/compose-file/workload-spec
- Laravel — déploiement (nginx → `fastcgi_pass php-fpm.sock`, racine `public/`,
  `php artisan optimize`, `APP_DEBUG=false` en prod, route health `/up`) :
  https://laravel.com/docs/12.x/deployment

### GitHub Actions (cache, matrices, déploiement progressif)
- Cache de dépendances (clé sur hashes de lockfiles, isolation par branche) :
  https://docs.github.com/en/actions/concepts/workflows-and-actions/dependency-caching
- Syntaxe workflow (`cache-mode: read/write/none`, environnements, primitive
  anti cache-poisoning sur déclencheurs non fiables) :
  https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax
- Matrices de jobs (variations OS/version/service) :
  https://docs.github.com/en/actions/using-jobs/using-a-build-matrix-for-your-jobs
- Environnements de déploiement (required reviewers, secrets d'environnement
  accessibles après approbation, restrictions de branche) :
  https://docs.github.com/en/actions/concepts/workflows-and-actions/deployment-environments
  et https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments

### Observabilité (logs, métriques, alertes)
- Prometheus — alerting : alerter sur les **symptômes** (`for:`, sévérité,
  annotations runbook), métasurveillance :
  https://prometheus.io/docs/practices/alerting/
- Règles d'alerte (`expr`, `for`, `keep_firing_for`, labels) :
  https://prometheus.io/docs/prometheus/latest/configuration/alerting_rules/
- Vue d'ensemble Alertmanager :
  https://prometheus.io/docs/alerting/latest/overview/
- OpenTelemetry — logs structurés corrélés aux traces (`trace_id`) :
  https://opentelemetry.io/docs/concepts/signals/logs/
- OpenTelemetry — métriques : https://opentelemetry.io/docs/concepts/signals/metrics/
- OpenTelemetry — instrumentation (API/SDK, Collector/OTLP, zéro-code) :
  https://opentelemetry.io/docs/concepts/instrumentation/

### IA sobre (SSE, modération, coûts, garde-fous)
- MDN — Server-Sent Events (unidirectionnel serveur → client) :
  https://developer.mozilla.org/en-US/docs/Web/API/Server-sent_events/Using_server-sent_events
- OpenAI — réponses en streaming SSE (`stream=true`, deltas) :
  https://platform.openai.com/docs/guides/streaming-responses
- OpenAI — modération : les scores de modération de sortie n'arrivent qu'à la
  **fin** de la génération en streaming, pas dans les deltas partiels :
  https://platform.openai.com/docs/guides/moderation
- OWASP — Top 10 LLM 2025 (LLM01 prompt injection, LLM06 excessive agency,
  LLM10 consommation illimitée) :
  https://owasp.org/www-project-top-10-for-large-language-model-applications/assets/PDF/OWASP-Top-10-for-LLMs-v2025.pdf

### Écosystème OpenCode / MCP
- Skills locaux (`.opencode/skills/<id>/SKILL.md`, `description` = découverte,
  id dérivé du chemin) : https://docs.opencode.ai/docs/skills
- Serveurs MCP dans OpenCode (activation globale ou par agent, désactivation
  par glob `serveur_*`) : https://docs.opencode.ai/docs/mcp-servers/
- Plugins OpenCode (locaux sous `.opencode/plugins/` ou packages npm déclarés
  dans la config) : https://opencode.ai/docs/plugins/
- Spécification MCP (consentement, vie privée, sécurité des outils :
  descriptions d'outils non fiables, validation, timeouts, rate-limit) :
  https://modelcontextprotocol.io/specification et
  https://modelcontextprotocol.io/docs/concepts/tools

## 2. Découvertes (synthèse opérationnelle)

- **Prod Laravel ≠ serveur intégré.** La doc officielle vise nginx →
  php-fpm (socket), racine `public/` (jamais la racine projet), `optimize`,
  `APP_DEBUG=false`. `php -S`/`artisan serve` est l'outil dev/framework,
  pas un runtime de production (mono-worker historique, pas de workers FPM).
- **Multi-stage = séparer build et runtime.** Stage Composer
  `--no-dev --optimize-autoloader` puis runtime FPM seul : plus petite image,
  moins de surface d'attaque, cache de layers réutilisable entre les 5 services
  via un stage de base commun.
- **Secrets par fichiers, pas par environnement.** Compose monte
  `/run/secrets/<nom>` accordé explicitement **par service** ; les variables
  d'env sont visibles par tous les processus et peuvent fuiter dans les logs.
  En build : `--mount=type=secret`, jamais `ARG`/`ENV` porteur d'un secret.
- **Healthcheck = preuve, pas décoration.** L'outil doit exister **dans
  l'image** (`command -v curl/wget/pg_isready`), avec `start_period` pour ne
  pas compter les échecs de démarrage, et `depends_on: service_healthy`.
- **CI : le cache est un risque autant qu'un gain.** Clés sur hash des
  lockfiles ; sur PR/forks non fiables, `cache-mode: read` (défaut GitHub
  décrit dans la syntaxe officielle) pour éviter le cache-poisoning.
- **Déploiement progressif via environnements GitHub.** `staging` libre →
  `production` avec required reviewers + branche `main` seule + secrets
  d'environnement débloqués après approbation. Rollback = redéployer le
  digest/SHA précédent, d'où des tags immuables (jamais `latest`).
- **Observabilité vendor-neutral.** Logs JSON structurés corrélés (`trace_id`)
  via OpenTelemetry ; alertes Prometheus sur les symptômes utilisateurs
  (latence/erreurs en haut de pile), pas sur chaque cause interne ;
  métasurveillance de Prometheus/Alertmanager eux-mêmes.
- **Streaming IA : modérer avant de montrer.** En SSE, la modération de
  sortie arrive en fin de génération : modérer l'**entrée**, garder la sortie
  en brouillon/non publiée tant qu'elle n'est pas validée. Appel modèle
  côté serveur uniquement (clé jamais au client).
- **MCP/OpenCode : consentement et moindre privilège.** Les outils MCP
  consomment du contexte ; les désactiver globalement et ne les activer que
  pour l'agent qui en a besoin ; confirmation humaine avant tout outil
  sensible ; descriptions d'outils et sorties traitées comme non fiables.
  Distinguer toujours doc officielle (docs.*, laravel.com, prometheus.io…)
  d'un blog qui « marche chez l'auteur ».

## 3. Erreurs du Lot 6 analysées → règles préventives ajoutées

| # | Erreur concrète (Lot 6) | Règle préventive vérifiable (installée) |
|---|---|---|
| 1 | `/up` → 200 testé sur `php -S` présenté comme validation alors que **php-fpm est absent** de `djassa-php:8.4` ; la limite était documentée « honnêtement » mais le lot a été clos comme terminé. | Un 200 de liveness ne prouve jamais la capacité prod. Contrôle bloquant avant clôture : `docker run --rm --entrypoint sh <image> -c 'command -v php-fpm'` doit réussir, sinon statut = « bloqué/incomplet » avec proposition datée, jamais « terminé ». |
| 2 | Bind-mounts `. :/repo` + `.env.docker` conservés en override prod, « neutralisés » seulement par surcharge d'environnement — le fichier dev reste physiquement dans le conteneur. | En prod : `docker compose -f … config` doit montrer **0** volume hôte de code et **0** `.env*` monté. Tout bind-mount applicatif restant = lot bloquant, pas une limite acceptable. |
| 3 | 14 variables requises listées à la main, validées avec des valeurs factices copiées-collées ; aucun mécanisme ne garantit que la liste reste complète quand le compose de base ou les `.env.example` évoluent. | Inventaire **généré/réconcilié** à chaque lot : liste `${VAR:?}` du prod == liste documentée (base + `.env.example`), `grep` = 0 fallback `:-`/défaut dev, double test sans variables (échec exigé) / avec factices jetables (succès exigé). |

## 4. Installations effectuées (cette formation, bornées)

1. **`.opencode/agents/deploiement-cloud-ia.md`** — ajout en fin de fichier d'une
   section `## Apprentissages (formation 2026-12-05)` : les 3 règles ci-dessus
   + règles issues des lectures (FPM/optimize, multi-stage, `/run/secrets`,
   healthchecks vérifiés, CI caches/matrices/environnements, observabilité
   OTel/Prometheus, SSE + modération différée, OWASP LLM01/06/10, OpenCode
   skills/MCP sûrs, primauté des docs officielles) — 14 lignes utiles.
2. **`.opencode/skills/formation-deploiement/SKILL.md`** (nouveau, court) —
   checklist pré-prod autonome : statut honnête (les 3 erreurs Lot 6),
   contrôles vérifiables (image, FPM, secrets, inventaire de variables,
   healthchecks), CI GitHub Actions, observabilité, IA sobre et MCP sûr.
   Frontmatter : `name: formation-deploiement` (conforme au dossier),
   `description` de découverte précise.
3. **Ce rapport** : `audits/formation/deploiement-cloud-ia-2026-12-05.md`.

Non modifié (vérifié par `git status` ciblé) : `docker-compose.yml`,
`docker-compose.prod.yml`, les autres agents `.opencode/agents/*`, la config
globale OpenCode. Aucun commit, aucun push.

## 5. Propositions (non installées — arbitrage du chef requis)

### P1. Passage php-fpm (vraies images par service)
- **Bénéfice** : runtime de production conforme Laravel (nginx → FPM),
  workers parallèles, image runtime réduite, fin des bind-mounts de code.
- **Risque** : refonte du routage gateway (aujourd'hui proxy HTTP vers
  `:8080` de `php -S`) — toucher `backend/gateway/nginx.conf` relève de
  l'agent `reseau` ; uploads du catalogue à rebrancher sur un volume nommé.
- **Coût** : 1 Dockerfile multi-stage par service (5) + nginx sidecar par
  service ou conteneur web partagé ; temps de build CI en plus, images plus légères ensuite.
- **Procédure exacte** : (1) stage `vendor` : `composer install --no-dev
  --optimize-autoloader` sur hash du lockfile ; (2) stage `runtime`
  `php:8.4-fpm-alpine` + extensions (`pdo_pgsql`…) + code copié **sans**
  `.env*` (`.dockerignore` par service), utilisateur non-root, `HEALTHCHECK`
  sur ping FPM ou `/up` via nginx ; (3) `php artisan optimize` au build
  (attention : `env()` uniquement dans `config/`, doc Laravel) ;
  (4) override prod : `build.target: runtime`, volumes = stockage seul
  (par service, nommé), ports FPM non publiés ; (5) valider sur **un**
  service d'abord (catalogue), smoke `/up` + upload + une route métier ;
  (6) rollback = revenir à l'override Lot 6 (image `djassa-php:8.4`).

### P2. Pipeline CI complet (GitHub Actions)
- **Bénéfice** : tests et builds reproductibles par SHA, plus de validation
  manuelle « ça passe sur ma machine », déploiement gaté par revue humaine.
- **Risque** : cache-poisoning si cache inscriptible sur PR non fiable ;
  actions tierces = surface de supply-chain (épingler par SHA).
- **Coût** : minutes de runners (matrice 5 services × build+tests),
  plan GitHub adapté si dépôt privé et environnements protégés.
- **Procédure exacte** : (1) workflow `ci.yml` — job `compose-config`
  (variables factices jetables, échec sans variables exigé), job matrix
  `service: [auth, catalog, troc, escrow, notification]` (`fail-fast: false`)
  PHPUnit + buildx ; (2) cache Composer clé
  `hashFiles('**/composer.lock')`, `cache-mode: read` sur `pull_request` ;
  (3) publication d'images taguées par SHA de commit (jamais `latest`) ;
  (4) job `staging` (environnement GitHub, auto) + smoke `/up` ;
  (5) job `production` : `environment: production` (required reviewers,
  branche `main`, secrets d'environnement), `concurrency` sans annulation,
  déploiement du digest précis ; (6) rollback = `workflow_dispatch` avec
  le digest précédent en entrée.

### P3. Monitoring / alerting (Prometheus + OTel)
- **Bénéfice** : détection d'indisponibilité réelle (symptômes) au lieu de
  conteneurs « Up » non sains ; corrélation logs/métriques par `trace_id`.
- **Risque** : scrape qui expose des endpoints en interne (réseau plat actuel),
  cardinalité de labels, RAM de Prometheus sur l'hôte unique.
- **Coût** : 2 conteneurs (Prometheus, Alertmanager) + exporters
  (postgres × bases, redis, nginx) ; Grafana optionnel en phase 2.
- **Procédure exacte** : (1) logs Laravel JSON sur stdout (rotation déjà
  bornée Lot 6) avec `trace_id`, sans secret/PIN ; (2) scrape des `/metrics`
  exposés en interne uniquement (jamais publiés par le gateway) ;
  (3) règles : `up == 0` (`for: 2m`, page), taux 5xx gateway, saturation
  disque/capacité, échec webhook escrow — annotations `summary` + lien
  runbook ; (4) métasurveillance : alerte si Prometheus/Alertmanager eux-mêmes
  sont `down` ; (5) validation `promtool check config` + `check rules`
  avant tout déploiement. Phase 2 : Collector OpenTelemetry devant les backends.

### P4. MCP / plugin OpenCode (à arbitrer, rien installé)
- **Bénéfice** : Context7 (doc de libs à jour en contexte, exemple officiel
  OpenCode) réduit les APIs inventées de mémoire ; skills locaux déjà installés
  couvrent le reste sans réseau.
- **Risque** : tout serveur MCP tiers voit les requêtes envoyées (interdit :
  secret, PIN, clé, code sensible) et ses outils consomment du contexte ;
  plugins npm = code tiers exécuté localement.
- **Coût** : contexte additionnel par session ; relecture de sécurité avant
  activation ; moteur de recherche incoming à déclarer.
- **Procédure exacte** : (1) n'ajouter que Context7, au projet seul :
  `opencode mcp add context7 --url mcp.context7.com/mcp` ; (2) vérifier
  `opencode mcp list` + connexion dans `/mcps` ; (3) désactiver globalement
  (`tools: { "context7_*": false }`), activer uniquement pour les agents
  `deploiement-cloud-ia` et `backend` ; (4) **aucun** plugin npm installé par
  défaut — tout plugin futur : version épinglée, relecture du code, activation
  par agent, jamais en global sans arbitrage.

### P5. Outil IA (aide à la rédaction d'annonces, SSE)
- **Bénéfice** : temps de saisie réduit côté vendeur ; génération en streaming
  perçue comme instantanée ; sortie en brouillon revue par l'humain.
- **Risque** : prompt-injection via les descriptions saisies (LLM01),
  fuite par la sortie (LLM02), coûts qui dérapent (LLM10), modération de
  sortie différée en streaming (doc OpenAI) — jamais de publication auto.
- **Coût** : tokens par génération (tarif provider à vérifier à
  l'implémentation, plafond à fixer avant activation) + latence d'appel
  modèle ; métrique coût/compteur par utilisateur obligatoire.
- **Procédure exacte** : (1) endpoint backend authentifié (JWT via gateway),
  clé modèle côté serveur uniquement ; (2) entrée modérée avant appel,
  contenu utilisateur délimité comme **données** hors instructions ;
  (3) `max_output_tokens` + timeout amont stricts + rate-limit par
  utilisateur + interrupteur d'activation par variable d'environnement ;
  (4) SSE serveur→client (MDN) ; (5) sortie stockée en brouillon, modérée,
  publiée seulement après validation explicite du vendeur ;
  (6) compteurs tokens/erreurs exportés pour le monitoring P3.
  Aucune action d'écriture autonome (anti LLM06 excessive agency).

## 6. Arbitrages attendus du chef

1. Autoriser P1 (php-fpm) — c'est le chantier qui débloque une vraie prod ;
   nécessite coordination avec `reseau` (gateway) et `dba` (stockage/uploads).
2. Autoriser P2 (CI) et choisir l'hébergement des images (GHCR vs registre privé).
3. Autoriser P3 en version minimale (Prometheus/Alertmanager) ou attendre P1.
4. Refuser ou borner P4 (MCP Context7 projet seul, par agent, rien d'autre).
5. Autoriser P5 en brouillon-only avec plafonds, ou reporter l'IA applicative.
