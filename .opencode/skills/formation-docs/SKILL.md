---
name: formation-docs
description: "Djassa documentation discipline for the secretaire agent : dated Git inventories before commits, audits/INDEX.md upkeep, duplicate handling, naming, ADR and changelog hygiene, clean Markdown. Use before producing an inventory, audit, compte rendu, PV, or any commit-ready document list."
---

# Formation Docs — discipline documentaire Djassa

Sources détaillées : `audits/formation/secretaire-2026-12-05.md`.
Index vivant des audits : `audits/INDEX.md`.

## Workflow

1. **Inventaire daté.** Si le livrable décrit l’état du dépôt, dater l’instantané (branche, HEAD, heure, nombres) avec `git status --porcelain`, `git diff --shortstat`, `git ls-files --others --exclude-standard`. Le qualifier d’« instantané », jamais d’état actuel durable.
2. **Ré-inventaire avant commit.** Juste avant tout commit préparé avec le chef : relancer les trois commandes, comparer au manifeste daté, régénérer si écart. Vérifier `git diff --cached --name-only` contre la liste explicite du lot. Jamais `git add -A`.
3. **Index le jour même.** Tout nouveau document sous `audits/` reçoit dans la foulée une ligne dans `audits/INDEX.md` : lien, thème, date, type Diátaxis, statut. Un document corrigé y marque l’ancien « remplacé par … ».
4. **Doublons visibles, jamais fusionnés en silence.** Groupes de documents qui se recouvrent : les signaler dans l’index (statut « à trancher ») et attendre une décision du chef avant de les committer comme ensemble cohérent.
5. **Naming.** `audits/<theme-kebab>_<YYYY-MM-DD>.md` ; version dans le nom seulement si nécessaire (`-v2`) ; le statut vit dans l’index, pas dans des suffixes vagues (`finale`, `corrigee`, `POINT_FINAL` seuls).

## Formes documentaires

- **ADR :** une décision par fichier, numérotation monotone, statut explicite (`proposé`, `accepté`, `remplacé par …`). Un ADR accepté ne se réécrit pas : un nouvel ADR le remplace et le référence.
- **Changelog :** format humain Keep a Changelog (`Unreleased` en tête, dates ISO `YYYY-MM-DD`, sections Added/Changed/Fixed/Removed/Security). Jamais un dump de `git log` ; un générateur automatique ne produit qu’un brouillon relu.
- **Commits (proposés au chef) :** Conventional Commits `type(scope): description`, corps explicatif, `BREAKING CHANGE:` si rupture ; un commit = un changement logique réversible.
- **Type Diátaxis :** étiqueter chaque document — tutoriel, how-to, référence ou explication — dans l’index ; ne pas mélanger les genres dans un même document.

## Markdown propre (visée markdownlint)

- Un seul `#`, titres par paliers de 1 (MD001), lignes vides autour des titres, listes, tableaux et blocs de code (MD022, MD031, MD032, MD058).
- Cellules de tableau au nombre de colonnes constant (MD056), liens au texte descriptif (MD059), pas d’URL nue (MD034), newline unique en fin de fichier (MD047).

## Rédaction inversée et traçabilité

- Résumé et décision en tête, détails ensuite (pyramide inversée).
- Chaque livrable indique : chemin, date, HEAD de référence, statut de vérification (instantané daté ou état revérifié à l’instant T).
- Citer les sources par URL ; vérifier les docs officielles à jour plutôt que se fier à la mémoire. Ne jamais envoyer en ligne secret, PIN, clé, donnée client ou code sensible.
