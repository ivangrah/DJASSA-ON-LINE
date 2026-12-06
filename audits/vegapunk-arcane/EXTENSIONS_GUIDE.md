# Guide des extensions — 4 implémentées, 4 différées

> Les extensions sont les concepts de la Phase 7 du plan initial, évalués un par un : utilité réelle, mécanismes natifs existants, recouvrements, difficulté, risques. Quatre ont été implémentées comme skills globaux `extension-*` ; quatre sont **différées et non implémentées**, avec motifs concrets de non-duplication ci-dessous.

## 1. Les 4 extensions implémentées (usage réel)

### FORGE — `extension-forge`

Créer un skill OpenCode nouveau et détectable, sans doublon ni écrasement. Usage réel : audit de doublon obligatoire dans les emplacements skills réels (`~/.config/opencode/skills/`, `.opencode/skills/`, `skills/`, `.agents/skills/`) avant toute création ; choix d’un nom unique préfixé par famille (`arcane-*`, `vegapunk`, `formation-*`, `extension-*`) ; gabarit imposé (frontmatter `name` + `description` déclencheuse, puis les 11 sections dans l’ordre) ; installation sans écrasement ; test de détection au tour suivant ; validation du chef pour toute installation globale destinée à un tiers ; capitalisation glossaire.

### HUNTER — `extension-hunter`

Gouverner l’activation conditionnelle des compétences (Phase 7, « chasse aux compétences »). Usage réel : avant de charger un skill, vérifier ses prérequis (conditions techniques, de périmètre ou de sécurité) et n’activer qu’avec des preuves vérifiées ; utile quand plusieurs compétences candidates existent ou qu’un doute subsiste sur le bon chargement. Complète le Grimoire : le Grimoire choisit, HUNTER vérifie que le choix est activable.

### QUEST — `extension-quest`

Gérer une mission dans la durée : fiche datée `audits/quetes/<AAAA-MM-JJ>-<slug>.md` créée seulement à la demande du chef/utilisateur, objectif en une phrase, périmètre et exclusions, critères de clôture nommément vérifiables, jalons alignés V1→V6 (mission complexe) ou liste simple (petite mission), statut daté sur preuve uniquement, journal des décisions. Clôture vérifiée par le `testeur`/le chef, capitalisation glossaire (`add` `decision`/`fonctionnalite`), archivage — la fiche se clôt, elle ne se supprime pas. Abandon et replanification tracés en append-only ; délégation possible au bridge avec identifiants de job consignés.

### RAPHAEL — `extension-raphael`

Aide à la décision analytique fondée sur les preuves (« Great Sage »). Usage réel : comparer des options réelles avec des critères explicites pondérés avant scoring, noter chaque option à partir de preuves citées (tests, mesures, retours documentés), produire une recommandation argumentée avec risques et conditions. RAPHAEL **recommande**, il ne tranche jamais seul une décision irréversible ou de niveau N3.

## 2. Les 4 concepts différés (non implémentés)

| Concept | Statut | Motif concret de non-duplication | Condition qui justifierait de le créer plus tard |
|---|---|---|---|
| **BANKAI** | Différé, non implémenté | Recouvrement avec **Ultimate** (`arcane-ultimate`) : l’orchestration sélective bout-en-bout d’une mission complexe existe déjà, avec ses étapes nécessaires uniquement et son repli modèle ; un second mode « tout libérer » dupliquerait la sémantique sans mécanisme nouveau | Un besoin démontré qu’Ultimate ne couvre pas (ex. mode d’exécution radicalement distinct, prouvé insuffisant par des tests), puis proposition séparée au chef |
| **SEAL** | Différé, non implémenté | Recouvrement avec **Barrier** (`arcane-barrier`) : la protection procédurale des fichiers sensibles est déjà active ; le durcissement technique deny/ask est une proposition différée qui relève d’une autorisation de configuration, pas d’un nouveau skill | L’autorisation du durcissement deny/ask étant donnée et les règles appliquées, évaluer si un scellement procédural distinct reste utile |
| **DOMAIN** | Différé, non implémenté | Recouvrement avec les **projets temporaires isolés** (tests Phase 2/6 : projet neuf sans `.opencode` local, créé à la demande) : isoler une expérimentation dispose déjà d’un mécanisme éprouvé, sans créer un domaine séparé | Un besoin répété d’espaces isolés structurés que les projets temporaires ad hoc ne satisfont plus, avec critères mesurables |
| **EVOLUTION** | Différé, non implémenté | Recouvrement avec la **formation** (skills `formation-*` datés du 2026-12-05 et section « Apprentissages » des agents) : l’évolution des compétences passe déjà par des skills datés, des règles vérifiables et la capitalisation glossaire | Un mécanisme d’évolution continue réellement distinct (mesure d’usage, propositions automatiques relues), avec garde-fous N3 inchangés |

## 3. Règle de décision

Aucun des quatre concepts différés ne sera implémenté sans proposition séparée au chef, démontrant un besoin que les mécanismes existants (Ultimate, Barrier, projets temporaires, formation) ne couvrent pas. Les notions restent documentées ici pour traçabilité : « différé » signifie évalué et volontairement non dupliqué, pas oublié.
