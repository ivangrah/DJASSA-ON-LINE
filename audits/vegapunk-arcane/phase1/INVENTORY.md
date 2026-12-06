# INVENTORY — Phase 1 VEGAPUNK + ARCANE ENGINE

> **Nature :** audit intégral en lecture seule de l'environnement OpenCode (mission utilisateur du 2026-12-05).
> **Règle respectée :** aucun composant existant modifié ; ce rapport et ses 4 compagnons sont les seuls fichiers créés par la Phase 1.
> **Date :** 2026-12-05 — projet audité : Djassa Online (`/home/aizen/DJASSA ON LINE`).

## 1. Version et exécutable

| Élément | Valeur vérifiée |
|---|---|
| CLI OpenCode | `opencode v2.4.4` |
| Exécutable | `/home/aizen/.opencode/bin/opencode` (dans le PATH) |
| Documentation de référence | V2 sur opencode.ai (pages agents, permissions, config — consultées pendant les lots précédents) |

## 2. Configuration globale (`~/.config/opencode/`)

| Élément | État vérifié |
|---|---|
| `opencode.jsonc` | 217 o — `plugins: ["@tarquinen/opencode-dcp@3.2.1"]`, `skills: [chemin absolu Djassa .opencode/skills, chemin absolu Djassa skills/]` ; **aucune clé model/provider** |
| `package.json` (global) | dépendance `@opencode-ai/plugin 1.19.5` (SDK plugins) |
| `cli.json` | clés : animations, diffs, image_preview, permissions, scrollbar, session, sidebar, thinking, wrap |
| `dcp.jsonc` | présent (plugin dcp) |
| Dossiers | `agents/` (9 fichiers), `skills/` (14 dossiers), `agence-virtuelle/` (template du bridge), `backup-agence-20261205-031507/`, `backup-agence-20261205-032850/`, `node_modules/` |
| `commands/` | **absent** → aucune commande personnalisée globale |
| `plugins/` | **absent** → plugins uniquement déclarés en config |
| MCP | aucune clé `mcp` dans les configs vérifiées → **aucun MCP configuré** |

## 3. Configuration projet (`/home/aizen/DJASSA ON LINE/.opencode/`)

