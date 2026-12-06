# IMPLEMENTATION_PLAN — Phase 1 VEGAPUNK + ARCANE ENGINE

> Plan d'extension **additive uniquement**, présenté pour validation. Aucune création des Phases 2/3 avant ton feu vert explicite.
> **Interdit pendant tout le plan :** supprimer/remplacer un agent ou skill existant ; modifier une instruction existante sans autorisation ; remplacer un fichier de configuration ; toucher aux modèles/Ollama ; modifier un projet existant ou son architecture frontend/backend ; réinitialiser un environnement ; supprimer une extension ; créer un système concurrent.

## 1. Phases et livrables

### Phase 2 — VEGAPUNK SYSTEM (après ta validation D1)

Nouveaux fichiers uniquement :

| Fichier | Contenu |
|---|---|
| `.opencode/agents/stella.md` (+ copie globale `~/.config/opencode/agents/stella.md`) | Orchestrateur complémentaire `mode: all`, mêmes 10 permissions que les autres agents ; corps : rôle (coordonne sans remplacer le chef), méthode V1→V6, règles mémoire PUNK RECORDS, délégation aux satellites via `subagent` |
| `audits/vegapunk-arcane/VEGAPUNK_GUIDE.md` | Rôles satellites mappés sur les agents existants : **SHAKA**→backend (logique/architecture) · **LILITH**→cybersecurite (sécurité/risques) · **EDISON**→frontend-uiux + deploiement (innovation/recherche) · **PYTHAGORAS**→dba + chef (analyse/raisonnement) · **ATLAS**→backend/testeur en exécution (mise en œuvre) · **YORK**→deploiement-cloud-ia (ressources/optimisation) |
| Convention PUNK RECORDS (dans le guide + corps de STELLA) | Mémoire projet = glossaire existant (slug du projet) ; mémoire globale = procédures communes des deux systèmes dans un slug glossaire dédié/versionné ; jamais de secret/PIN/donnée client ; jamais d'entrée dans le mauvais projet ; correction = entrée `correctif` (append-only) |

Aucun des 6 satellites n'est créé comme agent séparé en Phase 2. Si un test (Phase 6) prouve un manque réel, la création d'un agent dédié fera l'objet d'une proposition séparée.

**Tests Phase 2 (projet temporaire `/tmp/opencode/projet-test-vegapunk`, aucun projet existant touché) :** STELLA sélectionnable et résoluble en subagent ; une mission minimale dispatchée par STELLA à un satellite-alias avec preuves ; entrée glossaire globale écrite puis relue dans le bon slug, absence dans le slug projet (et inversement).

### Phase 3 — ARCANE ENGINE (après tests Phase 2)

Skills natifs, préfixe `arcane-`, chacun avec : nom, catégorie, description déclencheuse, conditions d'activation, paramètres, prérequis, actions autorisées, restrictions, résultat attendu, méthode de vérification, gestion des erreurs. Emplacement : `~/.config/opencode/skills/arcane-*/SKILL.md` (global, tous projets) — copie projet uniquement sur demande.

| Skill | Magie | Mécanisme réel sous-jacent |
|---|---|---|
| `arcane-invocation` | Invocation | Profil d'incantation (architect/security/debugger/full-audit) exécuté par l'agent compétent via subagent ; **commande slash seulement si vérifiée** (D2) |
| `arcane-clone` | Clone | Dispatch parallèle à périmètres disjoints + relecture croisée des contradictions |
| `arcane-grimoire` | Grimoire | Index de connaissances modulaires (Laravel, React, Flutter, MySQL/PostgreSQL, API, Security, DevOps) pointant vers les skills officiels/projet existants — jamais de copie concurrente du savoir |
| `arcane-alchemy` | Alchemy | Procédure refactoring/migration avec tests de préservation avant/après |
| `arcane-barrier` | Barrier | Règles procédurales + proposition de règles de permissions deny (application = autorisation D3) |
| `arcane-fusion` | Fusion | Revue chef des livraisons multiples avant adoption (aucune adoption aveugle) |
| `arcane-chronos` | Chronos | Restauration via Git (worktree/stash/commit) — reset destructif et écrasement interdits par construction |
| `arcane-magic-analysis` | Magic Analysis | Rapport architecture/sécurité/performance/qualité/tests/dépendances/maintenabilité via les agents existants |
| `arcane-ultimate` | Ultimate | Orchestration sélective : compétences nécessaires uniquement, ordre Shaka→Edison→Stella→Atlas→Pythagoras→Lilith→York→validation, repli modèle explicite en headless |

