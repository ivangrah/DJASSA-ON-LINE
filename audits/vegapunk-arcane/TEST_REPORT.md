# Rapport de tests — résultats réels consignés (2026-12-05)

> Ce rapport consigne les résultats **réels** des harnais et tests isolés des vagues VEGAPUNK+ARCANE. Il ne rejoue pas les harnais : les chiffres ci-dessous sont ceux des exécutions consignées pour cette documentation (harnais relancé frais par le chef pour la phase « all »).

## 1. Harnais statiques (existence et sections des skills)

| Harnais | Résultat réel | Interprétation |
|---|---|---|
| Phase vegapunk | **108 PASS / 0 FAIL / 9 EN ATTENTE** | Vérifications statiques des composants VEGAPUNK ; les 9 « en attente » restent ouverts dans ce harnais (non masqués, non convertis en succès) |
| Phase all | **243 PASS / 0 FAIL / 0 EN ATTENTE, exit 0** (relancé frais par le chef) | Couverture complète du périmètre du harnais au moment de la relance ; exit code 0 |
| Validation vague A | Validée frais | Contrôles de la vague A rejoués et conformes au moment de leur exécution |

Nature exacte de ces harnais : contrôles **statiques** (présence des fichiers/skills, sections requises, frontmatters) — ils prouvent la structure installée, pas le comportement métier des missions.

## 2. Tests isolés en projet temporaire

| Test | Résultat réel | Preuve |
|---|---|---|
| STELLA en projet temporaire neuf, **sans `.opencode` local** | Réponse « OK », `AGENCE_STATUT:termine`, **exit 0**, coût 0 ; résolution via les agents **globaux** | Un projet neuf sans configuration locale reçoit STELLA depuis le global seul |
| Auto-création `agence` en projet temporaire | Copie du gabarit **OK**, puis `EADDRINUSE` **attendu** | Le bridge de l’utilisateur tient déjà le port 5210 : le second lancement échoue proprement parce que le port est occupé — comportement mono-instance attendu, pas une panne |
| Mission réelle minimale via le bridge (API) | Terminée, **exitCode 0** | Travail de la vague bridge : un job réel soumis par l’API s’est exécuté jusqu’au bout |
| Skills `extension-*` détectés | Détectés par OpenCode | FORGE, HUNTER, QUEST, RAPHAEL apparaissent dans les skills disponibles après installation globale |

## 3. Limites explicites

- **Harnais statique :** existence des fichiers, sections et frontmatters — un PASS ne prouve ni la qualité d’une mission réelle, ni le comportement dynamique complet des agents.
- **Un seul prompt minimal STELLA** a été éprouvé en projet temporaire neuf : la résolution globale est prouvée, pas la robustesse de STELLA sur des missions longues ou ambiguës.
- **Pas de test navigateur** des nouvelles pages au-delà des captures précédentes : les résultats d’interface consignés antérieurement restent la seule preuve visuelle disponible.
- **`EADDRINUSE` = comportement mono-instance attendu :** ce n’est ni un succès de second lancement, ni une panne — le port 5210 est tenu par l’instance existante.
- Les 9 « EN ATTENTE » du harnais phase vegapunk restent **ouverts** dans ce rapport : ils ne sont ni comptés comme PASS, ni effacés.

## 4. Ce qui n’est pas affirmé

- Aucune commande slash `/invoke` ou `/ultimate` n’a été testée comme fonctionnelle : elles n’existent pas dans cette installation (voir [ARCANE_ENGINE_GUIDE.md](ARCANE_ENGINE_GUIDE.md)).
- Aucun MCP n’est installé : rien à tester de ce côté, et ce rapport ne prétend pas le contraire.
- Le durcissement Barrier deny/ask n’est pas appliqué : aucun test ne le couvre, il est différé (voir [SECURITY_MODEL.md](SECURITY_MODEL.md)).
