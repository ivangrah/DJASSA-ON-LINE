# Arbitrage du chef de projet — Programme de formation des agents (2026-12-05)

> Décisions du chef de projet sur les propositions issues des rapports `audits/formation/<agent>-2026-12-05.md`.
> Aucune installation globale (MCP, plugin, dépendance, infrastructure) n'a été effectuée dans ce programme :
> seuls les ajouts bornés et vérifiés par chaque agent dans son propre périmètre sont conservés.

## Installations bornées conservées (vérifiées le 2026-12-05 par le chef)

- Section « Apprentissages (formation 2026-12-05) » dans les 7 agents spécialisés
  (backend, frontend-uiux, dba, reseau, cybersecurite, deploiement-cloud-ia, secretaire).
- 7 skills locaux : `formation-backend`, `formation-db`, `formation-deploiement`,
  `formation-docs`, `formation-frontend`, `formation-reseau`, `formation-securite`.
- 7 rapports dans `audits/formation/` + `audits/INDEX.md` (secretaire).

## Décisions par proposition

### Backend

| ID | Proposition | Décision | Motif |
|---|---|---|---|
| P1 | Laravel Boost (pilote escrow) | Différé — lot dédié | Dépendance/outillage externe à auditer (sécurité, licence, périmètre d'écriture) avant pilote. |
| P2 | Horizon + Redis (queues) | Différé — lot infra/code | Dépendance + changements d'infra ; coordination reseau/dba requise. |
| P3 | Outbox transactionnel | Différé — lot architecture | Changement majeur de fiabilité ; conception + tests de concurrence d'abord. |
| P4 | Sweeper réconciliation des reversements inconnus | Accepté en principe — lot suivant | Petit, borné, utile ; à implémenter et tester dans un lot backend dédié, pas dans ce programme. |

### DBA

| ID | Proposition | Décision | Motif |
|---|---|---|---|
| P1 | Squawk (lint migrations en CI) | Différé — lot CI | Outil externe à épingler et intégrer à la CI. |
| P2 | pgroll (pilote non financier) | Différé | Nouvel outil de migration ; pilote seulement après évaluation. |
| P3 | pg_stat_statements | Différé — lot ops | Extension PostgreSQL par base : config/redémarrage, fenêtre ops. |
| P4 | PITR / pgBackRest | Différé — lot infra majeur | Sauvegarde/restauration : chantier d'infrastructure séparé. |
| P5 | MCP PostgreSQL lecture seule (projet-local) | Rejeté pour l'instant | Identifiants base via un processus MCP tiers : risque non acceptable sans audit dédié (cf. cybersecurite P6). |

### Déploiement / cloud / IA

| ID | Proposition | Décision | Motif |
|---|---|---|---|
| P1 | php-fpm multi-stage par service | Différé — lot infra coordonné | Remplace `artisan serve` : coordination reseau + dba, tests de charge/smoke. |
| P2 | CI GitHub Actions complète | Différé — lot CI | Nécessite la configuration des secrets du dépôt par le propriétaire. |
| P3 | Prometheus/Alertmanager + OpenTelemetry | Différé — lot observabilité | Stack d'observabilité complète, hors programme de formation. |
| P4 | MCP/plugin OpenCode (dont Context7) | Différé | Voir décision transversale MCP ci-dessous. |
| P5 | IA SSE « brouillon uniquement » avec plafonds | Différé — lot produit cadré | Fonctionnalité produit : budget, plafonds et garde-fous à définir avant code. |

### Frontend UI/UX

| ID | Proposition | Décision | Motif |
|---|---|---|---|
| P1 | Vitest (tests unitaires) | Différé — lot tests | Nouvelle dépendance de test ; à introduire avec le lot P2/P3. |
| P2 | Playwright (E2E navigateur réel) | **Accepté — lot suivant prioritaire** | Comble le trou de validation navigateur réel signalé par l'agent ; installation et tests dans un lot dédié. |
| P3 | axe-core (a11y automatisée) | **Accepté — lot suivant, avec P2** | Complète P2 pour la conformité WCAG ; aucun coût d'infra. |
| P4 | Lighthouse / RUM | Différé | Après P2/P3 ; métriques seulement après mesure initiale. |
| P5 | Imports explicites avec extension (zéro dépendance) | Différé — lot dédié si choisi | Refactor large ; rentable seulement avec la couverture de tests de P1/P2. |

### Réseau / gateway

| ID | Proposition | Décision | Motif |
|---|---|---|---|
| P1 | Durcissement en-têtes / héritage `add_header`/`proxy_set_header` | **Accepté — lot suivant prioritaire** | Lot reseau dédié avec `nginx -t`, smoke gateway et revue du chef ; non appliqué dans ce programme. |
| P2 | Compression explicite (`gzip_proxied`, `gzip_types`) | Différé — avec P1 | Même lot gateway, à mesurer. |
| P3 | Timeouts / keepalive upstream / DNS | Différé — lot gateway | Réglages fins après mesure. |
| P4 | Observabilité gateway | Différé | Dépend du lot monitoring (déploiement P3). |
| P5 | Tests gateway automatisés (goss) | Différé | Outil externe à épingler ; après P1. |
| P6 | Brotli / HTTP2 / TLS | Différé — lot prod | Brotli absent de l'image nginx actuelle ; TLS = chantier production. |

### Cybersécurité

| ID | Proposition | Décision | Motif |
|---|---|---|---|
| P1 | Gitleaks pré-merge + scan d'historique | **Accepté — lot suivant prioritaire** | Version épinglée, allowlist fixtures, rotation immédiate si vrai secret trouvé. |
| P2 | 4 règles Semgrep locales (`security/semgrep/djassa-rules.yml`) | **Accepté — premier lot suivant** | Fichier local au dépôt, aucune nouvelle dépendance externe ; mode WARNING + triage avant ERROR ; couverture à tester. |
| P3 | CI job sécurité unique durci | Différé — lot CI | Dépend de déploiement P2. |
| P4 | SBOM + signature Sigstore/cosign | Différé | Disproportionné sans distribution d'images (avis de l'agent lui-même). |
| P5 | Processus secrets/rotation par service | **Accepté comme doctrine** | Déjà amorcé (`scripts/gen-env.sh`) ; application continue, pas d'installation. |
| P6 | MCP/outil externe : ne rien installer | **Accepté — règle du programme** | Toute future intégration MCP passera d'abord par l'évaluation OWASP MCP Security. |

