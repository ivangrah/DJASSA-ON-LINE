# COMPATIBILITY_REPORT — Phase 1 VEGAPUNK + ARCANE ENGINE

> Compatibilité des deux systèmes demandés avec les mécanismes réellement présents dans OpenCode v2.4.4 (vérifié par inventaire + documentation V2). Aucune commande n'est déclarée opérationnelle sans preuve locale.

## 1. Mécanismes natifs disponibles (vérifiés)

| Mécanisme | État dans cet environnement | Utilisable par |
|---|---|---|
| Agents personnalisés (`.opencode/agents/*.md`, global `~/.config/opencode/agents/`) | **Présent et prouvé** — 9 agents projet + copies globales, modes primary/all | STELLA (nouveau fichier additif) |
| Permissions V2 déclaratives (règles ordonnées action/resource/effect ; dernières gagnantes) | **Présent et prouvé** — 10 actions par agent | ARCANE Barrier (règles `deny` ciblées possibles, Phase 2 sur autorisation) |
| Skills (`SKILL.md` dans les dossiers skills globaux/projet) | **Présent et prouvé** — 428 skills inventoriés tous emplacements confondus, découverte par description | ARCANE ENGINE entier (skills `arcane-*`) |
| Sous-agents + sessions réutilisables (`subagent`, sessionID) | **Présent et prouvé** — orchestration chef→spécialistes en production | Clone (parallèle à périmètres disjoints), Ultimate |
| Mode Plan intégré + compétence Plan par agent | **Présent et prouvé** | V1 Discovery / V2 Intelligence de la méthode VEGAPUNK |
| Recherche web (websearch/webfetch) | **Présent et prouvé** (doc officielle consultée, sources citées) | EDISON (recherche/innovation), V2 Intelligence |
| Plugins (`plugins:` en config + SDK `@opencode-ai/plugin`) | **Présent** — 1 plugin actif (dcp), aucun dossier plugins local | Non requis pour VEGAPUNK/ARCANE v1 ; tout nouveau plugin = installation (Niveau 3, autorisation) |
| MCP | **Absent** — aucun serveur configuré | Différé : tout MCP futur exige évaluation de sécurité préalable (revue cybersecurite) |
| Ollama / modèles locaux | **Absent** — aucun hit de configuration | Sans objet : rien à préserver ni à modifier de ce côté |
| Mémoire structurée | **Présente** — glossaire interdimensionnel append-only (projet×domaine), audits, agent/context | PUNK RECORDS (réutilisation directe, voir §2) |

## 2. Correspondances concept → mécanisme

| Concept demandé | Mécanisme retenu | Nouveaux fichiers en Phase 2/3 |
|---|---|---|
| STELLA orchestrateur central complémentaire | Agent `mode: all` (fichier dédié projet + copie globale), jamais primary par défaut | 1 fichier agent + copie globale |
| SHAKA / LILITH / EDISON / PYTHAGORAS / ATLAS / YORK | Rôles-alias mappés sur les 8 spécialistes existants (documentés) — pas de nouveaux agents tant qu'aucun manque n'est prouvé | Guide VEGAPUNK uniquement |
| PUNK RECORDS | Glossaire existant : mémoire projet = slug du projet ; mémoire globale = procédures communes des deux systèmes (slug dédié ou skills-guides globaux) ; jamais de secrets (le CLI refuse déjà les motifs secret/PIN) | Convention documentée + entrées glossaire |
| Méthode V1→V6 | Sections dans le corps de STELLA + skills d'étape si utile ; vérification = preuves fraîches (tests/builds) | Corps d'agent + éventuels skills |
| Invocation `/invoke …`, Ultimate `/ultimate …` | **À vérifier en Phase 2** : mécanisme de commandes personnalisées (config `command` / dossier `commands/`) documenté en V2 mais **aucune commande n'existe localement pour le prouver**. Repli compatible si non supporté dans ce build : skills `arcane-invocation` / `arcane-ultimate` exécutés par STELLA/le chef, jamais présentés comme des commandes slash fonctionnelles sans test | Doc officielle relue + test isolé, sinon skills |
| Clone | Sous-agents parallèles à périmètres disjoints (déjà la méthode projet) | Skill `arcane-clone` |
| Grimoire | Skills de connaissances modulaires (un par domaine, chargés par description) | Skills `arcane-grimoire-*` |
| Alchemy | Skills procéduraux (refactoring/migration avec tests de préservation) | Skill `arcane-alchemy` |
| Barrier | Règles de permissions V2 deny sur ressources sensibles + règles dans les skills ; un durcissement des agents existants = modification = autorisation requise | Skill + proposition de règles (Phase 2) |
| Fusion | Revue chef de projet des livraisons avant adoption (déjà la pratique) | Skill `arcane-fusion` |
| Chronos | Procédures Git (stash/commit/worktree) documentées ; jamais de reset destructif automatique | Skill `arcane-chronos` |
| Magic Analysis | Skills d'audit + agents existants (cybersecurite, dba, testeur) | Skill `arcane-magic-analysis` |

## 3. Non-compatibilités et limites connues

- **Commandes slash `/invoke`, `/ultimate` : non prouvées** dans ce build (aucune commande personnalisée existante). Elles ne seront documentées comme opérationnelles qu'après vérification dans un projet temporaire (Phase 2, sans toucher aux projets existants).
- **Un seul job actif** côté bridge agence et état en mémoire volatile : l'orchestration « Ultimate » via le bridge hérite de cette limite (documentée, pas un conflit).
- **Quota du modèle gratuit par défaut** (`provider.free-limit` observé) : tout lancement headless massif (Ultimate) doit prévoir le repli modèle (`AGENCE_MODEL*` côté bridge ; `--model` explicite côté CLI) — jamais présenté comme une exécution garantie.
- **Profondeur de délégation = 1** observée sur la plateforme : les chaînes STELLA→spécialiste→sous-sous-agent ne sont pas possibles en subagent imbriqué ; la coordination reste plate via le chef/STELLA.
- **242 + 168 skills** déjà découverts : l'espace des descriptions est saturé ; les skills ARCANE devront porter des descriptions déclencheuses précises et un préfixe de nommage (`arcane-`) pour rester trouvables sans ambiguïté.

## 4. Verdict de compatibilité

**Compatible en extension additive.** Tous les concepts VEGAPUNK/ARCANE se rattachent à des mécanismes natifs présents et prouvés (agents, permissions, skills, sous-agents, mémoire glossaire), à l'exception des commandes slash (à vérifier ou remplacer par des skills) et des durcissements de permissions (autorisation requise). Aucune modification d'un composant existant n'est nécessaire pour la Phase 2 minimale décrite dans IMPLEMENTATION_PLAN.md.
