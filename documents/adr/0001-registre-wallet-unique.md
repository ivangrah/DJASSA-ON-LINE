# ADR 0001 — Le wallet est le registre unique de vérité des droits à payout

- **Statut :** acceptée (décision du chef de projet, plan de stabilisation du 2026-12-05)
- **Date :** 2026-12-05

## Contexte

À la libération d’une transaction escrow, le vendeur (et le cas échéant le livreur) acquiert un droit à être payé. Deux canaux pouvaient solder ce droit : un crédit au wallet interne **et** un payout Mobile Money direct. Sans registre unique, un même droit pouvait être réglé deux fois — crédit wallet conservé **et** payout externe — ou dépensé deux fois sous concurrence. Le diagnostic du plan de stabilisation posait le risque explicitement : « double canal wallet/payout non résolu » (`tasks/plan.md`, § Source).

## Décision

Le **wallet est le registre unique de vérité** des droits à reversement :

1. À la libération, les versements sont crédités au wallet de façon idempotente (droit inscrit une fois, rejeu sans effet).
2. Le payout Mobile Money n’est **pas** un second règlement : c’est un **retrait du wallet**.
3. Le retrait exige un solde wallet suffisant, **débite atomiquement avant** l’appel externe au fournisseur, et **compense une seule fois** (recrédit idempotent du même montant) si le payout échoue de façon confirmée.
4. Invariant à garantir : un bénéficiaire ne peut recevoir à la fois un crédit wallet conservé et un payout Mobile Money pour le même droit.

## Conséquences

- **Positive :** double règlement et double dépense impossibles par construction — le débit précède l’appel externe et la compensation est bornée à une fois.
- **Positive :** l’historique du droit est lisible dans le wallet (débit daté, référence d’écriture, compensation datée), ce qui rend les litiges et la réconciliation auditables.
- **Négative / contrainte :** le wallet devient un service critique — indisponible, il bloque les payouts (refus propre sur solde insuffisant ou débit impossible, jamais d’appel payout « à découvert »).
- **Négative / contrainte :** la compensation après échec doit distinguer échec confirmé et état inconnu ; un état inconnu ne se recrédite pas aveuglément (risque de recréer le double règlement).

## Sources

- Décision : `tasks/plan.md:11` (« Le wallet devient le registre unique de vérité… »), `:29-33` (Lot 2).
- Crédit idempotent après commit de libération : `services/escrow-payment-service/app/Services/EscrowService.php:283-289`.
- Schéma « wallet → payout » et débit atomique avant payout : `services/escrow-payment-service/app/Services/EscrowService.php:600-614`, `:728-746`.
- Compensation unique sur échec confirmé : `services/escrow-payment-service/app/Services/EscrowService.php:839-873`.
- Diagnostic d’origine des dérives documentaires : `audits/diagnostic/secretaire-2026-12-05.md` (§2.2 : décision sans trace glossaire/ADR avant cette création).
