# Modèle de sécurité — N1/N2/N3, Barrier, secrets, append-only

> Modèle en vigueur pour VEGAPUNK, ARCANE et les agents du projet. Documentaire : il décrit les règles **actives** et distingue explicitement ce qui est appliqué de ce qui reste seulement proposé.

## 1. Les trois niveaux

| Niveau | Portée | Exemples |
|---|---|---|
| **N1 — Lecture libre** | Exploration sans modification | Lecture de code/configuration, `read`/`glob`/`grep`, recherche glossaire (`search`) et documentation web, inventaires Git en lecture |
| **N2 — Modifications contrôlées** | Écritures bornées par la mission et ses preuves | Nouveaux fichiers, modifications autorisées dans le périmètre exact de la mission, refactoring borné, exécution de tests, `add` glossaire (append-only) |
| **N3 — Autorisation explicite requise** | Actes destructifs ou structurants, jamais implicites | Suppression de fichiers, remplacement de configuration existante, migration destructive, changement d’architecture ou de paramètres globaux, installation/suppression de dépendances ou de plugins/MCP |

**Jamais de contournement :** une invocation (skill, alias satellite, commande du bridge, nom d’agent) ne vaut jamais autorisation générale. En cas de doute sur le niveau d’une action, s’arrêter et demander au chef.

## 2. Barrier : règles procédurales actives, durcissement différé

- **Actif (procédural) :** le skill `arcane-barrier` impose, avant toute modification de configuration ou de code critique, l’identification des fichiers sensibles du périmètre (environnements réels, configs gateway/proxy, configs de services et CI, migrations de production, glossaire append-only), les vérifications avant/après (ex. syntaxe nginx, routes internes fermées), et la remontée des preuves au chef.
- **Non appliqué (différé) :** la proposition de durcissement des permissions des agents existants — règles déclaratives `deny`/`ask` ordonnées par ressource (anti-écriture sur secrets et configs, par exemple) — **n’est pas appliquée**. État actuel vérifié : les 10 agents déclarent `edit` et `shell` en `allow` sur `*`. Appliquer ce durcissement modifierait des instructions existantes : c’est un acte **N3**, qui exige une autorisation séparée du chef, lot dédié à l’appui.

## 3. Secrets et PIN

- **Jamais en clair :** aucun secret, PIN, clé (GeniusPay, HMAC, API), mot de passe ni donnée client réelle dans le code, les rapports, les briefs d’agents, les fiches de mission ou les entrées glossaire. Les gabarits (`.env.example`) ne contiennent que des noms de variables, jamais des valeurs.
- **Glossaire :** le CLI refuse les motifs secret/PIN à l’ajout (exit 2/3) ; cette garde ne se contourne jamais (ni encodage, ni découpage, ni paraphrase). Un secret découvert est signalé par son emplacement, jamais recopié ni transmis en ligne.
- **PIN du séquestre (rappel métier Djassa) :** haché (bcrypt + secret serveur), jamais stocké ni renvoyé en clair ; webhooks vérifiés (HMAC-SHA256, temps constant) avant traitement et idempotents — cf. les règles du projet et le skill `formation-securite` pour l’audit défensif pré-commit.

## 4. Append-only du glossaire

- Les lignes `donnees/<slug>/<domaine>.jsonl` ne s’éditent ni ne se suppriment jamais ; une correction est une nouvelle entrée `correctif` référençant l’ancienne.
- `donnees/index.json` est un dérivé reconstruit par `rebuild-index`, jamais une source de vérité.
- Séparation des slugs : projet (`djassa-online`) pour le métier, `vegapunk-arcane` pour les procédures transverses — jamais de mélange inter-projets.

## 5. Limites connues (assumées, non masquées)

| Limite | Impact et parade actuelle |
|---|---|
| Permissions agents larges (`allow` sur `*`, 10 actions) | La discipline N1/N2/N3 est procédurale (instructions + arbitrage du chef) ; le durcissement technique deny/ask est différé (§2) |
| Quota du modèle gratuit (`provider.free-limit`, HTTP 429) | Repli modèle unique en headless (`AGENCE_MODEL_FALLBACK`, défaut `opencode/tinsel-alpha-free`) ; aucune exécution longue promise sans garde-fou ; signaler le vrai message au lieu de boucler |
| Aucun MCP installé | Pas de surface MCP à durcir pour l’instant ; toute installation future = N3 + évaluation de sécurité préalable |
| Commandes slash inexistantes (`/invoke`, `/ultimate`) | L’invocation passe par les skills et `subagent` ; ne jamais documenter de slash fonctionnel sans preuve locale |
| Chemins de skills globaux absolus vers ce dépôt | Globalisation partielle (§6 de [INSTALLATION.md](INSTALLATION.md)) ; nettoyage = N3, autorisation requise |
| Bridge mono-instance (port 5210) | `EADDRINUSE` attendu pour un second lancement ; une seule instance à la fois |
