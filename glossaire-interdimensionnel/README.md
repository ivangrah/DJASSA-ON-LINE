# Glossaire interdimensionnel

Mémoire partagée des agents, **append-only** : on n'écrase jamais une
entrée, on en ajoute. Une correction est une nouvelle entrée de type
`correctif` qui référence l'entrée visée.

Le glossaire conserve, par projet et par domaine, les erreurs rencontrées,
les connaissances utiles et les fonctionnalités implémentées. Les agents
peuvent y chercher avant de travailler et y ajouter après avoir appris
quelque chose. La source de vérité est l'ensemble des fichiers
`donnees/<slug-projet>/<domaine>.jsonl` (une entrée JSON par ligne).
`donnees/index.json` n'est qu'un dérivé reconstruit par `rebuild-index` :
il ne faut jamais le traiter comme la source.

## 1. À quoi ça sert

Une session d'agent repart d'un contexte frais. Sans mémoire externe, elle
redécouvre les mêmes pièges, refait les mêmes erreurs et perd le bénéfice
des décisions déjà prises.

Le glossaire répond à ce problème de façon volontairement simple :

- il survit aux sessions : les données sont des fichiers du dépôt ;
- il survit aux projets : même outil, données séparées par slug de projet,
  aucun écrasement croisé ;
- il conserve l'historique : une erreur corrigée reste visible, avec son
  correctif ajouté ensuite, jamais réécrit ;
- il est cherchable par les agents avant une tâche, pour réutiliser ce qui
  est déjà su.

Ce n'est ni une base de données, ni une recherche sémantique (voir
section 10). C'est un journal structuré, lisible par les humains et par les
agents.

## 2. Arbre des dossiers

```text
glossaire-interdimensionnel/
├── glossaire.py                  # CLI (outil, fourni avec le dossier)
├── README.md                     # ce document
├── INTEGRATION-AGENTS.md         # encadré à coller dans un AGENTS.md
├── SEED-DJASSA.md                # entrées réelles proposées pour Djassa
└── donnees/                      # créé par `init`, jamais à éditer à la main
    ├── index.json                # dérivé, reconstruit par `rebuild-index`
    └── <slug-projet>/            # un dossier par projet
        ├── projet.json           # créé une seule fois par `init`, jamais écrasé
        ├── backend.jsonl         # entrées du domaine backend
        ├── frontend.jsonl        # entrées du domaine frontend
        ├── dba.jsonl             # entrées du domaine dba
        ├── reseau.jsonl          # entrées du domaine reseau
        ├── securite.jsonl        # entrées du domaine securite
        ├── deploiement.jsonl     # entrées du domaine deploiement
        ├── docs.jsonl            # entrées du domaine docs
        └── fullstack.jsonl       # entrées du domaine fullstack
```

Règles qui en découlent :

- la source de vérité est le fichier `<domaine>.jsonl` du projet ;
- `projet.json` est créé une seule fois : un second `init` sur le même
  projet ne l'écrase pas ;
- `index.json` peut être reconstruit à tout moment par `rebuild-index` ;
  le supprimer ou le régénérer ne perd aucune entrée ;
- les agents n'éditent ni ne suppriment jamais une ligne existante d'un
  fichier `.jsonl` : ils ajoutent via `add`.

## 3. Principe d'or : append-only

> On n'écrase jamais, on ajoute.

Conséquences pratiques :

- une entrée existante n'est ni modifiée, ni supprimée, ni « corrigée » sur
  place ;
- si une entrée est fausse ou dépassée, on ajoute une entrée de type
  `correctif` qui référence l'`id` ou le titre de l'entrée visée et qui dit
  ce qui change ;
- l'historique reste lisible : on peut toujours retrouver ce qui était
  cru, puis ce qui l'a remplacé ;
- les doublons sont refusés par `add` (code de sortie 3) : avant d'ajouter,
  chercher d'abord (section 6).

