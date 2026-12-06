# Diagnostic documentation/contrats — traces manquantes et dérives doc↔code

> **Nature :** diagnostic en lecture seule (aucune rédaction corrective dans ce lot). **Instantané :** branche `main`, HEAD `1cfdd19`, contrôles effectués le 2026-12-05 — des agents travaillent en parallèle, les comptages peuvent dériver après cette date (un diagnostic `reseau` est d’ailleurs apparu dans `audits/diagnostic/` pendant le présent contrôle).
> **Sources croisées :** `documents/` (cahier v1.3, SPEC-SEQUESTRE-PIN, CONCEPTION-MVP-ESCROW-FRAIS), `routes/api-gateway.routes.json` et `backend/gateway/nginx.conf`, `models/schemas/`, routes réelles des services, `audits/` (+ `INDEX.md`), `AGENTS.md`, README racine et par service, glossaire interdimensionnel.

## Résumé

La documentation Djassa est riche mais **fragmentée en snapshots qui se contredisent sur l’argent et le livreur** : la SPEC décrit des frais « à confirmer » pendant que le code applique des taux par défaut précis ; le cahier décrit l’index unique des missions pendant que le code autorise la réattribution après refus. Les **contrats** (`models/schemas`) sont incomplets — aucun schéma livraison, un schéma utilisateur qui laisse passer tout champ — et le **README catalogue décrit des routes qui n’existent pas**. La traçabilité a de bons mécanismes (glossaire append-only, index d’audits, rapports datés) mais une exécution irrégulière : **25 documents d’audits non indexés**, **aucun ADR**, et les décisions argent majeures (wallet registre unique, base de calcul des frais) **absentes du glossaire**.

## 1. Dérives prouvées doc↔code

### 1.1 Frais escrow — SPEC §10 « à confirmer » vs code qui a tranché (P1)

| Sujet | Document | Code actuel |
|---|---|---|
| Frais GeniusPay | `documents/SPEC-SEQUESTRE-PIN.md:109` — taux 1 % « [À CONFIRMER : base, frais fixes éventuels, arrondi] » ; `:111` — `T = ceil(N / 0,99)`, `F = T − N` | `services/escrow-payment-service/config/services.php:31-44` — défauts appliqués : 1 % **+ fixe 100 FCFA** + taux opérateur par défaut (1,5 % à 10 % selon l’opérateur) ; `FraisService.php:32-40` — `T = ceil((N + fixe) / (1 − taux cumulé))` |
| Commission plateforme | `SPEC-SEQUESTRE-PIN.md:135` — proposition « à valider » : taux unique 5 % de `P`, minimum « [À DÉCIDER] » | `FraisService.php:68-77` — **0 pour un particulier**, 5 % avec **minimum 100 FCFA** pour un vendeur Pro seulement ; `config/services.php:51-52` |
| Troc avec soulte | `SPEC-SEQUESTRE-PIN.md:140` — commission sur la soulte seulement (proposition) | Le calcul de commission du code ne distingue pas la soulte du prix (`FraisService.php:68`, `PaymentController.php:76`) — **non vérifié exhaustivement** sur le parcours troc, à confirmer avant d’affirmer une divergence complète |
| Règle économique dupliquée | `documents/CONCEPTION-MVP-ESCROW-FRAIS.md:71,133` — instantané du 25/11 décrivant l’ancien taux de 3 % et des colonnes « à créer » ; `:202-205` — plan d’alignement devenu caduc | Le code actuel a depuis appliqué taux, fixe et commission (ci-dessus) sans que la conception soit marquée « remplacée » |

Ce qui reste **aligné** (à ne pas confondre avec la dérive de valeurs) : l’invariant `N = versé vendeur + versé livreur + commission + remboursé` (`SPEC-SEQUESTRE-PIN.md:118`, `FraisService.php:82-86`) et la commission comptabilisée seulement à `released` (`SPEC-SEQUESTRE-PIN.md:123`, `EscrowService.php:243`).

### 1.2 Livreur — cahier FR-54..58 en retard sur le code (refus livré, échec non documenté)