| Élément | État vérifié |
|---|---|
| `opencode.json(c)` projet | **absent** — toute la config vit en global + fichiers de définition |
| `agents/` | 9 fichiers (voir §4) |
| `skills/` | **242 entrées** (pack étendu : brainstorming, dispatching-parallel-agents, subagent-driven-development, verification-before-completion, etc.) |
| Fichiers racine `.opencode/` | `performance-cheatsheet.md`, `ui-cheatsheet.md` |
| `commands/` projet | **absent** → aucune commande personnalisée projet |
| `skills/` racine du dépôt | 4 skills métier Djassa : `laravel-microservices`, `postgres-integrity`, `react-ui-djassa`, `security-escrow-audit` |
| `.agents/skills/` | **168 skills** découverts (pack complémentaire de l'harness) |

Comptes de skills par emplacement : global 14 · projet `.opencode/skills` 242 · racine `skills/` 4 · `.agents/skills` 168.

## 4. Agents (projet, miroirs globaux)

Tous en mode `all` sauf le chef (`primary`), **10 actions de permission chacun** (Build : edit, shell, webfetch, websearch, subagent, skill — Plan : read, glob, grep, question), sections « Collaboration entre agents » et « Compétence Plan » présentes partout.

| Agent | Mode | Sections complémentaires |
|---|---|---|
| chef-de-projet | primary | — (coordinateur) |
| backend | all | Apprentissages (formation) |
| frontend-uiux | all | Apprentissages (formation) |
| dba | all | Apprentissages (formation) |
| reseau | all | Apprentissages (formation) |
| cybersecurite | all | Apprentissages (formation) |
| deploiement-cloud-ia | all | Apprentissages (formation) |
| secretaire | all | Apprentissages (formation) |
| testeur | all | créée après la formation (pas d'Apprentissages) |

Les 9 agents existent aussi en copie globale `~/.config/opencode/agents/` (installation du 2026-12-05, sauvegardes datées en cas de conflit).

Agents intégrés OpenCode : **Build** (primary, accès code large) et **Plan** (primary, exploration/planification sans édition des fichiers projet normaux).

## 5. Plugins, extensions, MCP, commandes

- **Plugins :** un seul, `@tarquinen/opencode-dcp@3.2.1`, déclaré dans la config globale ; SDK `@opencode-ai/plugin 1.19.5` présent en dépendance globale. Aucun dossier `plugins/` local.
- **MCP :** aucun serveur configuré (aucune clé `mcp` dans `opencode.jsonc` global ni config projet — inexistante).
- **Commandes personnalisées :** aucune (ni `~/.config/opencode/commands/`, ni `.opencode/commands/`, ni champ `command` dans la config globale vérifiée).
- **Ollama :** grep `ollama` sur les configs + `AGENTS.md` = **0 hit** → aucune intégration Ollama trouvée. Aucun modèle Ollama à préserver/modifier.

## 6. Modèles et providers

- Aucune clé `model`/`provider` dans `opencode.jsonc` ni `cli.json` (grep vérifié) : aucun modèle n'est épinglé dans les fichiers de configuration lus.
- État d'exécution observé : le modèle gratuit **par défaut** a atteint le quota `provider.free-limit` (HTTP 429) pendant les lots précédents ; le modèle `opencode/tinsel-alpha-free` fonctionne (utilisé par la session courante et par le repli automatique du bridge agence, `AGENCE_MODEL_FALLBACK`).
- **Non vérifié exhaustivement :** le magasin d'authentification providers et la résolution exacte du modèle par défaut n'ont pas été inspectés (aucun secret lu pendant cet audit). Aucune configuration fournisseur ne sera touchée sans autorisation (Phase 3+).

## 7. Mémoire et organisation des répertoires

| Mécanisme | Emplacement | Nature |
|---|---|---|
| Règles projet | `AGENTS.md` (7 règles, dont Glossaire interdimensionnel) | instructions permanentes lues par l'agent |
| Mémoire agents | `agent/` (context/, prompts/, system-rules.md) | contexte et prompts historiques |
| Audits | `audits/` (+ `INDEX.md`, rapports datés) | traces écrites vérifiables |
| Glossaire interdimensionnel | `glossaire-interdimensionnel/` (CLI `glossaire.py`, README, INTEGRATION-AGENTS.md, SEED-DJASSA.md, schema/, tests/) | mémoire structurée append-only par projet×domaine : `donnees/djassa-online/*.jsonl` = **16 entrées** (backend 3, dba 2, deploiement 1, docs 2, frontend 3, fullstack 1, reseau 1, securite 3) + `projet.json` ; index dérivé rebuildable, jamais source de vérité |
| Mémoire de session | sessions OpenCode (subagent avec `sessionID` réutilisable) | mémoire de travail éphémère |
| Bridge agence | jobs en RAM dans `agence-virtuelle/server.js` | état volatil, un seul job actif |

Recherches glossaire de la Phase 1 (avant audit) : `opencode agent` (docs), `orchestration subagent` (fullstack), `quota provider.free-limit` (securite) → **« Aucun résultat »** pour les trois (les 16 entrées existantes ne matchent pas ces requêtes).

## 8. Orchestration disponible

- **Agent principal + sous-agents** : `chef-de-projet` (primary) délègue via l'outil `subagent` aux agents spécialisés `mode: all` (sélectionnables manuellement et invocables en sous-agents) ; profondeur de délégation observée : 1 niveau (la plateforme refuse les chaînes plus profondes).
- **Parallélisme** : plusieurs sous-agents en parallèle sur périmètres disjoints, réutilisation de session par follow-up (`sessionID`).
- **Compétence Plan** : chaque agent embarque le mode exploration/planification en lecture seule avant édition (section dédiée), plus l'agent Plan intégré.
- **Bridge agence virtuelle** (`agence-virtuelle/`, port 5210, bind 127.0.0.1) : délègue une mission en lançant `opencode run --agent chef-de-projet --auto` (headless), convertit la sortie JSON en événements SSE affichés dans l'interface (bureaux + salle de réunion). Lanceur `agence` (`~/.opencode/bin/agence`) : auto-crée l'espace dans le projet courant depuis le template global.
- **Questions** : outil `question` disponible pour les points bloquants ; la méthode projet impose de décider seul le reste.

## 9. Ce qui n'a pas été vérifié (non vérifié)

- Magasin d'authentification des providers et liste complète des modèles disponibles (aucun secret lu ; seuls des identifiants publics de modèles ont été observés en exécution).
- Découverte effective des 168 skills `.agents/skills` par le CLI (inventaire de fichiers uniquement).
- Mécanisme de commandes personnalisées dans ce build précis (aucune commande n'existe pour en prouver le fonctionnement local ; la documentation V2 sera la référence en Phase 2, avec test isolé avant toute promesse).
- Aucun fichier existant n'a été modifié pendant cet audit ; les seuls fichiers créés sont les 5 rapports de `audits/vegapunk-arcane/phase1/`.
