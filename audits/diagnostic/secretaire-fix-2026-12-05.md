# Remédiation documentaire du diagnostic documentation/contrats — boucles 1 à 3

> **Décision du chef appliquée :** corriger la documentation vers le code réel (le code fait foi ; les écarts non tranchés sont signalés, pas lissés). **Périmètre respecté :** seuls les documents listés ci-dessous ont été édités/créés — aucun code, aucun rapport diagnostic/Phase 1 existant modifié. Aucun commit/push, aucun secret.
> **Glossairesearch avant travaux :** `wallet registre frais T FR-56` (domaine `docs`) → **aucun résultat** (cohérent avec le diagnostic : ces décisions n’y étaient pas capitalisées). Entrée d’ajout après livraison : voir §6.

## Boucle 0 — preuves « avant »

| Contrôle | Résultat avant |
|---|---|
| `UNIQUE(transaction_ref)` strict dans le cahier | **3 occurrences** (`cahier:206`, `:410`, `:508`) |
| SPEC : « À CONFIRMER » / « 3 % » | `SPEC-SEQUESTRE-PIN.md:109` (« À CONFIRMER ») ; conception du 25/11 : 3 % par défaut (`CONCEPTION-MVP-ESCROW-FRAIS.md:71,133,191,216`) |
| README catalogue : routes `/api/v1/catalog/…` | **6 occurrences**, aucune route réelle correspondante |
| INDEX vs `ls` réel (`audits/**/*.md`) | 48 fichiers, 15 entrées, **33 manquants** |

## Boucle 1 — corrections principales

### Fichiers édités

- **`documents/cahier_des_charges_djassa_online.md`** — FR-56 (`:206`) réécrit sur le réel : index unique **partiel** « une mission active par transaction » (`WHERE statut NOT IN ('refusee','annulee')`), statuts avec `echec`, transitions complètes (`echec → en_cours` reprise), refus terminal réattribuable, `motif_refus`, compteur `tentatives` **max 3, reprise refusée en 409** au-delà (mission annulée avec motif), note de sources code en fin de ligne. Échos alignés : tableau des données (`:410`) et réconciliation §14 (`:508`).
- **`documents/SPEC-SEQUESTRE-PIN.md`** — §10 : définition de `F` remplacée par la grille validée (**1 % + 100 XOF + frais opérateur selon la gateway**, renvoi `audits/tarifs-geniuspay-confirme_2026-12-04.md` et config `frais`) ; formule de majoration de `T` généralisée (`ceil((N + fixe) / (1 − taux cumulé))`) ; proposition commission remplacée par la décision validée (**0 particulier / 5 % min 100 Pro**) ; exemple chiffré étiqueté « cas simplifié / vendeur Pro ».
- **`documents/CONCEPTION-MVP-ESCROW-FRAIS.md`** — bandeau « Obsolète — remplacée par SPEC §10 + ADR 0002 » ajouté en tête uniquement ; le reste du document du 25/11 est intact (historique).
- **`services/catalog-boutique-service/README.md`** — section Endpoints réécrite vers les routes réelles du service (lues dans `routes/api.php` et contrôlées au gateway `nginx.conf` + `api-gateway.routes.json`) : `/products`, `/boutiques`, `/souhaits`, `/publicites` en lecture/écriture, admin catalogue et publicités. **Choix motivé :** le fichier est un README **vivant** (responsabilité, événements et sécurité encore actuels), pas une archive — correction des routes plutôt que marquage historique ; une note signale que le JSON gateway ne déclare pas encore toutes les routes catalogue de base.
- **`audits/INDEX.md`** — entrées ajoutées au format existant : 7 rapports `formation/` manquants, section Diagnostics (8 rapports), section VEGAPUNK+ARCANE (12 guides + 5 rapports Phase 1 + `tests/README.md`).

### Fichiers créés

- **`documents/adr/0001-registre-wallet-unique.md`** — wallet registre unique, wallet→payout avec débit atomique avant appel externe et compensation unique (sources code citées).
- **`documents/adr/0002-base-frais-t.md`** — base de calcul de `T` par majoration sur la grille 1 % + 100 XOF + opérateur, commission Pro seule (sources : tarifs du 04/12, `FraisService`, config). Aucun modèle ADR n’existait dans le dépôt (seuls des gabarits vendor) : format simple Titre/Statut/Contexte/Décision/Conséquences/Sources retenu, numérotation monotone.

### Preuves « après boucle 1 »

```text
SPEC « 3 % » : 0   ·   SPEC « À CONFIRMER » : 0   ·   cahier UNIQUE strict : 0 (unique partiel : 2)
catalogue anciennes routes /api/v1/catalog/ : 0   ·   ADR : 0001, 0002 présents
INDEX : 51 fichiers .md, 0 manquant hors le présent rapport (indexé d’avance) ;
        2 rapports *-fix d’agents parallèles apparus pendant la boucle (voir boucle 2)
```