- **Refus d’une mission : livré.** `documents/cahier_des_charges_djassa_online.md:206` (FR-56) liste bien le statut `refusee` ; le code l’implémente (`services/auth-subscription-service/app/Http/Controllers/LivreurMissionController.php:38`, `app/Models/Livraison.php:35`).
- **Dérive 1 — statut `echec` absent du cahier.** FR-56 (`cahier:206`) et le tableau des données (`cahier:410`) ne listent que `proposee | acceptee | refusee | en_cours | livree | annulee` ; le code ajoute `echec` et `reprise` : `database/migrations/2026_12_04_000001_add_refusee_echec_to_livraisons_statut_check.php:16`, `app/Models/Livraison.php:11-13` (machine d’états `echec → en_cours | annulee`), route `POST /livreur/missions/{id}/echec` (`routes/api.php:69`).
- **Dérive 2 — unicité assouplie sans trace au cahier.** FR-56 impose `UNIQUE(transaction_ref)` interdisant les doublons (`cahier:206`, répété `:410` et `:508`) ; le code est passé à un **index unique partiel** qui autorise une nouvelle mission après refus/annulation : `database/migrations/2026_12_04_000002_livraisons_transaction_ref_unique_partielle.php:22`, commenté dans `Livraison.php:15-17`.
- **Dérive 3 — champs d’évolution non documentés.** Le modèle déclare `motif_refus` et `tentatives` en `fillable` (`Livraison.php:27`, constantes `:48-52` : 3 missions actives max, 3 tentatives max) ; FR-56 ne cite que `motif_annulation` et aucun compteur de tentatives. Le README du service auth est, lui, à jour sur ce point (`services/auth-subscription-service/README.md:22-25`) — le cahier est donc en retard même sur la doc du service.
- **Différé assumé par le cahier lui-même (pas une dérive silencieuse) :** FR-55 (`cahier:205`) et §14 (`cahier:505`) disent que le report de `lieu_remise`/`deal_id` sur la transaction escrow est « arbitré séparément » / chantier dédié. Un lecteur doit aller jusqu’à §14 pour le savoir.

### 1.3 Routes gateway — échantillon aligné, mais contrats fragmentés

Échantillon vérifié **conforme** (déclaré = routé = implémenté) :

- **Livreur :** `routes/api-gateway.routes.json:103` (`POST /livreur/missions/{id}/echec`) ↔ `services/auth-subscription-service/routes/api.php:69` ; nginx route `^/api/v1/livreur(/|$)` (`backend/gateway/nginx.conf:225`).
- **Publicités :** `routes/api-gateway.routes.json:349` (`GET /publicites`) et `:356`/`:363` (`/admin/publicites`) ↔ `services/catalog-boutique-service/routes/api.php:51` (public) et `:30-35` (admin) ; nginx `:198` (admin) et `:288` (public).
- **Refund/payout admin :** `routes/api-gateway.routes.json:277` (`POST /escrow/admin/transactions/{transaction}/refund`) ↔ `services/escrow-payment-service/routes/api.php:20-21`.

Fragmentation des sources de contrat, en revanche :

- `routes/livreur.routes.php:8-9` ne déclare que **2 routes** (candidature GET/POST) sur tout l’espace livreur, alors que le gateway JSON et le service en portent 17 — trois endroits à maintenir pour un même périmètre, sans qu’aucun ne se dise la source unique.
- Le README catalogue décrit des routes **inexistantes** : `services/catalog-boutique-service/README.md:15-17` (`/api/v1/catalog/articles…`) ne correspondent à rien dans `services/catalog-boutique-service/routes/api.php:10-51` (les vraies routes sont `/api/v1/products`, `/boutiques`, `/souhaits`, `/publicites`) ni dans le gateway JSON.

### 1.4 Schémas `models/` — incomplets par construction