### Secrétaire

| ID | Proposition | Décision | Motif |
|---|---|---|---|
| P1 | markdownlint-cli2 | Différé — lot outillage docs | Dépendance à épingler ; l'INDEX et la discipline manuelle couvrent l'immédiat. |
| P2 | git-cliff (changelog) | Différé | Outil externe ; utile seulement quand le flux de commits sera rodé. |
| P3 | MCP Context7 (documentation) | Différé | Voir décision transversale MCP ci-dessous. |

## Décision transversale MCP / plugins / dépendances

Context7 (secretaire P3, déploiement P4) est utile pour la documentation officielle, mais tout MCP
introduit un processus tiers avec accès réseau (et potentiellement des identifiants) dans OpenCode.
**Décision : aucun MCP, plugin ou dépendance globale installé dans ce programme.** Une installation
éventuelle passera par un lot dédié : audit cybersecurite (référentiel OWASP MCP Security), version
épinglée, périmètre projet-local, aucun secret injecté, et validation du chef de projet.

## Lots suivants recommandés (ordre)

1. **Cybersecurite P2** — règles Semgrep locales en WARNING + triage (zéro dépendance nouvelle).
2. **Cybersecurite P1** — Gitleaks épinglé en pré-merge CI, allowlist fixtures.
3. **Reseau P1 (+P2)** — en-têtes gateway, lot dédié revérifié (`nginx -t` + smoke).
4. **Frontend P2+P3** — Playwright + axe-core (validation navigateur réel et a11y).
5. **Backend P4** — sweeper de réconciliation des reversements inconnus.

Aucun commit, aucun push effectués pour ce programme à ce stade.
