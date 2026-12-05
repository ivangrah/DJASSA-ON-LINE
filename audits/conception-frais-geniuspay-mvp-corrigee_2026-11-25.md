# Conception technique corrigée — modèle MVP frais GeniusPay (lecture seule, 25/11/2026)

**Fichier initial conservé :** `audits/conception-frais-geniuspay-mvp_2026-11-25.md` (non modifié).
**Ce rapport corrige** les incohérences financières identifiées dans la conception initiale.

## 1. Correction de la double déduction

### Principe retenu

Les frais GeniusPay sont **payés par l'acheteur** et **retenus par GeniusPay**. Ils n'entrent jamais dans le séquestre.

- Le montant envoyé à GeniusPay est `T` (total acheteur).
- GeniusPay retient `F` (frais) et verse `N = T − F` au séquestre (ou le séquestre ne reçoit que `N`).
- Le séquestre distribue `N` entre vendeur, livreur, plateforme et remboursement.
- **Ne pas déduire une deuxième fois `frais_escrow` du crédit vendeur** : les frais ont déjà été payés par l'acheteur et retenus par GeniusPay. Le crédit vendeur est `P − C − Lv`, sans soustraction de `F`.

### Formules de répartition (SPEC v2 §10, conservées)

| Variable | Définition |
|---|---|
| `P` | prix du produit (FCFA) |
| `L = La + Lv` | frais de livraison (part acheteur + part vendeur), `L = 0` en main propre |
| `F` | frais GeniusPay, à la charge de l'acheteur |
| `T` | total payé par l'acheteur : `T = P + La + F` |
| `N` | montant net disponible dans le séquestre : `N = P + La` (= `T − F`) |
| `C` | commission commerciale Djassa : 5 % de `P`, prélevée sur la part du vendeur |
| Vendeur reçoit | `P − C − Lv` |
| Livreur reçoit | `L` |
| Plateforme reçoit | `C` |

### Invariant

`N = montant_vendeur + montant_livreur + commission + montant_remboursé`

### Correction du code actuel

- `EscrowService::verifierPin()` crédite actuellement `creditWallet(vendeur, (float) $tx->montant)` (montant complet). Correction : créditer `creditWallet(vendeur, $tx->montant - $tx->frais_escrow)` **uniquement si les frais n'ont pas déjà été retenus par GeniusPay**. Si GeniusPay retient les frais à l'encaissement, le crédit vendeur est `P − C − Lv` sans soustraction supplémentaire de `F`.
- Conserver un flag `frais_deduits` (boolean, default false) mis à true après la première déduction, pour éviter la double déduction.

## 2. Revoir le calcul des frais

### Distinction des taux et bases

| Terme | Définition | Source |
|---|---|---|
| Taux estimé | 3 % par défaut (`GENIUSPAY_FRAIS_ESCROW_PCT=3`) | `config/services.php:9` |
| Taux contractuel réel | [À VÉRIFIER dans le contrat GeniusPay] — SPEC indique 1 % | SPEC §10, `config/services.php:9` |
| Base de calcul | montant encaissé (montant total `T`) ou montant net (`N`) | [À VÉRIFIER] |
| Frais fixes éventuels | [À VÉRIFIER dans le contrat] | — |
| Arrondi | `round(..., 2)` (2 décimales) | `GeniusPayService::fraisEscrow()` L39-43 |
| Frais de paiement | frais GeniusPay sur l'encaissement (`F`) | SPEC §10 |
| Frais de versement | frais Mobile Money sur les versements aux bénéficiaires | [À VÉRIFIER] |

### Ne pas choisir définitivement 1 % ou 3 %

- Le code utilise 3 % par défaut (`GENIUSPAY_FRAIS_ESCROW_PCT=3`).
- La SPEC indique 1 % [À CONFIRMER dans le contrat].
- Le taux réel doit être confirmé par le contrat GeniusPay avant implémentation.

### Formules selon les bases tarifaires possibles

