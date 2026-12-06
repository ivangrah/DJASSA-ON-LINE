# Catalogue des agents — les 10 agents du projet

> Inventaire vérifié le 2026-12-05 sur `.opencode/agents/` (copies globales identiques dans `~/.config/opencode/agents/`). Tous les agents portent les mêmes permissions résumées au §2 ; seule la **description** et le **mode** changent d’un agent à l’autre.

## 1. Les 10 agents

| Agent | Mode | Rôle | Domaine |
|---|---|---|---|
| `chef-de-projet` | `primary` | Découpe une demande, dispatche aux agents spécialisés, vérifie chaque livraison avec des preuves fraîches et rend compte | Orchestration principale et arbitrage final |
| `stella` | `all` | Orchestration **complémentaire** des missions complexes multi-domaines : méthode V1→V6, satellites-alias, validation, capitalisation glossaire | Coordination avancée, sur invocation explicite seulement |
| `backend` | `all` | Développement backend Laravel des microservices (endpoints, policies, migrations, tests PHPUnit) | API et services métier |
| `frontend-uiux` | `all` | Frontend React/Vite et design UI/UX (charte `#780000`, Space Grotesk/DM Sans, GSAP sobre) | Web et écrans |
| `dba` | `all` | Administration PostgreSQL (schémas, migrations, index, intégrité, performances) | Données, une base par service |
| `reseau` | `all` | Réseau et gateway (nginx, routage, JWT `auth_request`, rate limiting, en-têtes) | Point d’entrée et contrats d’accès |
| `cybersecurite` | `all` | Sécurité du séquestre, PIN, webhooks, OWASP, secrets, revue défensive | Protection des flux sensibles |
| `deploiement-cloud-ia` | `all` | Déploiement, cloud et IA (CI/CD, Docker, monitoring, intégrations IA) | Exploitation et infrastructure |
| `secretaire` | `all` | Production documentaire : comptes rendus, PV, courriers, archivage, inventaires Git | Documentation et traçabilité |
| `testeur` | `all` | Tests et vérification (TDD, PHPUnit en conteneur, suites complètes, concurrence PostgreSQL, smoke/build avec preuves fraîches) | Preuves et non-régression |

**Mode `all`** : l’agent peut être l’agent principal d’une session ou être invoqué en `subagent` par le chef/STELLA. Seul `chef-de-projet` est `primary`. STELLA n’est jamais l’orchestrateur par défaut : elle intervient sur invocation explicite.

## 2. Permissions résumées (identiques pour les 10 agents)

Chaque fichier d’agent déclare **10 actions en `allow` sur `*`** — les 6 actions « Build » plus les 4 actions « Plan » :

| Famille | Actions |
|---|---|
| Build (exécution) | `edit`, `shell`, `webfetch`, `websearch`, `subagent`, `skill` |
| Plan (lecture) | `read`, `glob`, `grep`, `question` |

Conséquence assumée et documentée : les agents actuels ont une capacité d’action large (`allow` sur tout) ; la discipline de lecture seule quand elle est requise repose sur les instructions du corps de chaque agent (compétence Plan intégrée) et sur les règles de niveau N1/N2/N3 — pas sur un confinement technique des permissions. Le durcissement en règles `deny`/`ask` ciblées est **proposé mais non appliqué** (voir [SECURITY_MODEL.md](SECURITY_MODEL.md)).

## 3. Correspondance satellites → agents (pour STELLA)

| Satellite | Rôle pour STELLA | Agent(s) |
|---|---|---|
| SHAKA | Architecture / logique | `backend` + `chef-de-projet` |
| LILITH | Sécurité / risques | `cybersecurite` |
| EDISON | Innovation / recherche | `frontend-uiux` + `deploiement-cloud-ia` |
| PYTHAGORAS | Analyse / raisonnement | `dba` + `chef-de-projet` |
| ATLAS | Exécution | `backend` + `testeur` |
| YORK | Ressources / optimisation | `deploiement-cloud-ia` |

Règles de délégation communes : profondeur 1 (jamais de sous-agent de sous-agent), briefs autonomes complets (objectif, périmètre exact, fichiers, contraintes, preuves attendues, risques), sessions réutilisées en follow-up, périmètres qui se recoupent séquencés — jamais deux agents sur les mêmes fichiers en parallèle. Voir [VEGAPUNK_GUIDE.md](VEGAPUNK_GUIDE.md).
