# Inventaire des commits de stabilisation — Lot 0

> **Nature :** inventaire Git pour préparer les commits par lots du plan `tasks/plan.md` (Lot 0, puis Lot 9).
> **Date de l’instantané :** 2026-12-05 — branche `docs/cahier-des-charges`, HEAD `5e7022a` (« docs: intégrer la SPEC séquestre PIN v2 »).
> **Statut vérifié :** `main` est un ancêtre de la branche (fast-forward possible au moment de l’instantané, à revérifier avant chaque commit).
> **Périmètre de ce document :** lecture Git + rédaction du présent rapport. Aucun code modifié, aucun `git add`, aucun commit, aucun push.
> **Avertissement instantané :** des agents backend, frontend et infrastructure travaillent en parallèle. Cet inventaire est un **instantané figé** : avant chaque commit du Lot 9, relancer `git status --porcelain`, `git diff --shortstat` et `git ls-files --others --exclude-standard`, et ne jamais recourir à un `git add -A` aveugle.

## Résumé

| Élément | Nombre |
|---|---:|
| Fichiers suivis modifiés ou supprimés (`git diff --name-status`) | 69 (67 `M`, 2 `D`) |
| Fichiers non suivis dépliés (`git ls-files --others --exclude-standard`) | 184 |
| **Total des éléments classés dans cet inventaire** | **253** |
| Lignes `git status --porcelain` (dossiers non suivis repliés) | 162 |
| Fichiers indexés (`git diff --cached --shortstat`) | 0 — rien n’est stagé |
| Diff suivi (`git diff --shortstat`) | 69 fichiers, 4 245 insertions, 259 deletions |
| Candidats à committer (lots 1 à 9) | 174 |
| Artefacts générés à exclure explicitement | 77 |
| Suppressions suivies à décider (voir §10) | 2 |

| Lot | Domaine | Suivis `M` | Nouveaux `??` | Total candidats |
|---|---|---:|---:|---:|
| 1 | Docs, agents, audits | 3 | 23 | **26** |
| 2 | Auth livreur / OTP / abonnements | 15 | 35 | **50** |
| 3 | Escrow paiement / frais / refund / payout / wallet / webhooks / réconciliation | 21 | 33 | **54** |
| 4 | Catalogue publicités | 4 | 5 | **9** |
| 5 | Gateway / contrats | 6 | 3 | **9** |
| 6 | Frontend web | 8 | 4 | **12** |
| 7 | Frontend mobile | 4 | 0 | **4** |
| 8 | Production / scripts / tests | 1 | 1 | **2** |
| 9 | Vidéo / design (sources et specs utiles) | 3 | 5 | **8** (+ 2 suppressions à décider) |
| — | **Exclusions (artefacts générés)** | 2 | 75 | **77** |
| | **Total** | **67** | **184** | **253** (251 fichiers + 2 suppressions suivies du lot 9) |

Le présent rapport, créé après l’instantané, est un fichier supplémentaire rattaché au lot 1 : après sa création, le lot 1 passe à 27 fichiers et le total inventorié à 254 éléments.

## Règles de classement appliquées

1. Chaque chemin est affecté à **un seul lot**, par chemin explicite, avec son statut `M` (suivi modifié), `D` (suivi supprimé) ou `??` (non suivi).
2. Les tests, `phpunit.xml` et fichiers d’amorçage de tests **internes à un service** suivent le lot de ce service (lots 2, 3 et 4). Seuls `test/run-all.sh` et `scripts/` relèvent du lot 8.
3. Les fichiers `.env.example` suivent le lot de leur service ; aucun fichier `.env` réel ne doit être committé (audit sécurité du Lot 1 du plan avant tout ajout).
4. Les contrats partagés (`models/`, `routes/`) et le gateway (`backend/gateway/nginx.conf`) forment le lot 5, y compris lorsqu’ils décrivent les lots 2 à 4.
5. Les publicités côté API relèvent du lot 4 ; les publicités côté interface (`AdCarousel`, `PromoBanner`, etc.) relèvent du lot 6 ; leur schéma relève du lot 5.
6. Le fichier `video/djassa-promo/SPEC.md` est classé au lot 9 (source/spec vidéo utile), et non au lot 1 — voir point de décision D6.
7. Classer ne vaut pas valider : l’inventaire ne prouve ni le fonctionnement, ni l’absence de secrets. Les lots 2, 3, 4, 7 et 8 du plan doivent trancher les questions financières et de sécurité avant les commits du Lot 9.

---

## 1. Lot 1 — Docs, agents et audits (26 fichiers)

**Message de commit proposé :**

```text
docs: agents, audits GeniusPay, plan de stabilisation et conception MVP escrow
```

