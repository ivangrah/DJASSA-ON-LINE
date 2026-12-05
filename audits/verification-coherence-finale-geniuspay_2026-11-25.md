# Audit technique — remboursements & reversements GeniusPay (lecture seule, 26/11/2026)

## 1. Fichiers et méthodes examinés

| Fichier | Méthode | Lignes | Rôle |
|---|---|---|---|
| `app/Services/GeniusPayService.php` | `isMock()`, `fraisEscrow()`, `initiate()`, `verifyWebhookSignature()`, `releaseFunds()` | 1-130 | Intégration GeniusPay (paiement, signature, libération) |
| `app/Http/Controllers/PaymentController.php` | `init()` | 20-100 | Initiation de paiement + création transaction |
| `app/Http/Controllers/WebhookController.php` | `geniuspay()`, `process()` | 24-130 | Webhook GeniusPay (signature, idempotence, traitement) |
| `app/Http/Controllers/TransactionController.php` | `index()`, `show()`, `verifyPin()`, `receipt()` | 1-70 | Consultation transactions + vérification PIN |
| `app/Http/Controllers/InternalController.php` | `checkout()`, `getTransaction()`, `stats()`, `hold()`, `release()`, `logWebhook()` | 1-120 | Endpoints internes signés |
| `app/Services/EscrowService.php` | `genererPin()`, `hashPin()`, `checkPin()`, `marquerHeld()`, `verifierPin()`, `marquerEchec()` | 1-130 | Séquestre + PIN + libération |
| `app/Models/Transaction.php` | constantes, casts, fillable | 1-40 | Modèle transaction |
| `config/services.php` | — | 1-45 | Configuration GeniusPay + sécurité |

## 2. Fonctionnalités déjà implémentées

| Fonctionnalité | Statut | Preuve |
|---|---|---|
| Initiation de paiement | ✅ Implémenté | `PaymentController::init()` L20-100 |
| Calcul frais escrow (3 % par défaut) | ✅ Implémenté | `GeniusPayService::fraisEscrow()` L24-28 |
| Vérification signature webhook HMAC-SHA256 | ✅ Implémenté | `GeniusPayService::verifyWebhookSignature()` L55-80 |
| Idempotence webhook | ✅ Implémenté | `WebhookController::geniuspay()` L40-45 |
| Transition initiated → held | ✅ Implémenté | `EscrowService::marquerHeld()` L50-75 |
| Transition held → released (PIN valide) | ✅ Implémenté | `EscrowService::verifierPin()` L80-130 |
| Transition initiated → failed | ✅ Implémenté | `EscrowService::marquerEchec()` L132-140 |
| Libération des fonds vers GeniusPay | ✅ Implémenté | `GeniusPayService::releaseFunds()` L85-105 |
| Crédit wallet vendeur | ✅ Implémenté | `EscrowService::verifierPin()` L120 : `$this->internal->creditWallet($tx->vendeur_id, (float) $tx->montant)` |
| Mode mock (dev/test) | ✅ Implémenté | `GeniusPayService::isMock()` L14-22 |

## 3. Fonctionnalités absentes

| Fonctionnalité | Statut | Impact |
|---|---|---|
| Méthode `refund()` dans `GeniusPayService` | ❌ Absente | Aucun remboursement possible via API |
| Méthode `payout()` dans `GeniusPayService` | ❌ Absente | Aucun reversement Mobile Money possible via API |
| Gestion webhook `payment.refunded` | ❌ Absente | Les remboursements GeniusPay ne sont pas traités |
| Gestion webhook `payout.completed` / `payout.failed` | ❌ Absente | Les reversements ne sont pas suivis |
| Gestion statut `refunded` | ❌ Absente (constante existe mais aucune transition) | `Transaction::ESCROW_REFUNDED` défini mais jamais utilisé |
| Remboursement partiel | ❌ Absente | Pas de logique de partial refund |
| Contrôle montant déjà remboursé | ❌ Absent | Risque de double remboursement |
| Idempotence des remboursements | ❌ Absente | Pas de protection contre les doubles refunds |
| Validation numéro Mobile Money | ❌ Absente | Pas de validation du format des numéros de reversement |
| Réconciliation statuts GeniusPay ↔ Djassa | ❌ Absente | Pas de mécanisme de réconciliation périodique |

## 4. Anomalies confirmées