## 4. Cycle de vie d'une entrée

1. **Création** — `init` crée le projet et ses 8 fichiers de domaines vides.
2. **Ajout** — `add` valide l'entrée (domaine et type fermés, titre et
   contenu requis) et l'ajoute à la fin du fichier du domaine. Code de
   sortie 2 si la validation échoue, 3 si l'entrée est un doublon ou si un
   secret/PIN est détecté.
3. **Lecture** — `search`, `list` et `stats` consultent les entrées sans les
   modifier.
4. **Correction** — une nouvelle entrée `correctif` référence l'entrée
   visée ; l'ancienne ligne reste intacte.
5. **Vérification** — `verify` contrôle l'intégrité des fichiers
   (code de sortie 1 en cas de corruption).
6. **Indexation** — `rebuild-index` régénère `donnees/index.json` depuis
   les fichiers `.jsonl`.
7. **Export** — `export` écrit les entrées sur la sortie standard, en
   Markdown ou en JSON, pour relecture ou archivage.

## 5. Types fermés

Le champ `type` est fermé : seules ces six valeurs sont acceptées. Chaque
exemple ci-dessous est fictif et générique, uniquement pour illustrer le
format.

### 5.1 `erreur`

Un problème rencontré, sa cause et le moyen de l'éviter.

> Titre : « Import circulaire entre deux modules »
> Contenu : exemple fictif — « L'import mutuel provoque une erreur au
> démarrage. Extraire l'interface commune dans un troisième module. »

### 5.2 `connaissance`

Un fait utile et durable sur le projet, un outil ou un domaine.

> Titre : « Le cache est invalidé par événement »
> Contenu : exemple fictif — « Toute écriture publiée émet un événement qui
> invalide le cache associé. Ne jamais purger le cache à la main. »

### 5.3 `fonctionnalite`

Une fonctionnalité livrée, avec son périmètre réel.

> Titre : « Recherche paginée livrée »
> Contenu : exemple fictif — « La recherche répond par pages de 20 résultats
> depuis le lot du jour. Le tri par date est le comportement par défaut. »

### 5.4 `decision`

Un choix arrêté, qui structurera les lots suivants.

> Titre : « Une base PostgreSQL par service »
> Contenu : exemple fictif — « Décision : chaque service possède sa base.
> Aucune requête SQL cross-service ; les références sont des UUID logiques. »

### 5.5 `terme`

La définition d'un mot du domaine métier, telle qu'elle est définie dans le
dépôt (ne pas inventer de définition).

> Titre : « Soulte »
> Contenu : exemple fictif — « Complément en argent ajouté à un échange
> d'objets. Le champ `montant_soulte_fcfa` porte ce montant. »

### 5.6 `correctif`

La correction d'une entrée antérieure, référencée par son `id` ou son titre.

> Titre : « Correctif : version du cache »
> Contenu : exemple fictif — « L'entrée « Le cache est invalidé par
> événement » est remplacée : l'invalidation est aujourd'hui assurée par
> expiration, plus par événement. »

## 6. Workflow agent

### 6.1 Avant de coder : chercher

Avant toute tâche dans un domaine, chercher dans le glossaire de ce
domaine (et, si utile, dans les autres projets connus) :

```bash
python3 glossaire.py search --requete "pagination" --domaine backend
python3 glossaire.py search --requete "snippet" --domaine frontend --json
```

La recherche est insensible à la casse et aux accents. Un résultat trouvé
fait foi dans la discussion du lot : on réutilise, on ne redécouvre pas.

### 6.2 Après le travail : ajouter

Ajouter une entrée dès qu'il y a matière durable :

- une **erreur** rencontrée, avec sa cause et son correctif ;
- une **décision** prise pendant le lot ;
- une **fonctionnalité** livrée ;
- un **correctif** si une entrée existante est devenue fausse.