**Dépendances :** aucune dépendance technique bloquante. Attention toutefois : `documents/CONCEPTION-MVP-ESCROW-FRAIS.md` et les audits GeniusPay décrivent des décisions argent (frais, remboursements) que les Lots 2 et 3 du plan doivent encore trancher (wallet registre unique, alignement de `frais_escrow_pct`, gabarits GeniusPay). Les committer comme intention documentée, pas comme vérité établie.

**Fichiers suivis modifiés (`M`) :**

- `PROMPT-CHANTIERS.md`
- `docs/CHECKLIST-MISE-EN-LIGNE.md`
- `documents/cahier_des_charges_djassa_online.md`

**Nouveaux fichiers (`??`) :**

- `.opencode/agents/backend.md`
- `.opencode/agents/chef-de-projet.md`
- `.opencode/agents/cybersecurite.md`
- `.opencode/agents/dba.md`
- `.opencode/agents/deploiement-cloud-ia.md`
- `.opencode/agents/frontend-uiux.md`
- `.opencode/agents/reseau.md`
- `.opencode/agents/secretaire.md`
- `audits/POINT_FINAL_chantiB_security-escrow_2026-11-25.md`
- `audits/analyse-financement-remboursements-geniuspay_2026-11-25.md`
- `audits/analyse-remboursements-partiels-geniuspay_2026-11-25.md`
- `audits/audit-technique-refunds-payouts-geniuspay_2026-11-25.md`
- `audits/conception-frais-geniuspay-mvp-corrigee_2026-11-25.md`
- `audits/conception-frais-geniuspay-mvp_2026-11-25.md`
- `audits/consolidation-finale-geniuspay-mvp_2026-11-25.md`
- `audits/investigation-frais-geniuspay_2026-11-25.md`
- `audits/reconciliation-financiere-geniuspay_2026-11-25.md`
- `audits/tarifs-geniuspay-confirme_2026-12-04.md`
- `audits/verification-coherence-finale-geniuspay_2026-11-25.md`
- `audits/verification-contractuelle-geniuspay_2026-11-25.md`
- `audits/inventaire-commits-stabilisation-2026-12-05.md` *(présent rapport, ajouté après l’instantané)*
- `documents/CONCEPTION-MVP-ESCROW-FRAIS.md`
- `tasks/plan.md`
- `tasks/todo.md`

**À rester hors de ce commit :**

- Aucun fichier de code, test ou configuration des lots 2 à 9 (chaque lot se commite séparément).
- Aucun secret : les audits doivent être relus pour vérifier qu’aucune clé, aucun PIN ni aucun secret GeniusPay/Brevo n’y figure en clair (Lot 1 du plan).
- `video/djassa-promo/SPEC.md` reste au lot 9, sauf décision contraire D6.

**Signalements particuliers :** voir §11 (doublons probables entre audits frais GeniusPay du 2026-11-25 ; nature de `tasks/todo.md` à confirmer).

---

## 2. Lot 2 — Auth livreur, OTP et abonnements (50 fichiers)

**Message de commit proposé :**

```text
feat(auth): parcours livreur, OTP e-mail et abonnements
```

**Dépendances :**

- Lot 5 (contrats) pour `models/enums/UserRole.php`, `models/enums/StatutCandidatureLivreur.php` et `routes/livreur.routes.php`.
- Lot 3 (escrow) pour le test d’intégration `MissionRemiseEscrowTest` (remise liée au séquestre).
- Revue DBA (Lot 7 du plan) pour les 8 migrations du dossier.

**Fichiers suivis modifiés (`M`) — service `auth-subscription-service` :**

- `services/auth-subscription-service/.env.example`
- `services/auth-subscription-service/README.md`
- `services/auth-subscription-service/app/Console/Commands/ConsumeAuthEvents.php`
- `services/auth-subscription-service/app/Http/Controllers/AbonnementController.php`
- `services/auth-subscription-service/app/Http/Controllers/AuthController.php`
- `services/auth-subscription-service/app/Http/Requests/RegisterRequest.php`
- `services/auth-subscription-service/app/Http/Resources/UserResource.php`
- `services/auth-subscription-service/app/Models/User.php`
- `services/auth-subscription-service/app/Services/InternalApiClient.php`
- `services/auth-subscription-service/bootstrap/app.php`
- `services/auth-subscription-service/phpunit.xml`
- `services/auth-subscription-service/routes/api.php`
- `services/auth-subscription-service/tests/Feature/EventConsumerTest.php`
- `services/auth-subscription-service/tests/Support/FakeInternalApiClient.php`
- `services/auth-subscription-service/tests/bootstrap.php`