- **Utilisateur :** `models/schemas/user.schema.json:62` déclare `"additionalProperties": true` et ne décrit que 10 propriétés ; la ressource réelle en renvoie au moins 12 de plus non décrites (`telephone`, `avatar`, `is_pro`, `abonnement`, `kyc_status`, `ville`, `quartier`, `initiales`, `solde_portefeuille`, `boutique`, `created_at`…) dans `services/auth-subscription-service/app/Http/Resources/UserResource.php` (`toArray`). Le payload ne viole donc jamais le schéma — le schéma ne protège rien. C’est en tension avec la règle du projet : tout champ échangé est défini dans `models/schemas/` (`AGENTS.md`, règles d’or).
- **Livraison :** **aucun** `livraison.schema.json` dans `models/schemas/` (12 schémas présents, tous listés au contrôle), alors que FR-56 (`cahier:206`) énumère les champs exposés au livreur. Le modèle ne déclare d’ailleurs en `fillable` que `transaction_ref, livreur_id, statut, motif_annulation, motif_refus, tentatives` (`Livraison.php:27`) — la fiche contrat champ-par-champ de la mission est introuvable en un seul endroit.

## 2. Traçabilité : index, décisions, changelog, README

### 2.1 `audits/INDEX.md` — créé, puis laissé en retard

Mesure au contrôle : **40 fichiers `.md` sous `audits/`, 15 entrées dans l’index, 25 documents non indexés** — les 12 guides + 5 rapports Phase 1 de `audits/vegapunk-arcane/` (18) et 7 rapports `audits/formation/` d’autres agents. Un 26ᵉ (`audits/diagnostic/reseau-2026-12-05.md`) est apparu pendant le diagnostic, sans indexation. L’index respecte sa propre règle de création le jour même pour les documents du lot qui l’a créé, pas pour ceux des lots suivants : la règle « une ligne le jour même » n’est pas tenue en régime de croisière multi-agents.

### 2.2 Décisions majeures sans trace glossaire ni ADR

| Décision (échantillon demandé) | Trace trouvée | Trace absente |
|---|---|---|
| Wallet registre unique | `tasks/plan.md:11` et `:29` (décision du chef, plan de stabilisation) | Recherche glossaire `wallet` (tous domaines projet) : **aucun résultat** ; aucun ADR |
| Base de calcul des frais `T`/`F` (fixe 100, taux opérateur) | Code : `config/services.php:31-44`, commentaires `FraisService.php` | Recherche `frais` : seul un résultat `securite` sans rapport (skill Barrier) ; aucun `decision`/`connaissance` sur la base `T` |
| Repli modèle sur quota | Glossaire `securite/erreur` « Quota provider.free-limit… » (repli `AGENCE_MODEL_FALLBACK` explicite) | — **capitalisée correctement**, mais en domaine `securite`, pas `docs` : retrouvable seulement si on cherche au bon endroit |

**ADR : aucun.** Aucun dossier `adr/` dans le dépôt (seuls des gabarits dans des skills vendor). Les décisions structurantes vivent donc dans des plans (`tasks/plan.md`), des commentaires de code et des fils de session — trois supports fragiles, non reliés entre eux.

### 2.3 Changelog par service : absent partout

**0 sur 5** services n’a de `CHANGELOG.md` (`services/*/CHANGELOG.md` absents au contrôle) ; le seul changelog récent est `audits/vegapunk-arcane/CHANGELOG.md` (systèmes agentiques, non indexé). L’historique métier se lit donc dans les rapports d’audits épars et le glossaire, jamais dans un journal par version.

### 2.4 README par service : présents, d’inégale fiabilité

| Service | Présent | État constaté |
|---|---|---|
| `auth-subscription-service` | Oui (53 lignes) | À jour, y compris `echec`/`refusee`/index partiel (`README.md:22-25`) — plus frais que le cahier |
| `escrow-payment-service` | Oui (99 lignes) | **daté** : titre « Phase 2 — Strangler Fig » (`README.md:3`) ; table des endpoints (`:12-21`) sans les routes admin `refund`/`payout` réelles (`routes/api.php:20-21`) ; aucun mot sur frais/commission/payout hors réconciliation |
| `catalog-boutique-service` | Oui (47 lignes) | **Mensonger sur les routes** : `/api/v1/catalog/articles` (`README.md:15-17`) inexistant ; publicités et admin catalogue absents ; checklist de tests (`:42`) encore à cocher alors que des tests existent |
| `notification-chat-service`, `troc-engine-service` | Oui | Présents, courte revue seulement (endpoints décrits en résumé) — **non vérifié en profondeur** dans ce diagnostic |

