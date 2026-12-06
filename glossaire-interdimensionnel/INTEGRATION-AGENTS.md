# Intégration aux agents — glossaire interdimensionnel

Résumé : ce document fournit un encadré court à coller dans un `AGENTS.md`
de projet, puis une procédure en quatre étapes pour ouvrir un nouveau
projet dans le glossaire.

## 1. Encadré à coller dans un `AGENTS.md`

Copier le bloc ci-dessous dans le `AGENTS.md` du projet, en remplaçant
`<Nom du projet>` par le nom exact passé à `init`.

```markdown
## Glossaire interdimensionnel (mémoire des agents)

Le glossaire est dans `glossaire-interdimensionnel/` à la racine du dépôt
(outil : `glossaire.py` ; données : `donnees/<slug-projet>/<domaine>.jsonl`,
source de vérité append-only — `donnees/index.json` n'est qu'un dérivé).

Pour le projet `<Nom du projet>` :

1. **Chercher AVANT toute tâche** dans le domaine concerné :
   `python3 glossaire.py search --requete "<mot>" --projet "<Nom du projet>" --domaine <domaine>`
   (domaines : backend, frontend, dba, reseau, securite, deploiement, docs, fullstack).
2. **Ajouter APRÈS** toute erreur rencontrée (erreur + cause + correctif),
   décision prise ou fonctionnalité livrée, via `add`
   (`--type erreur|connaissance|fonctionnalite|decision|terme|correctif`,
   `--source "fichier:ligne"` quand le fait est vérifiable).
3. **Correction = nouvelle entrée** de type `correctif` référençant l'`id`
   ou le titre visé.

Interdictions :

- éditer ou supprimer une ligne existante d'un fichier `.jsonl` ;
- saisir un secret, un PIN (réel ou haché), une clé ou une donnée client ;
- lancer un second `init` pour « corriger » `projet.json` : il n'est jamais
  écrasé.
```

## 2. Ouvrir un nouveau projet

En quatre étapes :

1. **Copier l'outil** — copier le dossier `glossaire-interdimensionnel/`
   dans le nouveau projet (ou recloner le dépôt source). Ne pas copier le
   dossier `donnees/` d'un autre projet.
2. **Initialiser** — créer le projet et ses 8 fichiers de domaines :

   ```bash
   python3 glossaire.py init --projet "<Nom du projet>" --description "<usage du glossaire>"
   ```

3. **Brancher les agents** — coller l'encadré de la section 1 dans
   l'`AGENTS.md` du projet, avec le nom exact du projet.
4. **Amorcer et vérifier** — saisir les premières entrées réelles
   (format : `SEED-DJASSA.md`), puis :

   ```bash
   python3 glossaire.py verify
   python3 glossaire.py stats
   ```

## 3. Points validés sur l'outil livré

- Adapter le chemin du dossier si le glossaire n'est pas à la racine du
  dépôt du projet cible (ou passer `--racine DIR` aux commandes).
- Le slug du projet est dérivé du nom passé à `init` (minuscules, sans
  accents, `[a-z0-9-]` ; ex. « Djassa Online » → `djassa-online`) : on passe
  toujours le nom libre à `--projet`, l'outil slugifie.