**Nouveaux fichiers (`??`) :**

- `services/auth-subscription-service/app/Enums/StatutCandidatureLivreur.php`
- `services/auth-subscription-service/app/Http/Controllers/AdminCandidatureLivreurController.php`
- `services/auth-subscription-service/app/Http/Controllers/AdminLivreurMissionController.php`
- `services/auth-subscription-service/app/Http/Controllers/CandidatureLivreurController.php`
- `services/auth-subscription-service/app/Http/Controllers/EmailVerificationController.php`
- `services/auth-subscription-service/app/Http/Controllers/LivreurMissionController.php`
- `services/auth-subscription-service/app/Http/Middleware/EnsureLivreurApproved.php`
- `services/auth-subscription-service/app/Http/Requests/CheckOtpRequest.php`
- `services/auth-subscription-service/app/Http/Requests/SendOtpRequest.php`
- `services/auth-subscription-service/app/Http/Requests/StoreCandidatureRequest.php`
- `services/auth-subscription-service/app/Jobs/SendEmailOtp.php`
- `services/auth-subscription-service/app/Models/CandidatureLivreur.php`
- `services/auth-subscription-service/app/Models/CandidatureLivreurHistorique.php`
- `services/auth-subscription-service/app/Models/Livraison.php`
- `services/auth-subscription-service/app/Services/CandidatureLivreurService.php`
- `services/auth-subscription-service/app/Services/EmailVerificationService.php`
- `services/auth-subscription-service/app/Services/MissionLivreurService.php`
- `services/auth-subscription-service/config/brevo.php`
- `services/auth-subscription-service/database/migrations/2026_11_25_000001_add_livreur_to_users_role_check.php`
- `services/auth-subscription-service/database/migrations/2026_11_25_000002_create_email_verification_codes_table.php`
- `services/auth-subscription-service/database/migrations/2026_11_25_000003_create_candidatures_livreur_table.php`
- `services/auth-subscription-service/database/migrations/2026_11_25_000004_create_livraisons_table.php`
- `services/auth-subscription-service/database/migrations/2026_12_04_000001_add_refusee_echec_to_livraisons_statut_check.php`
- `services/auth-subscription-service/database/migrations/2026_12_04_000002_livraisons_transaction_ref_unique_partielle.php`
- `services/auth-subscription-service/database/migrations/2026_12_05_000001_add_tentatives_to_livraisons_table.php`
- `services/auth-subscription-service/database/migrations/2026_12_05_000002_add_motif_refus_to_livraisons_table.php`
- `services/auth-subscription-service/database/seeders/DevUsersSeeder.php` *(voir signalement §11)*
- `services/auth-subscription-service/tests/Feature/CandidatureLivreurTest.php`
- `services/auth-subscription-service/tests/Feature/EmailVerificationTest.php`
- `services/auth-subscription-service/tests/Feature/LivraisonAttributionSuspensionTest.php`
- `services/auth-subscription-service/tests/Feature/LivreurPlanAccessTest.php`
- `services/auth-subscription-service/tests/Feature/MissionLivraisonTest.php`
- `services/auth-subscription-service/tests/Feature/MissionLivreurLimitesTest.php`
- `services/auth-subscription-service/tests/Feature/MissionLivreurTransitionsTest.php`
- `services/auth-subscription-service/tests/Feature/MissionRemiseEscrowTest.php`

**À rester hors de ce commit :**

- Aucun fichier `.env` réel, aucune clé Brevo/GeniusPay, aucun code OTP en clair ; seul `.env.example` (vérifié sans valeur réelle) est admis.
- `services/auth-subscription-service/database/seeders/DevUsersSeeder.php` ne doit être committé qu’après vérification qu’il ne crée aucun compte par défaut exploitable (point de décision D4).

---

## 3. Lot 3 — Escrow : paiement, frais, refund, payout, wallet, webhooks, réconciliation (54 fichiers)

**Message de commit proposé :**

```text
feat(escrow): frais, remboursements, payout wallet et réconciliation
```

**Dépendances :** dépendance forte aux décisions du plan avant commit (Lot 9) :

- Lot 2 du plan : wallet registre unique, débit atomique avant appel externe, compensation idempotente, invariant « pas de double règlement wallet + payout » testé.
- Lot 3 du plan : suppression ou alignement de l’ancien `frais_escrow_pct` après recherche d’appelants, gabarits de consultation GeniusPay toujours configurables (aucune URL inventée), payload payout et conversions FCFA/centimes verrouillés par tests (`tests/Unit/GeniusPayConversionTest.php`).
- Lot 7 du plan : revue des 7 migrations.
- Lot 5 de cet inventaire : déclaration des routes refund/payout/remise dans le gateway et les contrats.

