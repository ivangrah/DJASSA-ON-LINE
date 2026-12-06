---
name: formation-deploiement
description: Checklist pré-production Djassa (images PHP-FPM multi-stage, secrets requis sans défaut, healthchecks vérifiés dans l'image, CI GitHub Actions, observabilité, IA sobre en SSE) à utiliser avant tout livrable déploiement ou override compose prod.
---

# Formation déploiement — checklist pré-prod Djassa

À charger avant tout lot Docker/CI/monitoring/IA. Extraite des docs officielles
(Docker, Laravel, GitHub, Prometheus, OpenTelemetry, MCP, OpenCode, MDN, OWASP)
et des erreurs du Lot 6 (2026-12-05). Ne remplace ni `devops-engineer`, ni `docker-workflow`.

## Statut honnête (erreurs Lot 6 à ne pas répéter)

1. Un `/up` 200 = liveness, pas capacité prod. Si `php-fpm` est absent de
   l'image, le lot prod n'est pas « terminé » : le classer bloqué/incomplet.
2. Aucun bind-mount de code ni `.env.*` monté en prod (la surcharge par
   variables d'environnement ne suffit pas : le fichier dev reste dans le conteneur).
3. Inventaire des variables réconcilié automatiquement (voir ci-dessous),
   jamais dressé à la main uniquement.

## Contrôles avant livraison (preuves attendues)

- Image : `docker run --rm --entrypoint sh <image> -c 'command -v php-fpm nginx curl'`
  — l'outil du healthcheck et le serveur prod doivent exister dans l'image réelle.
- Runtime Laravel prod : nginx → php-fpm (ou FrankenPHP), racine `public/`,
  `php artisan optimize` au build, `APP_DEBUG=false`. `php -S`/`artisan serve` = dev uniquement.
- Build multi-stage : stage Composer `--no-dev` séparé du runtime FPM,
  utilisateur non-root, `.dockerignore` excluant `.env*`, `.git/`, artefacts.
  Aucun secret en `ARG`/`ENV` de build (`--mount=type=secret` si indispensable).
- Secrets : préférer `/run/secrets/<nom>` (accord explicite par service,
  convention `*_FILE`) aux variables d'environnement visibles par tous les processus.
- Variables requises : liste `${VAR:?}` du compose prod == liste documentée
  (diff contre compose de base + `.env.example`) ; `grep` = 0 fallback `:-`/
  défaut dev dans le fichier prod ; `config` échoue sans variables, passe
  avec des variables factices jetables (valeurs jamais consignées).
- Healthchecks : outil présent dans l'image, `start_period` + `timeout` +
  `retries` définis, `depends_on: service_healthy` sur les dépendances réelles.

## CI / déploiement progressif (GitHub Actions)

- Matrice par service (5 microservices) : tests + build d'image, `fail-fast: false`.
- Cache dépendances clé sur `hashFiles('**/composer.lock')` ; `cache-mode: read`
  sur les déclencheurs non fiables (anti cache-poisoning) ; actions épinglées par SHA.
- Environnements `staging` puis `production` : reviewers requis, branche `main`
  seule, secrets d'environnement accessibles après approbation uniquement.
- Images taguées par SHA de commit/digest (jamais `latest`) ;
  rollback = redéployer le digest précédent.

## Observabilité

- Logs structurés JSON corrélés (`trace_id`), jamais de secret/PIN/service key en clair.
- Métriques RED (rate/errors/duration) par service + alertes Prometheus sur les
  symptômes (`for:`, `severity`, annotation runbook) et métasurveillance (`up`).
- Préférer OpenTelemetry (Collector/OTLP) à du scraping ad hoc par vendor.

## IA sobre + OpenCode sûr

- Streaming SSE unidirectionnel (MDN `EventSource`), appel modèle côté serveur
  uniquement, clé jamais exposée au client.
- Garde-fous OWASP LLM01/06/10 : contenu externe = données non fiables (anti
  prompt-injection), outils au moindre privilège + validation humaine des actions
  sensibles (anti excessive agency), plafonds tokens/coût/temps + rate-limit
  (anti consommation illimitée). Modération d'entrée avant appel ; sortie en
  brouillon relue avant publication (la modération de sortie peut arriver en fin).
- OpenCode : ce skill vit dans `.opencode/skills/formation-deploiement/SKILL.md`
  (id = nom du dossier). MCP seulement si nécessaire : désactivé globalement,
  activé par agent, consentement avant tout outil sensible — jamais de secret,
  PIN, clé ni code sensible envoyé à un serveur MCP ou un plugin tiers non revu.
