# ADR 0002 — Base de calcul des frais : majoration de T (1 % + 100 XOF + frais opérateur)

- **Statut :** acceptée (grille validée par le propriétaire du projet le 2026-12-04, appliquée au code)
- **Date :** 2026-12-05

## Contexte

La SPEC séquestre (§10) définissait les montants `N` (bloqué net), `F` (frais GeniusPay) et `T` (total payé par l’acheteur) avec un taux communiqué de 1 % resté « à confirmer » pour la base de calcul, les frais fixes et l’arrondi. Dans le même temps, l’ancien code appliquait un taux par défaut de 3 % (`frais_escrow_pct`), sans fixe ni répartition par opérateur : deux vérités coexistaient pour le même calcul d’argent. La grille du 2026-12-04 a tranché les valeurs ; restait à fixer la **base de calcul** pour que le net bloqué soit toujours au moins `N`.

## Décision

1. **Grille validée :** frais GeniusPay de **1 % + 100 XOF fixe par transaction**, plus le **frais opérateur de la gateway retenue** (table par opérateur, configurable).
2. **Base de calcul par majoration :** les frais étant prélevés sur le montant encaissé `T`, on calcule `T = ceil((N + fixe) / (1 − (taux GeniusPay + taux opérateur)))` et `F = T − N`, de sorte que le net reçu après frais soit toujours au moins `N`. Cas simplifié sans fixe ni opérateur : `T = ceil(N / 0,99)` pour 1 %.
3. **Commission plateforme :** **0 pour un vendeur particulier** ; **5 % du prix, minimum 100 FCFA, pour un vendeur Pro** uniquement — toujours configurables, jamais en dur dans le calcul.
4. **À distinguer (non tranché par la grille) :** l’application éventuelle de frais aux **versements** (payouts) reste un point ouvert de la SPEC §10 ; elle ne doit pas être confondue avec les frais opérateur d’encaissement ci-dessus.

## Conséquences

- **Positive :** une seule formule pour `T`, `F` et la répartition GeniusPay/opérateur, identique entre l’affichage avant paiement, le montant envoyé au fournisseur et les tests.
- **Positive :** les taux restent configurables sans redéploiement ; la majoration garantit l’invariant `N = versé vendeur + versé livreur + commission + remboursé` après frais.
- **Négative / contrainte :** le total payé par l’acheteur dépend de la gateway retenue — l’opérateur doit être figé à la création de la transaction et affiché avant paiement, jamais recalculé après coup.
- **Négative / contrainte :** tout changement de grille (taux, fixe, table opérateur) est une décision financière : il se consigne ici (nouvel ADR remplaçant celui-ci) plutôt que par un simple changement de défaut de configuration.

## Sources

- Grille et décisions validées : `audits/tarifs-geniuspay-confirme_2026-12-04.md:5` (1 % + 100 XOF), `:25-26` (commission 0 particulier / 5 % min 100 Pro), `:34` (impact technique sur la config).
- Calcul : `services/escrow-payment-service/app/Services/FraisService.php:32-40` (taux cumulé, fixe, majoration), `:68-77` (commission Pro seule).
- Configuration appliquée : `services/escrow-payment-service/config/services.php:31-52` (section `frais`).
- Règle économique alignée : `documents/SPEC-SEQUESTRE-PIN.md` §10 (corrigée le 2026-12-05 vers cette grille) ; conception du 25/11 marquée obsolète en tête de `documents/CONCEPTION-MVP-ESCROW-FRAIS.md`.
- Diagnostic d’origine : `audits/diagnostic/secretaire-2026-12-05.md` (§1.1, §2.2).
