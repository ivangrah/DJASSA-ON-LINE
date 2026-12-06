# Guide ARCANE ENGINE — les 9 magies

> Les neuf capacités procédurales d’ARCANE ENGINE sont des **skills globaux**, chargés par leur nom exact via l’outil `skill`. Il n’existe **aucune commande slash** pour les invoquer : `/invoke` et `/ultimate` n’existent pas dans cette installation et ne doivent jamais être présentés comme fonctionnels. Toute activation passe par le chargement du skill nommé ci-dessous, puis par l’agent compétent (souvent via `subagent`).

## Règles communes aux 9 magies

- **Niveaux N1/N2/N3 :** N1 lecture libre (exploration, recherche) ; N2 modifications contrôlées (nouveaux fichiers, modifications autorisées par la mission, tests) ; N3 autorisation explicite (suppression, remplacement de configuration existante, migration destructive, changement d’architecture ou de paramètres globaux, installation/suppression de dépendances). Une incantation ne vaut jamais autorisation générale.
- **Permissions jamais contournées :** les règles déclaratives des agents (deny/ask éventuels — voir [SECURITY_MODEL.md](SECURITY_MODEL.md)) s’appliquent dans tous les cas ; aucun skill ne demande de contourner une règle système ou un refus du CLI glossaire.
- **Profondeur 1 :** délégation directe par le chef ou STELLA, jamais de chaîne de sous-agents.
- **Preuves d’abord :** les livraisons citent fichiers, commandes et résultats réels ; les hypothèses sont marquées comme telles.

## Les 9 magies

### 1. Invocation — `arcane-invocation`

- **But :** invoquer un spécialiste par profil (architecte, sécurité, debugger, gateway) via l’outil `subagent`, au lieu d’exécuter soi-même.
- **Activation :** charger `arcane-invocation`, puis déléguer avec `subagent` et un brief complet et autonome.
- **Paramètres essentiels :** profil/agent visé, objectif en une phrase, périmètre exact, preuves attendues.
- **Exemple d’usage :** « Invoque un spécialiste gateway en lecture seule pour relire les locations nginx du périmètre, preuves `fichier:ligne` à l’appui. »

### 2. Clone — `arcane-clone`

- **But :** exécution parallèle multi-agents à périmètres disjoints, avec relecture croisée des contradictions.
- **Activation :** charger `arcane-clone` ; découper en sous-missions indépendantes avant tout lancement.
- **Paramètres essentiels :** découpage par périmètres disjoints, preuves attendues par clone, règle d’arbitrage des contradictions (chef, en validation).
- **Exemple d’usage :** trois clones en parallèle — audit sécurité d’un service, revue de performance d’un autre, inventaire de tests — chacun sur son périmètre, jamais deux agents sur les mêmes fichiers.

### 3. Grimoire — `arcane-grimoire`

- **But :** choisir le bon skill existant et charger les connaissances spécialisées pertinentes, en ensemble minimal, par leur nom exact — jamais copier le contenu d’un skill.
- **Activation :** charger `arcane-grimoire` dès qu’une tâche touche un domaine spécialisé (Laravel, PostgreSQL, React/UI, Flutter, API, sécurité, DevOps, tests, accessibilité) ou que le bon skill est incertain.
- **Paramètres essentiels :** sujet de la tâche, domaine, ensemble minimal de skills à charger.
- **Exemple d’usage :** avant une revue de migration PostgreSQL, le Grimoire route vers le skill de connaissances bases de données du projet plutôt que de réinventer la procédure.

### 4. Alchemy — `arcane-alchemy`

- **But :** transformer du code (refactoring, migration de code ou de framework) en préservant fonctionnalités, contrats et dépendances.
- **Activation :** charger `arcane-alchemy` dès qu’il est question de refactoring, restructuration, modernisation ou préservation d’API/contrats pendant une transformation.
- **Paramètres essentiels :** baseline de tests verts capturée **avant**, contrats figés, plan par petits lots réversibles, tests après chaque lot.
- **Exemple d’usage :** migrer un module en petits lots, mêmes tests verts avant/après, diffs d’API/contrats vérifiés à l’identique, restauration Git préparée sans reset destructif.

