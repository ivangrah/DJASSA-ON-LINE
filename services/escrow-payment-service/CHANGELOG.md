# Changelog — escrow-payment-service

> Journal des changements notables du service séquestre/paiement.
> Entrées initiales créées le 2026-12-05 à l’occasion de la stabilisation ; les versions antérieures ne sont pas reconstituées ici (voir l’historique Git du service pour les messages de commits de stabilisation).

## [Unreleased] — 2026-12-05

### Added

- Grille de frais validée GeniusPay/opérateur : 1 % + 100 XOF fixe + frais opérateur selon la gateway, majoration de `T` garantissant le net `N` ; commission plateforme 0 pour un particulier, 5 % (minimum 100 FCFA) pour un vendeur Pro (voir `documents/adr/0002-base-frais-t.md`).
- Wallet registre unique : crédit idempotent à la libération, payout Mobile Money en retrait du wallet (débit atomique avant appel externe, compensation unique sur échec confirmé) — voir `documents/adr/0001-registre-wallet-unique.md`.
- Mouvements d’argent administrables : remboursement total/partiel et payout avec clé d’idempotence, consultation des transactions pour l’administration.
- Réconciliation avec GeniusPay : gabarits configurables, éléments non vérifiables classés comme tels (aucune URL inventée), écarts signalés sans correction automatique des divergences où l’argent a bougé.