### Phase 4 — Réutilisabilité globale

- Skills ARCANE + agent STELLA installés via le mécanisme global existant (`install-global.sh` étendu par ajouts, sauvegardes datées conservées).
- Aucune modification de `~/.config/opencode/opencode.jsonc` en Phase 2/3 (les chemins de skills absolus D4 restent en l'état).
- Critère : un projet neuf reçoit STELLA + les skills ARCANE sans copier de dossier projet (config globale seule), prouvé dans le projet temporaire de test.

### Phase 5 — Modèle de sécurité (documenté, pas appliqué de force)

Rappel acté dans les guides : Niveau 1 lecture libre ; Niveau 2 modifications contrôlées (nouveaux fichiers, modifications autorisées, refactoring, tests) ; Niveau 3 autorisation explicite (suppression, remplacement de configuration, migration destructive, changement d'architecture ou de paramètres globaux existants, installation/suppression de dépendances). Une incantation ne vaut jamais autorisation générale.

### Phase 6 — Tests et validation (isolés)

Scénarios en projet temporaire uniquement : préservation des composants existants (diff des fichiers agents/skills avant/après = uniquement des ajouts), détection des skills `arcane-*`, commandes documentées réellement fonctionnelles (ou repli skills assumé), séparation mémoire inter-projets (recherches croisées vides), communication STELLA↔satellites, barrières procédurales, réutilisation multi-projets sans modification de chaque projet.

### Phase 7 — Suggestions (proposition seule, rien d'implémenté)

Hunter/Nen, Raphael/Great Sage, Bankai, Seal, Domain, Evolution, Quest, Forge : pour chacun — utilité réelle, fonctionnement proposé sur les mécanismes natifs, interactions VEGAPUNK/ARCANE, difficulté, risques, intérêt. Aucune implémentation sans ton accord explicite ultérieur.

## 2. Fichiers créés (prévus) vs fichiers jamais modifiés

**Créés :** `.opencode/agents/stella.md` (+ copie globale), skills `arcane-*` globaux, guides sous `audits/vegapunk-arcane/` (VEGAPUNK_GUIDE, ARCANE_ENGINE_GUIDE, SECURITY_MODEL, INSTALLATION, SKILLS_CATALOG, AGENTS_CATALOG, TEST_REPORT, CHANGELOG, README d'assemblage), entrées glossaire `add`.

**Jamais modifiés sans autorisation séparée :** les 9 agents existants et leurs copies globales, les skills existants, `~/.config/opencode/opencode.jsonc` (dont les chemins de skills absolus, D4), `cli.json`, le plugin dcp, les modèles/providers, Ollama (absent), les projets existants et leurs architectures.

## 3. Autorisations demandées par ce plan

| ID | Décision | Recommandation du chef |
|---|---|---|
| D1 | STELLA en agent complémentaire `mode: all` + satellites-alias (pas 6 nouveaux agents) | **Valider** |
| D2 | Vérifier les commandes personnalisées en projet temporaire ; repli skills si non supporté | **Valider** |
| D3 | Phase 2 : proposer les règles Barrier ; application aux agents existants seulement sur autorisation ultérieure | **Valider la proposition, différer l'application** |
| D4 | Nettoyage des chemins de skills globaux absolus | **Différer** (lot config dédié) |
| D5 | Toute installation MCP/plugin/dépendance (incl. Context7 déjà différé) | **Différer** — évaluation sécurité préalable requise |

## 4. Ordre d'exécution après validation

1. Phase 2 (STELLA + guide + convention mémoire) → tests isolés.
2. Phase 3 (skills ARCANE) → tests isolés.
3. Documentation finale (README, ARCHITECTURE, INSTALLATION, guides, catalogues, SECURITY_MODEL, TEST_REPORT, CHANGELOG) + entrées glossaire de capitalisation.
4. Phase 7 : propositions présentées, rien d'implémenté.

**Arrêt actuel :** fin de Phase 1. En attente de ta validation (D1–D5) avant toute création des Phases 2/3.
