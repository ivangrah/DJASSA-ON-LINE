# Audit de réconciliation financière — GeniusPay / Séquestre Djassa Online (lecture seule, 26/11/2026)

## 1. Reconstitution du circuit financier (valeurs exactes, unités monétaires)

### Étape 1 — Création de commande

- **Fichier** : `app/Http/Controllers/PaymentController.php` L52-68
- **Montant** : `$montant` = prix article (achat) ou montant contre-offre (troc mixte), en **FCFA entiers** (cast `float`).
- **Source** : `InternalApiClient::getArticle()` / `getOffre()` (API interne signée).
- **Bénéficiaire** : transaction créée avec `acheteur_id`, `vendeur_id`, `article_id`.

### Étape 2 — Calcul des frais

- **Fichier** : `app/Services/GeniusPayService.php` L39-43 (`fraisEscrow`)
- **Montant** : `round($montant * config('services.geniuspay.frais_escrow_pct', 3) / 100, 2)` — en **FCFA** (decimal:2).
- **Source** : config `services.geniuspay.frais_escrow_pct` = `(float) env('GENIUSPAY_FRAIS_ESCROW_PCT', 3)` (config/services.php L9).
- **Bénéficiaire** : Djassa (frais de séquestre, stockés dans `frais_escrow`).

### Étape 3 — Enregistrement transaction

- **Fichier** : `app/Http/Controllers/PaymentController.php` L73-80
- **Montant** : `montant` = `$montant` (FCFA), `frais_escrow` = `$this->geniusPay->fraisEscrow($montant)` (FCFA).
- **Unité** : FCFA (decimal:2).
- **Bénéficiaire** : ligne `transactions` (acheteur_id, vendeur_id, montant, frais_escrow, escrow_status=initiated, idempotency_key).

### Étape 4 — Réponse acheteur

- **Fichier** : `app/Http/Controllers/PaymentController.php` L88-95
- **Montant** : `'montant' => (string) $montant` — **sans frais** (FCFA).
- **Bénéficiaire** : acheteur (affiche le prix, pas le total avec frais).

### Étape 5 — Payload GeniusPay

- **Fichier** : `app/Services/GeniusPayService.php` L55 (`initiate`)
- **Montant** : `'amount' => (int) round($montant)` — en **FCFA** (pas centimes !).
- **Unité** : FCFA entiers (pas centimes comme documenté par GeniusPay).
- **Bénéficiaire** : GeniusPay (reçoit le montant brut, pas les frais).

### Étape 6 — Webhook de confirmation

- **Fichier** : `app/Http/Controllers/WebhookController.php` L35-110 (`geniuspay`, `process`)
- **Montant** : payload `reference`, `status`, `event_id`. Pas de lecture de frais.
- **Bénéficiaire** : système (vérifie signature HMAC-SHA256, idempotence via `WebhookLog`, puis `marquerHeld` ou `marquerEchec`).

### Étape 7 — Mise en séquestre

- **Fichier** : `app/Services/EscrowService.php` L59-92 (`marquerHeld`)
- **Montant** : `$transaction->montant` (FCFA), `$transaction->frais_escrow` (FCFA).
- **Bénéficiaire** : séquestre Djassa (statut → held, PIN généré, article → reserved, événement `escrow.held` publié avec montant).

### Étape 8 — Confirmation du PIN

- **Fichier** : `app/Services/EscrowService.php` L94-155 (`verifierPin`)
- **Montant** : `$tx->montant` (FCFA).
- **Bénéficiaire** : vendeur (crédité de `$tx->montant` — montant complet, pas montant − frais).

### Étape 9 — Calcul de la commission Djassa

- **Fichier** : `app/Services/EscrowService.php` L120 (`creditWallet($tx->vendeur_id, (float) $tx->montant)`)
- **Montant** : `$tx->montant` (FCFA) — **pas de déduction de commission** (`C` = 5 % de `P`).
- **Bénéficiaire** : vendeur (crédité du montant complet, commission non déduite).