### 2.5 `documents/` : vivants et legacy mélangés sans statut

À côté des documents de référence (cahier v1.3 avec statut explicite, `cahier:9` ; SPEC ; CONCEPTION), le même dossier contient `guide.txt`, `trd.txt`, `backend_schema.pdf/.txt`, `schema_page-1..3.png`, `maquette_1/2.jpeg` — sans date ni statut dans le nom. Un nouvel arrivant ne peut pas distinguer à la seule arborescence ce qui fait foi de ce qui est archive. `docs/` ne contient plus qu’un fichier (`CHECKLIST-MISE-EN-LIGNE.md`).

## 3. Hygiène du dépôt (instantané `main@1cfdd19`)

149 chemins distincts non committés au contrôle (10 suivis modifiés + 139 non suivis dépliés), par racine : **`video/` 75** (artefacts HyperFrames exclus, connus), **`audits/` 28**, **`glossaire-interdimensionnel/` 25** (dont 19 sous `donnees/`), **`.opencode/` 17** (10 copies d’agents + 7 entrées de skills créées non committées), `services/` 1, `design/` 1, `AGENTS.md` 1, `.gitignore` 1 (ajout `agence-virtuelle/`, diff en attente). Catégories à signaler au chef :

- **Agents/skills créés non committés** (`.opencode/` 17) : la globalisation vit dans des copies non versionnées — risque de dérive projet↔global déjà décrit au rapport de conflits Phase 1.
- **Données glossaire non committées** (`donnees/` 19) : la mémoire append-only des vagues récentes n’est pas encore dans l’historique Git.
- **Artefacts exclus :** `video/djassa-promo` (75) — attendus et documentés dans l’inventaire Lot 0, hors périmètre de ce diagnostic.

**Doublons documentaires probables :** la règle économique des frais existe en **au moins trois exemplaires** (SPEC §10, CONCEPTION du 25/11, audits frais du 2026-11-25 de l’index) avec des valeurs divergentes — doublon déjà trié en groupes A/B/C dans `audits/INDEX.md`, toujours non tranché.
**Nomenclatures incohérentes :** coexistent `<theme>_<date>.md`, `POINT_FINAL_…`, `…-corrigee_…`, `formation/<agent>-2026-12-05.md`, `vegapunk-arcane/UPPERCASE_GUIDE.md`, `diagnostic/<agent>-2026-12-05.md` — quatre régimes de nommage dans le même arbre `audits/`.

## 4. Parcours « nouvel arrivant en 1 heure » : partiel, à réparer

La chaîne existe sur le papier — README racine → `AGENTS.md` → `audits/INDEX.md` → documents de référence — mais chaque maillon est affaibli :

1. **README racine** : daté du 22/11, carte d’architecture « Phase 4 » (`README.md:5,11`) sans livreur ni publicités — le système décrit a déjà deux extensions non reflétées.
2. **`AGENTS.md`** : riche et tenu (règles, glossaire `:70`), mais **aucun lien vers `audits/INDEX.md`** ni vers les guides `vegapunk-arcane/` — l’arrivant doit deviner où sont les audits.
3. **`audits/INDEX.md`** : 25 documents manquants (§2.1) — l’entrée prévue par la formation ne mène pas aux rapports récents.
4. **Documents de référence** : cahier solide mais en retard sur FR-56 ; SPEC claire mais valeurs de frais dépassées ; README catalogue trompeur sur les routes.

Verdict : le parcours est **à créer comme chemin explicite** (une page d’onboarding courte liant README → AGENTS → INDEX à jour → cahier/SPEC avec leurs limites connues), ou à réparer aux trois maillons ci-dessus. En l’état, un arrivant consciencieux comprendra le système en 1 heure… à condition de déjà savoir quelles docs ne pas croire.

