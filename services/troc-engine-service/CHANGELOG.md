# Changelog — troc-engine-service

> Journal des changements notables du service troc.
> Entrées initiales créées le 2026-12-05 à l’occasion de la stabilisation ; les versions antérieures ne sont pas reconstituées ici (voir l’historique Git du service pour les messages de commits de stabilisation).

## [Unreleased] — 2026-12-05

### Added

- Offres de troc pur (objet contre objet) et mixte (avec soulte en FCFA) : création, réponse, acceptation, refus et contre-offre, avec verrouillage temporaire du stock pendant la négociation.
- Intégration à la messagerie via les événements du domaine (offre créée), en séparation stricte des bases par service.
- Contraintes de données renforcées lors de la stabilisation : clés étrangères côté troc.
