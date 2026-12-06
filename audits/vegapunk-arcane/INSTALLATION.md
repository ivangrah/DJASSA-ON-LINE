# Installation et globalisation — VEGAPUNK + ARCANE

> Procédure d’installation des agents et skills dans la configuration OpenCode **globale**, pour les rendre disponibles dans tout projet. Aucune étape de ce document n’a été exécutée pour rédiger la documentation de la vague D : les éléments ci-dessous décrivent le mécanisme installé et vérifié lors des vagues précédentes.

## 1. Prérequis

| Prérequis | Version / état | Vérification |
|---|---|---|
| CLI OpenCode | **v2.4.4** (vérifiée lors de l’inventaire Phase 1, exécutable dans le PATH) | `opencode --version` |
| Node.js (bridge agence virtuelle) | **>= 18** | `node --version` |
| Python 3 (glossaire) | Présent requis pour `glossaire.py` | `python3 --version` |

Aucun MCP n’est installé ; aucun plugin nouveau n’est requis par VEGAPUNK/ARCANE. Toute installation de MCP, plugin ou dépendance relève du niveau 3 (autorisation explicite, évaluation de sécurité préalable).

## 2. Copie vers l’espace global

Les agents du projet vivent dans `.opencode/agents/` et leurs copies globales dans `~/.config/opencode/agents/` ; les skills globaux vivent dans `~/.config/opencode/skills/<id>/SKILL.md`. La copie se fait par le mécanisme dédié du bridge :

- **Script :** `agence-virtuelle/install-global.sh` — il copie les agents et skills vers `~/.config/opencode/agents/` et `~/.config/opencode/skills/`, avec des **sauvegardes datées** des copies globales antérieures (les dossiers `backup-agence-<date>-<heure>/` observés dans la config globale en témoignent), installe le **gabarit** du bridge et le **lanceur** `~/.opencode/bin/agence`.
- **Règle d’édition :** éditer la copie **projet**, puis relancer `install-global.sh` pour resynchroniser le global. Ne jamais éditer seulement le global : sinon deux vérités coexistent (risque C5 du rapport de conflits).

```bash
# Depuis la racine du dépôt (exemple de procédure, à relancer après édition projet)
agence-virtuelle/install-global.sh
opencode mcp list   # contrôle : aucun MCP n'est requis ni installé par cette procédure
```

## 3. Premier lancement dans un projet : création automatique de l’espace

```bash
cd <projet-cible>
agence
```

Au premier lancement dans un projet, l’espace de l’agence virtuelle est **créé automatiquement pour ce projet** (copie du gabarit), puis le bridge démarre et l’interface est servie sur **http://127.0.0.1:5210**. Le bridge est mono-instance : si une instance tourne déjà sur le port 5210, le lancement suivant renvoie `EADDRINUSE` — comportement attendu, déjà observé hostilement en test (voir [TEST_REPORT.md](TEST_REPORT.md)).

## 4. Variables d’environnement du bridge

| Variable | Rôle |
|---|---|
| `AGENCE_CWD` | Répertoire de projet dans lequel le bridge lance ses commandes |
| `AGENCE_AGENT` | Agent OpenCode sollicité en headless |
| `AGENCE_MODEL` | Modèle principal demandé |
| `AGENCE_MODEL_FALLBACK` | Modèle de repli en cas de quota ; défaut `opencode/tinsel-alpha-free` |
| `AGENCE_DRY_RUN` | Mode simulation sans exécution réelle du job |
| `AGENCE_OPENCODE_BIN` | Chemin explicite du binaire OpenCode (sinon résolution via le PATH) |

Ne jamais inscrire de secret dans ces variables ni dans un fichier de configuration du dépôt : ce sont des paramètres de lancement, pas des coffres.

## 5. Usage dans un projet neuf, étape par étape

1. Installer les prérequis du §1 sur la machine.
2. Copier le dépôt (ou au minimum les agents, skills et `agence-virtuelle/`) ou cloner le projet cible.
3. Lancer `agence-virtuelle/install-global.sh` depuis le dépôt source pour peupler `~/.config/opencode/agents/` et `~/.config/opencode/skills/` et installer le lanceur `~/.opencode/bin/agence`.
4. Ouvrir le projet neuf avec OpenCode : un projet sans `.opencode` local résout les agents globaux (cas prouvé par le test STELLA en projet temporaire neuf, voir [TEST_REPORT.md](TEST_REPORT.md)).
5. Si l’interface graphique est souhaitée : `cd <projet-neuf> && agence`, puis ouvrir http://127.0.0.1:5210. Au premier lancement, l’espace du projet est créé automatiquement.
6. Vérifier la détection des skills par leur nom (ex. charger `vegapunk` ou `arcane-magic-analysis` via l’outil `skill`) et lancer `python3 glossaire-interdimensionnel/glossaire.py verify` dans le projet pour la mémoire.

## 6. Note honnête : chemins de skills absolus de la config globale actuelle

La configuration globale actuelle de cette machine déclare des chemins de skills **absolus pointant sur ce dépôt** (`.opencode/skills` et `skills/` de Djassa Online), hérités de l’installation initiale. Conséquence : sur une autre machine, ces chemins seraient morts, et la « globalité » actuelle dépend de ce checkout précis. Le nettoyage de ces chemins **n’a pas été fait** : modifier `~/.config/opencode/opencode.jsonc` est une modification de configuration existante, donc une action de **niveau 3** — autorisation explicite requise, lot séparé. Les skills VEGAPUNK/ARCANE, eux, vivent dans le dossier global `~/.config/opencode/skills/` et ne dépendent pas de ces chemins absolus.
