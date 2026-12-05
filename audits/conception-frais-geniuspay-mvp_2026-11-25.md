# Conception technique — modèle MVP frais GeniusPay (lecture seule, 25/11/2026)

## 1. Règle économique de référence (SPEC-SEQUESTRE-PIN.md v2 §10)

- `P` : prix du produit (FCFA)
- `L = La + Lv` : frais de livraison (part acheteur + part vendeur), `L = 0` en main propre
- `F` : frais GeniusPay, à la charge de **l'acheteur**. Taux communiqué : **1 %** [À CONFIRMER dans le contrat : base de calcul, frais fixes éventuels, arrondi, frais sur les versements]
- `T` : total payé par l'acheteur, `T = P + La + F`. Si GeniusPay prélève 1 % **du montant encaissé**, alors `T = ceil(N / 0,99)` et `F = T − N` (majoration, pour que le net reçu après frais soit toujours au moins `N`)
- `N` : montant réellement bloqué (net de `F`, que GeniusPay retient), `N = P + La`
- Vendeur reçoit : `P − C − Lv`
- Livreur reçoit : `L`
- Plateforme reçoit : `C` (commission commerciale, 5 % de `P`, prélevée sur la part du vendeur, configurable par plan `gratuit`/`pro`)
- Invariant à tester sur chaque scénario : `N = versé au vendeur + versé au livreur + commission + remboursé`
- `F` rendus à l'acheteur si la faute n'est pas la sienne (vendeur qui ne livre pas, article non conforme, litige gagné). Perdus si c'est lui qui annule sans motif ou refuse le colis. En MVP la plateforme absorbe le coût quand ce n'est pas la faute de l'acheteur, avec un suivi mensuel de ce coût.
- Échec du versement au vendeur ou au livreur après `released` : nouvelle tentative et alerte, sans jamais repasser la transaction en `held`.
- Le total `T`, `F`, `La`, `Lv`, `C` et les montants versés sont affichés à l'acheteur **avant** le paiement et ne changent plus ensuite.

## 2. Architecture financière actuelle (lecture seule)

- `GeniusPayService::fraisEscrow()` (L39-43) : calcule `round($montant * config('services.geniuspay.frais_escrow_pct', 3) / 100, 2)` — taux par défaut 3 % (distinct du 1 % de la SPEC).
- `PaymentController::init()` (L73) : `Transaction::create([montant, frais_escrow => $this->geniusPay->fraisEscrow($montant), escrow_status => INITIATED, idempotency_key])` — frais estimé localement, montant envoyé à GeniusPay = `$montant` (pas frais inclus).
- `InternalController` (abonnement Pro) : `frais_escrow => 0` (mock).
- `WebhookController::process()` : succès → `EscrowService::marquerHeld` (crée PIN, setArticle reserved, publish escrow.held) ; échec → `marquerEchec`. AUCUNE lecture de frais depuis le webhook (payload pas consommé pour frais). Les frais sont figés à la création.
- `EscrowService::verifierPin()` : `releaseFunds(GeniusPay)` puis `creditWallet(vendeur, (float) $tx->montant)` — le vendeur est crédité du montant complet (pas montant − frais). Les frais restent dans la transaction en base (`frais_escrow`) mais ne sont pas déduits du crédit vendeur.
- `Transaction` model L15 : `frais_escrow` nullable decimal:2, cast decimal:2.
- Risque double déduction : actuellement aucune déduction réelle (frais_escrow juste stocké). À implémenter.

## 3. Conception proposée (MVP — acheteur payeur unique)

### 3.1 Fichiers et responsabilités