## 5. Manques priorisés (constats uniquement — aucun correctif appliqué)

**P1**

1. Aligner la source de vérité des frais : SPEC §10 (valeurs « à confirmer ») vs défauts du code (fixe, opérateurs, commission Pro) ; marquer `CONCEPTION-MVP-ESCROW-FRAIS.md` comme instantané remplacé.
2. Mettre le cahier FR-56 à niveau du code livreur : statut `echec`, index unique **partiel**, `tentatives`/`motif_refus`, limites (3 missions actives / 3 tentatives).
3. Créer le schéma `livraison` manquant et compléter `user.schema.json` (aujourd’hui `additionalProperties: true` qui laisse tout passer).
4. Rattraper `audits/INDEX.md` (25+ documents) et décider d’un responsable de sa tenue en régime multi-agents.
5. Capitaliser au glossaire (types `decision`) le wallet registre unique et la base de calcul `T`/`F` ; ouvrir le dossier ADR pour ces deux décisions.
6. Corriger le README catalogue (routes `/catalog/articles` inexistantes) — c’est le document qu’un arrivant lira en premier pour ce service.

**P2**

7. Unifier la déclaration des routes livreur (aujourd’hui : gateway JSON complet, `routes/livreur.routes.php` à 2 routes, routes de service).
8. README escrow : retirer la mention « Phase 2 », ajouter `refund`/`payout` admin et la tarification réelle.
9. Créer un changelog (racine unique ou par service — arbitrage chef) ; aujourd’hui 0/5 services.
10. Étiqueter/dater les documents legacy de `documents/` (vivant vs archive) et converger les quatre régimes de nommage d’`audits/`.
11. Committer les agents/skills créés et les données glossaire en attente (`.opencode/` 17, `donnees/` 19) pour éviter la dérive des copies.
12. Page d’onboarding explicite reliant README → AGENTS → INDEX → cahier/SPEC, avec les limites connues de chaque maillon.

## 6. Robustesse de la traçabilité — verdict

**Moyenne-faible en exécution, bonne en conception.** Les mécanismes sont sains : glossaire append-only avec garde anti-secret, rapports datés, index prévu pour être tenu le jour même, inventaires Git horodatés. Mais trois faiblesses reviennent partout dans ce diagnostic : (1) la tenue des mécanismes dépend de la diligence du lot du moment — l’index et le glossaire métier prennent du retard dès que les agents se succèdent ; (2) les décisions structurantes (argent surtout) n’ont **aucun lieu canonique** — ni ADR ni entrée glossaire `decision`, seulement des plans et des commentaires ; (3) les documents figés (conceptions datées, snapshots) ne sont jamais marqués « remplacé par », donc le passé ressemble au présent. Le cas « repli modèle », capitalisé proprement en `securite/erreur`, prouve que le système sait faire quand le lot s’en souvient — c’est l’irrégularité, pas l’outil, qui est en cause.

## 7. Limites de ce diagnostic

- **Échantillons, pas d’exhaustivité :** routes vérifiées sur livreur/publicités/refund-payout ; schémas sur `user` et livraison ; README relus en profondeur pour auth/escrow/catalogue seulement.
- **Instantané daté :** HEAD `1cfdd19` sur `main` au moment des contrôles ; l’arbre bouge en parallèle (fichier `diagnostic/reseau` apparu pendant le diagnostic) — les comptages d’hygiène et d’index sont des ordres de grandeur datés, à revérifier avant tout lot correctif.
- **Recherches glossaire par mots-clés :** une absence de résultat prouve l’absence des termes cherchés, pas de toute formulation équivalente ; les décisions « wallet » et « frais T » ont été cherchées en plusieurs variantes et domaines avant conclusion.
- Aucun test exécuté, aucune route appelée : les preuves sont des lectures croisées document↔code, pas des preuves d’exécution. Le parcours troc/commission (§1.1) reste explicitement **non vérifié en profondeur**.
