# Changelog — auth-subscription-service

> Journal des changements notables du service auth (identité, abonnements, livreur, wallet).
> Entrées initiales créées le 2026-12-05 à l’occasion de la stabilisation ; les versions antérieures ne sont pas reconstituées ici (voir l’historique Git du service pour les messages de commits de stabilisation).

## [Unreleased] — 2026-12-05

### Added

- Parcours livreur V1.3 : candidature autonome, vérification e-mail par OTP, approbation administrative, missions (`proposee`, `acceptee`, `refusee`, `en_cours`, `echec`, `livree`, `annulee`), refus motivé, reprise après échec plafonnée à 3 tentatives, 3 missions actives maximum par livreur.
- Index unique partiel sur `livraisons.transaction_ref` (une mission active par transaction ; réattribution possible après refus ou annulation).
- Abonnements et ledger wallet : formules, progression Pro, solde wallet exposé par `UserResource` (voir `models/schemas/user.schema.json` complété le 2026-12-05).
- Schéma de contrat `models/schemas/livraison.schema.json` ajouté ; déclaration des routes livreur alignée sur `route:list` (17 routes).
