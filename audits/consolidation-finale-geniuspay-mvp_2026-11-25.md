# Consolidation finale — modèle MVP GeniusPay (lecture seule, 25/11/2026)

## 1. Cohérence des orientations avec la SPEC et le code Escrow

### 1.1 Orientations validées par la SPEC

| Orientation | SPEC § | Code Escrow | Conforme |
|---|---|---|---|
| Remboursement partiel avec commande maintenue → conserver le solde | § 10 (remboursement total avant livraison = `held → refunded`) | `Transaction::ESCROW_REFUNDED` existe ; `marquerEchec`/`marquerHeld` existent | ✔ (règle à ajouter pour le partiel) |
| Annulation définitive → rembourser le solde restant à l'acheteur | § 10 (remboursement total) | `creditWallet` existe | ✔ |
| Litige ouvert → bloquer les fonds concernés | § 10 (held → disputed) | `ESCROW_DISPUTED` existe | ✔ |
| Remboursement après distribution → plateforme finance dans la limite de sa trésorerie | SPEC § 10 (F rendus si faute non acheteur) | `creditWallet` existe | ⚠️ (mécanisme de trésorerie à définir) |
| Trésorerie insuffisante → suspendre + intervention manuelle | — | — | ⚠️ (nouvelle règle, pas dans le code) |
| Double remboursement → idempotence | — | `idempotency_key` existe | ✔ (à étendre aux remboursements) |
| Aucun déblocage sans preuve de remise | SPEC § 10 (PIN prouve la remise) | `verifierPin` existe | ✔ |
| Aucun mouvement financier sans fonds disponibles et traçabilité | — | `WebhookLog` existe (reference, payload_hash, traite_le) | ✔ (à étendre) |

### 1.2 Écarts identifiés

- **E1** : le code crédit le vendeur du montant complet (`creditWallet(vendeur, montant)`), pas du montant net de frais (`montant - frais_escrow`). Corrigé dans la conception (§ 3.1).
- **E2** : le taux par défaut est 3 % (`GENIUSPAY_FRAIS_ESCROW_PCT=3`) vs 1 % dans la SPEC. À aligner avec le contrat.
- **E3** : le webhook ne lit pas les frais réels. À implémenter (rapprochement).
- **E4** : `frais_escrow` est stocké mais jamais déduit. À corriger (`creditWallet(vendeur, montant - frais_escrow)`).
- **E5** : pas de mécanisme de trésorerie pour financer les remboursements après distribution. À définir (Option A pour MVP).

## 2. Statuts et transitions nécessaires

### 2.1 Statuts existants (Transaction.php)

- `initiated`, `held`, `released`, `refunded`, `failed`, `disputed` (const L33-38).

### 2.2 Transitions nécessaires pour le MVP

| Transition | Déclencheur | Condition |
|---|---|---|
| `initiated → held` | webhook GeniusPay succès | montant et devise vérifiés |
| `held → released` | PIN valide (acheteur ou vendeur selon mode) | statut = held, pin_attempts < 5 |
| `held → refunded` | vendeur n'a pas livré dans le délai, ou annulation acceptée | statut = held |
| `held → disputed` | signalement d'un problème, 5 échecs de PIN, délai dépassé | statut = held |
| `disputed → released` ou `disputed → refunded` | arbitrage admin | statut = disputed |

### 2.3 Nouveaux statuts proposés (MVP)

- `remboursement_partiel` : transaction avec remboursement partiel effectué, commande maintenue.
- `solde_restant` : solde restant dans le séquestre après remboursement partiel.

### 2.4 Transitions pour le remboursement partiel

| Transition | Déclencheur | Condition |
|---|---|---|
| `held → remboursement_partiel` | remboursement partiel demandé et accepté | solde disponible ≥ montant remboursé |
| `remboursement_partiel → held` | nouvelle tentative de livraison | commande maintenue |
| `remboursement_partiel → refunded` | annulation définitive | solde restant remboursé à l'acheteur |

## 3. Invariants financiers et cas de concurrence

### 3.1 Invariants

