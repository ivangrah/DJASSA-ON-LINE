# Guide VEGAPUNK — STELLA, V1→V6, satellites

> Guide d’usage du skill global `vegapunk` et de l’agent complémentaire `stella`. Le chef de projet reste l’orchestrateur principal ; STELLA le seconde sur les missions complexes.

## 1. Quand invoquer STELLA, quand le chef seul suffit

| Situation | Conduite |
|---|---|
| Tâche mono-domaine bornée (une correction, un audit ciblé, une question) | **Chef seul** (ou le spécialiste direct) : appliquer V1 + V2 + V5 mentalement, sans invoquer STELLA |
| Mission multi-domaines (ex. backend + sécurité + déploiement) dépassant un seul agent | **Invoquer STELLA** par `subagent` avec un brief complet et autonome |
| Demande explicite de second regard structuré (analyser → expérimenter → exécuter → valider) | **Invoquer STELLA** |
| Hypothèse risquée à tester avant de toucher le réel (spike, prototype) | **Invoquer STELLA** : V3 expérimente à petit prix, en projet temporaire isolé |
| Les mots STELLA, VEGAPUNK, satellites ou V1-V6 apparaissent | **Charger le skill `vegapunk`** et appliquer la méthode |

STELLA ne doit jamais devenir l’agent par défaut ni le mode principal : son invocation est toujours explicite, et le chef arbitre chaque livraison.

## 2. Méthode V1→V6 et livrables par phase

| Phase | Travail | Livrable vérifiable |
|---|---|---|
| **V1 Discovery** | Explorer en lecture seule (read/glob/grep) ; chercher d’abord dans le glossaire du projet (`search` dans le domaine concerné) | Note de périmètre : fichiers lus, risques, inconnues, résultat de la recherche glossaire cité (même « aucun résultat ») |
| **V2 Intelligence** | Décider qui intervient (satellites), dans quel ordre, avec quelles preuves ; périmètres disjoints ou séquencés | Plan d’intervention phase par phase, preuves attendues nommées avant exécution |
| **V3 Experimentation** | Tester les hypothèses risquées à petit prix : prototype ou projet temporaire isolé, jamais sur le réel si c’est réversible | Commande + résultat brut daté, ou hypothèse invalidée avec sa correction |
| **V4 Engineering** | Déléguer aux satellites-alias par `subagent`, profondeur 1, briefs autonomes ; suivre les résultats | Fichiers produits + tests réels de chaque satellite, commandes et résultats exacts |
| **V5 Validation** | Rejouer les preuves de V2 (pas les recopier), relire les livraisons en croisé, lister les contradictions | Rapport de validation : verdict par livrable, preuves rejouées ; le chef arbitre les désaccords |
| **V6 Capitalization** | Capitaliser dans le glossaire par `add` (append-only, `--source fichier:ligne`) | Entrées ajoutées (titres + sources) relues par `search`, ou mention explicite « rien à capitaliser » |

Petites missions : V1 + V2 + V5 (+ V6 si leçon durable). Jamais de bureaucratie disproportionnée.

## 3. Table complète des satellites-alias

| Satellite | Rôle | Agent(s) existant(s) |
|---|---|---|
| SHAKA | Architecture / logique | `backend` + `chef-de-projet` |
| LILITH | Sécurité / risques | `cybersecurite` |
| EDISON | Innovation / recherche | `frontend-uiux` + `deploiement-cloud-ia` |
| PYTHAGORAS | Analyse / raisonnement | `dba` + `chef-de-projet` |
| ATLAS | Exécution | `backend` + `testeur` |
| YORK | Ressources / optimisation | `deploiement-cloud-ia` |

Aucun satellite n’est un agent séparé : ce sont des alias de rôle vers les agents existants. Un nouvel agent dédié ne se créerait que si un test prouve un manque réel.

## 4. Profondeur 1 — la règle qui évite les chaînes

STELLA délègue aux satellites par `subagent` direct, et le chef délègue de même : **un niveau de délégation suffit**. Aucun sous-agent de sous-agent, aucune chaîne, aucune boucle. Pour poursuivre un échange, réutiliser la session du satellite (`sessionID`) en follow-up plutôt que recréer un contexte. Deux intervenants ne touchent jamais les mêmes fichiers en parallèle : périmètres disjoints dès V2, sinon séquence.

## 5. Gestion du quota modèle

Le modèle par défaut gratuit peut tomber en `provider.free-limit` (HTTP 429, réinitialisation après plusieurs heures). En exécution headless via le bridge, le repli est le modèle `AGENCE_MODEL_FALLBACK` (défaut `opencode/tinsel-alpha-free`) : **une seule** relance automatique sur free-limit. Règles pratiques :

- ne jamais promettre une longue exécution headless sans ce garde-fou ;
- signaler le vrai message d’erreur plutôt que relancer en boucle ;
- hors bridge, relancer avec `--model <fallback>` seulement si c’est autorisé par le chef.

## 6. Exemples concrets de missions

**Exemple 1 — Revue de stabilisation multi-domaines (mission type STELLA).** Le working tree est chargé et plusieurs agents ont déjà produit du code en parallèle. Le chef invoque STELLA : V1 lit l’inventaire Git et les rapports d’audit existants (sans les réécrire), V2 alloue les vérifications (LILITH/cybersecurite pour l’escrow, ATLAS/testeur pour rejouer les suites), V3 valide une hypothèse risquée en projet temporaire, V4 fait produire les lots séparés, V5 rejoue toutes les preuves et tranche les contradictions, V6 capitalise erreurs et décisions dans le glossaire. Livrable final : un rapport de validation arbitré par le chef, pas un commit sauvage.

**Exemple 2 — État des lieux sécurité d’un service (petite mission, chef seul + skill).** Un seul domaine (sécurité/escrow) et un périmètre borné : pas d’invocation STELLA nécessaire. Le chef charge `arcane-magic-analysis`, mobilise `cybersecurite` en lecture seule, obtient des constats prouvés `fichier:ligne`, puis décide — ou non — d’ouvrir un lot de correction séparé.

**Exemple 3 — Mission déléguée au bridge.** Une quête ouverte dans une fiche de mission (voir le skill `extension-quest`) est déléguée à l’agence virtuelle : le bridge lance le job en headless, la fiche reçoit l’identifiant de job, et la clôture exige les mêmes preuves qu’en mode interactif — le canal change, pas le niveau de preuve.