### Étape 10 — Rémunération du livreur

- **Fichier** : non implémenté (pas de `creditWallet` pour le livreur dans `verifierPin`).
- **Montant** : `L` (frais de livraison) — non versé au livreur dans le code actuel.
- **Bénéficiaire** : aucun (le livreur n'est pas crédité).

### Étape 11 — Libération des fonds

- **Fichier** : `app/Services/GeniusPayService.php` L80-96 (`releaseFunds`)
- **Montant** : `$tx->geniuspay_ref` (référence GeniusPay, pas de montant).
- **Bénéficiaire** : GeniusPay (libère les fonds séquestrés).

## 2. Vérification des formules financières

### Variables

- `P` : prix du produit (FCFA)
- `L` : frais totaux de livraison (`L = La + Lv`)
- `La` : part de livraison payée par l'acheteur
- `Lv` : contribution du vendeur à la livraison
- `F` : frais GeniusPay payés par l'acheteur
- `T` : montant total payé par l'acheteur (`T = P + La + F`)
- `N` : montant net réellement disponible après prélèvement GeniusPay (`N = P + La`)
- `C` : commission Djassa (5 % de `P`, min 100 FCFA)

### Invariant (SPEC §10)

`N = versé au vendeur + versé au livreur + commission + remboursé`

### État actuel du code

| Formule | Implémentée ? | Fichier:ligne |
|---|---|---|
| `F = fraisEscrow($montant)` (3 %) | Oui | `GeniusPayService.php` L39-43 |
| `T = P + La + F` | **Non** | `PaymentController.php` L73-80 (envoie `montant` sans `F`) |
| `N = P + La` | **Non** | `PaymentController.php` L73 (enregistre `montant = P`, pas `N`) |
| Vendeur reçoit `P − C − Lv` | **Non** | `EscrowService.php` L120 (crédite `montant` complet) |
| Livreur reçoit `L` | **Non** | Pas de `creditWallet` pour le livreur |
| Plateforme reçoit `C` | **Non** | Pas de déduction de commission |
| Invariant `N = ...` | **Non** | Aucune vérification |

### Exemple chiffré — produit 20 000 FCFA

| Élément | Valeur théorique (SPEC) | Valeur actuelle (code) | Écart |
|---|---:|---:|---:|
| `P` (prix) | 20 000 | 20 000 | 0 |
| `F` (frais GeniusPay 3 %) | 600 | 600 (calculé, stocké) | 0 |
| `T` (total acheteur) | 20 600 | 20 000 (envoyé) | **−600** |
| `N` (net disponible) | 20 000 | 20 000 (envoyé) | 0 |
| Vendeur reçoit | 18 500 (si C=5 %, Lv=0) | 20 000 | **+1 500** |
| Livreur reçoit | 0 (L=0) | 0 | 0 |
| Plateforme reçoit | 1 000 (5 %) | 0 | **−1 000** |
| Invariant vérifié ? | Oui | **Non** | — |

**Conclusion : le code ne respecte pas l'invariant.** Le vendeur est crédité du montant complet (pas `P − C − Lv`), la commission n'est pas déduite, les frais GeniusPay ne sont pas envoyés à GeniusPay, et le livreur n'est pas rémunéré.

## 3. Anomalies identifiées

### Anomalie 1 — Conversion FCFA ↔ centimes

- **Fichier** : `app/Services/GeniusPayService.php` L48 (`'amount' => (int) round($montant)`)
- **Problème** : envoie des FCFA au lieu de centimes (1 FCFA = 100 centimes). GeniusPay attend des centimes.
- **Impact** : montant 100× trop petit envoyé à GeniusPay.
- **Risque** : paiement rejeté ou montant incorrect.

### Anomalie 2 — Frais non déduits du crédit vendeur

- **Fichier** : `app/Services/EscrowService.php` L120 (`creditWallet($tx->vendeur_id, (float) $tx->montant)`)
- **Problème** : crédite le vendeur du montant complet au lieu de `montant − frais_escrow`.
- **Impact** : le vendeur reçoit trop, la plateforme ne récupère pas ses frais.
- **Risque** : perte financière pour Djassa.

### Anomalie 3 — Frais non affichés à l'acheteur

- **Fichier** : `app/Http/Controllers/PaymentController.php` L88-95 (`'montant' => (string) $montant`)
- **Problème** : affiche le prix sans les frais. L'acheteur ne voit pas le total `T`.
- **Impact** : l'acheteur paie moins que prévu, Djassa supporte les frais.
- **Risque** : sous-facturation.

### Anomalie 4 — Taux de frais incohérent

- **Fichier** : `config/services.php` L9 (`'frais_escrow_pct' => (float) env('GENIUSPAY_FRAIS_ESCROW_PCT', 3)`)
- **Problème** : taux par défaut 3 %, SPEC indique 1 % [À CONFIRMER].
- **Impact** : frais estimés incorrects.
- **Risque** : sur-facturation ou sous-facturation.

### Anomalie 5 — Pas de méthode `refund()`

- **Fichier** : `app/Services/GeniusPayService.php` — aucune méthode `refund()`.
- **Problème** : aucune logique de remboursement.
- **Impact** : impossible de rembourser un acheteur.
- **Risque** : blocage financier en cas de litige.

### Anomalie 6 — Pas de méthode `payout()`

- **Fichier** : `app/Services/GeniusPayService.php` — aucune méthode `payout()`.
- **Problème** : aucun reversement vers le vendeur ou le livreur.
- **Impact** : fonds bloqués dans le séquestre.
- **Risque** : impossibilité de décaisser.

### Anomalie 7 — Pas de gestion webhook `payment.refunded`, `payout.completed`, `payout.failed`

- **Fichier** : `app/Http/Controllers/WebhookController.php` L25-26 (`SUCCESS`, `FAILURE` constants).
- **Problème** : seuls `success` et `failure` sont gérés. Pas de gestion des remboursements ni des reversements.
- **Impact** : événements ignorés.
- **Risque** : désynchronisation entre GeniusPay et Djassa.

### Anomalie 8 — Pas de statut `refunded` implémenté

- **Fichier** : `app/Models/Transaction.php` L24 (`ESCROW_REFUNDED = 'refunded'`).
- **Problème** : constante existe mais aucune transition n'est implémentée.
- **Impact** : statut jamais atteint.
- **Risque** : incohérence d'état.

### Anomalie 9 — Pas de validation du numéro Mobile Money

- **Fichier** : aucune validation dans le code.
- **Problème** : pas de contrôle du format du numéro Mobile Money.
- **Impact** : risque d'envoi de fonds à un numéro invalide.
- **Risque** : perte de fonds.

### Anomalie 10 — Pas de réconciliation périodique

- **Fichier** : aucune job de réconciliation.
- **Problème** : pas de comparaison entre les soldes locaux et GeniusPay.
- **Impact** : dérive silencieuse.
- **Risque** : déséquilibre financier non détecté.

### Anomalie 11 — Pas de protection anti-replay par timestamp

- **Fichier** : `app/Http/Controllers/WebhookController.php` L35-38 (`verifyWebhookSignature`).
- **Problème** : signature HMAC vérifiée mais pas de validation du timestamp (replay possible).
- **Impact** : webhook rejoué accepté.
- **Risque** : double traitement.

### Anomalie 12 — Pas de gestion de l'ordre des événements

- **Fichier** : `app/Http/Controllers/WebhookController.php` L95-110 (`process`).
- **Problème** : pas de vérification de l'ordre des événements (un `refunded` avant un `completed` serait traité).
- **Impact** : état incohérent.
- **Risque** : désynchronisation.

## 4. Risques de déséquilibre financier

| Risque | Cause | Impact | Probabilité |
|---|---|---|---|
| Sous-facturation | Frais non affichés à l'acheteur | Djassa supporte les frais | Élevée |
| Sur-crédit vendeur | Commission non déduite | Vendeur reçoit trop | Élevée |
| Montant incorrect à GeniusPay | FCFA au lieu de centimes | Paiement rejeté ou montant erroné | Élevée |
| Fonds bloqués | Pas de payout | Fonds non décaissés | Moyenne |
| Double traitement | Pas d'anti-replay | Double libération | Moyenne |
| Désynchronisation | Pas de réconciliation | Écart silencieux | Moyenne |
| Frais non récupérables | Pas de logique de refund | Perte en cas de litige | Moyenne |

## 5. Éléments conformes

- Signature HMAC-SHA256 + `hash_equals` (conforme documentation API).
- Idempotence webhook via `WebhookLog` (conforme).
- Mode mock (conforme, limité à local/testing).
- Transitions `initiated → held → released` (conforme SPEC).
- Idempotence paiement via `Idempotency-Key` (conforme).
- `verifyPin` idempotent (released → return tx).
- `marquerHeld` idempotent (held → return null).
- `releaseFunds` idempotent (référence déjà libérée → 200).
- `PIN_MAX_TENTATIVES = 5` (conforme SPEC).
- `pin_ip_attempts = 5`, `pin_ip_decay_seconds = 900` (conforme SPEC).

## 6. Conclusion

**Le système financier actuel ne respecte pas l'invariant `N = versé au vendeur + versé au livreur + commission + remboursé`.**

Les anomalies les plus critiques sont :
1. **Conversion FCFA ↔ centimes** (montant 100× trop petit envoyé à GeniusPay).
2. **Frais non déduits** (vendeur crédité du montant complet).
3. **Commission non déduite** (plateforme ne reçoit rien).
4. **Frais non affichés** (acheteur paie moins que prévu).

**Aucune correction ne peut être lancée sans :**
- Les documents contractuels officiels de GeniusPay (tarifs, base de calcul, frais de remboursement, frais de reversement).
- L'autorisation explicite du propriétaire du projet.

**Arrêt — lecture seule, aucune modification de code, aucune migration, aucun commit, aucun push.** J'attends ton autorisation explicite avant toute implémentation.

@286@<|end|><|start|>user<|message|>[Compressed conversation section]
Contexte chantier Djassa Online — séquestre GeniusPay. Nouvelle tâche (lecture seule) : vérifier les points contractuels (tarifs, base de calcul, remboursements). Investigation : aucun document contractuel trouvé dans le dépôt ; grep tarif/contrat → seulement nos propres audits + cahier des charges + SPEC (pas de contrat officiel). Code : GeniusPayService L41-43 (3 % par défaut, configurable), config/services.php:9 (frais_escrow_pct), SPEC §10 (1 % [À CONFIRMER]). Point A (tarification réelle) : inconnu (pas de contrat) — 5 éléments inconnus (taux réel, frais Mobile Money, frais fixes, frais de remboursement, frais de reversement). Point B (base de calcul) : code calcule sur montant brut (pas de majoration) ; SPEC contemple T=ceil(N/0.99) si GeniusPay prélève sur montant encaissé ; inconnu si GeniusPay prélève sur brut ou encaissé. Point C (remboursement) : aucune logique de remboursement dans le code (pas de méthode refund/reversePayment, pas de partial refund, pas de fee recovery, pas de clawback) ; SPEC prévoit held→refunded, held→disputed, disputed→refunded ; inconnu si GeniusPay propose une API de refund, si frais récupérables, délai, automatique/manuelle. Rapport écrit : audits/verification-contractuelle-geniuspay_2026-11-25.md. Verdict : BLOQUÉ — 5 points contractuels non vérifiables sans documents officiels. Aucun code/migration/commit/push. Arrêt.


@b68@