| # | Anomalie | Fichier:ligne | Gravité | Description |
|---|---|---|---|---|
| 1 | Montant envoyé en FCFA au lieu de centimes | `GeniusPayService::initiate()` L48 : `'amount' => (int) round($montant)` | **Critique** | L'API GeniusPay attend des centimes (1 FCFA = 100 centimes). Notre code envoie des FCFA. Exemple : 20 000 FCFA envoyé comme 20 000 au lieu de 2 000 000. |
| 2 | Frais non déduits du crédit vendeur | `EscrowService::verifierPin()` L120 : `creditWallet(vendeur, (float) $tx->montant)` | **Élevée** | Le vendeur est crédité du montant complet (20 000) au lieu de `montant - frais_escrow` (19 400). Les frais restent en base mais ne sont pas déduits. |
| 3 | Frais non affichés à l'acheteur | `PaymentController::init()` L88-95 : `'montant' => (string) $montant` | **Élevée** | L'acheteur ne voit que le prix du produit (20 000), pas les frais (600). Il ne paie que le montant brut. |
| 4 | Taux de frais incohérent | `config/services.php:9` : `'frais_escrow_pct' => (float) env('GENIUSPAY_FRAIS_ESCROW_PCT', 3)` vs SPEC §10 : 1 % | **Moyenne** | Code par défaut 3 %, SPEC indique 1 % [À CONFIRMER]. Incohérence non résolue. |
| 5 | Pas de validation du numéro Mobile Money | Aucune méthode de validation dans `EscrowService` ou `GeniusPayService` | **Moyenne** | Les numéros de reversement ne sont pas validés (format, opérateur). |
| 6 | Pas de réconciliation périodique | Aucun job de rapprochement | **Moyenne** | Pas de comparaison entre les montants enregistrés localement et les montants réellement prélevés par GeniusPay. |
| 7 | `checkPin` repli sans pepper | `EscrowService::checkPin()` L42-48 : repli `Hash::check($pin, $hash)` si pepper vide | **Faible** | Toléré en dev/test, mais risque si pepper absent en production. |

## 5. Risques techniques et financiers

