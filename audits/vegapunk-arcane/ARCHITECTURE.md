# Architecture finale — VEGAPUNK + ARCANE ENGINE

> Vue d’ensemble des composants réellement installés au 2026-12-05. L’analyse préalable est conservée dans [`phase1/ARCHITECTURE_MAP.md`](phase1/ARCHITECTURE_MAP.md) ; ce document décrit l’état final additif : aucun composant existant n’a été remplacé.

## 1. Deux orchestrateurs, un seul arbitre

| Agent | Mode | Place |
|---|---|---|
| `chef-de-projet` | `primary` | **Orchestrateur principal.** Découpe les demandes, dispatche aux spécialistes, vérifie avec des preuves fraîches, arbitre les désaccords et rend compte. |
| `stella` | `all` | **Orchestrateur complémentaire**, invoqué explicitement par le chef ou l’utilisateur pour les missions complexes multi-domaines. Jamais agent par défaut, jamais substituée au chef : elle analyse, décompose (V1→V6), coordonne les satellites en profondeur 1, valide et rend compte au chef. |

Les autres agents intégrés d’OpenCode (`build`, `plan`) restent le socle : exécution et exploration/planification. Voir [AGENTS_CATALOG.md](AGENTS_CATALOG.md) pour les 10 agents du projet.

## 2. Satellites-alias → agents existants

Les six satellites VEGAPUNK sont des **alias de rôle**. Aucun agent satellite séparé n’a été créé : l’invocation passe par l’outil `subagent`, **profondeur 1** (aucun sous-agent de sous-agent).

| Satellite | Rôle | Agent(s) existant(s) |
|---|---|---|
| SHAKA | Architecture / logique | `backend` + `chef-de-projet` |
| LILITH | Sécurité / risques | `cybersecurite` |
| EDISON | Innovation / recherche | `frontend-uiux` + `deploiement-cloud-ia` |
| PYTHAGORAS | Analyse / raisonnement | `dba` + `chef-de-projet` |
| ATLAS | Exécution | `backend` + `testeur` |
| YORK | Ressources / optimisation | `deploiement-cloud-ia` |

## 3. Place des skills

| Emplacement | Contenu | Rôle |
|---|---|---|
| `~/.config/opencode/skills/` (global) | 29 skills : 14 initiaux, `vegapunk`, `punk-records`, 9 `arcane-*`, 4 `extension-*` | Capacités réutilisables tous projets ; voir [SKILLS_CATALOG.md](SKILLS_CATALOG.md) |
| `.opencode/skills/` (projet) | 242 entrées (pack étendu) | Connaissances procédurales chargées à la demande par description |
| `skills/` (racine du dépôt) | 4 skills métier Djassa | Savoir-faire spécifique au projet, prioritaire sur les génériques |
| `.agents/skills/` (projet) | 168 entrées (pack complémentaire) | Ressources supplémentaires découvertes par OpenCode |

Chargement : par nom exact via l’outil `skill` (l’ID est dérivé du chemin). Les skills globaux portent un préfixe de famille (`arcane-`, `extension-`, `formation-`) pour rester trouvables malgré le volume. Aucun skill « toujours actif » n’a été ajouté aux corps des agents existants.

## 4. Mémoire : glossaire et PUNK RECORDS

- **Glossaire interdimensionnel** (`glossaire-interdimensionnel/`) : source de vérité `donnees/<slug>/<domaine>.jsonl`, **append-only strict** ; `index.json` est un dérivé reconstruit, jamais une source.
- **Slug projet** (ex. `djassa-online`) : erreurs, décisions, fonctionnalités et connaissances du projet.
- **Slug global `vegapunk-arcane`** : uniquement les procédures communes des systèmes transverses (VEGAPUNK, ARCANE), jamais une règle métier de projet.
- **PUNK RECORDS** est la convention d’usage de ce glossaire (skill `punk-records`), pas une mémoire concurrente : chercher avant (`search`), capitaliser après (`add`), corriger par une entrée `correctif`. Le CLI refuse les motifs secrets à l’ajout.

Détail et commandes : [PUNK_RECORDS_GUIDE.md](PUNK_RECORDS_GUIDE.md).

## 5. Bridge de l’agence virtuelle

`agence-virtuelle/` (Node, sans dépendance déclarée dans le périmètre VEGAPUNK/ARCANE) fournit une interface locale — bureaux d’agents et salle de réunion — servie sur **http://127.0.0.1:5210**. Le bridge délègue au CLI OpenCode en mode headless (`opencode run`) et relaie les résultats en SSE. Il est **mono-instance** : un seul bridge tient le port ; un second lancement renvoie `EADDRINUSE`. En exécution headless, le quota du modèle gratuit (`provider.free-limit`, HTTP 429) déclenche un repli modèle unique (`AGENCE_MODEL_FALLBACK`, défaut `opencode/tinsel-alpha-free`).

## 6. Flux d’une mission (V1→V6)

```text
Demande du chef / de l’utilisateur
        │
        ▼
chef-de-projet (arbitre) ── invoque si besoin ──▶ STELLA (complémentaire)
        │                                              │
        │                                   V1 Discovery ──▶ note de périmètre
        │                                   V2 Intelligence ──▶ plan + preuves attendues
        │                                   V3 Experimentation ──▶ preuve à petit prix
        │                                   V4 Engineering ──▶ satellites-alias (profondeur 1)
        │                                   V5 Validation ──▶ tests rejoués, rapport
        │                                   V6 Capitalization ──▶ glossaire (add)
        ▼                                              │
   Revue des livraisons ◀────────────────────────────┘
        │
        ▼
Compte rendu au chef / à l’utilisateur (preuves citées, aucun secret)
```

Chaque phase produit un livrable vérifiable ; pour les petites tâches, V1 + V2 + V5 suffisent (plus V6 si une leçon durable en ressort).

## 7. Schéma texte des composants et dépendances

```text
Utilisateur
   │
   ├─ OpenCode interactif (CLI v2.4.4)
   │    ├─ chef-de-projet (primary) ──délègue (subagent, prof. 1)──▶ 8 spécialistes
   │    ├─ stella (all, complémentaire) ──satellites-alias──▶ backend, cybersecurite,
   │    │                                                     frontend-uiux, dba,
   │    │                                                     deploiement-cloud-ia, testeur
   │    └─ skills globaux (29) + skills projet (242 + 4 + 168), chargés par nom
   │
   ├─ Agence virtuelle : interface http://127.0.0.1:5210 ──▶ bridge ──▶ opencode run (headless)
   │         secrets/flags : AGENCE_* (voir INSTALLATION.md) ; repli modèle sur quota
   │
   └─ Mémoire
        ├─ glossaire append-only : slug projet · slug global vegapunk-arcane
        └─ audits datés (traçabilité documentaire, index audits/INDEX.md)

Dépendances dures : CLI OpenCode v2.4.4 · Node >= 18 (bridge) · Python 3 (glossaire)
Extensions différées : commandes slash (inexistantes) · MCP (aucun installé) ·
                       durcissement deny/ask des agents (proposition non appliquée)
```