**Fichiers suivis modifiés (`M`) — service `escrow-payment-service` :**

- `services/escrow-payment-service/.env.example`
- `services/escrow-payment-service/README.md`
- `services/escrow-payment-service/app/Http/Controllers/InternalController.php`
- `services/escrow-payment-service/app/Http/Controllers/PaymentController.php`
- `services/escrow-payment-service/app/Http/Controllers/TransactionController.php`
- `services/escrow-payment-service/app/Http/Controllers/WebhookController.php`
- `services/escrow-payment-service/app/Http/Requests/InitPaymentRequest.php`
- `services/escrow-payment-service/app/Http/Resources/TransactionResource.php`
- `services/escrow-payment-service/app/Models/Transaction.php`
- `services/escrow-payment-service/app/Providers/AppServiceProvider.php`
- `services/escrow-payment-service/app/Services/BrevoNotificationService.php`
- `services/escrow-payment-service/app/Services/EscrowService.php`
- `services/escrow-payment-service/app/Services/GeniusPayService.php`
- `services/escrow-payment-service/bootstrap/app.php`
- `services/escrow-payment-service/config/services.php`
- `services/escrow-payment-service/phpunit.xml`
- `services/escrow-payment-service/routes/api.php`
- `services/escrow-payment-service/tests/Feature/GeniusPayWebhookTest.php`
- `services/escrow-payment-service/tests/Feature/PinValidationBruteForceTest.php`
- `services/escrow-payment-service/tests/Support/FakeInternalApiClient.php`
- `services/escrow-payment-service/tests/bootstrap.php`

**Nouveaux fichiers (`??`) :**

- `services/escrow-payment-service/app/Console/Commands/ReconcilierEscrow.php`
- `services/escrow-payment-service/app/Console/Commands/VerifierDelaisEscrow.php`
- `services/escrow-payment-service/app/Http/Controllers/Concerns/MouvementsEscrow.php`
- `services/escrow-payment-service/app/Http/Requests/EscrowPayoutRequest.php`
- `services/escrow-payment-service/app/Http/Requests/EscrowRefundRequest.php`
- `services/escrow-payment-service/app/Models/Reconciliation.php`
- `services/escrow-payment-service/app/Models/Remboursement.php`
- `services/escrow-payment-service/app/Models/Reversement.php`
- `services/escrow-payment-service/app/Rules/MobileMoneyIvoirien.php`
- `services/escrow-payment-service/app/Services/FraisService.php`
- `services/escrow-payment-service/app/Services/TransactionConsultationService.php`
- `services/escrow-payment-service/database/migrations/2026_12_05_000000_add_financial_fields_to_transactions_table.php`
- `services/escrow-payment-service/database/migrations/2026_12_05_000001_add_refund_status_to_transactions_table.php`
- `services/escrow-payment-service/database/migrations/2026_12_05_000002_create_remboursements_and_reversements_tables.php`
- `services/escrow-payment-service/database/migrations/2026_12_05_000003_create_reconciliations_table.php`
- `services/escrow-payment-service/database/migrations/2026_12_05_000004_add_remise_to_transactions_table.php`
- `services/escrow-payment-service/database/migrations/2026_12_05_000005_add_litige_to_transactions_table.php`
- `services/escrow-payment-service/database/migrations/2026_12_05_000006_create_cache_tables.php`
- `services/escrow-payment-service/tests/Feature/AdminTransactionsConsultationTest.php`
- `services/escrow-payment-service/tests/Feature/DelaisEscrowTest.php`
- `services/escrow-payment-service/tests/Feature/EscrowFinancialFlowTest.php`
- `services/escrow-payment-service/tests/Feature/EscrowParcoursE2ETest.php`
- `services/escrow-payment-service/tests/Feature/GeniusPayConsultationTest.php`
- `services/escrow-payment-service/tests/Feature/GeniusPayInitiatePayloadTest.php`
- `services/escrow-payment-service/tests/Feature/ReconcilierEscrowTest.php`
- `services/escrow-payment-service/tests/Feature/RemboursementReversementTest.php`
- `services/escrow-payment-service/tests/Feature/RemiseLivraisonTest.php`
- `services/escrow-payment-service/tests/Feature/StartupSecretCheckTest.php`
- `services/escrow-payment-service/tests/Feature/WebhookFiabiliteTest.php`
- `services/escrow-payment-service/tests/Support/FakeBrevoNotificationService.php`
- `services/escrow-payment-service/tests/Support/FakeGeniusPayService.php`
- `services/escrow-payment-service/tests/Support/FakeTransactionConsultationService.php`
- `services/escrow-payment-service/tests/Unit/GeniusPayConversionTest.php`

