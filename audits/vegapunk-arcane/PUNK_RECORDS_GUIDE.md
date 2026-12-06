# Guide PUNK RECORDS — la convention mémoire du glossaire

> PUNK RECORDS n’est **pas** un nouveau format ni une quatrième mémoire : c’est la convention d’usage du **glossaire interdimensionnel** existant, portée par le skill global `punk-records`. Source de vérité : `donnees/<slug-projet>/<domaine>.jsonl` (une entrée JSON par ligne), dans `glossaire-interdimensionnel/`. `donnees/index.json` est un dérivé reconstruit par `rebuild-index` : jamais une source, jamais à éditer comme vérité.

## 1. Slug projet vs slug global

| Mémoire | Slug | Contenu |
|---|---|---|
| Projet | Nom libre du projet courant (ex. `Djassa Online` → slug déduit par l’outil) | Erreurs, décisions, fonctionnalités et connaissances **du projet** |
| Globale des systèmes | `vegapunk-arcane` | Uniquement le fonctionnement des systèmes transverses (procédures, compétences réutilisables, guides) — jamais de règle métier d’un projet |

**Règle d’or :** avant toute écriture, vérifier le slug visé en lisant `donnees/<slug>/projet.json` (champ `nom`) et passer le **nom libre** du projet à `--projet` (l’outil slugifie). Jamais écrire une entrée du projet A dans le slug du projet B ; jamais une entrée métier de projet dans le slug `vegapunk-arcane`.

## 2. Le cycle : search → travail → add → correctif

1. **Search AVANT la tâche**, dans le domaine concerné, avec le nom libre du projet courant :

```bash
python3 glossaire-interdimensionnel/glossaire.py search --requete "<mots-clés du sujet>" --projet "Djassa Online" --domaine docs
```

Un « aucun résultat » est un résultat normal : il se cite au rapport, et le travail se fait sans mémoire sur ce point.

2. **Travail** : appliquer ce que la mémoire prouve déjà connue ; signaler toute contradiction mémoire/code au chef plutôt que trancher seul.

3. **Add APRÈS le travail**, une entrée par fait durable, via le CLI uniquement (types fermés : `connaissance`, `correctif`, `decision`, `erreur`, `fonctionnalite`, `terme`) :

```bash
python3 glossaire-interdimensionnel/glossaire.py add \
  --projet "Djassa Online" --domaine docs --type fonctionnalite \
  --titre "Titre court du fait durable" \
  --contenu "Contenu factuel en 2-4 phrases, avec cause et correctif pour une erreur." \
  --tags "mot1,mot2" --agent <nom-agent> \
  --source "<fichier:ligne vérifiable>"
```

4. **Correctif** : une correction est une **nouvelle** entrée de type `correctif` référençant l’ancienne (par ses 8 premiers caractères d'`id` affichés par `list`, ou son titre exact) — jamais l’édition ni la suppression d’une ligne existante. Append-only strict : on n’écrase jamais une entrée.

## 3. Interdictions

- **Jamais de secret** : PIN (réel ou haché), clé API/HMAC, mot de passe, ni donnée client réelle (nom, téléphone, e-mail, montant individuel) dans un titre, un contenu, une source ou un tag. Le CLI refuse certains motifs à l’ajout (exit 2 ou 3 selon validation/doublon-secret) : cette garde ne se contourne jamais — ni encodage, ni découpage, ni paraphrase d’un vrai secret. La garde automatique ne détecte pas les données personnelles : relecture humaine obligatoire en cas de doute — en cas de doute, ne pas saisir.
- **Jamais de mélange inter-projets** : pas d’entrée métier d’un projet dans le slug `vegapunk-arcane`, pas d’entrée système globale dans le slug d’un projet.
- **Jamais d’édition manuelle** d’une ligne `.jsonl`, ni de `index.json` comme source, ni de relance `init` pour « corriger » un projet.
- **Pas de dump de code sensible** dans les contenus : citer `fichier:ligne`, ne pas coller de blocs de code secret ou de données réelles.

## 4. Commandes exactes et vérification

```bash
# Recherche avant la tâche (domaine concerné, slug du projet courant)
python3 glossaire-interdimensionnel/glossaire.py search --requete "<mots>" --projet "Djassa Online" --domaine <domaine>

# Capitalisation après le travail (voir §2 pour les paramètres complets)
python3 glossaire-interdimensionnel/glossaire.py add --projet "Djassa Online" --domaine <domaine> \
  --type <connaissance|correctif|decision|erreur|fonctionnalite|terme> \
  --titre "<titre>" --contenu "<contenu>" --source "<fichier:ligne>"

# Vérification d’intégrité (exit 1 si corruption) — pas d’option --projet sur verify
python3 glossaire-interdimensionnel/glossaire.py verify

# Reconstruction de l’index dérivé (sûr : régénéré depuis les .jsonl), puis comptages
python3 glossaire-interdimensionnel/glossaire.py rebuild-index
python3 glossaire-interdimensionnel/glossaire.py stats

# Relecture de l’entrée ajoutée, dans le bon slug uniquement
python3 glossaire-interdimensionnel/glossaire.py list --projet "Djassa Online" --domaine <domaine>
```

**Résultat attendu d’un lot conforme :** résultats de `search` cités dans le rapport du lot (ou « aucun résultat » explicite) ; entrées ajoutées avec code retour 0 et `id`/hash rapportés ; `verify` vert ; comptages avant/après cohérents avec les ajouts revendiqués ; aucune ligne existante modifiée ou supprimée.
