# Grille tarifaire GeniusPay confirmée + décisions projet (04/12/2026)

## Tarifs GeniusPay (communiqué par le propriétaire du projet)

- **GeniusPay : 1 % + 100 XOF** par transaction réussie (0 abonnement, 0 frais mensuel).
- Des **frais opérateur** s'ajoutent selon la gateway utilisée :

| Gateway | Frais opérateur | Total indicatif |
|---|---:|---:|
| Wave | 1,5 % | 2,5 % + 100 XOF |
| PawaPay | ~3,5 % | ~4,5 % + 100 XOF |
| PAL | 3,5 % | 4,5 % + 100 XOF |
| Paystack | 3,5 % | 4,5 % + 100 XOF |
| Carte bancaire | 5 % | 6 % + 100 XOF |
| CinetPay | 5 % | 6 % + 100 XOF |
| PaiementPro | 5 % | 6 % + 100 XOF |
| PayPal | 10 % | 11 % + 100 XOF |
| Stripe | 5 % | 6 % + 100 XOF |
| Abonnements | 6 % | 7 % + 100 XOF |

Exemple Wave : 10 000 FCFA → frais Wave 150 + GeniusPay 200 = 350 → net reçu 9 650 FCFA.

## Décisions validées par le propriétaire (04/12/2026)

1. **Commission Djassa = 0 sur les ventes des particuliers.**
2. **Commission Pro maintenue : 5 % du prix, minimum 100 FCFA** (boutiques `vendeur_pro`, configurable par plan).
3. Opérateurs Mobile Money retenus : **Orange, MTN, Moov, Wave**.
4. Délais : **24 h remise vendeur, 24 h confirmation acheteur, 48 h litige, 3 tentatives de livraison, 3 missions actives max par livreur**.
5. **Migrations autorisées** pour les lots en cours.
6. Les commits du chantier seront faits après revue (aucune autorisation de push).

## Impact technique

- `config/services.php` (escrow) : `frais_escrow_pct` → 1 %, ajouter un **frais fixe 100 XOF**, et une table de frais opérateur par gateway.
- La conversion **FCFA ↔ centimes** reste obligatoire à chaque frontière API GeniusPay.
- Le calcul de la commission doit distinguer `particulier` (0) et `vendeur_pro` (5 %, min 100 FCFA).

## Statut

Document de référence en lecture seule pour les lots à venir. Aucun code modifié par ce document.