1. `N = remboursement_acheteur + montant_vendeur + montant_livreur + commission_plateforme + solde_non_distribué`
2. `S ≥ 0` toujours (pas de solde négatif).
3. `frais_deduits` flag (boolean, default false) mis à true après la première déduction.
4. `idempotency_key` unique par transaction (pas de double-clic).
5. Clé `(reference, event_id)` pour l'idempotence webhook.

### 3.2 Cas de concurrence

- **Double remboursement** : verrou transactionnel (`lockForUpdate`) sur la ligne de transaction + vérification `S ≥ R` dans la transaction.
- **Double webhook** : idempotence par clé `(reference, event_id)` — ignorer si déjà traité.
- **Double versement** : flag `frais_deduits` + `lockForUpdate` sur la ligne de transaction.
- **Concurrence attribution/suspension** : verrou ligne livreur (`lockForUpdate`) + check statut dans la transaction (déjà corrigé en étape 7).

## 4. Décisions métier validées vs propositions en attente

### 4.1 Décisions validées (par la SPEC v2)

- Frais GeniusPay payés par l'acheteur (§ 10).
- Commission commerciale 5 % prélevée sur la part du vendeur (§ 10).
- Frais de livraison partagés moitié-moitié (§ 10).
- PIN appartient à l'acheteur (§ 2).
- 5 erreurs de PIN → litige (§ 2).
- Aucune libération automatique sans preuve de remise (§ 2).
- Troc = double confirmation (§ 2).
- 12 critères d'acceptation (§ 13).

### 4.2 Propositions en attente d'approbation (marquées [À DÉCIDER])

1. **Qui paie les frais d'échec** : recommandation « acheteur absent → acheteur supporte la livraison, livreur payé `L` prélevé sur `N` ».
2. **Répartition frais GeniusPay/Mobile Money** : tarif réel vs 3 %, frais fixes éventuels, arrondi — [À VÉRIFIER dans le contrat].
3. **Litiges partiels** : [À DÉCIDER].
4. **Base de calcul** : montant encaissé vs montant brut — [À VÉRIFIER dans le contrat GeniusPay].
5. **Taux GeniusPay réel** : 1 % (SPEC) vs 3 % (code par défaut) — à aligner avec le contrat.
6. **Remboursement après versement** : Option A (plateforme absorbe) vs Option B (clawback).
7. **Frais non récupérables** : Option A (plateforme absorbe) vs Option B (déduire `F` du remboursement).
8. **Remboursement supérieur au solde** : refuser vs rembourser le solde restant.
9. **Double webhook** : ignorer vs rejeter.
10. **Arrondis** : floor vs ceil vs round.
11. **Commission minimale** : [À DÉCIDER], pour qu'une petite vente ne soit jamais à perte.
12. **Max missions par livreur** : [À DÉCIDER].

### 4.3 Orientations MVP proposées (à valider)

1. Remboursement partiel avec commande maintenue → conserver le solde dans le séquestre.
2. Annulation définitive → rembourser le solde restant à l'acheteur.
3. Litige ouvert → bloquer les fonds concernés.
4. Remboursement après distribution → plateforme finance dans la limite de sa trésorerie réellement disponible.
5. Trésorerie insuffisante → suspendre l'opération et déclencher une intervention manuelle.
6. Double remboursement → interdit par idempotence.
7. Aucun déblocage sans preuve de remise.
8. Aucun mouvement financier sans fonds disponibles et traçabilité.

## 5. Dépendances avec GeniusPay

| Dépendance | Statut | Impact |
|---|---|---|
| Frais GeniusPay | Non appliqués (frais calculés mais pas envoyés/prélevés) | Bloquant pour la conformité § 10 |
| Remboursements | Non implémentés (pas de route `refund`) | Bloquant pour les litiges |
| Libération des fonds | Implémentée (`releaseFunds` + `creditWallet`) | Fonctionnelle, mais `creditWallet` crédite le montant complet (pas net de frais) |
| Versements | Implémentés (`creditWallet` vendeur, `creditWallet` livreur) | Fonctionnels, mais montant incorrect (pas déduction des frais) |
| Webhook | Implémenté (HMAC + idempotence) | Fonctionnel, mais ne lit pas les frais réels |

