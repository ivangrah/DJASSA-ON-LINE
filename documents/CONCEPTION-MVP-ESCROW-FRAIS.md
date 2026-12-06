> **Obsolète — remplacée par [`SPEC-SEQUESTRE-PIN.md` §10 (grille validée)](SPEC-SEQUESTRE-PIN.md)** et l’ADR [`0002-base-frais-t.md`](adr/0002-base-frais-t.md). Ce document du 25/11 est conservé à titre historique : ses montants et taux (notamment l’ancien taux de 3 % par défaut) ne font plus foi.

# Conception technique — Modèle MVP des frais GeniusPay (lecture seule)

**Date :** 25/11/2026  
**Branche :** `docs/cahier-des-charges`  
**Source de vérité économique :** `documents/SPEC-SEQUESTRE-PIN.md` § 10  
**Statut :** conception, aucune modification de code, aucune migration, aucun commit.

---

## 1. Règle économique de référence (SPEC § 10)

### 1.1 Notations (FCFA, francs entiers, `NUMERIC(12,2)`)

| Symbole | Définition |
|---|---|
| `P` | Prix de l'objet (ou soulte pour un troc) |
| `L` | Frais de livraison, `L = La + Lv` (part acheteur + part vendeur), `L = 0` en main propre |
| `F` | Frais GeniusPay, à la charge de l'acheteur. Taux communiqué : **1 %** [À CONFIRMER dans le contrat] |
| `C` | Commission plateforme (5 % de `P`, prélevée sur le vendeur) |
| `T` | Total payé par l'acheteur, `T = P + La + F`. Si GeniusPay prélève 1 % du montant encaissé : `T = ceil(N / 0,99)`, `F = T − N` |
| `N` | Montant réellement bloqué (net de `F`), `N = P + La` |

### 1.2 Flux à la libération (`released`)

- Vendeur reçoit : `P − C − Lv`
- Livreur reçoit : `L` (mode `livreur` seulement)
- Plateforme reçoit : `C`
- Invariant : `N = versé vendeur + versé livreur + commission + remboursé`
  (vérification : `(P − C − Lv) + (La + Lv) + C = P + La = N`)

### 1.3 Flux au remboursement (`refunded`)

- L'acheteur récupère `N` (prix + sa part de livraison), la commission n'est **jamais** prélevée.
- La commission est **calculée et figée** à la création, mais **comptabilisée seulement à `released`**.
- Le total `T`, `F`, `La`, `Lv`, `C` et les montants versés sont affichés à l'acheteur **avant** le paiement et ne changent plus ensuite.

### 1.4 Règles techniques

- Montants en `NUMERIC(12,2)` côté base, toujours en francs entiers dans les calculs, une seule règle d'arrondi.
- Montant et devise d'un webhook toujours comparés à la transaction.
- Échec du versement après `released` : nouvelle tentative + alerte, sans repasser en `held`.

### 1.5 Échec de livraison (§ 10.5)

| Cause | Livreur | Acheteur | Vendeur |
|---|---|---|---|
| Acheteur absent, 1ʳᵉ tentative | non payé | — | — |
| Acheteur absent, tentatives épuisées | payé `L`, prélevé sur `N` | supporte toute la livraison, récupère `N − L` | récupère son article |
| Article non conforme (litige gagné) | payé `L` par la plateforme (MVP) | remboursé de `N` | sanction, `L` à recouvrer |
| Faute du livreur | non payé | remboursé de `N` | non pénalisé |

### 1.6 Règles à valider (propositions)

| # | Sujet | Proposition |
|---|---|---|
| 1 | Commission | Taux unique de départ 5 % de `P`, prélevé sur le vendeur, configurable par plan (`gratuit` / `pro`). Commission minimale : [À DÉCIDER]. |
| 2 | Livraison | Répartition moitié-moitié. `Lv = floor(L / 2)`, `La = L − Lv` (acheteur paie le franc restant). |
| 3 | Frais Mobile Money de versement | Supportés par celui qui reçoit (déduits de son versement). Taux GeniusPay 1 % sur l'encaissement ; application aux versements, frais fixes, arrondi : [À VÉRIFIER dans le contrat]. |
| 4 | `F` si remboursement | Rendus à l'acheteur si la faute n'est pas la sienne. Perdus si c'est lui qui annule sans motif ou refuse le colis. En MVP la plateforme absorbe le coût quand ce n'est pas la faute de l'acheteur. |
| 5 | Échec de livraison | Voir tableau ci-dessus. |
| 6 | Troc avec soulte | Commission calculée sur la soulte seulement. Troc sans soulte : pas de commission en MVP. |

---

