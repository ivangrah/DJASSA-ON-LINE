# ARCHITECTURE_MAP — Phase 1 VEGAPUNK + ARCANE ENGINE

> Carte de l'architecture agentique actuelle (lecture seule). VEGAPUNK et ARCANE ENGINE s'y insèrent en **extension additive** : aucun bloc ci-dessous n'est remplacé.

## 1. Vue d'ensemble

```
Utilisateur
    │
    ├─ OpenCode interactif (TUI/CLI v2.4.4)
    │     ├─ Agents intégrés : build (primary) · plan (primary, lecture/planification)
    │     └─ Agents du projet (mode all, sélectionnables + invocables en subagent)
    │           chef-de-projet (primary) ──délègue──▶ backend · frontend-uiux · dba
    │                                                  reseau · cybersecurite
    │                                                  deploiement-cloud-ia · secretaire · testeur
    │
    ├─ Agence virtuelle (agence-virtuelle/, 127.0.0.1:5210)
    │     UI (bureaux + salle de réunion) ◀──SSE── bridge ──spawn──▶ opencode run headless
    │                                                              (agent chef-de-projet, --auto)
    │
    └─ Config OpenCode
          ├─ Globale ~/.config/opencode/ : agents (9), skills (14), plugins (dcp),
          │    template agence, sauvegardes, cli.json, package.json (SDK plugin)
          ├─ Projet .opencode/ : agents (9), skills (242), cheatsheets
          └─ Dépôt : AGENTS.md · skills/ (4 métier) · .agents/skills (168) · agent/ · audits/
```

## 2. Couches et frontières

| Couche | Contenu | Rôle dans l'orchestration |
|---|---|---|
| **Agents intégrés** | build, plan | socle OpenCode : exécution (build) et exploration/planification (plan) |
| **Agents projet** | 9 agents (1 primary + 8 all) | spécialisation métier Djassa ; le chef délègue, les spécialistes produisent avec preuves |
| **Permissions V2** | 10 actions par agent (Build + Plan) en allow `*` | capacité d'action uniforme ; repli lecture seule via la compétence Plan intégrée au corps de chaque agent |
| **Skills** | 4 emplacements (global 14, projet 242, racine 4, .agents 168) | connaissances procédurales chargées à la demande par description |
| **Config** | globale uniquement (pas de `opencode.jsonc` projet) ; `skills:` globale pointe sur les dossiers Djassa en absolu | résolution de config ; point de vigilance n°1 du CONFLICT_REPORT |
| **Mémoire** | glossaire append-only (projet×domaine) · audits datés · agent/context · sessions | capitalisation des décisions, erreurs et fonctionnalités livrées, sans jamais mélanger les projets |
| **Agence virtuelle** | bridge Node zéro dépendance + UI vanilla | façade graphique : délègue au CLI headless, relaie le rendu en SSE sur la page du projet d'où part la délégation |
| **Plugins** | `@tarquinen/opencode-dcp` (config globale) | compression de contexte (dcp.jsonc associé) ; hors périmètre VEGAPUNK/ARCANE |

## 3. Points d'insertion envisagés (Phase 2/3, additif uniquement)

```
Utilisateur ──▶ chef-de-projet (existant, inchangé)
                    │  invoque en complément explicite
                    ▼
                 STELLA (nouveau, mode all) ── coordonne ──▶ satellites = rôles
                    │                                        mappés sur les 8 spécialistes
                    │                                        existants (aucun doublon créé)
                    ├─ ARCANE ENGINE : skills arcane-* (invocation, clone, grimoire,
                    │     alchemy, barrier, fusion, chronos, magic-analysis, ultimate)
                    └─ PUNK RECORDS : s'appuie sur le glossaire existant
                          ├─ mémoire globale : procédures communes des deux systèmes
                          └─ mémoire projet : slug du projet (inchangée, jamais mélangée)
```

- **STELLA** n'est ni primary par défaut ni remplaçant : agent `mode: all` complémentaire, invoqué par le chef ou par l'utilisateur (« demande à Stella »), avec la même grille de permissions que les autres agents.
- **Satellites** = alias de rôle documentés (pas de nouveaux fichiers agents en Phase 2) : SH AKA→backend (logique/architecture), LILITH→cybersecurite, EDISON→frontend-uiux + deploiement (innovation/recherche), PYTHAGORAS→dba + chef (analyse/raisonnement), ATLAS→backend/testeur en mode exécution, YORK→deploiement-cloud-ia (ressources/optimisation). Création d'agents dédiés uniquement si un manque réel est prouvé en test.
- **ARCANE** = skills (mécanisme natif), pas de nouveau runtime ; les « incantations » `/invoke`, `/ultimate` seront soit de vraies commandes personnalisées (si le mécanisme est vérifié dans ce build), soit des skills d'orchestration invoqués par l'agent — jamais documentées comme disponibles sans preuve.
- **PUNK RECORDS** = convention d'usage du glossaire existant + un guide ; aucune nouvelle base de mémoire concurrente.

## 4. Flux de délégation (existant, inchangé)

1. L'utilisateur (ou le bridge agence) énonce une mission → chef de projet.
2. Le chef planifie (compétence Plan intégrée à tous les agents), tranche seul les ambiguïtés non bloquantes.
3. Spécialistes dispatchés en parallèle sur périmètres disjoints ; chaque livraison est revue avec preuves fraîches par le chef.
4. Intégration, vérification complète, commits uniquement sur autorisation explicite, par lots.
5. Capitalisation : entrées glossaire (`add`) + audits datés.

VEGAPUNK s'insère aux étapes 2–3 comme couche de coordination optionnelle (STELLA + méthode V1→V6) et à l'étape 5 comme discipline de mémoire (PUNK RECORDS) ; ARCANE fournit les procédés spécialisés invocables aux étapes 2–4. Aucune étape existante n'est court-circuitée.