## 6. Plan d'implémentation découpé en lots

### Lot 1 — Calcul financier (pepper + démarrage d'abord)

1. `app/Services/GeniusPayService.php` — ajouter `montantTotalAcheteur()` ; conserver `fraisEscrow()`.
2. `config/services.php` — aligner `'frais_escrow_pct'` avec le taux réel (1 % ou 3 % selon contrat).
3. `app/Http/Controllers/PaymentController.php` — calculer `T`, envoyer `T` à GeniusPay, afficher `T` à l'acheteur, enregistrer `montant = N` et `frais_escrow = F`.
4. `app/Models/Transaction.php` — ajouter champs `frais_geniuspay_reels`, `frais_geniuspay_statut`, `frais_geniuspay_calcule_le`, `frais_deduits`.
5. Migration (différée) — ajouter les nouveaux champs.
6. `app/Http/Controllers/InternalController.php` — conserver `frais_escrow => 0` (mock).

**Critères de validation :** test unitaire `fraisEscrow(20000) = 600` ; test unitaire `montantTotalAcheteur(20000)` = `T` ; test feature `PaymentController::init` envoie `T` à GeniusPay.

### Lot 2 — Paiement et affichage

7. `app/Http/Controllers/WebhookController.php` — lire les frais réels du payload si disponibles ; sinon marquer `divergent` + alerter.
8. `app/Services/EscrowService.php` — `verifierPin()` : `creditWallet(vendeur, $tx->montant - $tx->frais_escrow)` ; flag `frais_deduits = true`.
9. Frontend — afficher `T` (total) à l'acheteur avant paiement.
10. Tests — ajouter les tests unitaires et feature listés.

**Critères de validation :** test feature webhook avec frais réels → statut `confirme` ; test feature webhook sans frais → statut `divergent` + alerte ; test feature double-clic → une seule transaction, frais déduits une fois ; test d'invariant `N = versé vendeur + versé livreur + commission + remboursé`.

### Lot 3 — Rapprochement et suivi

11. Job mensuel de rapprochement — comparer `frais_escrow` avec les frais réels prélevés par GeniusPay.
12. Dashboard admin — afficher les divergences `frais_geniuspay_statut = divergent`.
13. Alerting — notifier si divergence > seuil.

**Critères de validation :** job exécuté sans erreur ; dashboard affiche les divergences ; alerte envoyée si divergence > seuil.

### Lot 4 — Remboursements et litiges

14. Route `refund` — `POST /api/v1/escrow/transactions/{id}/refund` (admin uniquement).
15. `EscrowService::rembourser()` — remboursement total ou partiel, avec idempotence.
16. `EscrowService::ouvrirLitige()` — ouverture de litige avec motif et pièces.
17. `EscrowService::arbitrerLitige()` — arbitrage admin (released ou refunded).
18. Tests — ajouter les tests pour les remboursements et les litiges.

**Critères de validation :** test remboursement total avant livraison → `R = N`, `S = 0` ; test remboursement partiel → `R ≤ N`, `S = N − R` ; test double webhook → ignoré ; test remboursement après versement → plateforme absorbe (Option A).

## 8. Décisions métier validées (12 décisions)

Les 12 propositions [À DÉCIDER] de la § 4.2 sont désormais validées et transformées en décisions métier pour le MVP.

### 8.1 Décision 1 — Délais

- Préparation et remise par le vendeur : **24 heures**.
- Confirmation de réception par l'acheteur : **24 heures** après livraison.
- Ouverture d'un litige : **48 heures** après livraison.
- Le dépassement d'un délai ne constitue jamais, à lui seul, une preuve de livraison et ne déclenche pas un versement automatique sans preuve valable.

### 8.2 Décision 2 — Tentatives de livraison

- Maximum : **3 tentatives**.
- Chaque tentative doit être tracée : date, heure, motif et preuve éventuelle.
- Après 3 échecs, la mission passe dans un processus de traitement d'échec de livraison.