**À rester hors de ce commit :**

- Aucun secret GeniusPay, clé HMAC, PIN ou fichier `.env` réel ; seul `.env.example` vérifié est admis. Aucun montant ne doit transiter en flottant (règle projet : `NUMERIC(12,2)`).
- Aucune URL de consultation GeniusPay inventée dans la configuration : les gabarits vides doivent rester configurables et produire un statut « non vérifiable ».

---

## 4. Lot 4 — Catalogue publicités (9 fichiers)

**Message de commit proposé :**

```text
feat(catalogue): publicités boutique et administration
```

**Dépendances :** lot 5 pour `models/schemas/publicite.schema.json` ; lot 6 pour l’affichage web des publicités (`AdCarousel`, `PromoBanner`, `AdminPublicites`).

**Fichiers suivis modifiés (`M`) — service `catalog-boutique-service` :**

- `services/catalog-boutique-service/app/Http/Controllers/AdminBoutiqueController.php`
- `services/catalog-boutique-service/phpunit.xml`
- `services/catalog-boutique-service/routes/api.php`
- `services/catalog-boutique-service/tests/Feature/AdminBoutiqueTest.php`

**Nouveaux fichiers (`??`) :**

- `services/catalog-boutique-service/app/Http/Controllers/AdminPubliciteController.php`
- `services/catalog-boutique-service/app/Http/Controllers/PubliciteController.php`
- `services/catalog-boutique-service/app/Models/Publicite.php`
- `services/catalog-boutique-service/database/migrations/2026_12_05_000000_create_publicites_table.php`
- `services/catalog-boutique-service/tests/Feature/PubliciteTest.php`

**À rester hors de ce commit :** aucun fichier `.env` réel ni secret ; les fichiers frontend de publicités restent au lot 6 et le schéma au lot 5 (pas de commit fourre-tout).

---

## 5. Lot 5 — Gateway et contrats (9 fichiers)

**Message de commit proposé :**

```text
feat(gateway): nginx, schémas partagés et routes livreur/publicités
```

**Dépendances :** ce lot se commite **après** le gel des routes des lots 2, 3 et 4 (cohérent avec le Lot 4 du plan, qui dépend des Lots 2–3) : chaque route publique ou admin utilisée doit être déclarée dans `routes/api-gateway.routes.json`, routée par nginx, et `/internal` doit rester fermé au public. Vérifications du plan : `nginx -t`, relecture du JSON de routes, injection `X-User-Id`/`X-User-Role` uniquement par le gateway.

**Fichiers suivis modifiés (`M`) :**

- `backend/gateway/nginx.conf`
- `models/enums/UserRole.php`
- `models/schemas/conversation.schema.json`
- `models/schemas/transaction.schema.json`
- `models/schemas/user.schema.json`
- `routes/api-gateway.routes.json`

**Nouveaux fichiers (`??`) :**

- `models/enums/StatutCandidatureLivreur.php`
- `models/schemas/publicite.schema.json`
- `routes/livreur.routes.php`

**À rester hors de ce commit :** tout certificat, clé ou configuration réelle du gateway ; les implémentations de services des lots 2 à 4 (elles se committent avant, séparément) ; les pages frontend consommatrices (lots 6 et 7).

---

## 6. Lot 6 — Frontend web (12 fichiers)

**Message de commit proposé :**

```text
feat(web): publicités sur l’accueil et mises à jour des pages
```

**Dépendances :** lot 4 (API publicités) et lot 5 (schéma `publicite`, routes). Le Lot 5 du plan (revue UI/UX, build, lint, smoke tests, charte `#780000`) doit passer avant le commit du Lot 9.

**Fichiers suivis modifiés (`M`) :**

- `frontend/web/src/App.jsx`
- `frontend/web/src/components/DjassaLogo3D.jsx`
- `frontend/web/src/index.css`
- `frontend/web/src/layout/ProLayout.jsx`
- `frontend/web/src/lib/adminApi.js`
- `frontend/web/src/pages/Feed.jsx`
- `frontend/web/src/pages/Messages.jsx`
- `frontend/web/src/pages/pro/DashboardPro.jsx`

**Nouveaux fichiers (`??`) :**

- `frontend/web/src/components/AdCarousel.jsx`
- `frontend/web/src/components/PromoBanner.jsx`
- `frontend/web/src/lib/publicites.js`
- `frontend/web/src/pages/admin/AdminPublicites.jsx`

**À rester hors de ce commit :** artefacts de build (`dist/`, caches Vite), `node_modules`, captures ou fichiers temporaires de debug. Aucun n’apparaît dans l’instantané au-delà des exclusions standards de Git, mais ils ne doivent jamais être ajoutés.