## 2. Architecture financière actuelle (code)

### 2.1 État des lieux

| Composant | Fichier | Ligne | Comportement actuel |
|---|---|---|---|
| Calcul frais | `GeniusPayService::fraisEscrow()` | L39-43 | `round($montant * config('services.geniuspay.frais_escrow_pct', 3) / 100, 2)` — **taux 3 % par défaut**, non aligné avec le 1 % de la SPEC |
| Initiation paiement | `PaymentController::init()` | L73-80 | Crée `Transaction` avec `montant` et `frais_escrow` (figés) ; envoie `$montant` à GeniusPay (sans frais) ; répond `'montant' => (string) $montant` (sans frais) |
| Abonnement Pro | `InternalController` | — | `frais_escrow => 0` (mock) |
| Webhook | `WebhookController::process()` | L65+ | Succès → `marquerHeld` (crée PIN, setArticle reserved, publish escrow.held) ; **aucune lecture de frais** |
| Libération | `EscrowService::verifierPin()` | L94-155 | `releaseFunds(GeniusPay)` puis `creditWallet(vendeur, (float) $tx->montant)` — crédit du montant complet, **pas** `montant - frais` |
| Modèle | `Transaction` | L15 | `frais_escrow` nullable decimal:2, cast decimal:2 |

### 2.2 Constat

Le frais est **calculé et stocké** (`frais_escrow`) mais :
- jamais envoyé dans le payload GeniusPay (montant brut envoyé),
- jamais affiché à l'acheteur,
- jamais déduit du crédit vendeur,
- jamais réellement encaissé.

**Risque : Djassa supporte indirectement les frais GeniusPay.**

### 2.3 Écart SPEC vs code

| Règle SPEC § 10 | État code | Conforme ? |
|---|---|---|
| `F` à la charge de l'acheteur, ajouté au prix | `frais_escrow` stocké, jamais envoyé ni affiché | **Non** |
| `T = P + La + F` affiché avant paiement | Réponse `montant` = `P` seul | **Non** |
| `N = P + La` bloqué | `montant` envoyé = `P` (pas `N`) | **Non** |
| Vendeur reçoit `P − C − Lv` | `creditWallet(vendeur, montant)` = `P` complet | **Non** |
| Invariant `N = versé vendeur + livreur + commission + remboursé` | Non testé, non vérifié | **Non** |
| Commission figée à la création, comptabilisée à `released` | Non implémenté | **Non** |
| Frais GeniusPay rendus à l'acheteur si faute non sienne | Non implémenté | **Non** |

---

## 3. Conception proposée (MVP — acheteur payeur unique)

> **Décision MVP retenue :** l'acheteur est le payeur unique des frais GeniusPay. Le partage 50/50 et l'OPT-OUT vendeur sont reportés à un chantier ultérieur.

### 3.1 Champs base de données (migration future, non créée ici)

