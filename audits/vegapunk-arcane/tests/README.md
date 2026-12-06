# Harnais de tests VEGAPUNK + ARCANE

Tests de conformité en lecture seule (Phase 6) : existence et contenu des fichiers STELLA, correspondance des satellites-alias, skills `vegapunk` / `punk-records` / `arcane-*` globaux, isolation des mémoires glossaire, absence de secret basique, non-régression minimale (9 agents projet, agence virtuelle globale OpenCode, `glossaire.py`).

Zéro dépendance externe (bibliothèque standard Python uniquement). Le harnais ne lance **aucun agent OpenCode** : la validation de STELLA et d'`arcane-ultimate` par exécution réelle se fera par le chef de projet via le bridge.

## Lancement

```bash
python3 audits/vegapunk-arcane/tests/test_vegapunk_arcane.py                  # phase all (défaut)
python3 audits/vegapunk-arcane/tests/test_vegapunk_arcane.py --phase vegapunk # arcane-* absents = en attente
python3 audits/vegapunk-arcane/tests/test_vegapunk_arcane.py --phase arcane   # arcane-* absents = échec
python3 audits/vegapunk-arcane/tests/test_vegapunk_arcane.py --racine <dépôt> # racine explicite (défaut : déduite du fichier)
python3 -m py_compile audits/vegapunk-arcane/tests/test_vegapunk_arcane.py    # contrôle syntaxe
```

Sortie : une ligne `PASS` / `FAIL` / `EN ATTENTE` détaillée par contrôle, puis un résumé (compteurs + total). Code de sortie `0` si aucun `FAIL`, `1` sinon.

## Phases, « en attente » et échec

- `--phase vegapunk` : les skills `arcane-*` absents sont rapportés **« EN ATTENTE »** (pas encore livrés, ce n'est pas un échec et ça ne fait pas échouer le code de sortie). S'ils sont présents mais incomplets (frontmatter ou sections manquantes), c'est un **FAIL**.
- `--phase arcane` / `--phase all` : les skills `arcane-*` absents sont des **FAIL**.
- Un fichier attendu mais absent (STELLA, skill vegapunk, skill punk-records, slug glossaire global…) est un **FAIL** dans toutes les phases : un seul FAIL pour l'absence, les contrôles dépendants sont sautés plutôt que répétés en cascade, et ce statut n'est jamais maquillé en « en attente » par le harnais.

## Contrôles souple assumés

- Sections des skills : recherche par mots-clés normalisés (casse et accents ignorés, alternatives acceptées, ex. « actions » pour « Actions autorisées »).
- Correspondance satellites : le nom du satellite et au moins un de ses agents associés doivent apparaître dans le **même fichier** source (stella.md projet/global ou skill vegapunk), pas nécessairement sur la même ligne.
- Agence virtuelle : l'autorité est le template global `~/.config/opencode/agence-virtuelle/` (« l'agence appartient à OpenCode, pas au projet »). La copie projet `agence-virtuelle/` est un runtime régénéré : **absente ou présente, les deux états sont légitimes** et ne font jamais échouer le harnais à eux seuls.
- Secrets : motifs basiques uniquement (`BEGIN … PRIVATE KEY`, `sk-` suivi d'au moins 20 caractères alphanumériques, `password=<valeur non vide>`). Les mentions de la règle « jamais de secret » et les exemples vides (`password=` vide ou placeholder) sont exclus et comptés comme mentions, pas comme échecs. Le mot « secret » ou « PIN » seul ne fait jamais échouer un contrôle (il apparaît légitimement dans les règles et les entrées glossaire).

## Limites

- Pas de lancement réel d'agents dans le harnais (voir ci-dessus) : « STELLA sélectionnable en subagent » et « dispatch satellite » ne sont pas prouvés ici.
- Contrôles de présence et de contenu textuel : aucun test d'exécution des skills, aucun test de charge, aucune vérification sémantique profonde des procédures documentées.
- La détection de secrets est volontairement basique (3 motifs) : elle ne remplace pas un audit de sécurité.