### 5. Barrier — `arcane-barrier`

- **But :** protéger les fichiers sensibles avant modification de configuration ou de code critique (environnements réels, configs gateway/proxy, configs de services et CI, migrations de production, glossaire append-only).
- **Activation :** charger `arcane-barrier` avant toute modification touchant ces surfaces.
- **Paramètres essentiels :** liste des fichiers sensibles du périmètre, vérifications avant/après, proposition de règles deny/ask **non appliquée sans autorisation séparée**.
- **Exemple d’usage :** avant de toucher `backend/gateway/nginx.conf`, Barrier liste les vérifications (syntaxe, routes internes fermées) et les preuves à rapporter au chef. Le durcissement permanent des permissions reste différé — voir [SECURITY_MODEL.md](SECURITY_MODEL.md).

### 6. Fusion — `arcane-fusion`

- **But :** consolider des résultats multi-agents avant adoption : inventaire des livraisons, matrice de concordance, re-vérification fraîche, note de fusion datée.
- **Activation :** charger `arcane-fusion` quand plusieurs rapports/diffs/sessions doivent être arbitrés ; c’est aussi là qu’aboutissent les contradictions relevées par Clone.
- **Paramètres essentiels :** livraisons à consolider, critères d’adoption, re-vérification à rejouer avant toute adoption.
- **Exemple d’usage :** trois rapports d’audit parallèles se contredisent sur un même constat : Fusion rejoue la preuve, tranche avec le chef, et n’adopte rien aveuglément.

### 7. Chronos — `arcane-chronos`

- **But :** restaurer prudemment via Git et sauvegardes : worktree, stash nommé, patch de modifications non committées, restauration ciblée par chemins explicites.
- **Activation :** charger `arcane-chronos` dès qu’il faut restaurer, revenir en arrière ou récupérer après une erreur ou un mauvais lot.
- **Paramètres essentiels :** état cible nommé, chemins explicites concernés, preuve de restauration rejouée.
- **Exemple d’usage :** un lot a touché de mauvais fichiers : restauration ciblée par chemins, jamais de reset destructif automatique — toute restauration de base de données est niveau 3, autorisation explicite.

### 8. Magic Analysis — `arcane-magic-analysis`

- **But :** audit approfondi **en lecture seule (N1 uniquement)** sur 7 dimensions : architecture, sécurité, performance, qualité de code, couverture de tests, dépendances, maintenabilité.
- **Activation :** charger `arcane-magic-analysis` pour un audit complet, une revue architecture/sécurité/performance ou un état des lieux technique.
- **Paramètres essentiels :** périmètre (dossier/service), profondeur (`rapide`, `standard`, `approfondie`), livrable (rapport daté dans `audits/`).
- **Exemple d’usage :** état des lieux d’un microservice avant stabilisation — constats classés par gravité avec preuves `fichier:ligne`, section « non vérifié » explicite, aucune correction appliquée pendant l’audit.

### 9. Ultimate — `arcane-ultimate`

- **But :** orchestration sélective d’une mission complexe bout en bout, avec uniquement les étapes nécessaires (chaîne satellite Shaka→Edison→Stella→Atlas→Pythagoras→Lilith→York→validation).
- **Activation :** charger `arcane-ultimate` quand une mission dépasse un seul domaine et exige le bout-en-bout orchestré ; jamais pour une tâche simple (renvoyer alors à Clone ou Invocation).
- **Paramètres essentiels :** mission complète, étapes retenues et écartées (avec motif), preuves par étape, repli modèle explicite en headless.
- **Exemple d’usage :** fonctionnalité complète multi-domaines : STELLA/Ultimate séquence recherche, exécution, validation et capitalisation glossaire — en profondeur 1, jamais en imbrication.