### 8.3 Décision 3 — Frais d'échec de livraison

La responsabilité détermine qui supporte les frais :

- Acheteur responsable : acheteur.
- Vendeur responsable : vendeur.
- Livreur responsable : livreur ou plateforme, selon les règles contractuelles.
- Cas indépendant des parties : traitement spécifique à définir.

Le paiement du livreur ne signifie pas automatiquement que le vendeur doit recevoir le prix du produit.

### 8.4 Décision 4 — Frais GeniusPay et Mobile Money

**Statut : EN ATTENTE DE VÉRIFICATION CONTRACTUELLE.**

Ne fixer aucun tarif définitif sans la grille tarifaire officielle.

Vérifier notamment :
- Frais GeniusPay.
- Frais Mobile Money.
- Éventuels frais fixes.
- Cumul ou inclusion des frais opérateur.
- Règles d'arrondi.

### 8.5 Décision 5 — Litiges partiels

- Les remboursements partiels sont autorisés dans le MVP.
- Ils nécessitent une validation manuelle.
- Si la commande continue, le solde restant demeure en séquestre.
- Aucun remboursement ne doit dépasser les fonds réellement disponibles et les financements externes effectivement autorisés.

### 8.6 Décision 6 — Missions par livreur

- Maximum **3 missions actives simultanément** par livreur.
- Une mission terminée ou annulée libère une place.
- Une mission en cours reste comptabilisée comme active.

### 8.7 Décision 7 — Commission minimale Djassa

- Commission standard : **5 % du prix du produit**.
- Commission minimale : **100 FCFA**.
- Formule indicative : maximum entre 5 % du prix du produit et 100 FCFA.
- La commission et son montant doivent être visibles avant paiement.

Vérifier la cohérence de cette commission avec les frais et les autres distributions.

### 8.8 Décision 8 — OPT-OUT vendeur

- Fonctionnalité reportée à **V2**.
- Pour le MVP, les frais GeniusPay restent entièrement à la charge de l'acheteur, conformément à la SPEC actuelle.
- Aucun partage 50/50 ne doit être implémenté dans le MVP.

### 8.9 Décision 9 — Base de calcul GeniusPay

**Statut : EN ATTENTE DE VÉRIFICATION CONTRACTUELLE.**

Déterminer si les frais sont calculés sur le montant brut, le montant net ou le montant total encaissé.

### 8.10 Décision 10 — Taux GeniusPay réel

**Statut : EN ATTENTE DE VÉRIFICATION CONTRACTUELLE.**

L'incohérence entre le taux de 1 % de la SPEC et le taux par défaut de 3 % dans le code doit rester explicitement signalée.

Ne choisir aucun taux définitif avant vérification du contrat.

### 8.11 Décision 11 — Remboursement après versement

**Option A retenue pour le MVP** : Djassa peut financer le remboursement avec sa propre trésorerie, uniquement si les fonds sont réellement disponibles.

Règles :
- Vérifier la trésorerie disponible avant toute opération.
- Ne jamais créer de solde négatif fictif.
- Si les fonds sont insuffisants, suspendre le remboursement automatique et transmettre le dossier en traitement manuel.
- Enregistrer séparément les sorties de trésorerie de Djassa et les mouvements du séquestre.
- Ne jamais présenter un remboursement financé par la plateforme comme un remboursement provenant du solde du séquestre.

Le clawback auprès des bénéficiaires est reporté à **V2**.

### 8.12 Décision 12 — Frais GeniusPay non récupérables

La prise en charge dépend de la responsabilité :

- Annulation imputable au vendeur : Djassa absorbe les frais non récupérables.
- Produit non conforme : Djassa absorbe les frais non récupérables.
- Litige remporté par l'acheteur : Djassa absorbe les frais non récupérables.
- Annulation injustifiée imputable à l'acheteur : les frais peuvent rester à sa charge, sous réserve d'une information préalable claire et de la validation juridique de cette règle.

Ne jamais déduire automatiquement les frais une deuxième fois du montant vendeur si GeniusPay les a déjà prélevés.

## 8.13 Hypothèses conservées

