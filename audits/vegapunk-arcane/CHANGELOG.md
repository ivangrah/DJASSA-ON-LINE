# Changelog — VEGAPUNK + ARCANE ENGINE

Toutes les évolutions notables de ce dossier documentaire et des systèmes qu’il décrit sont consignées ici, format humain (dates ISO, entrées regroupées par type).

## 2026-12-05

### Added

- **VEGAPUNK :** agent complémentaire `stella` (`mode: all`, satellites-alias SHAKA/LILITH/EDISON/PYTHAGORAS/ATLAS/YORK vers les agents existants, profondeur 1) et skill global `vegapunk` (méthode V1→V6).
- **Mémoire PUNK RECORDS :** skill global `punk-records` (convention d’usage du glossaire append-only) et slug global `vegapunk-arcane` pour les procédures transverses, séparé du slug projet.
- **ARCANE ENGINE :** 9 skills globaux `arcane-*` — Invocation, Clone, Grimoire, Alchemy, Barrier, Fusion, Chronos, Magic Analysis, Ultimate — activables par nom exact via l’outil `skill` (aucune commande slash `/invoke` ni `/ultimate` dans cette installation).
- **Extensions :** 4 skills globaux `extension-*` — FORGE (création de skills), HUNTER (activation conditionnelle), QUEST (gestion de missions dans le temps), RAPHAEL (aide à la décision sur preuves). BANKAI, SEAL, DOMAIN et EVOLUTION évalués puis **différés, non implémentés** (recouvrements Ultimate/Barrier/projets temporaires/formation).
- **Globalisation :** copies des agents et skills dans `~/.config/opencode/agents/` et `~/.config/opencode/skills/` via `agence-virtuelle/install-global.sh` (sauvegardes datées, gabarit du bridge, lanceur `~/.opencode/bin/agence`), création automatique de l’espace par projet au premier lancement.
- **Documentation :** 12 guides dans `audits/vegapunk-arcane/` — README, ARCHITECTURE, INSTALLATION, VEGAPUNK_GUIDE, ARCANE_ENGINE_GUIDE, PUNK_RECORDS_GUIDE, SKILLS_CATALOG, AGENTS_CATALOG, SECURITY_MODEL, EXTENSIONS_GUIDE, TEST_REPORT et le présent CHANGELOG. Les rapports d’analyse Phase 1 sont conservés intacts dans `phase1/`.

### Notes

- **Aucun composant existant modifié** par ces créations : agents, skills, configurations et rapports antérieurs sont inchangés (extensions purement additives, copies globales synchronisées par le mécanisme dédié).
- **Différés assumés :** durcissement deny/ask des permissions (Barrier technique), nettoyage des chemins de skills absolus de la config globale, installation d’un MCP — chacun requiert une autorisation séparée (niveau 3).