---

## 7. Lot 7 — Frontend mobile (4 fichiers)

**Message de commit proposé :**

```text
feat(mobile): écrans d’accueil, carte produit et thème
```

**Dépendances :** lot 5 pour les contrats `user` et `conversation` ; contrôles Expo disponibles sans casser l’application (Lot 8 du plan).

**Fichiers suivis modifiés (`M`) :**

- `frontend/mobile/src/components/ProductCard.js`
- `frontend/mobile/src/screens/FeedScreen.js`
- `frontend/mobile/src/screens/MonDjassaScreen.js`
- `frontend/mobile/src/theme.js`

**Nouveaux fichiers (`??`) :** aucun dans l’instantané.

**À rester hors de ce commit :** caches Expo/Metro, builds Android/iOS, `node_modules`, tout fichier `.env` réel.

---

## 8. Lot 8 — Production, scripts et tests (2 fichiers)

**Message de commit proposé :**

```text
chore(prod): génération d’environnement et lanceur de tests global
```

**Dépendances :** les suites internes des services sont déjà rattachées aux lots 2, 3 et 4 ; ce lot ne contient que l’outillage racine. Le Lot 6 du plan (override production du compose) reste à appliquer avant le commit final. `scripts/gen-env.sh` doit passer l’audit secrets du Lot 1 du plan avant tout ajout.

**Fichiers suivis modifiés (`M`) :**

- `test/run-all.sh`

**Nouveaux fichiers (`??`) :**

- `scripts/gen-env.sh`

**À rester hors de ce commit :**

- Tout fichier `.env` **généré** par `scripts/gen-env.sh` (c’est le but du script, mais sa sortie ne se committe jamais), tout rapport de couverture ou de test généré.
- Les `phpunit.xml`, `tests/bootstrap.php` et tests internes des services : ils restent dans les lots 2, 3 et 4 pour garder chaque commit cohérent et testable.

---

## 9. Lot 9 — Vidéo et design : sources et specs utiles (8 candidats + 2 suppressions)

**Message de commit proposé** (variante recommandée, suppressions incluses) :

```text
video: sources et specs de la promo, suppression des rendus mp4 suivis
```

Corps de commit suggéré pour la variante ci-dessus :

```text
Supprime du suivi Git les rendus video/djassa-promo/output-with-music.mp4
(4 164 283 octets) et video/djassa-promo/renders/djassa-promo_2026-11-19_23-36-18.mp4
(3 653 916 octets) : sorties régénérables, non sources. Le rendu local
video/djassa-promo/djassa-ad.mp4 n’est pas committé.
```

**Fichiers suivis modifiés utiles (`M`) :**

- `video/README.md`
- `video/djassa-promo/index.html`
- `video/djassa-promo/package.json`

**Nouveaux fichiers utiles (`??`) :**

- `design/brand/charte-graphique.html`
- `design/brand/charte-graphique.png` *(voir signalement §11 : export probable, décision D3)*
- `video/djassa-promo/REVIEW.md`
- `video/djassa-promo/SPEC.md`
- `video/djassa-promo/STORYLINES.md`

**Suppressions suivies à décider (`D`) :**

- `video/djassa-promo/output-with-music.mp4`
- `video/djassa-promo/renders/djassa-promo_2026-11-19_23-36-18.mp4`

**Ce qu’il faut décider dans le message de commit (point de décision D1) :**

1. **Variante recommandée :** inclure les deux suppressions dans le commit vidéo ci-dessus, avec le corps explicite proposé, afin de sortir les binaires lourds régénérables du suivi Git (le nouveau rendu `djassa-ad.mp4` reste hors commit, cf. §10.3).
2. **Variante alternative :** conserver les mp4 suivis (restauration des suppressions avant le Lot 9) ; le message devient alors `video: sources et specs de la promo` sans mention de suppression, et les deux suppressions restent hors commit dans un working tree propre seulement si elles sont annulées.

Dans les deux cas, le message doit dire explicitement ce qui arrive aux fichiers mp4 : une suppression silencieuse est le résultat à éviter.

**À rester hors de ce commit :** les 77 artefacts du §10, en particulier tout le dossier `video/djassa-promo/.hyperframes/` (frames, snapshots, caches, sorties) et `video/djassa-promo/djassa-ad.mp4`.

---

## 10. Exclusions explicites — artefacts générés à ne pas committer (77 fichiers)

Ces éléments sont inventoriés et classés, mais **ne doivent entrer dans aucun commit**. Recommandation associée : ajouter ces chemins aux règles d’ignore ou les purger localement lors du Lot 9 ; en attendant, ne jamais les ajouter au staging.

