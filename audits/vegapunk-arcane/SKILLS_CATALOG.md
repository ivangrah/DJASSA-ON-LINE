# Catalogue des skills — globaux et projet

> Inventaire vérifié le 2026-12-05 par listage réel des dossiers. Les usages en une ligne résument la description portée par le frontmatter de chaque skill global ; pour les emplacements projet, seuls les volumes et les familles sont décrits (pas de liste exhaustive des 414 entrées).

## 1. Skills globaux : 29 entrées (`~/.config/opencode/skills/`)

### 1.1 Les 14 initiaux

| Skill | Usage en une ligne |
|---|---|
| `formation-backend` | Checklist préventive backend Djassa (Laravel, PostgreSQL, Redis, microservices) avant tout lot touchant argent, webhooks, jobs ou appels inter-services |
| `formation-db` | Checklist DBA pour migrations PostgreSQL 16 sûres (ordre lexicographique, `lock_timeout`, `NOT VALID`/`CONCURRENTLY`, expand/contract, PITR) |
| `formation-deploiement` | Checklist pré-production (images multi-stage, secrets requis sans défaut, healthchecks, CI, observabilité) avant livrable déploiement |
| `formation-docs` | Discipline documentaire du secrétaire : inventaires Git datés avant commit, index des audits, doublons, naming, ADR/changelog, Markdown propre |
| `formation-frontend` | Checklist pré-livraison frontend Djassa (charte `#780000`, WCAG 2.2, cibles 44 px) avant tout changement `frontend/web` |
| `formation-reseau` | Checklist préventive gateway nginx (auth_request JWT, `X-User-Id`/`X-User-Role`, rate limiting, séparation interne/public) |
| `formation-securite` | Audit défensif pré-commit en lecture seule (secrets masqués, PIN/OTP fail-closed, ordre de vérification webhook HMAC/idempotence) — nom d’affichage « Formation Sécurité » |
| `frontend-designer` | Génération d’interfaces modernes (Tailwind, mobile-first, accessibilité, micro-interactions) — en-tête lu sans frontmatter `name`/`description` en tête de fichier |
| `hyperframes` | Rendre, éditer et animer des vidéos HyperFrames (HTML→vidéo) : contrat de rendu, boucle de fabrication, titres, captions, overlays |
| `hyperframes-cli` | CLI HyperFrames : scaffold, vérification d’images, timelines, preview, rendu, partage et historique de projet |
| `hyperframes-registry` | Registre d’environ 450 blocs/composants HyperFrames prêts à installer comme sources éditables |
| `media-use` | Obtenir ou fabriquer les médias d’une vidéo HyperFrames (musique, sons, images, voix, avatar) et mixer l’audio |
| `reverse-any-video` | Reconstruire une vidéo existante (motion graphics, talking heads, live action, IA) comme projet HyperFrames éditable |
| `style-sampling` | Produire un épisode dans un style vidéo éprouvé (collage, finance, 3D brand, documentaire) à partir d’un sujet |

### 1.2 VEGAPUNK et PUNK RECORDS

| Skill | Usage en une ligne |
|---|---|
| `vegapunk` | Orchestration complémentaire STELLA : missions complexes en phases V1→V6, satellites-alias en profondeur 1, capitalisation glossaire |
| `punk-records` | Convention d’usage du glossaire interdimensionnel append-only : chercher avant, ajouter après, jamais de secret ni de mélange inter-projets |

### 1.3 Les 9 `arcane-*` (ARCANE ENGINE)

| Skill | Usage en une ligne |
|---|---|
| `arcane-invocation` | Invoquer un spécialiste par profil via `subagent` (aucune commande `/invoke` dans cette installation) |
| `arcane-clone` | Exécution parallèle multi-agents à périmètres disjoints, profondeur 1 |
| `arcane-grimoire` | Index de connaissances : choisir et charger le bon skill existant, en ensemble minimal, sans copier son contenu |
| `arcane-alchemy` | Refactoring/migration de code préservant fonctionnalités et contrats : baseline de tests avant, petits lots réversibles |
| `arcane-barrier` | Barrière procédurale pour protéger les fichiers sensibles avant modification de config ou code critique |
| `arcane-fusion` | Consolider des livraisons multi-agents avec re-vérification fraîche avant adoption (aucune adoption aveugle) |
| `arcane-chronos` | Restauration prudente via Git (worktree, stash nommé, patchs) — jamais de reset destructif automatique |
| `arcane-magic-analysis` | Audit complet en lecture seule N1 sur 7 dimensions, preuves `fichier:ligne`, rapport classé par gravité |
| `arcane-ultimate` | Orchestration sélective bout-en-bout d’une mission complexe, étapes nécessaires uniquement (aucune commande `/ultimate`) |

Détail des 9 magies : [ARCANE_ENGINE_GUIDE.md](ARCANE_ENGINE_GUIDE.md).

### 1.4 Les 4 `extension-*`

| Skill | Usage en une ligne |
|---|---|
| `extension-forge` | Procédure guidée pour créer un skill OpenCode nouveau et détectable, avec audit de doublon préalable |
| `extension-hunter` | Gouvernance de l’activation conditionnelle : prérequis et preuves avant le chargement d’une compétence |
| `extension-quest` | Gérer une mission dans le temps : fiche datée, jalons, statut sur preuve, clôture vérifiée et archivage |
| `extension-raphael` | Aide à la décision sur preuves : options comparées avec critères pondérés, recommandation argumentée (recommande, ne tranche jamais seul un N3) |

## 2. Emplacements de skills projet (volumes, sans liste exhaustive)

| Emplacement | Volume vérifié | Familles / rôle |
|---|---:|---|
| `.opencode/skills/` | 242 entrées | Pack projet étendu : processus de travail des agents (brainstorming, planification, dispatch parallèle, développement piloté par les tests, vérification avant livraison), développement par stack, design/animation/vidéo, qualité et documentation. Liste volontairement non exhaustive |
| `skills/` (racine du dépôt) | 4 skills métier | `laravel-microservices`, `postgres-integrity`, `react-ui-djassa`, `security-escrow-audit` — le savoir-faire spécifique Djassa, prioritaire sur les génériques |
| `.agents/skills/` | 168 entrées | Pack complémentaire découvert par OpenCode au niveau projet ; mêmes grandes familles que le pack projet, sans liste nominative ici |

**Total projet :** 242 + 4 + 168 = 414 entrées, auxquelles s’ajoutent les 29 skills globaux. Règle de choix : les skills propres au projet (commencant par `skills/` racine) passent avant les génériques ; les préfixes `arcane-`, `extension-`, `formation-` et `vegapunk` identifient les familles transverses dans l’espace global saturé.

## 3. Limite de ce catalogue

Les usages en une ligne des 29 skills globaux sont vérifiés par lecture des frontmatters au 2026-12-05. Les 414 entrées projet ne sont pas listées une par une : pour trouver le bon skill projet, utiliser la découverte OpenCode (par description) ou un listage direct du dossier concerné au moment de la tâche.