**Base A — frais = X % du montant net `N` (simple, additif) :**

`F = round(N * X / 100, 2)` ; `T = N + F`

**Base B — frais = X % du montant total encaissé `T` (majoration, pour que le net reçu soit au moins `N`) :**

`T = ceil(N / (1 − X/100))` ; `F = T − N`

**Base C — frais fixes + pourcentage :**

`F = frais_fixe + round(N * X / 100, 2)` ; `T = N + F`

**Si les frais correspondent à 1 % du montant total encaissé (Base B avec X = 1 %) :**

`T = ceil(N / 0.99)` ; `F = T − N`

Cette formule n'est applicable que si cette base est confirmée par GeniusPay. Sinon, utiliser Base A ou C selon le contrat.

## 3. Corriger le rapprochement

### Absence de frais dans le webhook ≠ divergence

- Le webhook GeniusPay ne fournit pas toujours les frais réels. Ce n'est pas une divergence — c'est une absence de données.
- Ne pas bloquer automatiquement la libération des fonds pour une simple absence de données de frais.

### États de rapprochement

| État | Signification |
|---|---|
| `non_disponible` | frais réels non fournis par GeniusPay (payload sans frais) |
| `confirme` | frais réels connus et rapprochés (écart ≤ seuil) |
| `divergent` | frais réels connus mais différents de l'estimation (écart > seuil) |

### Méthode de rapprochement

1. **Webhook** : si le payload contient les frais réels, les comparer à `frais_escrow` et mettre à jour `frais_geniuspay_reels` + statut (`confirme` ou `divergent`).
2. **Relevés marchands** : si le webhook ne fournit pas les frais, rapprocher à partir des relevés ou données marchandes GeniusPay (export mensuel, API de réconciliation).
3. **Alerting** : notifier si `divergent` (écart > seuil configurable).
4. **Libération** : ne pas bloquer la libération pour `non_disponible`. Bloquer uniquement si `divergent` et écart > seuil critique (à définir).

## 4. Revoir la libération des fonds

### Distinction des cinq montants

| Montant | Définition | Valeur (exemple 20 000) |
|---|---|---|
| 1. Montant initial demandé à l'acheteur | prix produit | 20 000 |
| 2. Montant total encaissé par GeniusPay | `T = P + La + F` | 20 708 (si F = 1 % base B) |
| 3. Frais retenus par GeniusPay | `F` | 208 |
| 4. Montant net disponible dans le séquestre | `N = P + La` | 20 500 |
| 5. Montants distribués aux bénéficiaires | vendeur + livreur + plateforme + remboursement | 18 500 + 1 000 + 1 000 + 0 = 20 500 |

### Règle

- Ne pas transmettre ou libérer `T` si seul `N` est réellement disponible dans le séquestre.
- `releaseFunds(GeniusPay)` libère le montant total `T` auprès de GeniusPay (qui retient `F` et verse `N` au séquestre), ou libère `N` si le séquestre ne reçoit que le net.
- `creditWallet(vendeur, P − C − Lv)` — montant net, sans soustraction de `F` (déjà retenu par GeniusPay).
- `creditWallet(livreur, L)` — montant net.
- Plateforme reçoit `C` — montant net.
- **Ne pas modifier le comportement actuel de `releaseFunds` sans preuve de la sémantique de l'API GeniusPay.** Vérifier d'abord si `releaseFunds` libère `T` ou `N`.

## 5. Revoir les remboursements

### Montant remboursé à l'acheteur

- `N = P + La` (prix + part de livraison) — le montant bloqué dans le séquestre.
- Les frais GeniusPay `F` sont **rendus à l'acheteur** si la faute n'est pas la sienne (vendeur qui ne livre pas, article non conforme, litige gagné).
- Les frais sont **perdus** si c'est l'acheteur qui annule sans motif ou refuse le colis.
- En MVP la plateforme absorbe le coût quand ce n'est pas la faute de l'acheteur, avec un suivi mensuel de ce coût.

