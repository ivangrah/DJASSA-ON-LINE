# Formation 2026-12-05 — agent SECRÉTAIRE

> **Périmètre :** production documentaire Djassa (comptes rendus, PV, courriers, archivage, inventaires Git).
> **Résultat :** 3 installations bornées effectuées (section « Apprentissages » dans mon propre fichier agent, skill local `formation-docs`, index `audits/INDEX.md`), 3 propositions soumises à l’arbitrage du chef sans installation, 3 erreurs de mes lots précédents transformées en règles vérifiables.
> **Limites :** aucun commit, aucun push, aucun autre agent ni configuration globale modifiés, aucun audit existant modifié, aucun secret ou contenu sensible envoyé en ligne (seules des pages de documentation publique ont été lues).

## 1. Sources consultées

- [Modèle d’ADR de Michael Nygard](https://architecture-decision-record.github.io/en-001/templates/decision-record-template-by-michael-nygard) — structure minimale d’un ADR.
- [Pratiques ADR de la communauté adr.github.io](https://adr.github.io/ad-practices) et [modèles MADR](https://adr.github.io/adr-templates) — une décision par document, alternatives et compromis.
- [Architecture Decision Record, Martin Fowler](https://martinfowler.com/bliki/ArchitectureDecisionRecord.html) — ADR courts, numérotés, dans le dépôt, rédaction en pyramide inversée.
- [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/) — changelog pour humains, section `Unreleased`, dates ISO, jamais un dump de `git log`.
- [Conventional Commits 1.0.0](https://www.conventionalcommits.org/en/v1.0.0/) — grammaire `type(scope): description`, corps et `BREAKING CHANGE:`.
- [DavidAnson/markdownlint](https://github.com/DavidAnson/markdownlint) et [markdownlint-cli2](https://github.com/DavidAnson/markdownlint-cli2) — règles MD001 à MD060, CLI recommandé, options d’installation.
- [Diátaxis](https://diataxis.fr/) — quatre genres de documentation à ne pas mélanger : tutoriel, how-to, référence, explication.
- [OpenCode — Skills](https://opencode.ai/docs/skills/) — format `.opencode/skills/<id>/SKILL.md`, frontmatter `name`/`description`, découverte par ID de chemin.
- [OpenCode — Agents](https://opencode.ai/docs/agents/) — agents Markdown dans `.opencode/agents/`, corps devenu prompt système.
- [OpenCode — MCP servers](https://opencode.ai/docs/mcp-servers/) — ajout d’un serveur MCP par projet, commandes `opencode mcp add/list`, coût en contexte.
- [git-cliff](https://git-cliff.org/docs) — génération de changelog depuis Conventional Commits, gabarit « keepachangelog » intégré.
- [conventional-changelog](https://github.com/conventional-changelog/conventional-changelog) — génération Node.js par presets (angular, conventionalcommits).

## 2. Découvertes appliquées à Djassa

### 2.1 ADR — la décision, pas le fourre-tout

Un ADR capture **une seule** décision architecturale : contexte, options écartées, décision, conséquences (y compris négatives), statut. Il vit dans le dépôt, en Markdown, numéroté de façon monotone. Un ADR accepté ne se réécrit pas : un nouvel ADR le remplace et le référence — l’ancien est marqué « remplacé par … », ce qui conserve l’historique des hésitations au lieu de le perdre.

### 2.2 Changelog — un document humain, pas un journal Git

Keep a Changelog oppose le changelog curaté au dump de `git log` : bruit (commits de merge, WIP, docs), absence de dates lisibles, incohérence. La forme retenue : section `Unreleased` en tête pour noter au fil de l’eau, puis versions datées en ISO (`YYYY-MM-DD`), entrées regroupées par type (`Added`, `Changed`, `Fixed`, `Removed`, `Security`), ruptures et dépréciations toujours signalées.

### 2.3 Commits — lisibles par les humains et par les outils

Les Conventional Commits (`type(scope): description`, corps après une ligne vide, pied `BREAKING CHANGE:`) rendent l’historique interrogeable et permettent la génération automatisée (changelog, version). Pour Djassa, la règle utile au SECRÉTAIRE est la discipline de lot qui accompagne les messages : un commit = un changement logique réversible et testable, jamais un ajout global.

### 2.4 Markdown — des règles mécaniques vérifiables

markdownlint fournit des règles objectives et automatisables : paliers de titres sans saut (MD001), lignes vides autour des titres, listes, tableaux et code (MD022, MD031, MD032, MD058), colonnes de tableau constantes (MD056), liens descriptifs (MD059), pas d’URL nue (MD034), newline final (MD047). Tant que l’outil n’est pas adopté (proposition P1), ces règles s’appliquent à la relecture manuelle.

### 2.5 Diátaxis et README efficaces — un document, un genre

Les quatre genres de Diátaxis (tutoriel, how-to, référence, explication) répondent à des besoins différents : les mélanger rend chaque document moins utile. Règle pratique retenue : étiqueter le genre de chaque document dans `audits/INDEX.md`. Complément de rédaction : la pyramide inversée (résumé et décision en tête, détails ensuite), déjà en usage pour les comptes rendus Djassa.

### 2.6 OpenCode — skills et agents locaux suffisent à ce périmètre

Un skill local est un dossier `.opencode/skills/<id>/SKILL.md` avec frontmatter `name` et `description` (l’ID vient du chemin, en kebab-case) ; il est chargé à la demande par l’outil `skill`, sans alourdir chaque prompt. C’est le bon niveau d’installation pour une discipline d’agent : borné au projet, réversible, sans toucher à la configuration globale. Les agents sont des fichiers Markdown dans `.opencode/agents/` dont le corps devient le prompt système — mon fichier `secretaire.md` relève de ce mécanisme.

## 3. Erreurs analysées et règles préventives

| Erreur | Constat concret | Règle préventive vérifiable |
|---|---|---|
| **E1 — Inventaire figé devenu obsolète (dérive D9)** | Le Lot 0 a produit un inventaire daté et honnête (253 éléments, HEAD `5e7022a`), mais présenté comme base des commits futurs alors que des agents travaillaient en parallèle ; la seule parade consignée était un point de décision (« relancer l’inventaire »), sans procédure ni preuve exigée. | **Ré-inventaire obligatoire juste avant chaque commit :** relancer `git status --porcelain`, `git diff --shortstat`, `git ls-files --others --exclude-standard`, comparer les comptes au manifeste daté (branche + HEAD + heure + nombre d’éléments affichés dans l’inventaire), régénérer la liste du lot si écart. Preuve exigée avant commit : la sortie de `git diff --cached --name-only` égale exactement la liste des chemins du lot — jamais de `git add -A`. |
| **E2 — Doublons d’audits GeniusPay sans index de tranchage** | Les 12 audits du 2026-11-25 (dont une conception des frais et sa version « corrigée », plusieurs analyses de remboursements qui se recouvrent) ont été classés comme candidats au commit en bloc au lot 1, avec un simple signalement « à trancher » — aucun index ne disait quel document fait foi, ni lequel remplace lequel. | **Index obligatoire et décision consignée :** tout nouveau document sous `audits/` reçoit le jour même une ligne dans `audits/INDEX.md` (lien, thème, date, type, statut). Un document corrigé y marque l’ancien « remplacé par … ». Aucun groupe de doublons n’est committé comme ensemble cohérent sans décision du chef consignée dans l’index. Vérifiable : `INDEX.md` contient une ligne par fichier de `audits/` et les groupes A/B/C sont nommés. |
| **E3 — Naming sans convention de statut** | Les noms existants mélangent les conventions : suffixes « finale », « corrigee », « POINT_FINAL », « confirme » — le statut est porté par le nom de façon ambiguë, alors que plusieurs documents semblent se succéder sans lien explicite. | **Convention de nom + statut dans l’index :** `audits/<theme-en-kebab>_<YYYY-MM-DD>.md` ; version dans le nom seulement si nécessaire (`-v2`) ; les mots « finale/corrigée/confirmée » ne suffisent plus — le statut (brouillon, vérifié, remplacé par …) vit dans `audits/INDEX.md`. Vérifiable : tout nouveau document respecte le motif et a sa ligne d’index le jour même. |

## 4. Installations effectuées (périmètre SECRÉTAIRE uniquement)

| Fichier exact | Action | Contenu |
|---|---|---|
| `.opencode/agents/secretaire.md` | **Ajout en fin de fichier** (aucune autre ligne touchée) | Section `## Apprentissages (formation 2026-12-05)` : 13 règles concrètes issues des sources et des erreurs E1–E3 (ré-inventaire avant commit, preuve de lot, instantané daté, index obligatoire, doublons tranchés, naming, ADR, changelog humain, Conventional Commits, Markdown propre, type Diátaxis, rédaction inversée, traçabilité agentique) |
| `.opencode/skills/formation-docs/SKILL.md` | **Création** | Skill local autonome et court (frontmatter `name: formation-docs`, `description` explicite) : workflow inventaire → ré-inventaire → index → doublons → naming, formes ADR/changelog/commits, visée markdownlint, traçabilité. Chargé à la demande par les agents autorisés, sans modifier la configuration globale |
| `audits/INDEX.md` | **Création** | Index classant les 13 audits existants + le rapport de formation, par thème et par date, avec type Diátaxis et statut « à confirmer » ; groupes de doublons A (conception frais), B (consolidation/vérification finale), C (remboursements) nommés et laissés à la décision du chef. **Aucun audit existant modifié, supprimé ni fusionné** |
| `audits/formation/secretaire-2026-12-05.md` | **Création** | Le présent rapport |

**Non installé, explicitement :** aucun outil npm, aucun binaire, aucun serveur MCP, aucune modification d’un autre agent (`.opencode/agents/backend.md`, etc.), aucune configuration OpenCode globale ou projet (`opencode.jsonc`), aucun hook Git.

## 5. Propositions soumises à l’arbitrage du chef (non installées)

### P1 — Lint Markdown avec markdownlint-cli2

- **Bénéfice :** transforme les règles de forme (MD001, MD022, MD031, MD032, MD047, MD056, MD058, MD059) en contrôle mécanique répétable en local, éditeur et CI ; réduit les revues de pure forme.
- **Risque :** bruit initial élevé sur le corpus existant (longueur de ligne MD013 en français, tableaux) ; dépendance Node à fixer ; risque de corrections automatiques aveugles si `--fix` est lancé sans relecture.
- **Coût :** faible à moyen — environ 30 à 60 minutes de configuration et de premier tri, puis quelques minutes par document.
- **Procédure exacte proposée :**

```bash
# 1) Sur une branche dédiée, épingler la version (ne pas installer en global)
npm install --save-dev markdownlint-cli2@<version-épinglée>
# 2) Créer .markdownlint-cli2.jsonc à la racine : globs audits/**/*.md et .opencode/**/*.md,
#    ignores node_modules, config limitée aux règles E1–E3 ci-dessus (MD013 désactivée au départ)
# 3) Premier passage en rapport seul, sur le périmètre SECRÉTAIRE d'abord
npx markdownlint-cli2 "audits/**/*.md" "#node_modules"
# 4) Corriger à la main ou par --fix relu, commiter la config seule
# 5) Seulement ensuite : script "lint:md" au package.json racine, puis hook ou CI si le chef l'approuve
```

### P2 — Automatisation du changelog (git-cliff en priorité, conventional-changelog en alternative)

- **Bénéfice :** brouillon de changelog structuré (versions, types, ruptures) depuis des commits conventionnels ; gabarit « keepachangelog » disponible nativement chez git-cliff, sans runtime Node dans la chaîne.
- **Risque :** la qualité de sortie dépend entièrement de l’historique réel — les anciens messages (français libre, commits de lot) tomberont dans « Other » ou créeront du bruit ; un changelog généré **sans relecture humaine** contredit Keep a Changelog (document pour humains) ; politique de tags à définir avant tout usage.
- **Coût :** moyen — installation épinglée d’un binaire ou d’un paquet dev, fichier de configuration `cliff.toml`, un échantillon relu, arbitrage sur les tags.
- **Procédure exacte proposée :**

```bash
# 1) Installer git-cliff épinglé (binaire officiel ou gestionnaire de paquets), jamais en exécution improvisée
git cliff --version
# 2) Générer le gabarit Keep a Changelog dans un fichier de test, inspecter avant tout usage
git cliff --init keepachangelog --config /tmp/cliff-test.toml
# 3) Aperçu en lecture seule sur le dernier intervalle tagué (ou non tagué), sans écrire CHANGELOG.md
git cliff --config /tmp/cliff-test.toml --unreleased
# 4) Faire relire l'aperçu par le chef : bruit, commits non conventionnels, ruptures manquantes
# 5) Si validé : figer cliff.toml au dépôt, définir la politique de tags, et n'utiliser la sortie
#    que comme brouillon relu avant insertion dans un CHANGELOG.md au format Keep a Changelog
```

Alternative Node (conventional-changelog) : `npm install --save-dev conventional-changelog conventional-changelog-angular` puis `npx conventional-changelog -p angular -i CHANGELOG.md -s` — écartée en priorité car le dépôt racine n’a pas de chaîne Node unique et les presets imposent leurs catégories.

### P3 — MCP de documentation officielle (type Context7) dans OpenCode

- **Bénéfice :** les agents peuvent interroger la documentation à jour des librairies (Laravel, fournisseurs) au lieu de se fier à la mémoire ; réduit les APIs inventées.
- **Risque :** toute requête part vers un service externe — acceptable uniquement pour des noms de librairies et questions publiques, **jamais** pour un secret, un PIN, une donnée client ou du code sensible du dépôt ; consommation de contexte des outils MCP ; disponibilité et conditions du fournisseur à vérifier ; authentification éventuelle (OAuth ou clé en variable d’environnement).
- **Coût :** faible pour un essai borné au projet, moyen en gouvernance si étendu à tous les agents.
- **Procédure exacte proposée :**

```bash
# 1) Décision du chef, périmètre projet uniquement (pas de --global)
opencode mcp add context7 --url https://mcp.context7.com/mcp
# 2) Vérifier l'état sans l'activer pour tous les agents
opencode mcp list
# 3) Dans OpenCode : /mcps pour connecter et s'authentifier si demandé
# 4) Essai borné : une question de documentation publique, vérifier qu'aucune donnée du dépôt n'est envoyée
# 5) Si validé : restreindre par les permissions OpenCode aux seuls agents/searches utiles ;
#    sinon retirer l'entrée du projet avec `opencode mcp logout context7` et suppression de la config ajoutée
```

## 6. Vérification et limites

- Fichiers touchés par cette formation : uniquement les 4 fichiers du §4. Aucun commit ni push effectué ; les audits existants n’ont été ni modifiés ni fusionnés.
- L’index `audits/INDEX.md` est classé d’après les **noms de fichiers** : les thèmes et recouvrements y sont des hypothèses signalées comme telles (« probable », « à confirmer », « à trancher »), pas des conclusions de relecture de contenu.
- Les propositions P1–P3 sont décrites avec des procédures reproductibles mais **non exécutées** : versions exactes, compatibilité Node/Bun du dépôt et politique de tags restent à l’arbitrage du chef.