- Les 8 orientations MVP déjà validées (§ 4.3) sont conservées sans modification.
- Les 13 décisions déjà prises (§ 4.1) restent valides et non remplacées.
- L'invariant financier `N = remboursement_acheteur + montant_vendeur + montant_livreur + commission_plateforme + solde_non_distribué` reste inchangé.
- L'idempotence, l'interdiction des soldes négatifs, la traçabilité et le remboursement du solde lors d'une annulation définitive sont préservés.
- Le maintien du solde en séquestre lorsqu'une commande continue est préservé.
- Le blocage des fonds concernés pendant un litige est préservé.
- L'absence de versement automatique sans preuve valable de remise est préservée.

## 8.14 Points nécessitant une vérification contractuelle

- **Décision 4** : tarifs GeniusPay et Mobile Money (taux, frais fixes, cumul, arrondi) — en attente de la grille tarifaire officielle.
- **Décision 9** : base de calcul des frais (montant brut, net ou total encaissé) — à vérifier dans le contrat GeniusPay.
- **Décision 10** : taux GeniusPay réel (1 % dans la SPEC vs 3 % par défaut dans le code) — à aligner avec le contrat.

Ces trois points restent explicitement bloquants pour l'intégration financière définitive.

## 8.15 Contrôles de cohérence