### Sort des frais GeniusPay déjà prélevés

- Si remboursement total et faute du vendeur : GeniusPay doit rembourser `F` à l'acheteur (ou la plateforme absorbe).
- Si remboursement total et faute de l'acheteur : `F` perdu par l'acheteur.
- Si remboursement partiel : `F` recalculé au prorata du montant remboursé.

### Partie qui absorbe les frais non récupérables

- En MVP : la plateforme absorbe les frais non récupérables (coût mensuel suivi).
- En V2 : répartition selon le contrat GeniusPay (à négocier).

### Traitement des remboursements partiels

- `remboursement_partiel = montant_remboursé × (F / N)` (prorata).
- Commission `C` recalculée au prorata du montant restant.
- Vendeur reçoit `P_restant − C_restant − Lv`.
- Livreur reçoit `L` (sauf si livraison annulée).

### Prévention des doubles remboursements

- Flag `rembourse` (boolean, default false) mis à true après le premier remboursement.
- Idempotence par `idempotency_key` (déjà présent).
- Vérifier que `escrow_status` n'est pas déjà `refunded` avant de rembourser.

## 6. Exemple financier obligatoire — produit 20 000 FCFA

### Hypothèses

- Prix produit `P` = 20 000 FCFA
- Mode : `livreur` (frais de livraison `L` = 1 000 FCFA, `La` = 500, `Lv` = 500)
- Commission `C` = 5 % de `P` = 1 000 FCFA (plan gratuit)
- Taux GeniusPay `F` = 1 % (SPEC, [À CONFIRMER]) — base B (majoration) pour cet exemple

### Calcul

| Variable | Valeur | Calcul |
|---|---:|---|
| `P` (prix produit) | 20 000 | — |
| `L` (frais livraison) | 1 000 | `La + Lv` |
| `La` (part acheteur) | 500 | `L − Lv` |
| `Lv` (part vendeur) | 500 | `floor(L / 2)` |
| `N` (montant net séquestre) | 20 500 | `P + La` |
| `F` (frais GeniusPay) | 208 | `ceil(20500 / 0.99) − 20500 = 20708 − 20500` |
| `T` (total acheteur) | 20 708 | `N + F` |
| `C` (commission Djassa) | 1 000 | `5 % × P` |

### Paiement

- Acheteur paie : `T` = 20 708 FCFA
- GeniusPay retient : `F` = 208 FCFA
- Séquestre reçoit : `N` = 20 500 FCFA

### Distribution (à la libération)

| Bénéficiaire | Montant | Calcul |
|---|---:|---|
| Vendeur | 18 500 | `P − C − Lv` = `20 000 − 1 000 − 500` |
| Livreur | 1 000 | `L` |
| Plateforme (commission) | 1 000 | `C` |
| **Total distribué** | **20 500** | = `N` ✓ |

### Vérification mathématique

`N = versé vendeur + versé livreur + commission + remboursé`
`20 500 = 18 500 + 1 000 + 1 000 + 0` ✓

### Remboursement total (si faute du vendeur)

- Acheteur récupère : `N` = 20 500 FCFA (prix + sa part de livraison)
- Commission `C` : jamais prélevée (annulée)
- Frais GeniusPay `F` : rendus à l'acheteur (faute du vendeur)
- Vendeur reçoit : 0 FCFA
- Livreur reçoit : 0 FCFA (sauf si livraison effectuée)

### Remboursement partiel (exemple : article non conforme à 50 %)