```bash
python3 glossaire.py add \
  --projet "Mon Projet" \
  --domaine backend \
  --type erreur \
  --titre "Exemple de titre" \
  --contenu "Description factuelle : erreur, cause, correctif." \
  --tags "exemple,lot" \
  --agent backend \
  --source "services/exemple/Fichier.php:42"
```

Options utiles de `add` :

| Option | Rôle |
|---|---|
| `--tags a,b` | Mots-clés séparés par des virgules |
| `--agent backend` | Nom de l'agent auteur de l'entrée |
| `--source "fichier:ligne"` | Référence vérifiable du fait affirmé |
| `--gravite info\|mineure\|majeure\|critique` | Gravité, surtout pour `erreur` |

## 7. Commandes

Toutes les commandes acceptent `--racine DIR` (défaut : dossier du script),
c'est-à-dire le dossier qui contient `donnees/`.

| Commande | Effet |
|---|---|
| `init --projet "Nom" [--description ...]` | Crée `donnees/<slug-projet>/projet.json` (une seule fois, jamais écrasé) et les 8 fichiers de domaines vides |
| `add --projet X --domaine Y --type T --titre ... --contenu ...` | Ajoute une entrée ; refuse doublons et secrets/PIN (exit 3), validation (exit 2) |
| `search --requete ... [--projet][--domaine][--type][--json]` | Recherche insensible à la casse et aux accents |
| `list` | Liste les entrées (avec filtres analogues à `search`) |
| `stats` | Compteurs par projet, domaine et type |
| `verify` | Contrôle d'intégrité ; exit 1 si corruption |
| `export` | Écrit les entrées sur la sortie standard (Markdown ou JSON) |
| `rebuild-index` | Reconstruit `donnees/index.json` depuis les `.jsonl` |

Exemples copiables :

```bash
# 1. Créer un projet (une seule fois)
python3 glossaire.py init --projet "Nom du Projet" --description "À quoi sert ce projet"

# 2. Chercher avant de coder
python3 glossaire.py search --requete "sequestre" --projet "Nom du Projet"

# 3. Ajouter après le travail
python3 glossaire.py add \
  --projet "Nom du Projet" \
  --domaine securite \
  --type connaissance \
  --titre "PIN haché, jamais en clair" \
  --contenu "Contenu factuel, en 2 à 4 phrases, sans aucun secret." \
  --tags "pin,securite" \
  --agent secretaire \
  --source "AGENTS.md:54"

# 4. Vérifier l'intégrité
python3 glossaire.py verify

# 5. Compter et lister
python3 glossaire.py stats
python3 glossaire.py list --projet "Nom du Projet" --domaine securite

# 6. Exporter (stdout)
python3 glossaire.py export --projet "Nom du Projet"
```

## 8. Sécurité

Le glossaire est un journal de connaissances, pas un coffre.

Interdictions absolues dans toute entrée :

- secret, clé API, clé HMAC ou mot de passe, même partiel ;
- PIN réel (ni son hachage réel) ;
- donnée client réelle (nom, téléphone, e-mail, montant individuel).

Deux lignes de défense :

1. **Garde automatique** — `add` refuse les entrées détectées comme
   contenant un secret ou un PIN (code de sortie 3).
2. **Relecture humaine** — la garde automatique ne remplace pas la
   relecture : avant de committer un lot de données, relire les lignes
   ajoutées. En cas de doute, ne pas saisir l'entrée.