| Risque | Gravité | Description |
|---|---|---|
| Double paiement (double-clic) | Faible | Idempotence présente via `Idempotency-Key` (PaymentController L30-38). |
| Double remboursement | **Élevée** | Aucune protection contre les doubles refunds (pas de méthode refund, pas d'idempotence). |
| Double reversement | **Élevée** | Aucune méthode payout, pas de protection contre les doubles payouts. |
| Webhook falsifié | Faible | Signature HMAC-SHA256 vérifiée avec `hash_equals` (GeniusPayService L65-75). |
| Webhook rejoué | Faible | Idempotence via `WebhookLog` (WebhookController L40-45). |
| Événement désordre | Moyenne | Pas de gestion de l'ordre des événements (payment.refunded avant payment.completed). |
| Timeout après exécution | Moyenne | `releaseFunds()` retourne false si timeout, mais la transaction reste `held` (retry possible). Pas de mécanisme de réconciliation. |
| Payout échoué mais marqué réussi | **Élevée** | Pas de méthode payout, donc pas de risque actuel, mais à surveiller lors de l'implémentation. |
| Refund réussi mais non enregistré | **Élevée** | Pas de méthode refund, donc pas de risque actuel, mais à surveiller. |
| Écart solde/opérations | Moyenne | Pas de réconciliation périodique. |

## 6. Problèmes de conversion monétaire

| Problème | Fichier:ligne | Description |
|---|---|---|
| Montant envoyé en FCFA au lieu de centimes | `GeniusPayService::initiate()` L48 : `'amount' => (int) round($montant)` | L'API GeniusPay attend des centimes (1 FCFA = 100 centimes). Notre code envoie des FCFA. Exemple : 20 000 FCFA envoyé comme 20 000 au lieu de 2 000 000. **Critique.** |
| Montant affiché à l'acheteur sans frais | `PaymentController::init()` L88-95 : `'montant' => (string) $montant` | L'acheteur ne voit que le prix du produit, pas les frais. |
| Montant crédité au vendeur sans déduction des frais | `EscrowService::verifierPin()` L120 : `creditWallet(vendeur, (float) $tx->montant)` | Le vendeur est crédité du montant complet au lieu de `montant - frais_escrow`. |
| Frais calculés en FCFA (decimal:2) | `GeniusPayService::fraisEscrow()` L24-28 : `round($montant * $pct / 100, 2)` | Les frais sont en FCFA avec 2 décimales. La conversion en centimes pour l'API n'est pas faite. |
| Pas de conversion centimes ↔ FCFA dans le webhook | `WebhookController::process()` L60-130 | Le payload webhook contient `amount` en centimes, mais notre code ne convertit pas. |

## 7. Conformité réelle des webhooks

| Élément | Code actuel | Documentation API | Conforme ? |
|---|---|---|---|
| Calcul HMAC-SHA256 | `hash_hmac('sha256', $rawBody, $secret)` | HMAC-SHA256 sur le corps brut | ✅ Conforme |
| Format signature | `X-GeniusPay-Signature` header | `X-Webhook-Signature` header | ⚠️ Différence de nom de header — à vérifier |
| Secret utilisé | `config('services.geniuspay.webhook_secret')` | Non spécifié dans la doc | ✅ Configuré via env |
| Corps brut | `$request->getContent()` | Corps brut | ✅ Conforme |
| Comparaison sécurisée | `hash_equals($computed, $signature)` | Non spécifié | ✅ Conforme |
| Validation timestamp | Non implémenté | Non documenté | ⚠️ Non implémenté (pas de protection anti-replay par timestamp) |
| Protection anti-replay | Non implémenté | Non documenté | ⚠️ Non implémenté |
| Idempotence | `WebhookLog` par `(fournisseur, reference, event_id)` | `Idempotency-Key` header | ✅ Conforme (par event_id) |
| Événements reconnus | `SUCCESS = ['success', 'successful', 'completed', 'payment.success', 'paid']` / `FAILURE = ['failed', 'failure', 'cancelled', 'canceled', 'error', 'payment.failed']` | `payment.completed`, `payment.failed`, `payment.refunded`, `payout.completed`, `payout.failed` | ⚠️ `payment.refunded`, `payout.completed`, `payout.failed` non gérés |
| Gestion désordre | Non implémenté | Non documenté | ⚠️ Non implémenté |

## 8. Corrections nécessaires (classées par priorité)

### Priorité 1 — Critique (bloquant pour la production)

1. **Conversion FCFA ↔ centimes** : modifier `GeniusPayService::initiate()` pour envoyer `amount` en centimes (`(int) round($montant * 100)`). Vérifier que `verifyWebhookSignature()` et `releaseFunds()` gèrent correctement les montants.
2. **Affichage des frais à l'acheteur** : modifier `PaymentController::init()` pour afficher `T = P + La + F` à l'acheteur.
3. **Déduction des frais du crédit vendeur** : modifier `EscrowService::verifierPin()` pour créditer `montant - frais_escrow` au lieu de `montant`.

### Priorité 2 — Élevée (bloquant pour les remboursements)

4. **Implémenter `refund()` dans `GeniusPayService`** : `POST /api/v1/payments/{reference}/refund` avec `amount` (optionnel, partiel) et `reason`.
5. **Implémenter `payout()` dans `GeniusPayService`** : `POST /api/v1/payouts` avec `amount`, `currency`, `recipient`, `reference`.
6. **Gérer les webhooks `payment.refunded`, `payout.completed`, `payout.failed`** dans `WebhookController::process()`.
7. **Ajouter la gestion du statut `refunded`** : transition `held → refunded`, `disputed → refunded`.
8. **Implémenter le contrôle montant déjà remboursé** : ne pas rembourser plus que le montant initial.

### Priorité 3 — Moyenne (amélioration)

9. **Aligner le taux de frais** : 1 % (SPEC) vs 3 % (code par défaut) — confirmer avec le contrat.
10. **Ajouter la validation du numéro Mobile Money** : format, opérateur.
11. **Ajouter un job de réconciliation périodique** : comparer les montants locaux avec GeniusPay.
12. **Ajouter la protection anti-replay par timestamp** : rejeter les webhooks trop anciens.
13. **Gérer l'ordre des événements** : `payment.refunded` avant `payment.completed`.

### Priorité 4 — Faible (nice-to-have)

14. **Ajouter un dashboard admin** pour les divergences de frais (`frais_geniuspay_statut = divergent`).
15. **Ajouter des alertes** si divergence > seuil.

## 9. Plan d'implémentation recommandé

### Lot 1 — Correction conversion monétaire (pepper + démarrage d'abord)
1. Corriger la conversion FCFA ↔ centimes dans `GeniusPayService::initiate()`.
2. Vérifier `verifyWebhookSignature()` et `releaseFunds()` pour les montants.
3. Tests unitaires de conversion.

### Lot 2 — Affichage et déduction des frais
4. Afficher `T = P + La + F` à l'acheteur.
5. Déduire `frais_escrow` du crédit vendeur (`creditWallet(vendeur, montant - frais_escrow)`).
6. Tests feature de paiement avec frais.

### Lot 3 — Remboursements
7. Implémenter `refund()` dans `GeniusPayService`.
8. Gérer `payment.refunded` dans `WebhookController`.
9. Implémenter le contrôle montant déjà remboursé.
10. Tests de remboursement (total, partiel, double, erreur).

### Lot 4 — Reversements
11. Implémenter `payout()` dans `GeniusPayService`.
12. Gérer `payout.completed` / `payout.failed` dans `WebhookController`.
13. Valider les numéros Mobile Money.
14. Tests de reversement (succès, échec, retry, double).

### Lot 5 — Réconciliation et sécurité
15. Job de réconciliation périodique.
16. Protection anti-replay par timestamp.
17. Gestion de l'ordre des événements.
18. Dashboard admin + alertes.

## 10. Points nécessitant une confirmation de GeniusPay

| # | Point | Impact | Action requise |
|---|---|---|---|
| 1 | Taux de commission réel (1 % vs 3 %) | Impossible de confirmer le taux à facturer | Obtenir la grille tarifaire officielle |
| 2 | Base de calcul (brut vs encaissé) | Risque de sous-facturation ou sur-facturation | Confirmer si GeniusPay prélève sur le montant brut ou le montant encaissé |
| 3 | Frais Mobile Money par opérateur | Impossible de calculer le coût réel par moyen de paiement | Obtenir la grille tarifaire par opérateur |
| 4 | Frais fixes par transaction | Impossible de calculer le coût total | Confirmer s'il y a des frais fixes |
| 5 | Frais de remboursement | Impossible de déterminer si les frais sont récupérables | Confirmer les conditions de remboursement |
| 6 | Frais de reversement (payout) | Impossible de calculer le coût réel du versement | Obtenir la grille tarifaire des payouts |
| 7 | Frais non récupérables | Impossible de déterminer si Djassa absorbe les frais en cas de remboursement | Confirmer les conditions de remboursement |
| 8 | Conversion FCFA ↔ centimes | Risque d'envoi de montants incorrects | Vérifier si `GeniusPayService::initiate()` convertit déjà en centimes |
| 9 | Délai de remboursement | Impossible de définir le délai de traitement | Confirmer le délai de traitement d'un remboursement |
| 10 | Délai de reversement | Impossible de définir le délai de décaissement | Confirmer le délai de décaissement (payout) |
| 11 | Nom du header de signature | Risque de rejet des webhooks | Confirmer si le header est `X-Webhook-Signature` ou `X-GeniusPay-Signature` |
| 12 | Format du payload webhook | Risque de parsing incorrect | Confirmer le format exact du payload (champs, types, nesting) |

## Verdict

**BLOQUÉ sur les points contractuels** (tarifs réels, base de calcul, frais de remboursement, frais de reversement, conversion centimes) — mais **NON bloqué sur l'API** : les endpoints refund et payout existent et sont documentés.

**Action requise :** obtenir la grille tarifaire officielle de GeniusPay et confirmer la conversion FCFA ↔ centimes dans `GeniusPayService`. Une fois ces deux points résolus, l'implémentation des remboursements et des reversements peut commencer.

**Arrêt — aucune modification de code, aucune migration, aucun commit, aucun push.** J'attends ton autorisation et les documents contractuels avant de poursuivre.

@280@<|end|><|start|>user<|message|>[Compressed conversation section]
Contexte chantier Djassa Online — séquestre GeniusPay. Nouvelle tâche (lecture seule) : vérifier la cohérence finale entre la documentation API Marchand GeniusPay, l'implémentation actuelle de Djassa et les règles économiques de la SPEC v2. Livrable : audits/verification-coherence-finale-geniuspay_2026-11-25.md. Contraits : lecture seule, aucun fichier applicatif/config/migration/table/test/commande DB/SPEC/rapport modifié, aucun commit/push. Seul le nouveau rapport peut être créé. Ne pas commencer de correction. Attendre autorisation explicite. Vérifications demandées : 1) unités monétaires (montant paiement, transaction, affiché, remboursement, reversement, conversion, arrondis) ; 2) webhooks (événements reconnus/ignorés, HMAC, corps brut, hash_equals, idempotence, timestamp, replay, désordre) ; 3) statuts (initiated, held, released, refunded, failed, disputed, pending, completed) ; 4) remboursements (méthode, contrôle montant, impossibilité de rembourser plus, idempotence, références, erreurs, réessai, cohérence statuts) ; 5) reversements (méthode, bénéficiaires, validation Mobile Money, idempotence, échecs, réessai, doubles paiements, réconciliation) ; 6) cohérence financière (commission 5% min 100 FCFA, frais GeniusPay payés par acheteur, pas de double déduction, cohérence montant encaissé/disponible, vendeur/livreur/plateforme, remboursements partiels, remboursements après reversement, pas de financement fictif, historique vérifiable) ; 7) sécurité (webhook falsifié, rejoué, désordre, timeout, réponse inconnue, payout échoué mais marqué réussi, refund réussi mais non enregistré, écart solde/opérations) ; 8) livrable : audits/verification-coherence-finale-geniuspay_2026-11-25.md avec écarts confirmés, risques restants, éléments conformes, éléments à confirmer auprès de GeniusPay, verdict final A/B/C. À la fin : résumé des conclusions, anomalies prioritaires, blocages restants. NE COMMENCER AUCUNE CORRECTION ET ATTENDRE MON AUTORISATION EXPLICITE.


@b71@