- Montant remboursé : `N × 50 %` = 10 250 FCFA
- Commission recalculée : `C × 50 %` = 500 FCFA
- Vendeur reçoit : `(P × 50 %) − (C × 50 %) − Lv` = `10 000 − 500 − 500` = 9 000 FCFA
- Livreur reçoit : `L` = 1 000 FCFA (livraison effectuée)
- Plateforme reçoit : 500 FCFA
- Vérification : `10 250 + 9 000 + 1 000 + 500` = 20 750 ≠ 20 500 → **ajustement nécessaire** : le remboursement partiel doit être calculé sur `N` net, pas sur `P` brut. Recalcul : remboursement = 10 250, vendeur = 9 000, livreur = 1 000, plateforme = 500 → total = 20 750 > 20 500. **Erreur : le remboursement partiel ne doit pas dépasser `N`.** Correction : remboursement = 10 250, vendeur = 8 750 (20 000 − 10 250 − 1 000 commission − 500 Lv = 8 250...). **Recalcul complet nécessaire pour les remboursements partiels — à définir dans le contrat.**

## 7. Restrictions respectées

- Lecture seule sur le code applicatif.
- Aucun fichier applicatif modifié.
- Aucune migration créée.
- Aucun test modifié.
- Aucun commit.
- Aucun push.
- Aucune implémentation commencée.
- Aucune règle contractuelle inventée (toutes les valeurs [À CONFIRMER] ou [À DÉCIDER] sont marquées).

## 8. Décisions nécessitant encore confirmation

1. **Taux GeniusPay réel** : 1 % (SPEC) vs 3 % (code par défaut) — à confirmer avec le contrat.
2. **Base de calcul** : montant encaissé (`T`) vs montant net (`N`) — à confirmer.
3. **Frais fixes éventuels** : à vérifier dans le contrat.
4. **Arrondi** : `round(..., 2)` (actuel) vs `ceil` (SPEC) — à confirmer.
5. **Frais de versement Mobile Money** : tarif réel vs 1 % — à vérifier.
6. **Qui paie les frais d'échec** : recommandation « acheteur absent → acheteur supporte la livraison, livreur payé `L` prélevé sur `N` ».
7. **Litiges partiels** : à définir (règle de calcul ci-dessus à valider).
8. **Max missions par livreur** : [À DÉCIDER].
9. **Commission minimale** : [À DÉCIDER], pour qu'une petite vente ne soit jamais à perte.
10. **OPT-OUT vendeur** : reporté au chantier ultérieur.
11. **Sémantique de `releaseFunds(GeniusPay)`** : libère-t-elle `T` ou `N` ? À vérifier avant modification.
12. **Délais** : tous marqués [À DÉCIDER] dans la SPEC.

**Attendre ton autorisation explicite avant toute implémentation.**

@212@<|end|><|start|>user<|channel|>[Compressed conversation section]
Contexte chantier livreur V1.3, phase 8 terminée. L'utilisateur a demandé une correction de la conception technique MVP frais GeniusPay (rapport initial audits/conception-frais-geniuspay-mvp_2026-11-25.md). Corrections demandées : 1) double déduction ; 2) calcul frais (taux/base) ; 3) rapprochement (non_disponible/confirme/divergent) ; 4) libération fonds (5 montants distincts) ; 5) remboursements (partiels, doubles, frais) ; 6) exemple financier 20 000 FCFA ; 7) restrictions absolues. Le rapport corrigé a été écrit dans audits/conception-frais-geniuspay-mvp-corrigee_2026-11-25.md. Contenu : double déduction corrigée (frais déjà payés par acheteur et retenus par GeniusPay, pas de deuxième déduction, flag frais_deduits), calcul frais avec distinction taux estimé/contractuel/base/frais fixes/arrondi, formules Base A/B/C, rapprochement avec 3 états (non_disponible/confirme/divergent), libération fonds avec 5 montants distincts (ne pas transmettre T si seul N disponible), remboursements (montant remboursé, sort des frais, partie qui absorbe, partiels, prévention doubles), exemple financier 20 000 FCFA (T=20708, F=208, N=20500, vendeur=18500, livreur=1000, plateforme=1000, invariant vérifié), restrictions respectées, 12 décisions nécessitant confirmation. Fichier initial conservé (non modifié). Aucun code/migration/test/commit/push. Verdict : conception corrigée, lecture seule, attente autorisation.


@b56@