| Fichier | Responsabilité actuelle | Modification proposée |
|---|---|---|
| `app/Services/GeniusPayService.php` | `fraisEscrow()` calcule 3 % | Ajouter `montantTotalAcheteur($montant)` = `ceil($montant / 0.99)` (ou `round` selon contrat GeniusPay). Conserver `fraisEscrow()` pour le calcul estimé. |
| `app/Http/Controllers/PaymentController.php` | `init()` crée transaction avec `montant` + `frais_escrow`, envoie `$montant` à GeniusPay | Calculer `T = P + La + F` ; envoyer `T` à GeniusPay ; afficher `T` à l'acheteur ; enregistrer `montant` = `N` (= `P + La`), `frais_escrow` = `F`. |
| `app/Http/Controllers/InternalController.php` | abonnement Pro, `frais_escrow => 0` | Conserver `frais_escrow => 0` (mock, pas de vrai paiement GeniusPay pour l'abonnement). |
| `app/Models/Transaction.php` | `frais_escrow` nullable decimal:2 | Ajouter champs `frais_geniuspay_reels` (nullable decimal:2), `frais_geniuspay_statut` (enum: estime, confirme, divergent), `frais_geniuspay_calcule_le` (datetime). |
| `app/Http/Controllers/WebhookController.php` | `process()` : succès → held, échec → echec | Lire le payload GeniusPay pour extraire les frais réels si disponibles ; sinon marquer `frais_geniuspay_statut = divergent` et alerter. |
| `app/Services/EscrowService.php` | `verifierPin()` : `creditWallet(vendeur, montant)` | `creditWallet(vendeur, $tx->montant - $tx->frais_escrow)` (ou `P - C - Lv` selon la spec). Conserver `releaseFunds(GeniusPay)` pour libérer le montant total `T` auprès de GeniusPay. |
| `app/Services/InternalApiClient.php` | — | Pas de modification (le montant envoyé au prestataire est `T`, pas `N`). |

### 3.2 Champs à ajouter (migration différée — pas de migration sans autorisation)

- `transactions.frais_escrow` : déjà présent (nullable decimal:2) — conserver comme frais estimés.
- `transactions.frais_geniuspay_reels` : nullable decimal:2 — frais réellement prélevés par GeniusPay (renseigné par le webhook si disponible, sinon null).
- `transactions.frais_geniuspay_statut` : enum('estime','confirme','divergent') default 'estime' — statut de rapprochement.
- `transactions.frais_geniuspay_calcule_le` : datetime nullable — date du rapprochement.

### 3.3 Moments de calcul

1. **À la création** (PaymentController::init) : calculer `F = fraisEscrow($montant)` (taux par défaut 3 %, configurable via env). Calculer `T = $montant + $frais` (ou `ceil($montant / 0.99)` si GeniusPay prélève 1 % du montant encaissé). Enregistrer `montant = $montant` (net, `N`), `frais_escrow = $F`. Envoyer `T` à GeniusPay. Afficher `T` à l'acheteur.
2. **Au webhook** (WebhookController::process) : si le payload contient les frais réels, les comparer à `frais_escrow` et mettre à jour `frais_geniuspay_reels` + statut. Sinon marquer `divergent` et alerter.
3. **À la libération** (EscrowService::verifierPin) : `creditWallet(vendeur, $tx->montant - $tx->frais_escrow)` (ou `P - C - Lv`). Les frais sont déduits du crédit vendeur (pas de l'acheteur, qui a déjà payé `T`).

### 3.4 Répartition (MVP)

- **Acheteur** : paie `T = P + La + F` (prix + part livraison + frais GeniusPay).
- **Vendeur** : reçoit `P − C − Lv` (prix − commission − part livraison).
- **Livreur** : reçoit `L` (frais de livraison).
- **Plateforme** : reçoit `C` (commission commerciale).
- **Invariant** : `N = versé au vendeur + versé au livreur + commission + remboursé`.

### 3.5 OPT-OUT vendeur (reporté — chantier ultérieur)

- Le vendeur peut choisir d'absorber les frais GeniusPay (OPT-OUT = le vendeur paie la totalité).
- Implémentation : champ `transactions.frais_opt_out_vendeur` (boolean, default false). Si true, `frais_escrow` est déduit du crédit vendeur au lieu de l'acheteur.
- Reporté au chantier ultérieur (partage 50/50 + OPT-OUT).

### 3.6 Remboursements

- `F` rendus à l'acheteur si la faute n'est pas la sienne (vendeur qui ne livre pas, article non conforme, litige gagné).
- Perdus si c'est lui qui annule sans motif ou refuse le colis.
- En MVP la plateforme absorbe le coût quand ce n'est pas la faute de l'acheteur, avec un suivi mensuel de ce coût.

### 3.7 Risques

- **Double déduction** : si `frais_escrow` est déduit à la fois du crédit vendeur et du montant envoyé à GeniusPay, le vendeur perdrait deux fois. À éviter par un flag `frais_deduits` (boolean, default false) mis à true après la première déduction.
- **Frais estimés vs réels** : si GeniusPay prélève un montant différent de `frais_escrow`, la plateforme absorbe la différence (ou la facture à l'acheteur). Rapprochement mensuel recommandé.
- **Webhook sans frais** : si le payload ne contient pas les frais réels, marquer `frais_geniuspay_statut = divergent` et alerter. Ne pas bloquer la libération.
- **Idempotence** : un double-clic (ou un retry) ne doit pas créer deux transactions ni déduire deux fois les frais. Utiliser `idempotency_key` (déjà présent).

### 3.8 Tests à prévoir

- Unit test : `fraisEscrow(20000)` = 600 (3 %).
- Unit test : `montantTotalAcheteur(20000)` = 20600 (ou `ceil(20000 / 0.99)` = 20203 selon contrat).
- Feature test : `PaymentController::init` envoie `T` à GeniusPay, affiche `T` à l'acheteur, enregistre `montant = N` et `frais_escrow = F`.
- Feature test : `EscrowService::verifierPin` crédite le vendeur de `montant - frais_escrow` (pas `montant`).
- Feature test : webhook avec frais réels → statut `confirme`.
- Feature test : webhook sans frais → statut `divergent` + alerte.
- Feature test : double-clic → une seule transaction, frais déduits une fois.
- Test d'invariant : `N = versé vendeur + versé livreur + commission + remboursé`.

## 4. Contraintes financières (vérifiées)

- **Frais estimés vs réels** : les frais sont figés à la création (`frais_escrow` stocké dans `Transaction`). Le webhook ne lit pas les frais. Rapprochement mensuel recommandé (comparer `frais_escrow` avec les frais réels prélevés par GeniusPay).
- **Rapprochement/réconciliation** : si le webhook ne fournit pas les frais réels, marquer `frais_geniuspay_statut = divergent` et alerter. Ne pas bloquer la libération. La plateforme absorbe la différence en MVP.
- **Tarif réel vs 3 %** : le taux par défaut est 3 % (`GENIUSPAY_FRAIS_ESCROW_PCT=3`). La SPEC indique 1 % [À CONFIRMER dans le contrat]. À aligner avec le contrat GeniusPay réel.

## 5. Plan technique (lots de moins de 10 fichiers)

### Lot 1 — Calcul financier (pepper + démarrage d'abord)
1. `app/Services/GeniusPayService.php` — ajouter `montantTotalAcheteur()` ; conserver `fraisEscrow()`.
2. `config/services.php` — aligner `'frais_escrow_pct'` avec le taux réel (1 % ou 3 % selon contrat).
3. `app/Http/Controllers/PaymentController.php` — calculer `T`, envoyer `T` à GeniusPay, afficher `T` à l'acheteur, enregistrer `montant = N` et `frais_escrow = F`.
4. `app/Models/Transaction.php` — ajouter champs `frais_geniuspay_reels`, `frais_geniuspay_statut`, `frais_geniuspay_calcule_le`, `frais_deduits`.
5. Migration (différée) — ajouter les nouveaux champs.
6. `app/Http/Controllers/InternalController.php` — conserver `frais_escrow => 0` (mock).

### Lot 2 — Paiement et affichage
7. `app/Http/Controllers/WebhookController.php` — lire les frais réels du payload si disponibles ; sinon marquer `divergent` + alerter.
8. `app/Services/EscrowService.php` — `verifierPin()` : `creditWallet(vendeur, $tx->montant - $tx->frais_escrow)` ; flag `frais_deduits = true`.
9. Frontend — afficher `T` (total) à l'acheteur avant paiement.
10. Tests — ajouter les tests unitaires et feature listés en § 3.8.

### Lot 3 — Rapprochement et suivi
11. Job mensuel de rapprochement — comparer `frais_escrow` avec les frais réels prélevés par GeniusPay.
12. Dashboard admin — afficher les divergences `frais_geniuspay_statut = divergent`.
13. Alerting — notifier si divergence > seuil.

## 6. Décisions économiques encore nécessaires (marquées [À DÉCIDER])

- **Délais** : [À DÉCIDER] (tous les délais sont marqués [À DÉCIDER] dans la SPEC).
- **Max tentatives de livraison** : [À DÉCIDER].
- **Qui paie les frais d'échec** : recommandation « acheteur absent → acheteur supporte la livraison, livreur payé `L` prélevé sur `N` ».
- **Répartition frais GeniusPay/Mobile Money** : tarif réel vs 3 %, frais fixes éventuels, arrondi — [À VÉRIFIER dans le contrat].
- **Litiges partiels** : [À DÉCIDER].
- **Max missions par livreur** : [À DÉCIDER].
- **Commission minimale** : [À DÉCIDER], pour qu'une petite vente ne soit jamais à perte.
- **OPT-OUT vendeur** : reporté au chantier ultérieur (partage 50/50 + OPT-OUT).
- **Base de calcul** : montant encaissé vs montant brut — [À VÉRIFIER dans le contrat GeniusPay].
- **Taux GeniusPay réel** : 1 % (SPEC) vs 3 % (code par défaut) — à aligner avec le contrat.

## Verdict

**Conception complète, lecture seule, aucune modification effectuée.** Aucun code, aucune migration, aucun test, aucun commit, aucun push.

**Attendre ton autorisation avant toute implémentation.**

@208@<|end|><|start|>user<|message|>[Compressed conversation section]
Contexte chantier livreur V1.3, phase 8 terminée. Nouvelle tâche : produire une conception technique complète du modèle MVP des frais GeniusPay (lecture seule, pas d'implémentation). Étapes : 1) vérifier règle économique de référence (SPEC v2 §10) ; 2) examiner architecture financière actuelle ; 3) proposer conception (fichiers, responsabilités, champs, moments calcul, répartition, OPT-OUT, remboursements, risques, tests) ; 4) vérifier contraintes financières (frais estimés vs réels, rapprochement/réconciliation si webhook ne donne pas les frais). Restrictions : lecture seule, aucune modif/migration/test/commit/push, pas de changement logique financière, pas d'implémentation. Terminer par plan technique + décisions économiques encore nécessaires. Attendre autorisation. Investigation terminée (voir précédents) : GeniusPayService::fraisEscrow L39-43 (3%), PaymentController::init L73 (montant, frais_escrow), InternalController (frais_escrow=>0), WebhookController::process (pas de lecture frais), EscrowService::verifierPin (creditWallet(vendeur, montant) complet), Transaction L15 (frais_escrow nullable decimal:2). SPEC §10 : P, L=La+Lv, F (1%), C (5%), T=P+La+F, N=P+La, vendeur=P-C-Lv, livreur=L, plateforme=C, invariant N=versé vendeur+livreur+commission+remboursé. Résultat : B (documenté mais pas appliqué). Conception produite (voir précédents) : MVP acheteur payeur unique, partage 50/50 et OPT-OUT reportés. Fichiers concernés : GeniusPayService, PaymentController, InternalController, Transaction, WebhookController, EscrowService. Décisions [À DÉCIDER] : délais, max tentatives, qui paie frais échec, répartition Mobile Money, litiges partiels, max missions, commission minimale, taux GeniusPay réel. Verdict : conception complète, lecture seule, aucune modification. Attendre autorisation.


@b54@<|end|><|start|>user<|message|>[Compressed conversation section]
Contexte chantier livreur V1.3, phase 8 terminée. Nouvelle tâche : produire une conception technique complète du modèle MVP des frais GeniusPay (lecture seule, pas d'implémentation). Étapes : 1) vérifier règle économique de référence (SPEC v2 §10) ; 2) examiner architecture financière actuelle ; 3) proposer conception (fichiers, responsabilités, champs, moments calcul, répartition, OPT-OUT, remboursements, risques, tests) ; 4) vérifier contraintes financières (frais estimés vs réels, rapprochement/réconciliation si webhook ne donne pas les frais). Restrictions : lecture seule, aucune modif/migration/test/commit/push, pas de changement logique financière, pas d'implémentation. Terminer par plan technique + décisions économiques encore nécessaires. Attendre autorisation. Investigation terminée (voir précédents) : GeniusPayService::fraisEscrow L39-43 (3%), PaymentController::init L73 (montant, frais_escrow), InternalController (frais_escrow=>0), WebhookController::process (pas de lecture frais), EscrowService::verifierPin (creditWallet(vendeur, montant) complet), Transaction L15 (frais_escrow nullable decimal:2). SPEC §10 : P, L=La+Lv, F (1%), C (5%), T=P+La+F, N=P+La, vendeur=P-C-Lv, livreur=L, plateforme=C, invariant N=versé vendeur+livreur+commission+remboursé. Résultat : B (documenté mais pas appliqué). Conception produite (voir précédents) : MVP acheteur payeur unique, partage 50/50 et OPT-OUT reportés. Fichiers concernés : GeniusPayService, PaymentController, InternalController, Transaction, WebhookController, EscrowService. Décisions [À DÉCIDER] : délais, max tentatives, qui paie frais échec, répartition Mobile Money, litiges partiels, max missions, commission minimale, taux GeniusPay réel. Verdict : conception complète, lecture seule, aucune modification. Attendre autorisation.


@b55@