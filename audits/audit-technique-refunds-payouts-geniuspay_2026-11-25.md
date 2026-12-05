# Audit technique — intégration GeniusPay (remboursements, reversements, sécurité)

**Date :** 26/11/2026
**Périmètre :** `services/escrow-payment-service` (GeniusPayService, EscrowService, PaymentController, WebhookController, InternalController, Transaction) + documentation API Marchand GeniusPay.
**Nature :** lecture seule — aucun fichier applicatif modifié, aucune migration, aucun test exécuté, aucun commit, aucun push.
**Livrable :** `audits/audit-technique-refunds-payouts-geniuspay_2026-11-25.md`.

---

## 1. Fichiers et méthodes examinés

| Fichier | Méthodes examinées |
|---|---|
| `app/Services/GeniusPayService.php` | `isMock()`, `fraisEscrow()`, `initiate()`, `verifyWebhookSignature()`, `releaseFunds()` |
| `app/Services/EscrowService.php` | `genererPin()`, `hashPin()`, `checkPin()`, `marquerHeld()`, `verifierPin()`, `marquerEchec()` |
| `app/Http/Controllers/PaymentController.php` | `init()` |
| `app/Http/Controllers/WebhookController.php` | `geniuspay()`, `process()` |
| `app/Http/Controllers/InternalController.php` | `verifyInternalSignature()`, `checkout()` |
| `app/Models/Transaction.php` | constantes, `$casts`, `$fillable` |
| `config/services.php` | clés `geniuspay.*`, `security.*` |
| `routes/api.php` | routes escrow et webhook |

## 2. Fonctionnalités déjà implémentées

- **Paiement initial** : `PaymentController::init()` crée une `Transaction` (`montant`, `frais_escrow`, `escrow_status=initiated`, `idempotency_key`), appelle `GeniusPayService::initiate()` et renvoie `payment_url`.
- **Signature webhook** : `GeniusPayService::verifyWebhookSignature()` calcule `hash_hmac('sha256', $rawBody, $secret)` et compare avec `hash_equals`.
- **Idempotence webhook** : `WebhookLog` par `(fournisseur, reference, event_id)`.
- **Transition initiated → held** : `EscrowService::marquerHeld()` génère le PIN haché, réserve l'article, publie `escrow.held`.
- **Validation PIN + libération** : `EscrowService::verifierPin()` (lockForUpdate, SEULEMENT vendeur, 5 tentatives max, idempotent si déjà released, `releaseFunds()` puis `creditWallet(vendeur, montant)`).
- **Mode mock** : `isMock()` actif uniquement en `local`/`testing` si clé absente ; jamais en production.
- **Rate limiting IP sur PIN** : `RateLimiter::tooManyAttempts` (5 tentatives, decay 900s).

## 3. Fonctionnalités absentes (confirmé dans le code)