### 10.1 État HyperFrames suivi mais généré (2 fichiers suivis `M`)

- `video/djassa-promo/.hyperframes/render-outputs.json`
- `video/djassa-promo/.hyperframes/video-state.json`

Ces deux fichiers sont **suivis** et modifiés : les laisser hors commit ne suffira pas à nettoyer l’arbre. Avant le Lot 9, décider (point D2) de les restaurer (`git checkout -- <chemins>`) ou de les laisser en modification documentée dans le working tree final.

### 10.2 Artefacts HyperFrames non suivis (74 fichiers `??`)

- `video/djassa-promo/.hyperframes/artifacts/checks/552b7cf5-b363-40e6-9cc2-a160eb88df74.json`
- `video/djassa-promo/.hyperframes/artifacts/checks/7ba47095-97c3-4669-b00c-1e9c5400c106.json`
- `video/djassa-promo/.hyperframes/cache/check.json`
- `video/djassa-promo/.hyperframes/artifacts/snapshots/356b1ef3-2172-4fd3-b1c4-9d89bc65eff9/` — **71 fichiers**, détaillés ainsi :
  - `.capture-owner.json` (1 fichier JSON) ;
  - `beat-01-at-0.3s.png` à `beat-18-at-29.25s.png` (18 images PNG, une par beat) ;
  - `review-beats-1.jpg`, `review-beats-2.jpg`, `review-phone-1.jpg`, `review-phone-2.jpg`, `review-seam-01.jpg` à `review-seam-08.jpg` (12 images JPG de revue) ;
  - `seam-01-1-at-2.8s.png` à `seam-08-5-at-28.2s.png` (40 images PNG : 8 coutures × 5 pas de 0,1 s).

Total du dossier snapshots : 18 + 12 + 40 + 1 = 71 fichiers.

### 10.3 Sorties vidéo non suivies (1 fichier `??`)

- `video/djassa-promo/djassa-ad.mp4` — rendu de sortie, régénérable ; à exclure comme les deux mp4 suivis supprimés du §9.

### 10.4 Hors inventaire par construction

Les fichiers ignorés par Git (`.env` réels, `node_modules`, builds, caches divers) n’apparaissent pas dans `git ls-files --others --exclude-standard` et ne sont donc pas comptés ici. Ils doivent rester hors commit ; c’est l’objet de l’audit sécurité du Lot 1 du plan, avant chaque ajout explicite par chemins.

---

## 11. Fichiers temporaires, debug ou générés signalés

| # | Chemin ou ensemble | Nature présumée | Traitement recommandé |
|---|---|---|---|
| T1 | `video/djassa-promo/.hyperframes/artifacts/snapshots/356b1ef3-…/` (71 fichiers) | Frames et images de revue générées par HyperFrames | Exclure (§10.2) ; ne jamais committer de frames |
| T2 | `video/djassa-promo/.hyperframes/cache/check.json` et `artifacts/checks/*.json` (3 fichiers) | Caches et résultats de contrôles générés | Exclure (§10.2) |
| T3 | `video/djassa-promo/.hyperframes/render-outputs.json`, `video-state.json` (suivis `M`) | État de rendu généré, déjà suivi par accident | Exclure du commit ; restaurer avant Lot 9 (D2) |
| T4 | `video/djassa-promo/djassa-ad.mp4` | Sortie de rendu régénérable | Exclure (§10.3) |
| T5 | `video/djassa-promo/output-with-music.mp4`, `video/djassa-promo/renders/djassa-promo_2026-11-19_23-36-18.mp4` (suivis `D`) | Ancien(ne)s rendus suivis, supprimés localement | Décider explicitement dans le message du lot 9 (§9, D1) |
| T6 | `services/auth-subscription-service/database/seeders/DevUsersSeeder.php` | Seeder de développement : suspicion de comptes de test par défaut | Ne committer qu’après vérification d’absence de compte/mot de passe par défaut exploitable (D4) |
| T7 | `scripts/gen-env.sh` | Générateur d’environnement : la sortie `.env` est un artefact secret | Committer le script après audit ; ne jamais committer sa sortie (§8) |
| T8 | `design/brand/charte-graphique.png` | Export PNG probable du `charte-graphique.html` adjacent | Décider : asset de référence à committer (lot 9) ou artefact régénérable à exclure (D3) |
| T9 | Audits frais GeniusPay du 2026-11-25 (`conception-frais-geniuspay-mvp_2026-11-25.md` et sa version `…-corrigee_…`, analyses et vérifications multiples) | Itérations et doublons probables de travail | Trancher avant le commit du lot 1 : conserver, fusionner ou écarter les doublons (D5) |
| T10 | `tasks/todo.md` | Liste de travail potentiellement ponctuelle | Confirmer qu’elle est un document pérenne à committer, sinon l’écarter (D7) |