Portée exacte de la garde (revue cybersécurité du 2026-12-05) : elle
détecte les formulations d'affectation de secret (y compris préfixées,
type `DB_*=<valeur>` ou extrait JSON `"password": ...`), les jetons de
type Bearer/JWT, les en-têtes de clé privée, un PIN suivi d'un code à
4 chiffres et les longues chaînes hexadécimales autonomes, dans tous
les champs libres (titre, contenu, source, agent, tags, description
d'`init`). `verify` rescane les entrées déjà écrites. En revanche,
**nom, téléphone, e-mail et montant individuel ne sont pas détectés
automatiquement** : pour ces données, la relecture humaine est la
seule barrière. Astuce anti-faux-positive : l'id complet (32 hex)
déclenche la garde hex — pour référencer une entrée dans un
`correctif`, citer ses 8 premiers caractères (ceux affichés par
`list`), jamais l'id entier.

Rappel aligné sur les règles du projet : aucun secret, PIN ou clé dans le
code, les logs, les tests ou les réponses API ; variables d'environnement
uniquement. Le glossaire ne fait pas exception.

## 9. Démarrer sur un nouveau projet

Nouveau projet = même outil, données séparées par slug de projet, aucun
écrasement croisé.

1. **Copier l'outil** — copier le dossier `glossaire-interdimensionnel/`
   dans le nouveau projet, ou recloner le dépôt qui le contient. Ne pas
   copier `donnees/` d'un autre projet : les données ne se mélangent pas
   entre projets.
2. **Initialiser** — lancer `init` avec le nom du projet :

   ```bash
   python3 glossaire.py init --projet "Nom du Nouveau Projet" --description "..."
   ```

3. **Brancher les agents** — coller l'encadré de `INTEGRATION-AGENTS.md`
   dans le `AGENTS.md` du projet et adapter le nom du projet.
4. **Amorcer** — saisir les premières entrées réelles (voir
   `SEED-DJASSA.md` pour le format attendu), puis vérifier :

   ```bash
   python3 glossaire.py verify
   python3 glossaire.py stats
   ```

Si le dossier `donnees/` doit vivre ailleurs que dans le dossier du
script, passer `--racine DIR` à chaque commande.

## 10. Limites

Assumées, à cette échelle (un journal d'équipe, pas une plateforme) :

- **Pas de base de données** : des fichiers JSONL suffisent tant que le
  volume reste celui d'un glossaire d'équipe. Pas de transactions, pas de
  verrouillage multi-écriture au-delà de l'append séquentiel.
- **Pas de recherche sémantique ou vectorielle** : `search` est une
  recherche textuelle insensible à la casse et aux accents. Elle ne devine
  pas les synonymes ; les `tags` compensent en partie.
- **Pas de serveur, pas d'interface web** : l'outil est une CLI Python
  locale (`python3 glossaire.py ...`).
- **Qualité = rédaction** : une entrée vague ou non sourcée (`--source`)
  vaut peu. Le format n'impose pas la vérité ; la relecture la contrôle.

Si le volume ou les usages dépassent ces limites, le format JSONL reste
exportable (`export --json`) vers un autre outil : rien n'est enfermé.

## 11. Vérification

```bash
# Intégrité des données (exit 1 si corruption)
python3 glossaire.py verify

# Vue d'ensemble
python3 glossaire.py stats
```

Lancer aussi la suite de tests fournie avec l'outil :

```bash
python3 glossaire-interdimensionnel/tests/test_glossaire.py
```

Elle couvre notamment le refus des doublons, le refus des secrets, la
validation, la recherche insensible aux accents et l'isolation entre
projets (69 tests, dont la garde anti-secrets élargie et ses bornes).
Tout lot de données ou de code de l'outil se termine par `verify` vert et
la suite de tests verte, avec le résultat réel consigné dans le rapport du
lot.

## 12. Points validés sur l'outil livré

- `export --format markdown|json` (défaut : markdown) et `--projet` filtrent
  sur stdout uniquement, vérifiés par la suite de tests.
- Slugification : minuscules, accents supprimés, tout caractère hors
  `[a-z0-9]` devient `-`, tirets fusionnés (ex. « Djassa Online » →
  `djassa-online` dans `donnees/djassa-online/projet.json`). Toujours passer
  le nom libre du projet à `--projet` : le slug est dérivé par l'outil.
- `add` exige un projet préalablement créé par `init` (exit 2 sinon) ;
  `gravite` absente est stockée `null` (champ toujours présent).
