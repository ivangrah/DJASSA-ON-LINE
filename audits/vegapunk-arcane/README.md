# VEGAPUNK + ARCANE ENGINE — vue d’ensemble

> Documentation des systèmes d’orchestration et de capacités agentiques installés pour Djassa Online et réutilisables dans d’autres projets OpenCode. Date de cette documentation : 2026-12-05. Les rapports d’analyse de la Phase 1 sont conservés intacts dans [`phase1/`](phase1/INVENTORY.md).

## Ce que sont ces systèmes

- **VEGAPUNK — le cerveau organisationnel.** Un agent complémentaire, **STELLA** (`mode: all`, jamais orchestrateur principal), qui structure les missions complexes multi-domaines en six phases vérifiables **V1→V6** (Discovery, Intelligence, Experimentation, Engineering, Validation, Capitalization). Le `chef-de-projet` reste l’orchestrateur principal et l’arbitre final. STELLA mobilise six **satellites-alias** — des rôles, pas de nouveaux agents — qui renvoient vers les spécialistes existants, en profondeur de délégation 1. Le skill global `vegapunk` porte la méthode ; la convention `punk-records` porte la mémoire.
- **ARCANE ENGINE — les capacités procédurales.** Neuf skills globaux préfixés `arcane-*` (Invocation, Clone, Grimoire, Alchemy, Barrier, Fusion, Chronos, Magic Analysis, Ultimate), chargés à la demande par leur nom exact via l’outil `skill`. Ce sont des procédures décrites en Markdown, pas des commandes slash : il n’existe **aucune commande `/invoke` ni `/ultimate`** dans cette installation.
- **Extensions (vague C).** Quatre skills globaux `extension-*` : FORGE (créer un skill), HUNTER (gouverner l’activation des compétences), QUEST (gérer une mission dans le temps), RAPHAEL (aider à décider sur preuves). BANKAI, SEAL, DOMAIN et EVOLUTION sont **différés, non implémentés** — voir le guide des extensions.

## État réel : opérationnel/testé ou différé

| Composant | État | Preuve ou limite |
|---|---|---|
| STELLA + satellites-alias | Opérationnel et testé | Agent présent en copies projet et globale ; test en projet temporaire neuf sans `.opencode` local : réponse OK, `AGENCE_STATUT:termine`, exit 0 — voir [TEST_REPORT.md](TEST_REPORT.md) |
| Méthode V1→V6 | Opérationnelle | Portée par le skill `vegapunk` et le corps de STELLA ; harnais statiques : phase vegapunk 108 PASS, phase all 243 PASS exit 0 |
| PUNK RECORDS / glossaire | Opérationnel | Append-only, refus des motifs secrets par le CLI ; `verify` vert lors des ajouts de la vague D |
| 9 skills `arcane-*` | Créés et détectés | Présents dans `~/.config/opencode/skills/` ; usage = chargement par nom via l’outil `skill` |
| 4 skills `extension-*` | Créés et détectés | FORGE, HUNTER, QUEST, RAPHAEL détectés par OpenCode (constat de la vague C) |
| Bridge agence virtuelle | Opérationnel, mono-instance | Mission réelle minimale via l’API terminée (`exitCode 0`) ; un second bridge sur le même port renvoie `EADDRINUSE`, comportement attendu |
| Commandes slash `/invoke`, `/ultimate` | **Inexistantes** | Aucune commande personnalisée dans cette installation ; ne jamais les documenter comme fonctionnelles |
| Durcissement Barrier (deny/ask sur agents) | **Différé, non appliqué** | Proposition seulement ; application = autorisation séparée (voir [SECURITY_MODEL.md](SECURITY_MODEL.md)) |
| MCP | **Aucun installé** | Toute installation MCP/plugin = niveau 3, évaluation de sécurité préalable |
| Nettoyage des chemins de skills absolus globaux | **Non fait** | La config globale actuelle pointe sur ce dépôt ; modification de config = autorisation requise |

## Démarrage rapide

Dans le projet de votre choix, depuis sa racine :

```bash
# Lanceur installé par agence-virtuelle/install-global.sh (voir INSTALLATION.md)
agence
```

Au premier lancement dans un projet, l’espace de l’agence virtuelle est créé automatiquement pour ce projet (copie du gabarit), puis le pont démarre. L’interface locale s’ouvre à l’adresse **http://127.0.0.1:5210**. Une seule instance du bridge peut tenir le port 5210 à la fois : un second lancement renvoie `EADDRINUSE` tant que la première instance tourne — c’est le comportement attendu, pas une panne.

En session OpenCode interactive, l’usage courant ne demande aucun lanceur : le chef invoque STELLA par `subagent` quand une mission dépasse un seul domaine, et charge les skills `arcane-*` / `extension-*` par leur nom exact quand la procédure correspond.

## Les guides

| Guide | Contenu |
|---|---|
| [ARCHITECTURE.md](ARCHITECTURE.md) | Architecture finale : composants, satellites, skills, glossaire, bridge, flux V1→V6 |
| [INSTALLATION.md](INSTALLATION.md) | Installation et globalisation : prérequis, copie vers le global, variables, projet neuf pas à pas |
| [VEGAPUNK_GUIDE.md](VEGAPUNK_GUIDE.md) | Quand invoquer STELLA, méthode V1→V6, satellites, profondeur 1, quota modèle |
| [ARCANE_ENGINE_GUIDE.md](ARCANE_ENGINE_GUIDE.md) | Les 9 magies ARCANE : but, activation par nom de skill, paramètres, exemples |
| [PUNK_RECORDS_GUIDE.md](PUNK_RECORDS_GUIDE.md) | Convention mémoire glossaire : slugs, cycle search→add→correctif, interdictions |
| [SKILLS_CATALOG.md](SKILLS_CATALOG.md) | Catalogue des 29 skills globaux et des emplacements de skills projet |
| [AGENTS_CATALOG.md](AGENTS_CATALOG.md) | Les 10 agents : rôle, domaine, permissions, correspondance satellites |
| [SECURITY_MODEL.md](SECURITY_MODEL.md) | Niveaux N1/N2/N3, Barrier, secrets, append-only, limites connues |
| [EXTENSIONS_GUIDE.md](EXTENSIONS_GUIDE.md) | Les 4 extensions réelles et les 4 concepts différés (BANKAI, SEAL, DOMAIN, EVOLUTION) |
| [TEST_REPORT.md](TEST_REPORT.md) | Résultats réels des harnais et des tests isolés, avec leurs limites |
| [CHANGELOG.md](CHANGELOG.md) | Entrée datée 2026-12-05 : créations VEGAPUNK, ARCANE, extensions, globalisation, documentation |

Les rapports d’analyse initiaux restent dans [`phase1/`](phase1/IMPLEMENTATION_PLAN.md) : inventaire, carte d’architecture, compatibilité, conflits, plan d’implémentation. Ils sont conservés tels quels.