Aucun autre fichier de l’instantané ne présente de nom ou de chemin évoquant un temporaire, un debug (`debug-…`, `tmp…`, `*.log`, `*.bak`) ou une sortie générée, hors les ensembles ci-dessus et les fichiers ignorés (§10.4).

---

## 12. Ordre de commit recommandé et dépendances entre lots

1. **Lot 1 (docs)** peut partir tôt, après traitement des doublons D5 — mais sans présenter la conception escrow comme validée.
2. **Lot 2 (auth)** avant le **lot 3 (escrow)**, car les missions livreur touchent à la remise de séquestre (`MissionRemiseEscrowTest`).
3. **Lot 3 (escrow)** seulement après les décisions financières du plan (wallet unique, frais, gabarits GeniusPay) et la revue DBA.
4. **Lot 4 (catalogue)** est indépendant des lots 2–3.
5. **Lot 5 (gateway/contrats)** après le gel des routes des lots 2, 3 et 4.
6. **Lots 6 (web) et 7 (mobile)** après les lots 4 et 5, et après build/lint/smoke tests (Lot 5 du plan).
7. **Lot 8 (production/scripts)** après l’audit secrets et la préparation production (Lots 1 et 6 du plan).
8. **Lot 9 (vidéo/design)** en dernier, avec la décision D1 sur les mp4 et l’exclusion effective des 77 artefacts du §10.

Chaque lot se commite par **chemins explicites** tirés des listes ci-dessus, jamais par ajout global. Avant chaque commit, revérifier l’instantané (les agents parallèles peuvent avoir fait évoluer l’arbre) et confirmer que `main` est toujours l’ancêtre attendu pour l’avance en fast-forward.

---

## 13. Points de décision restants

| ID | Décision attendue | Impact sur les lots |
|---|---|---|
| D1 | Inclure les suppressions des deux mp4 suivis dans le commit vidéo (message proposé §9), ou les restaurer et garder les binaires suivis | Lot 9 : contenu et message du commit |
| D2 | Sort des deux fichiers d’état HyperFrames suivis modifiés (`render-outputs.json`, `video-state.json`) : restauration avant Lot 9 ou modification documentée assumée | Arbre final ; lot 9 |
| D3 | `design/brand/charte-graphique.png` : asset de référence ou export régénérable à exclure (auquel cas le lot 9 passe de 8 à 7 fichiers) | Lot 9, total candidats |
| D4 | `DevUsersSeeder.php` : contenu vérifié sans compte par défaut, ou exclusion du commit | Lot 2 |
| D5 | Doublons d’audits frais GeniusPay (2026-11-25) : tout conserver, fusionner ou écarter | Lot 1 (26 fichiers, hors doublons écartés) |
| D6 | `video/djassa-promo/SPEC.md` : rester au lot 9 (classement retenu) ou rejoindre le lot 1 docs | Lots 1 et 9 (déplacement d’1 fichier) |
| D7 | `tasks/todo.md` : document pérenne à committer ou brouillon de travail à écarter | Lot 1 |
| D8 | Décisions argent du plan (wallet unique, `frais_escrow_pct`, gabarits GeniusPay vides = « non vérifiable ») toujours pendantes au moment du commit | Lot 3 ne doit pas être committé avant les Lots 2–3 du plan |
| D9 | Dérive de l’instantané due aux agents parallèles : relancer l’inventaire Git avant chaque commit et traiter tout nouveau fichier avant de l’ajouter | Tous les lots |

---

## Annexe — Commandes sources de l’instantané

```bash
git branch --show-current                       # docs/cahier-des-charges
git rev-parse --short HEAD                      # 5e7022a
git merge-base --is-ancestor main HEAD          # oui : fast-forward possible
git status --porcelain=v1                       # 162 lignes (dossiers non suivis repliés)
git diff --name-status                          # 69 fichiers : 67 M, 2 D
git diff --shortstat                            # 69 files changed, 4245 insertions(+), 259 deletions(-)
git diff --cached --shortstat                   # vide : rien n’est indexé
git ls-files --others --exclude-standard        # 184 fichiers non suivis dépliés
```

Tailles des mp4 suivis supprimés (HEAD) : `video/djassa-promo/output-with-music.mp4` = 4 164 283 octets ; `video/djassa-promo/renders/djassa-promo_2026-11-19_23-36-18.mp4` = 3 653 916 octets.