| Colonne | Type | Rôle | Existant ? |
|---|---|---|---|
| `montant` | `NUMERIC(12,2)` | `P` (prix / soulte) | ✅ existant |
| `frais_escrow` | `NUMERIC(12,2)` | `F` (frais GeniusPay) | ✅ existant |
| `commission` | `NUMERIC(12,2)` | `C` (commission plateforme) | ❌ à créer |
| `part_livraison_acheteur` | `NUMERIC(12,2)` | `La` | ❌ à créer |
| `part_livraison_vendeur` | `NUMERIC(12,2)` | `Lv` | ❌ à créer |
| `montant_total` | `NUMERIC(12,2)` | `T` (total payé par l'acheteur) | ❌ à créer |
| `montant_bloque` | `NUMERIC(12,2)` | `N` (net de `F`) | ❌ à créer (ou calculé) |

### 3.2 Moments de calcul

| Moment | Calcul | Responsable |
|---|---|---|
| Initiation (`PaymentController::init`) | `F = fraisEscrow(P)` ; `La`, `Lv` si mode livreur ; `C = 5% × P` ; `N = P + La` ; `T = ceil(N / 0.99)` (si majoration) ou `T = P + La + F` | `PaymentController` |
| Affichage acheteur | `T`, `F`, `La`, `Lv`, `C` affichés **avant** le paiement, ne changent plus | frontend (lecture) |
| Paiement GeniusPay | Envoi de `T` (montant total incluant frais) | `GeniusPayService::initiate` |
| Webhook succès | `marquerHeld` avec `N` bloqué | `WebhookController::process` |
| Libération | `creditWallet(vendeur, P − C − Lv)` ; `creditWallet(livreur, L)` ; plateforme reçoit `C` | `EscrowService::verifierPin` |
| Remboursement | Acheteur récupère `N` ; commission jamais prélevée | `EscrowService` |

### 3.3 Fichiers et responsabilités

| Fichier | Responsabilité actuelle | Modification proposée |
|---|---|---|
| `GeniusPayService::fraisEscrow()` | Calcule 3 % (taux par défaut) | Aligner le taux sur la SPEC (1 % confirmé par contrat) ; garder configurable |
| `GeniusPayService::initiate()` | Envoie `montant` brut | Envoyer `T` (montant total incluant frais) |
| `PaymentController::init()` | Crée `Transaction` avec `montant` + `frais_escrow` ; répond `montant` | Calculer `T`, `F`, `La`, `Lv`, `C`, `N` ; stocker tous les champs ; répondre `montant_total` (= `T`) |
| `InternalController` | `frais_escrow => 0` (mock) | Idem : calculer les frais pour les abonnements Pro |
| `Transaction` model | `frais_escrow` nullable decimal:2 | Ajouter les colonnes `commission`, `part_livraison_acheteur`, `part_livraison_vendeur`, `montant_total`, `montant_bloque` |
| `WebhookController::process()` | Succès → `marquerHeld`, pas de lecture frais | Comparer `F` calculé vs `F` rapporté par le webhook (si disponible), journaliser l'écart, alerter si > 1 FCFA |
| `EscrowService::verifierPin()` | `creditWallet(vendeur, montant)` complet | `creditWallet(vendeur, P − C − Lv)` ; `creditWallet(livreur, L)` ; plateforme reçoit `C` |

### 3.4 Répartition à la libération (`released`)

```
Vendeur  = P − C − Lv
Livreur  = L  (= La + Lv, mode livreur seulement)
Plateforme = C
Invariant : N = Vendeur + Livreur + Commission + Remboursé
            (P − C − Lv) + (La + Lv) + C = P + La = N  ✓
```

### 3.5 OPT-OUT vendeur (reporté à un chantier ultérieur)

Le vendeur peut choisir d'absorber la totalité des frais GeniusPay (`F`). Dans ce cas :
- `T = P + La` (pas de majoration),
- le vendeur reçoit `P − C − Lv − F`.

À implémenter dans un chantier dédié (pas dans le MVP).

### 3.6 Remboursement (`refunded`)

- L'acheteur récupère `N` (prix + sa part de livraison).
- La commission n'est **jamais** prélevée.
- La commission est **calculée et figée** à la création, mais **comptabilisée seulement à `released`**.
- Les frais `F` sont **rendus à l'acheteur** si la faute n'est pas la sienne (vendeur qui ne livre pas, article non conforme, litige gagné). Perdus si c'est lui qui annule sans motif ou refuse le colis. En MVP la plateforme absorbe le coût quand ce n'est pas la faute de l'acheteur.

### 3.7 Risques et garde-fous

| Risque | Garde-fou |
|---|---|
| Double déduction | Idempotence sur `released` (déjà implémentée côté `verifierPin` : `if ($tx->escrow_status === ESCROW_RELEASED) return $tx`) |
| Frais estimés vs réels | Comparer `F` calculé et `F` rapporté par le webhook, journaliser l'écart, alerter si > 1 FCFA |
| Majoration insuffisante | Si GeniusPay prélève 1 % du montant encaissé : `T = ceil(N / 0.99)`, `F = T − N` (net reçu ≥ `N`) |
| Versements avec frais | Si le même 1 % s'applique aux versements : vendeur reçoit `P − C − Lv − (1% × (P − C − Lv))`, livreur `L − (1% × L)` |
| Escrow indisponible | Réponse 503, administration sans erreur 500 (règle AGENTS.md) |

### 3.8 Tests à ajouter (future implémentation)

1. Invariant d'argent respecté sur chaque scénario de test.
2. Deux validations simultanées du même PIN : une seule libération (test à deux connexions).
3. Webhook rejoué : aucun double effet. Webhook sans signature valide : 401.
4. Escrow indisponible : réponse 503, administration sans erreur 500.
5. Comparaison `F` calculé vs `F` rapporté, journalisation de l'écart.
6. Exemple chiffré : `P = 20 000`, `L = 1 000`, taux 5 % → `La = 500`, `Lv = 500`, `C = 1 000`, `N = 20 500`. À la libération : vendeur `18 500`, livreur `1 000`, plateforme `1 000` = `20 500 = N`. `F` s'ajoute au total payé par l'acheteur mais n'entre pas dans cette égalité.

---

## 4. Contraintes financières à vérifier

| Contrainte | État actuel | Action requise |
|---|---|---|
| Frais estimés vs réels | `F` calculé localement à 3 %, jamais comparé au réel | Ajouter comparaison dans `WebhookController::process` |
| Rapprochement webhook | Payload non consommé pour les frais | Vérifier si le webhook GeniusPay fournit les frais réels ; si oui, les stocker dans `frais_geniuspay_reel` |
| Double déduction | Aucune déduction réelle actuellement | Implémenter `creditWallet(vendeur, P − C − Lv)` avec idempotence |
| Majoration | Non implémentée | Si GeniusPay prélève 1 % du montant encaissé : `T = ceil(N / 0.99)` |

---

## 5. Fichiers concernés par une future implémentation

| Fichier | Modification |
|---|---|
| `app/Services/GeniusPayService.php` | `fraisEscrow()` : aligner taux (1 % confirmé par contrat) ; `initiate()` : envoyer `T` au lieu de `montant` |
| `app/Http/Controllers/PaymentController.php` | `init()` : calculer `T`, `F`, `La`, `Lv`, `C`, `N` ; stocker tous les champs ; répondre `montant_total` |
| `app/Http/Controllers/InternalController.php` | `abonnement` : calculer les frais pour les abonnements Pro |
| `app/Models/Transaction.php` | Ajouter colonnes `commission`, `part_livraison_acheteur`, `part_livraison_vendeur`, `montant_total`, `montant_bloque` |
| `app/Http/Controllers/WebhookController.php` | `process()` : comparer `F` calculé vs `F` rapporté, journaliser l'écart |
| `app/Services/EscrowService.php` | `verifierPin()` : `creditWallet(vendeur, P − C − Lv)` ; `creditWallet(livreur, L)` |

---

## 6. Décisions économiques encore nécessaires (marquées [À DÉCIDER] dans la SPEC)

1. **Délais** : délai de confirmation, délai de libération automatique (variante B déconseillée en MVP).
2. **Max tentatives de livraison** : nombre maximal avant annulation.
3. **Qui paie les frais d'échec** : recommandation — acheteur absent supporte la livraison, livreur payé `L` prélevé sur `N`.
4. **Répartition frais GeniusPay/Mobile Money** : tarif réel vs 3 % actuel ; application aux versements ; frais fixes ; arrondi.
5. **Litiges partiels** : remboursement partiel possible ou tout-ou-rien.
6. **Max missions par livreur** : capacité maximale simultanée.
7. **Commission minimale** : pour qu'une petite vente ne soit jamais à perte.
8. **Taux GeniusPay réel** : confirmer 1 % dans le contrat (base de calcul, frais fixes, arrondi, frais sur les versements).

---

## 7. Verdict

**Conception complète, lecture seule, aucune modification effectuée.**  
Attendre autorisation avant toute implémentation.

@207@<|end|><|start|>user<|message|>[Compressed conversation section]
Contexte chantier livreur V1.3, phase 8 terminée. Nouvelle tâche : produire une conception technique complète du modèle MVP des frais GeniusPay (lecture seule, pas d'implémentation). Étapes : 1) vérifier règle économique de référence (SPEC v2 §10) ; 2) examiner architecture financière actuelle ; 3) proposer conception (fichiers, responsabilités, champs, moments calcul, répartition, OPT-OUT, remboursements, risques, tests) ; 4) vérifier contraintes financières (frais estimés vs réels, rapprochement/réconciliation si webhook ne donne pas les frais). Restrictions : lecture seule, aucune modif/migration/test/commit/push, pas de changement logique financière, pas d'implémentation. Terminer par plan technique + décisions économiques encore nécessaires. Attendre autorisation. Investigation terminée (voir précédents) : GeniusPayService::fraisEscrow L39-43 (3%), PaymentController::init L73 (montant, frais_escrow), InternalController (frais_escrow=>0), WebhookController::process (pas de lecture frais), EscrowService::verifierPin (creditWallet(vendeur, montant) complet), Transaction L15 (frais_escrow nullable decimal:2). SPEC §10 : P, L=La+Lv, F (1%), C (5%), T=P+La+F, N=P+La, vendeur=P-C-Lv, livreur=L, plateforme=C, invariant N=versé vendeur+livreur+commission+remboursé. Résultat : B (documenté mais pas appliqué). Conception produite (voir précédents) : MVP acheteur payeur unique, partage 50/50 et OPT-OUT reportés. Fichiers concernés : GeniusPayService, PaymentController, InternalController, Transaction, WebhookController, EscrowService. Décisions [À DÉCIDER] : délais, max tentatives, qui paie frais échec, répartition Mobile Money, litiges partiels, max missions, commission minimale, taux GeniusPay réel. Verdict : conception complète, lecture seule, aucune modification. Attendre autorisation.


@b52@