1. Les délais ne déclenchent pas automatiquement un versement sans preuve de remise. ✔
2. Les frais de livraison ne sont pas payés deux fois (moitié-moitié, `L = La + Lv`). ✔
3. La commission minimale (100 FCFA) ne crée pas de distribution supérieure aux fonds disponibles (vérifier lors de l'implémentation). ⚠️
4. Les remboursements après versement sont financés par une trésorerie réellement disponible (Option A, avec suspension si insuffisant). ✔
5. Les frais GeniusPay ne sont jamais déduits deux fois (flag `frais_deduits`). ✔
6. Les remboursements partiels respectent le solde disponible et les règles de litige (validation manuelle + solde conservé). ✔
7. Les frais supportés par chaque partie sont clairement identifiés (acheteur = GeniusPay, vendeur = commission + part livraison, livreur = part livraison). ✔
8. Les points contractuels non vérifiés restent explicitement bloquants (Décisions 4, 9, 10). ✔

## 8.16 Contradictions découvertes

Aucune contradiction majeure découverte entre les 12 décisions et les 8 orientations MVP / 13 décisions déjà prises.

Points de vigilance :
- La commission minimale (100 FCFA) pourrait, pour de très petites ventes, dépasser la commission standard de 5 % — à vérifier lors de l'implémentation que la distribution totale ne dépasse pas `N`.
- Le taux GeniusPay (1 % vs 3 %) reste non résolu — ne pas implémenter de taux définitif sans vérification contractuelle.

## 8.17 Conditions restantes avant implémentation

1. Vérification contractuelle des tarifs GeniusPay et Mobile Money (Décisions 4, 9, 10).
2. Validation juridique de la règle « frais à la charge de l'acheteur en cas d'annulation injustifiée » (Décision 12).
3. Validation de la règle « acheteur absent → acheteur supporte la livraison » (Décision 3) avec l'équipe produit.
4. Confirmation de la base de calcul des frais (montant brut/net/encaissé) dans le contrat GeniusPay.

## 8.18 Verdict final

**Décisions métier documentées et prêtes pour validation finale** — sous réserve des 4 conditions listées en § 8.17 (vérification contractuelle + validation juridique + validation produit).

**Bloquants identifiés :**
- Décision 4 (tarifs GeniusPay/Mobile Money) — en attente de vérification contractuelle.
- Décision 9 (base de calcul) — en attente de vérification contractuelle.
- Décision 10 (taux GeniusPay réel) — en attente de vérification contractuelle.
- Décision 12 (frais non récupérables en cas d'annulation injustifiée) — en attente de validation juridique.

**Arrêt — aucune modification applicative, aucune migration, aucun test, aucun commit, aucun push. J'attends ton autorisation explicite avant toute implémentation.**","oldString":"## 7. Verdict\n\n**Prêt pour validation métier** — sous réserve de validation des 12 décisions [À DÉCIDER] listées en § 4.2.\n\n**Bloquant restant :** aucune décision [À DÉCIDER] n'est validée. Sans validation, l'implémentation ne peut pas commencer.\n\n**Arrêt — aucune modification, aucune migration, aucun test, aucun commit, aucun push. J'attends ton autorisation explicite.**","path":"/home/aizen/DJASSA ON LINE/audits/consolidation-finale-geniuspay-mvp_2026-11-25.md"})
[Tool result]: Edited services/auth-subscription-service/app/Services/MissionLivreurService.php (1 replacement)

[Assistant]: The edit tool returned "Edited services/auth-subscription-service/app/Services/MissionLivreurService.php" — wait, that's weird. I passed path to the consolidation file. But the result says it edited MissionLivreurService.php? That's a bug in the tool response? Let me verify the file content.<|end|><|start|>assisant to=read<|channel|>analysis <|constrain|>xml<|message|><rfl:parameter name="path">
/home/aizen/DJASSA ON LINE/audits/consolidation-finale-geniuspay-mvp_2026-11-25.md

**Prêt pour validation métier** — sous réserve de validation des 12 décisions [À DÉCIDER] listées en § 4.2.

**Bloquant restant :** aucune décision [À DÉCIDER] n'est validée. Sans validation, l'implémentation ne peut pas commencer.

**Arrêt — aucune modification, aucune migration, aucun test, aucun commit, aucun push. J'attends ton autorisation explicite.**

@226@<|end|><|start|>user<|message|>[Compressed conversation section]
Contexte chantier Djassa Online — séquestre GeniusPay. Nouvelle tâche (lecture seule) : produire un rapport de consolidation finale du modèle MVP GeniusPay. Documents de référence : SPEC-SEQUESTRE-PIN.md, conception-frais-geniuspay-mvp-corrigee_2026-11-25.md, analyse-remboursements-partiels-geniuspay_2026-11-25.md, analyse-financement-remboursements-geniuspay_2026-11-25.md. Décisions MVP à intégrer : 1) remboursement partiel avec commande maintenue → conserver le solde ; 2) annulation définitive → rembourser le solde restant ; 3) litige ouvert → bloquer les fonds ; 4) remboursement après distribution → plateforme finance dans la limite de sa trésorerie ; 5) trésorerie insuffisante → suspendre + intervention manuelle ; 6) double remboursement → idempotence ; 7) aucun déblocage sans preuve de remise ; 8) aucun mouvement financier sans fonds disponibles et traçabilité. Travail demandé : 1) vérifier cohérence orientations avec SPEC et code Escrow ; 2) vérifier statuts/transitions ; 3) vérifier invariants et concurrence ; 4) distinguer décisions validées vs propositions en attente ; 5) identifier dépendances GeniusPay ; 6) proposer plan d'implémentation en lots avec critères de validation et tests. Restrictions : lecture seule, aucun code/migration/test/commit/push, ne modifier aucun rapport précédent. Créer uniquement audits/consolidation-finale-geniuspay-mvp_2026-11-25.md. Ne pas commencer l'implémentation. Terminer par verdict clair : prêt pour validation métier ou bloqué avec raisons. Attendre autorisation explicite.

Rapport produit : audits/consolidation-finale-geniuspay-mvp_2026-11-25.md (écrit, lecture seule). Contenu : 1) cohérence orientations (8 orientations vérifiées, 5 écarts E1-E5 identifiés) ; 2) statuts/transitions (existants + proposés + remboursement partiel) ; 3) invariants (5) + concurrence (4 cas) ; 4) décisions validées (13) vs propositions [À DÉCIDER] (12) vs orientations MVP (8) ; 5) dépendances GeniusPay (5 dépendances, 3 bloquantes) ; 6) plan d'implémentation en 4 lots avec critères de validation et tests ; 7) verdict : prêt pour validation métier sous réserve des 12 décisions [À DÉCIDER]. Aucun code/migration/test/commit/push. Verdict : attente autorisation explicite.


@b60@