- **Aucune méthode de remboursement** : pas de `refund()`, `partialRefund()`, `reversePayment()` dans `GeniusPayService` ni dans `EscrowService`. L'endpoint `POST /api/v1/payments/{ref}/refund` de la doc GeniusPay n'est **pas appelé**.
- **Aucune méthode de reversement (payout)** : pas de `payout()`, `releaseToVendor()`, `releaseToDriver()`. L'endpoint `POST /api/v1/payouts` n'est **pas appelé**.
- **Aucune gestion des événements `payment.refunded`, `payout.completed`, `payout.failed`** dans `WebhookController::process()` : les statuts reconnus sont uniquement `SUCCESS` et `FAILURE` (L13-14). Un webhook `payment.refunded` tombe dans le cas `ignored` (L158).
- **Aucune route locale** pour déclencher un remboursement ou un reversement.
- **Aucune table** de suivi des payouts (`payouts` n'existe pas).

## 4. Anomalies confirmées

### 4.1 Conversion monétaire FCFA ↔ centimes — anomalie confirmée

- **Confirmé dans le code** : `GeniusPayService::initiate()` L55 envoie `'amount' => (int) round($montant)` où `$montant` est en FCFA. La doc GeniusPay attend des **centimes** (1 FCFA = 100 centimes). **Aucune multiplication par 100** n'est effectuée.
- **Confirmé dans la doc** : "Montants transmis en centimes : 1 FCFA = 100 centimes."
- **Impact** : pour un produit de 20 000 FCFA, GeniusPay recevrait `20000` centimes = 200 FCFA au lieu de 20 000 FCFA. **Anomalie critique.**
- **Fichiers concernés** : `app/Services/GeniusPayService.php` L55 (`initiate`), `app/Http/Controllers/PaymentController.php` L73 (montant en FCFA), `app/Http/Controllers/InternalController.php` L51 (montant en FCFA).

### 4.2 Webhook HMAC — conforme avec réserve

- **Confirmé dans le code** : `verifyWebhookSignature()` L106-131 utilise `hash_hmac('sha256', $rawBody, $secret)` et `hash_equals`. Le corps brut est lu via `$request->getContent()` (WebhookController L30).
- **Confirmé dans la doc** : "Signature HMAC-SHA256", "En-tête X-GeniusPay-Signature".
- **Réserve** : la doc ne précise pas si le secret est la clé API ou un secret webhook dédié. Le code utilise `config('services.geniuspay.webhook_secret')` (dédié). Conforme si le secret webhook est bien configuré.
- **Non vérifié** : validation du timestamp, protection contre les rejeux (aucune vérification de `timestamp` ni de fenêtre de tolérance dans le code). La doc ne précise pas non plus le format exact du timestamp.
- **Idempotence** : `WebhookLog` par `(fournisseur, reference, event_id)` — conforme.

### 4.3 Webhook — événements reconnus vs documentés

| Événement documenté | Reconnu dans le code | Statut |
|---|---|---|
| `payment.completed` | Oui (SUCCESS) | Conforme |
| `payment.failed` | Oui (FAILURE) | Conforme |
| `payment.refunded` | **Non** (ignoré) | **Anomalie** |
| `payout.completed` | **Non** | **Anomalie** |
| `payout.failed` | **Non** | **Anomalie** |

### 4.4 Libération des fonds — anomalie confirmée

- **Confirmé dans le code** : `EscrowService::verifierPin()` L120 appelle `$this->geniusPay->releaseFunds($tx->geniuspay_ref)` puis `$this->internal->creditWallet($tx->vendeur_id, (float) $tx->montant)`.
- **Confirmé dans la doc** : la libération se fait via `POST /api/v1/payments/{reference}/release` (implicite) ou `POST /api/v1/payouts`.
- **Anomalie** : `releaseFunds()` appelle `POST /payments/{ref}/release` — endpoint non documenté dans la doc fournie (la doc mentionne `POST /api/v1/payments/{reference}/refund` et `POST /api/v1/payouts`). L'endpoint `/release` n'est **pas confirmé** dans la doc. À vérifier.
- **Anomalie** : le vendeur est crédité de `$tx->montant` (montant brut) et non `montant - frais_escrow`. Les frais ne sont jamais déduits (confirmé dans l'investigation précédente).

### 4.5 Remboursements — absents du code

- **Confirmé dans le code** : aucune méthode `refund()`, `partialRefund()`, `reversePayment()` dans `GeniusPayService` ni dans `EscrowService`. Aucune route locale pour déclencher un remboursement.
- **Confirmé dans la doc** : endpoint `POST /api/v1/payments/{reference}/refund` avec `amount` (partiel) et `reason`. Webhook `payment.refunded`.
- **Gap** : le code ne peut pas initier de remboursement ni recevoir de notification de remboursement. À implémenter.

### 4.6 Reversements — absents du code

- **Confirmé dans le code** : aucune méthode `payout()`, `releaseToVendor()`, `releaseToDriver()`. Aucune table `payouts`. Le crédit vendeur se fait via `InternalApiClient::creditWallet()` (API interne signée), pas via GeniusPay payouts.
- **Confirmé dans la doc** : endpoint `POST /api/v1/payouts` avec `recipient` (phone, provider) et `amount` (centimes). Webhooks `payout.completed`, `payout.failed`.
- **Gap** : le code ne peut pas effectuer de reversement Mobile Money via GeniusPay. Le crédit vendeur passe par l'API interne (portefeuille Djassa), pas par GeniusPay. À clarifier si le versement se fait via portefeuille Djassa (crédit interne) ou via payout GeniusPay.

### 4.7 Idempotence — conforme

- **Confirmé dans le code** : `PaymentController::init()` utilise `Idempotency-Key` header (L28-35). `WebhookController` utilise `WebhookLog` par `(fournisseur, reference, event_id)`.
- **Confirmé dans la doc** : "Idempotence : support de Idempotency-Key".
- **Conforme**.

### 4.8 Rate limiting — conforme

- **Confirmé dans le code** : `RateLimiter::tooManyAttempts` sur PIN (5 tentatives, decay 900s).
- **Confirmé dans la doc** : "Rate limiting : 60 requêtes/minute par clé API".
- **Non vérifié** : le rate limiting de 60 req/min est-il appliqué côté GeniusPay (pas côté Djassa). Djassa ne contrôle pas ce rate limit.

## 5. Risques techniques et financiers

| Risque | Gravité | Preuve |
|---|---|---|
| Montant envoyé en FCFA au lieu de centimes | **Critique** | `GeniusPayService::initiate()` L55 : `'amount' => (int) round($montant)` |
| Webhook `payment.refunded` ignoré | Élevée | `WebhookController` L13-14 : seuls SUCCESS et FAILURE reconnus |
| `payout.completed/failed` ignorés | Élevée | idem |
| Endpoint `/release` non documenté | Moyenne | `GeniusPayService::releaseFunds()` L108 : `POST /payments/{ref}/release` |
| Vendeur crédité du montant brut (pas − frais) | Élevée | `EscrowService::verifierPin()` L120 : `creditWallet(vendeur, (float) $tx->montant)` |
| Aucune méthode de refund/payout | Élevée | absence confirmée dans `GeniusPayService` et `EscrowService` |
| Timestamp webhook non validé | Moyenne | `verifyWebhookSignature()` L106-131 : pas de vérification de timestamp |
| Replay protection absente | Moyenne | idem |

## 6. Problèmes de conversion monétaire

- **FCFA → centimes** : aucune conversion n'est effectuée. Le code envoie des FCFA bruts. La doc attend des centimes. **Anomalie confirmée.**
- **Centimes → FCFA** : aucune conversion n'est effectuée (aucun webhook ne renvoie de montant à convertir actuellement).
- **Arrondi** : `round($montant * $pct / 100, 2)` dans `fraisEscrow()` — arrondi à 2 décimales (FCFA centimes). Cohérent avec la précision FCFA.
- **Risque** : si GeniusPay renvoie des montants en centimes dans le webhook, le code les interpréterait comme des FCFA (×100 erreur).

## 7. Conformité réelle des webhooks

| Critère | Statut | Preuve |
|---|---|---|
| Calcul HMAC-SHA256 | Conforme | `verifyWebhookSignature()` L106-131 : `hash_hmac('sha256', $rawBody, $secret)` |
| Comparaison sécurisée | Conforme | `hash_equals($computed, $signature)` |
| Corps brut utilisé | Conforme | `$request->getContent()` (WebhookController L30) |
| Idempotence | Conforme | `WebhookLog` par `(fournisseur, reference, event_id)` |
| Validation timestamp | **Non vérifié** | Aucune vérification de timestamp dans le code |
| Protection replay | **Non vérifié** | Aucune fenêtre de tolérance |
| Événements reconnus | Partiel | Seuls `payment.completed` et `payment.failed` reconnus |
| Événements ignorés | **Anomalie** | `payment.refunded`, `payout.completed`, `payout.failed` ignorés |

## 8. Corrections nécessaires (classées par priorité)

### Priorité 1 — Bloquant
1. **Conversion FCFA → centimes** : multiplier par 100 dans `GeniusPayService::initiate()` et dans tout appel à l'API GeniusPay.
2. **Ajouter les événements webhook manquants** : `payment.refunded`, `payout.completed`, `payout.failed` dans `WebhookController`.
3. **Implémenter le refund** : méthode `refund()` dans `GeniusPayService`, route locale, gestion des statuts.
4. **Implémenter le payout** : méthode `payout()` dans `GeniusPayService`, gestion des statuts `payout.completed/failed`, table `payouts`.

### Priorité 2 — Important
5. **Dédire les frais du crédit vendeur** : `creditWallet(vendeur, montant - frais_escrow)` au lieu de `montant`.
6. **Vérifier l'endpoint `/release`** : confirmer qu'il existe dans la doc GeniusPay (non documenté dans la doc fournie).
7. **Ajouter la validation du timestamp webhook** : si la doc fournit un timestamp, vérifier la fenêtre de tolérance.
8. **Ajouter la protection replay** : stocker les `event_id` traités et rejeter les doublons.

### Priorité 3 — Amélioration
9. **Rapprochement mensuel** : comparer `frais_escrow` avec les frais réels prélevés par GeniusPay.
10. **Alerting** : notifier si divergence > seuil.

## 9. Plan d'implémentation recommandé

### Lot 1 — Conversion monétaire (bloquant)
- Modifier `GeniusPayService::initiate()` : `'amount' => (int) round($montant * 100)`.
- Modifier `GeniusPayService::releaseFunds()` : vérifier l'endpoint `/release` (confirmer avec GeniusPay).
- Modifier `GeniusPayService::fraisEscrow()` : si GeniusPay renvoie des frais en centimes, convertir.
- Tests : unit test conversion FCFA → centimes.

### Lot 2 — Webhooks manquants
- Ajouter `payment.refunded`, `payout.completed`, `payout.failed` dans `WebhookController::SUCCESS/FAILURE` ou dans un nouveau tableau.
- Implémenter `processRefund()` et `processPayout()`.
- Tests : feature test webhook `payment.refunded`.

### Lot 3 — Refund et payout
- Ajouter `GeniusPayService::refund($ref, $amount, $reason)` → `POST /payments/{ref}/refund`.
- Ajouter `GeniusPayService::payout($recipient, $amount, $reference)` → `POST /payouts`.
- Créer la table `payouts` (migration — à autoriser).
- Ajouter les routes locales pour déclencher un refund/payout.
- Tests : feature test refund partiel, feature test payout échoué.

### Lot 4 — Rapprochement et alerting
- Job mensuel de rapprochement.
- Dashboard admin.
- Alerting.

## 10. Points nécessitant une confirmation de GeniusPay

1. **Endpoint `/release`** : la doc ne mentionne pas `POST /payments/{ref}/release`. Confirmer qu'il existe ou utiliser `POST /payouts`.
2. **Format du timestamp webhook** : la doc ne précise pas le format ni la fenêtre de tolérance pour la protection replay.
3. **Frais réels** : la doc ne documente pas les frais GeniusPay (taux, base de calcul, frais fixes, frais Mobile Money, frais de remboursement, frais de reversement, frais non récupérables).
4. **Base de calcul** : montant encaissé vs montant brut.
5. **Tarif réel** : 1 % (SPEC) vs 3 % (code par défaut).
6. **Remboursement partiel** : confirmation que `amount` dans `POST /payments/{ref}/refund` accepte un montant partiel.
7. **Idempotence des refunds** : confirmation que `Idempotency-Key` est supporté pour les refunds.
8. **Payout** : confirmation du format `recipient` (phone, provider) et du montant en centimes.
9. **Webhook payout** : confirmation des événements `payout.completed` et `payout.failed`.
10. **Délais de reversement** : confirmation du délai entre `released` et le versement effectif au bénéficiaire.

## 11. Verdict

**BLOQUÉ sur les points contractuels** (tarifs, base de calcul, frais non récupérables) — nécessite les documents contractuels officiels de GeniusPay.

**NON BLOQUÉ sur l'API** — les endpoints `refund` et `payout` existent, les webhooks sont signés, l'idempotence est supportée. L'implémentation peut commencer sur la base de l'API documentée, avec les réserves identifiées.

**Anomalies prioritaires :**
1. Conversion FCFA → centimes (critique).
2. Webhooks manquants (élevée).
3. Refund/payout absents (élevée).
4. Vendeur crédité du montant brut (élevée).

**Arrêt — aucune correction, aucune migration, aucun commit, aucun push. Attendre autorisation explicite.**

@285@<|end|><|start|>user<|channel|>[Compressed conversation section]
Contexte chantier Djassa Online — séquestre GeniusPay. Dernière tâche : audit technique complet de l'intégration GeniusPay (unités monétaires, webhooks HMAC, remboursements, reversements, cohérence financière, sécurité/fiabilité). Livrable : audits/audit-technique-refunds-payouts-geniuspay_2026-11-25.md. Contraits : lecture seule, aucun code/config/migration/table/test/commande DB/SPEC/rapport modifié, aucun commit/push. Seul le nouveau rapport peut être créé. Ne pas commencer de correction. Attendre autorisation explicite.

The following previously compressed summaries were also part of this conversation section:
### compressed block 70
Contexte chantier Djassa Online — séquestre GeniusPay. Dernière tâche : audit technique complet de l'intégration GeniusPay (unités monétaires, webhooks HMAC, remboursements, reversements, cohérence financière, sécurité/fiabilité). Livrable : audits/audit-technique-refunds-payouts-geniuspay_2026-11-25.md. Contraits : lecture seule, aucun code/config/migration/table/test/commande DB/SPEC/rapport modifié, aucun commit/push. Seul le nouveau rapport peut être créé. Ne pas commencer de correction. Attendre autorisation explicite.


@b71@<|end|><|start|>user<|message|>Nous avons maintenant un premier bilan complet de l'intégration GeniusPay dans Djassa Online.

Je souhaite maintenant effectuer une **vérification de cohérence finale** entre :

- la documentation API Marchand GeniusPay ;
- l'implémentation actuelle de Djassa ;
- les règles économiques de la SPEC v2.

Cette vérification est **strictement en lecture seule**.

# OBJECTIF

Déterminer si l'intégration actuelle de Djassa avec GeniusPay peut être considérée comme :

A. **Conforme**  
B. **Partiellement conforme**  
C. **Non conforme**

et identifier les écarts restants avant implémentation.

## 1. Vérification des unités monétaires

Comparer les montants utilisés dans Djassa avec les exigences de GeniusPay.

Vérifier notamment :

- Le montant envoyé lors de la création d'un paiement.
- Le montant enregistré dans la transaction.
- Le montant affiché à l'acheteur.
- Le montant utilisé pour les remboursements.
- Le montant utilisé pour les reversements.
- Les conversions FCFA ↔ centimes.
- Les arrondis.

## 2. Vérification des webhooks

Comparer l'implémentation actuelle avec la documentation API.

Vérifier :

- Les événements reconnus.
- Les événements ignorés.
- La signature HMAC-SHA256.
- L'utilisation du corps brut.
- La comparaison sécurisée.
- L'idempotence.
- La validation du timestamp.
- La protection contre les rejeux.
- La gestion des événements reçus dans le désordre.

## 3. Vérification des statuts

Comparer les statuts de transaction de Djassa avec ceux de GeniusPay.

Vérifier notamment :

- `initiated`
- `held`
- `released`
- `refunded`
- `failed`
- `disputed`
- `pending`
- `completed`

Signaler les écarts.

## 4. Vérification des remboursements

Vérifier :

- La présence d'une méthode de remboursement.
- Le contrôle du montant déjà remboursé.
- L'impossibilité de rembourser plus que le montant initial.
- L'idempotence.
- La conservation des références GeniusPay.
- La gestion des erreurs.
- La possibilité de réessayer sans double remboursement.
- La cohérence des statuts locaux.

## 5. Vérification des reversements

Vérifier :

- La présence d'une méthode de reversement.
- L'identification des bénéficiaires.
- La validation des numéros Mobile Money.
- L'idempotence.
- La gestion des reversements échoués.
- Les possibilités de réessai.
- La prévention des doubles paiements.
- La réconciliation entre GeniusPay et Djassa.

## 6. Vérification de la cohérence financière

Prendre comme référence :

- `documents/SPEC-SEQUESTRE-PIN.md`
- `audits/consolidation-finale-geniuspay-mvp_2026-11-25.md`

Vérifier notamment :

- Commission Djassa : 5 %, minimum 100 FCFA.
- Frais GeniusPay payés par l'acheteur selon la SPEC actuelle.
- Absence de double déduction.
- Cohérence entre montant encaissé et montant disponible.
- Cohérence entre vendeur, livreur et plateforme.
- Remboursements partiels.
- Remboursements après reversement.
- Absence de financement fictif.
- Conservation d'un historique financier vérifiable.

## 7. Vérification de la sécurité

Examiner :

- Webhook falsifié.
- Webhook rejoué.
- Événement reçu dans le désordre.
- Timeout après exécution effective chez GeniusPay.
- Réponse GeniusPay inconnue.
- Payout échoué mais marqué comme réussi localement.
- Remboursement réussi mais non enregistré localement.
- Écart entre le solde disponible et les opérations réellement effectuées.

## 8. LIVRABLE

Créer uniquement :

`audits/verification-coherence-finale-geniuspay_2026-11-25.md`

Le rapport doit présenter :

1. Les écarts confirmés.
2. Les risques restants.
3. Les éléments conformes.
4. Les éléments à confirmer auprès de GeniusPay.
5. Le verdict final : A, B ou C.

# CONTRAINTES ABSOLUES

Cette mission est STRICTEMENT EN LECTURE SEULE sur l'application.

- Ne modifier aucun fichier applicatif.
- Ne modifier aucune configuration.
- Ne créer aucune migration.
- Ne modifier aucune table.
- Ne lancer aucun test.
- Ne lancer aucune commande susceptible de modifier la base de données.
- Ne modifier aucune SPEC existante.
- Ne modifier aucun rapport existant.
- Ne créer aucun commit.
- Ne faire aucun push.

Seul le nouveau rapport d'audit demandé peut être créé.

À la fin, présenter un résumé des conclusions, les anomalies prioritaires et les blocages restants.

NE COMMENCER AUCUNE CORRECTION ET ATTENDRE MON AUTORISATION EXPLICITE. 

@288@<|end|><|start|>advisor<|channel|>analysis<|message|>Context at max — must compress NOW before doing anything. The new task: produce a final coherence verification report comparing GeniusPay API docs, Djassa implementation, and SPEC v2 rules. Output: `audits/verification-coherence-finale-geniuspay_2026-11-25.md`. Read-only.

Compress the oldest resolved history first. The newest active messages are @287@ (compress result) and @288@ (the new task). Let me compress a range of older messages. The most recent compress was @287@. So compress @271@→@286@? Let me compress @271@→@286@ (the audit report + the user's "Nous avons maintenant un premier bilan" + the new task @288@? No, keep @288@ visible).

Actually @288@ is the active task. Compress @271@→@287@? @287@ is the compress result. Let me compress @271@→@286@.<|end|><|start|>advisor to=compress<|channel|>analysis <|constrain|>xml<|message|><rfl:parameter name="topic">
input removed due to failed tool call]