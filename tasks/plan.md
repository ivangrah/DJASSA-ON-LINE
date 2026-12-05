# Plan d’implémentation — Stabilisation, sécurisation financière et commits sur `main`

## Source

Diagnostic du 05/12/2026 : application locale fonctionnelle, mais working tree très chargé, double canal wallet/payout non résolu, consultation GeniusPay dépendante de gabarits vides, ancienne configuration de frais coexistante, absence de tests frontend/mobile, configuration locale non adaptée à la production et suites à relancer sur l’état actuel.

## Décisions autonomes du chef de projet

- Aucune question de clarification pendant l’exécution ; seuls un risque de perte de données, un secret en clair ou une impossibilité technique bloqueraient un lot.
- `main` est l’ancêtre de `docs/cahier-des-charges` (0 commit propre à `main`, 12 commits sur la branche de travail). Les lots seront committés proprement puis `main` sera avancée en fast-forward ; aucun push.
- Le wallet devient le registre unique de vérité : le payout Mobile Money est un retrait du wallet, avec débit atomique avant appel externe et compensation idempotente en cas d’échec. Aucun double règlement wallet + payout.
- Aucune URL GeniusPay de consultation n’est inventée : les gabarits restent configurables et l’absence de gabarit produit un statut « non vérifiable », jamais un faux succès.
- La configuration historique `frais_escrow_pct` sera supprimée/alignée après vérification de ses appelants.
- Les artefacts vidéo générés (frames, snapshots, caches) ne sont pas committés ; seuls les sources/specs/fichiers de production vidéo explicitement utiles le seront, après inventaire.
- Aucun `.env` ni secret n’est committé.

## Tâches

### Lot 0 — Inventaire Git et préparation des commits
- Classer les fichiers modifiés et untracked par domaine : auth/livreur, escrow/GeniusPay, catalogue/publicités, gateway/contrats, frontend web/mobile, agents/audits/docs, production/scripts, vidéo/design.
- Critère : chaque fichier du `git status` est rattaché à un lot ou explicitement exclu (artefact généré).
- Vérification : `git status --porcelain`, `git diff --stat`.

### Lot 1 — Audit sécurité pré-commit
- Vérifier qu’aucun `.env`, secret, PIN, clé ou valeur sensible n’est suivi ou sur le point d’être ajouté.
- Critère : aucun secret en clair dans le diff des lots à committer.
- Vérification : recherches ciblées sans affichage des valeurs, `git ls-files`, `git check-ignore`.

### Lot 2 — Wallet registre unique (escrow)
- Le crédit wallet à la libération reste idempotent.
- Le payout exige un solde wallet suffisant, débite atomiquement avant l’appel GeniusPay, et compense une seule fois si le payout échoue.
- Double payout et double dépense impossibles sous concurrence.
- Critère : invariant testé — un bénéficiaire ne peut recevoir à la fois un crédit wallet conservé et un payout Mobile Money pour le même droit.
- Vérification : tests escrow ciblés puis suite complète du service.

### Lot 3 — Durcissement GeniusPay et alignement des frais
- Supprimer/aligner l’ancien paramètre de frais après recherche d’appelants.
- Conserver les gabarits de consultation configurables ; aucune URL inventée.
- Verrouiller le payload payout et les conversions FCFA ↔ centimes par tests.
- Critère : aucun ancien taux par défaut concurrent dans la configuration active ; absence de gabarit = « non vérifiable ».
- Vérification : tests GeniusPay/Frais + suite escrow.

### Lot 4 — Gateway et contrats
- Vérifier les locations nginx, `auth_request`, `X-User-Id`/`X-User-Role`, les routes admin/refund/payout/remise et la séparation interne 8081.
- Critère : chaque route publique ou admin utilisée est déclarée et routée ; `/internal` public reste fermé.
- Vérification : `nginx -t`, `php artisan route:list` des services concernés, relecture du JSON de routes.

### Lot 5 — UI/UX frontend avec skills adaptés
- Skills à appliquer : `react-ui-djassa` ( charte projet), `web-design-guidelines`, `break-ui`.
- Auditer l’accueil, les publicités, les pages clé, les états vides/erreur, le focus clavier, les contrastes et les cibles tactiles.
- Ajouter ou exécuter des smoke tests automatisés adaptés à l’infrastructure déjà présente ; build et lint obligatoires.
- Critère : build vert, lint vert, parcours critiques vérifiés sur desktop et mobile.

### Lot 6 — Préparation production
- Créer un override production séparé du compose de développement : refus des secrets par défaut, variables requises, healthchecks et limites de logs.
- Conserver le compose local inchangé dans son usage courant.
- Critère : `docker compose config` valide sans secret de développement utilisé silencieusement en mode production.
- Vérification : validation compose + smoke des conteneurs existants.

### Lot 7 — Revue DBA des migrations et contraintes
- Vérifier les migrations auth/escrow/catalogue, les contraintes CHECK, index uniques et l’absence d’opération destructive non maîtrisée.
- Critère : schéma wallet/reversements/missions cohérent et requêtes critiques indexées.
- Vérification : inventaire des migrations, contrôles en base de test/dev sans destruction.

### Lot 8 — Vérification complète
- Suites PHPUnit auth, escrow, catalogue, notification-chat et troc ; `test/run-all.sh` si son environnement le permet.
- Frontend web : lint + tests/smoke + build. Mobile : contrôles disponibles sans casser Expo.
- Gateway : `nginx -t` et healthchecks.
- Critère : résultats exacts consignés ; tout échec est corrigé ou explicitement bloquant avec preuve.

### Lot 9 — Commits par lots sur `main`
- Commits séparés et en français : agents/audits/docs, auth/livreur/OTP, escrow/frais/refund/payout/wallet, catalogue/publicités, gateway/contrats, frontend web/mobile, production/scripts, vidéo utile.
- Avancer `main` en fast-forward après chaque groupe validé ou à la fin sur l’ensemble validé, sans push.
- Critère : `main` contient les lots ; le working tree final ne contient que les exclusions documentées.

## Dépendances

- Lot 2 dépend de l’état actuel escrow/auth déjà présent dans le working tree.
- Lot 4 dépend des routes finales des Lots 2–3 pour la déclaration définitive.
- Lot 8 dépend des Lots 2–7.
- Lot 9 dépend du Lot 8 pour chaque lot committé.

## Risques et parades

| Risque | Parade |
|---|---|
| Confusion dans l’arbre très chargé | Inventaire Lot 0 et commits par chemins explicites, jamais `git add -A` aveugle |
| Double paiement wallet/payout | Registre unique, verrou transactionnel, index unique et tests de concurrence |
| Fausse disponibilité GeniusPay | Gabarits vides = non vérifiable, aucune URL inventée |
| Secret accidentellement committé | Audit Lot 1 avant chaque ajout |
| Régression frontend | Build, lint, smoke tests et revue charte avant commit |
| Casse du compose local | Override production séparé et validation `docker compose config` |

## Critère de fin

Tous les problèmes du diagnostic sont traités ou explicitement classés comme dépendance externe non inventable (documents/endpoints GeniusPay réels), les tests pertinents sont verts avec preuves fraîches, les commits par lots sont présents sur `main`, et aucun secret ni arte893 généré n’est committé.