## Boucle 2 — résiduel corrigé

Le re-contrôle a trouvé trois dérives encore corrigeables dans le périmètre, toutes prouvées par le code :

- **`documents/cahier_des_charges_djassa_online.md` FR-48 (`:194`) et son écho §14 (`:499`)** — l’ancienne « commission de 10 % pour particuliers et Pro » contredisait la grille validée ; remplacée par « 0 particulier / 5 % min 100 FCFA Pro seulement » (les montants d’abonnement 0 / 5 000 FCFA sont inchangés : prix Pro confirmé dans le code, `Abonnement.php:19`).
- **`documents/SPEC-SEQUESTRE-PIN.md` §6** — `echec_livraison` (nom inexistant dans le code) remplacé par le statut réel `echec` (tableau des situations et machine d’états) ; « nombre maximal de tentatives [À DÉCIDER] (recommandation : 2) » remplacé par **3 validé** (`MAX_TENTATIVES`, 409 au-delà) ; « maximum de missions actives [À DÉCIDER] » remplacé par **3 validé** (`MAX_MISSIONS_ACTIVES`).
- **`audits/INDEX.md`** — lignes ajoutées pour les rapports `*-fix` parus entre-temps (`dba-fix`, `reseau-fix`, `deploiement-fix`, et le présent rapport).

**Preuves « après boucle 2 » :** commission 10 % au cahier : **0** (la seule occurrence restante de « 10 % » est la mention historique « l’ancienne mention est abandonnée », `:499`) ; `echec_livraison` dans la SPEC : **0** ; INDEX : **0 manquant** sur l’état du dossier au contrôle (51 fichiers), seul lien en attente = le présent rapport, créé dans cette boucle.

## Boucle 3 — vérification finale

Relance des mêmes greps après rédaction du présent rapport : SPEC « 3 % » **0**, « À CONFIRMER » **0**, `echec_livraison` **0** ; cahier `UNIQUE(transaction_ref)` strict **0**, commission 10 % **0** ; README catalogue anciennes routes **0** ; bandeau d’obsolescence présent (1). Le contrôle INDEX vs `ls` réel a trouvé un résiduel corrigeable apparu en parallèle pendant la boucle — `diagnostic/cybersecurite-fix-2026-12-05.md` non indexé — **corrigé en boucle 3** par l’ajout de sa ligne à `audits/INDEX.md` ; re-contrôle après correction : 0 manquant, 0 lien cassé sur l’état du dossier au moment du contrôle (53 fichiers `.md` sous `audits/`).

## Résiduels (signalés, non lissés, hors périmètre éditable ou non tranchés)

1. **Conception du 25/11 :** les 5 mentions « 3 % » du corps subsistent **volontairement** sous le bandeau d’obsolescence (consigne : ne pas toucher au reste) — à ne jamais citer comme référence vigente.
2. **SPEC §10, frais de versement :** l’application de frais aux payouts reste **[À VÉRIFIER dans le contrat]** (`SPEC:137`) — distincte des frais opérateur d’encaissement validés ; le code ne déduit pas de frais de versement à ce titre.
3. **SPEC, points [À DÉCIDER] restants** (`:70` coût d’une tentative ratée, `:78-81` effets des délais, `:91-92` partiels/conséquences, `:97` troc pur sans confirmation, `:140` commission troc/soulte, `:148` recouvrement `L`) : aucune preuve dans la grille du 04/12 ni dans le code lu en boucle 2 ne permet de les trancher proprement — ils restent ouverts, tels quels.
4. **Gateway JSON incomplet pour le catalogue de base :** `routes/api-gateway.routes.json` ne déclare pas `GET /products`, le CRUD boutiques/souhaits, etc. (il couvre `mine`, `dashboard`, publicités). Fichier hors périmètre éditable de ce lot ; écart signalé dans le README catalogue corrigé.
5. **CHANGELOG par service : 0/5, inchangé.** Hors périmètre (créer 5 changelogs = lot dédié, arbitrage chef sur le format racine unique vs par service) — laissé en résiduel motivé.
6. **Schémas `models/` et README escrow :** le diagnostic P1 (`livraison.schema.json` absent, `user.schema.json` en `additionalProperties: true`, README escrow « Phase 2 » sans routes admin) n’est **pas** dans le périmètre éditable de cette boucle (seuls le cahier, la SPEC, l’INDEX, les ADR et le README catalogue l’étaient) — résiduels à traiter dans un lot contrats dédié.
7. **README catalogue, section Tests :** la checklist « Tests Feature attendus » non cochée est laissée telle quelle (hors correction de routes) ; les tests réels du service n’ont pas été relus dans ce lot.

## Glossaire

Recherche avant travaux : `wallet registre frais T FR-56` (docs) → aucun résultat. Ajout après livraison : 1 entrée `docs/fonctionnalite` décrivant cette remédiation, source = le présent rapport (voir retour au chef pour le hash). Aucun commit/push effectué ; aucun secret manipulé.
