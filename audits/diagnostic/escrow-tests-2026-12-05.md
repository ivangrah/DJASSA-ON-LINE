# Diagnostic lecture seule — tests escrow Djassa (2026-12-05)

> Périmètre : `services/escrow-payment-service/tests/` (19 fichiers Feature, 1 Unit, 5 fakes Support, `TestCase`, `bootstrap`), référence métier `documents/SPEC-SEQUESTRE-PIN.md`.
> Méthode : inventaire et lecture intégrale des tests, métriques par assertion, exécution fraîche de la suite complète dans le conteneur. **Aucun code ni test modifié par cet audit** ; seul ce rapport est écrit. Correctifs recommandés non appliqués. Aucune valeur de secret/PIN n’est reproduite (constantes factices désignées sans valeur).

## 1. Preuve fraîche d’exécution

| Exécution | Commande | Résultat exact | Exit |
|---|---|---|---|
| Run 1 (`--testdox`) | `docker compose exec -T escrow-payment-service vendor/bin/phpunit --testdox` | **OK (134 tests, 611 assertions)**, 15,531 s, 52,50 MB, PHPUnit 11.5.58 / PHP 8.4.27 | 0 |
| Run 2 (confirmation anti-flaky) | `docker compose exec -T escrow-payment-service vendor/bin/phpunit` | **OK (134 tests, 611 assertions)**, 8,936 s, 50,50 MB | 0 |

- Conteneur vérifié avant exécution : `djassa-escrow-payment-service-1`, service `escrow-payment-service`, statut Up.
- Aucun test ignoré/skipped signalé dans les deux sorties ; aucun `TODO`/`FIXME`/`markTestSkipped` dans `tests/` (grep : 0 occurrence).
- Isolation base de test active : `phpunit.xml:13` force `DB_DATABASE=djassa_escrow_test` et `tests/bootstrap.php:6-10` réimpose la même base avant autoload — les runs ne touchent pas `djassa_escrow_db`.
- Les deux runs ont des durées différentes (15,531 s puis 8,936 s, amorce à froid probable) mais des comptes identiques : pas de flaky observé sur ce.double passage.

### Inventaire compté (134 méthodes `test_*`)

| Fichier | Tests | Fichier | Tests |
|---|---:|---|---:|
| `AdminTransactionsConsultationTest.php` | 7 | `GeniusPayWebhookTest.php` | 5 |
| `AdminWebhooksTest.php` | 3 | `LivraisonCheckoutTest.php` | 4 |
| `ContractTest.php` | 3 | `PinValidationBruteForceTest.php` | 8 |
| `DelaisEscrowTest.php` | 11 | `ReconcilierEscrowTest.php` | 12 |
| `DisputedEscrowStatusTest.php` | 3 | `RemboursementReversementTest.php` | 15 |
| `EscrowFinancialFlowTest.php` | 8 | `RemiseLivraisonTest.php` | 11 |
| `EscrowParcoursE2ETest.php` | 2 | `SouhaitMatchInternalTest.php` | 2 |
| `GeniusPayConsultationTest.php` | 7 | `StartupSecretCheckTest.php` | 5 |
| `GeniusPayInitiatePayloadTest.php` | 1 | `WalletRegistreUniqueTest.php` | 7 |
| `WebhookFiabiliteTest.php` | 15 | `Unit/GeniusPayConversionTest.php` | 5 |

Métriques globales (grep sur `tests/`) : occurrences `->assertOk()` : 59 ; `assertStatus` : 29 ; `Http::fake` : 17 ; `Http::assertSent*` : 17 ; `Http::assertNothingSent` : 7. Le `200` seul est rare comme unique preuve : la majorité des tests forts cumulent statut + champs JSON + état en base + compteurs d’appels HTTP/e-mails/événements fake.

## 2. Matrice parcours SPEC → tests

Légende force : **Forte** = statut + montants/état en base + effets (HTTP fake, e-mail, événement) ; **Moyenne** = statut + un effet vérifié ; **Faible** = statut seul ou tautologique. Références § = `SPEC-SEQUESTRE-PIN.md`.

| Parcours SPEC | Test(s) présent(s) ? Preuve | Force |
|---|---|---|
| Checkout : total, frais, commission particulier/Pro, opérateur (§10) | `EscrowFinancialFlowTest.php:34-95` — T=20304/F=304 à 20 000, Pro 5 %, Wave 1,5 %, champs JSON **et** colonnes base | **Forte** |
| Checkout : payload GeniusPay en centimes (§10-11) | `GeniusPayInitiatePayloadTest.php:12-37` — `Http::assertSent` amount/devise/référence ; `WalletRegistreUniqueTest.php:180-209` pour payout | **Forte** (nominal seul) |
| Checkout livraison : parts livreur (§10) | `LivraisonCheckoutTest.php:34-116` ; libération livreur `:87-116` | Moyenne — répartitions figées à la main, voir M6 |
| `initiated → held` par webhook signé, montant+devise vérifiés (§3, §10-11) | `EscrowParcoursE2ETest.php:76-93` (`held`, `held_at`, `pin_hash`, compteur PIN, e-mail PIN, événement sans PIN) ; montant incohérent refusé `WebhookFiabiliteTest.php:322-345` | **Forte**, devise non testée en écart (M1) |
| PIN : génération unique, hachage+pepper, jamais en clair (§4) | `PinValidationBruteForceTest.php:69-110` (pepper présent/absent/configuré, hash sans pepper refusé) ; PIN absent des événements `EscrowParcoursE2ETest.php:92-93` ; absent réponse admin `AdminTransactionsConsultationTest.php:120-130` | Moyenne — pas d’assertion sur les **logs** (M5) |
| PIN remise : refus avant remise confirmée, 409 (§2, §6) | `RemiseLivraisonTest.php:55-70` (409, `pin_attempts=0`, aucun crédit) ; E2E `:100-108` | **Forte** |
| PIN par mode : `livreur`=acheteur, `main_propre`=vendeur, tiers 403 (§2, §5, §13.2-4) | Seul le rôle `livreur` est testé 403 : `RemiseLivraisonTest.php:100-123`. Aucun test ne distingue `mode_remise` ni ne fait valider par l’acheteur en mode livreur ; l’E2E valide avec l’identifiant vendeur (`EscrowParcoursE2ETest.php:101-112`) et `LivraisonCheckoutTest.php:108-110` documente l’écart avec FR-57 | **Faible/absent** (Majeur) |
| Libération + distribution vendeur/livreur/commission, invariant (§10) | `EscrowFinancialFlowTest.php:101-144` — crédits exacts 18500/1000, commission 1000, invariant via `FraisService::invariantRespecte` `:137-143` | **Forte** (scénario unique) |
| Libération idempotente (séquentielle) | `EscrowFinancialFlowTest.php:146-158` — 2ᵉ appel après `fresh()`, crédits inchangés | Moyenne — séquentiel seulement (Bloquant B1) |
| Remboursement séquestre total/partiel, trésorerie, au-delà du solde (§10) | `RemboursementReversementTest.php:44-193` — états, `refunded_at`, source, payload centimes + `Idempotency-Key` `:65-67`, refus 422 sans appel HTTP `:112-122` | **Forte** |
| Remboursement : frais jamais déduits deux fois ; invariant partiel→libération (§10) | `RemboursementReversementTest.php:139-182` — somme des montants envoyés = N, crédit 15000 après partiel 5000 | **Forte** |
| Payout wallet : débit unique, compensation unique, inconnu (§10-11) | `WalletRegistreUniqueTest.php:42-158` — `Http::assertSentCount(1)`, solde fake revenu à 0/20000, rejeux même/autre clé `:58-65` | **Forte** |
| Payout/refund idempotents par clé | `RemboursementReversementTest.php:124-137,254-271` — `idempotent:true`, 1 ligne, 1 appel HTTP | **Forte** (séquentiel) |
| Litige par délais : `held → disputed`, jamais de libération auto (§7) | `DelaisEscrowTest.php:56-201` — motifs `pin_non_saisi`/`delai_depasse`/`remise_non_confirmee`, `pin_hash` inchangé `:85`, 2 notifications `:88-89`, passage sec, borne `--limite`, notification KO `:165-175` | **Forte** |
| Litige : arbitrage admin seul, motif obligatoire, journal (§8, §13.11) | **Aucun test.** Aucune route d’arbitrage dédiée dans `routes/api.php:19-23` (seuls refund/payout/webhooks admin) ; `motif_litige` n’est lu qu’en consultation/délais | **Absent** (Bloquant B3) |
| Webhook signé avant traitement, sans signature rejeté (§11, §13.9) | Signature invalide → 401 `GeniusPayWebhookTest.php:31-35`. **Signature absente GeniusPay non testée** (les absences testées sont internes : `RemiseLivraisonTest.php:154-163`, `RemboursementReversementTest.php:302-311`, `SouhaitMatchInternalTest.php:63-73`) | Faible (statut seul, pas d’assert d’absence d’effet) |
| Webhook rejoué : aucun double effet (§11) | `payment.refunded` déjà réussi non recompté `WebhookFiabiliteTest.php:90-108` ; `payout.completed` rejoué `:132-153` (`WebhookLog::count()=1`). Le rejeu de `GeniusPayWebhookTest.php:42-51` vise une référence `DJASSA-PRO-*` (abonnement), pas une transaction escrow `held` | Forte sur payout/refund, **escrow `payment.completed` rejoué non isolé** |
| Webhooks dans le désordre : jamais de recul (§3) | `WebhookFiabiliteTest.php:155-223` — failed après completed ignoré, completed après failed ignoré + `pin_hash` null `:222` | **Forte** |
| Anti-rejeu horodatage (§11) | `WebhookFiabiliteTest.php:229-257` — vieux timestamp → 401 + 0 log ; **sans timestamp : accepté** (rétro-compat assumée `:241-247`) | Forte sur le rejet ; angle mort documenté (M8) |
| Réconciliation : lecture seule, corrections sûres, critiques jamais corrigées (§11) | `ReconcilierEscrowTest.php:40-181` — dry-run sans effet + `pin_hash` null `:66-68`, held/failed corrigés, divergent critique `:110-124`, montant distant incohérent `:126-148`, idempotence `:169-181` | **Forte** |
| Réconciliation remboursements/reversements inconnus | `ReconcilierEscrowTest.php:183-245` + montant incohérent non confirmé `:150-167` ; mais `test_reversement_en_attente_est_aligne:229-245` n’asserte que le statut (1 assert) | Forte / Faible selon cas |
| GeniusPay indisponible : consultation (§11) | `GeniusPayConsultationTest.php:27-116` — sans chemin configuré/mock → `indisponible` sans requête, 404 → `introuvable`, 500 → `indisponible`, statuts normalisés | **Forte** (HTTP fake) |
| GeniusPay indisponible : checkout/payout/refund en direct | Payout 500 → 503 + statut inconnu conservé `WalletRegistreUniqueTest.php:108-138` ; payout 422 → compensation. **Checkout initiate en échec (500/timeout) : aucun test** (`GeniusPayInitiatePayloadTest` = nominal seul). Refund distant 500/inconnu : aucun test dédié | Partiel (Majeur M1) |
| Escrow indisponible côté admin : 503, jamais 500 (§11, §13.10) | `AdminTransactionsConsultationTest.php:95-118` — liste et détail → 503 avec message exact, via fake qui lève une exception de service | Moyenne — boîte interne du même service, pas une coupure réelle (voir §4) |
| Admin : rôles, isolation propriété, filtres (§5, §13.4) | `AdminTransactionsConsultationTest.php:38-93` (admin voit tout, partie = ses tx, étranger 403, inconnu 404) ; `AdminWebhooksTest.php:29-63` (admin seul, paginé, pas de `payload`) | **Forte** en lecture ; refund admin seul `RemboursementReversementTest.php:290-300` |
| Démarrage sans secrets (§4, §13.1) | `StartupSecretCheckTest.php:40-80` — clé interne courte et secret webhook absent bloquent en prod. **Aucun cas `PIN_PEPPER` absent/<32 en prod** (le pepper n’apparaît qu’en cas passant `:73-80`) | Partiel (Bloquant B4) |
| Contrat/schema (§13 implicite, AGENTS contrats partagés) | `ContractTest.php:58-86` — checkout et ressource transaction contre `models/schemas/*.json` | Faible — validateur maison `:23-56` (voir m3) ; payload webhook tautologique `:81-86` |
| Troc avec/sans soulte (§9) | Aucun test (`troc` : 0 occurrence ; le stub `getOffre` de `FakeInternalApiClient.php:65` n’est appelé par aucun test) | **Absent** |

Critères d’acceptation SPEC §13 : **1** partiel (B4), **2/3** non prouvés par mode (Majeur), **4** prouvé en lecture seulement, **5** non prouvé (B2), **6** partiel (M5), **7** partiel (M4), **8** **non prouvé** (B1), **9** prouvé sauf signature absente explicite, **10** prouvé en consultation admin, **11** non prouvé (B3), **12** prouvé sur 2 scénarios, pas « chaque scénario ».

## 3. Cas limites et concurrence

- **Concurrence réelle : absente.** Grep `lockForUpdate|55P03|lock_timeout|concurren|parall|fork|pcntl|DB::beginTransaction` sur `tests/` : 1 seule occurrence, un commentaire (`WalletRegistreUniqueTest.php:162`). Tous les tests « idempotent » sont **séquentiels dans la même connexion** : libération rejouée `EscrowFinancialFlowTest.php:146-158`, double confirmation remise `RemiseLivraisonTest.php:178-191`, double refund `RemboursementReversementTest.php:124-137`, rejeux webhook rejoignent le même `event_id` après coup. Rien ne prouve le verrou de ligne ni l’unicité sous deux requêtes simultanées (SPEC §11, §13.8).
- **Rejeu webhook** : couvert en séquentiel (voir matrice). Pas de rejeu **concurrent** du même `event_id`, pas de rejeu du `payment.completed` escrow lui-même (seulement payout/refund et le cas abonnement `DJASSA-PRO-*`).
- **PIN brute force** : `PinValidationBruteForceTest.php:50-57` démarre la transaction **déjà** à `PIN_MAX_TENTATIVES` et attend l’exception 423 — les 4 premiers échecs, l’incrément du compteur par essai raté en HTTP, le passage `disputed` motif `pin_verrouille` (0 occurrence du motif), les notifications aux deux parties et le refus de la 6ᵉ tentative (SPEC §13.5) ne sont jamais exercés. La limite IP est en revanche réelle : `:112-132` (2 échecs ≠ 429, 3ᵉ = 429). **Limite par compte** (SPEC §4 « par compte et par IP ») : aucun test. PIN mal formé : un seul cas (`123` → 422, `:41-48`), sans assert d’absence d’incrément (l’assert `pin_attempts=0` existe pour le refus de remise, `RemiseLivraisonTest.php:68`, pas pour le mal formé).
- **Montants extrêmes/arrondis** : la conversion centimes est bien bornée en unitaire (`Unit/GeniusPayConversionTest.php:19-60` : 0, demi-centime supérieur dont le cas binaire 1.005, 999999.99, aller-retour). En revanche tout le flux financier tourne à **20 000 FCFA** (`prix_actuel` assigné 20000 partout où il est fixé) : aucun `dataProvider` sur les frais — pas de commission Pro au minimum 100 FCFA pour petit prix, pas de livraison impaire (répartition moitié/floor SPEC §10.2), pas de prix 0/négatif/`NUMERIC(12,2)` limite au checkout, pas de cas d’arrondi `ceil` de `F` aux bords. `LivraisonCheckoutTest.php:48-55` fige même `part_livraison_vendeur=0` et `part_livreur=null` pour L=2000, et sa ligne 55 est auto-référentielle (`part_vendeur + 2000` recalculé dans le test) ; le scénario à invariant (`EscrowFinancialFlowTest.php:114-144`) pose ses parts à la main dans le fixture `:117-128` au lieu de passer par le checkout livraison.
- **Payloads malformés / fournisseur** : référence manquante → 422 (`GeniusPayWebhookTest.php:37-40`, statut seul) ; montant incohérent → refus sans `held` (`WebhookFiabiliteTest.php:322-345`). Non couverts : signature GeniusPay **absente**, JSON malformé, `event_id` manquant, `amount` en chaîne/négatif, **devise ≠ XOF ou absente** (toujours `XOF` correct dans les fixtures), événement inconnu, réponse GeniusPay de création sans référence/`checkout_url`, fenêtres 429/timeout/connexion refusée côté HTTP (aucune `ConnectionException` simulée ; `Http::fake` ne renvoie que des réponses déclarées 200/404/422/500).
- **Transitions interdites** : cas épars mais réels (remise sur `refunded|failed` → 409 `RemiseLivraisonTest.php:193-207` ; payout avant libération 422 ; refund sur `initiated` 422). Pas de matrice : `released→held`, `refunded→released`, `failed→held` (hors cas webhook `:212-223`), `disputed→released` hors arbitrage, etc. Côté base, `DisputedEscrowStatusTest.php:32-43` prouve seulement le CHECK sur valeur inconnue, pas de garde de transition en contrainte (SPEC §3 « application **et** base »).

## 4. Qualité des fakes

| Fake | Fidélité | Angles morts |
|---|---|---|
| `FakeGeniusPayService.php:11-30` (réconciliation) | Défaut **fail-closed** `indisponible` `:23-29` ; réponses déclarées par `type\|référence`, consultations journalisées | N’imite que `consulterOperation` ; tout autre appel hérité partirait en vrai HTTP. Les statuts distants sont inventés par les tests (« held », « retenu »…) sans fixture de contrat fournisseur |
| `Http::fake` GeniusPay (Initiate/Payout/Refund/Consultation) | Le plus fidèle : assertions sur le **payload réel envoyé** (centimes, devise, référence, `Idempotency-Key`, en-tête secret factice) `GeniusPayInitiatePayloadTest.php:31-36`, `WalletRegistreUniqueTest.php:194-202`, `RemboursementReversementTest.php:65-67` | Corps de réponse minimaux (une référence) ; aucune réponse malformée, aucun timeout, aucun 429 ; en `EscrowParcoursE2ETest.php:34` le mode mock (clé vide) fait que le checkout n’appelle jamais le faux fournisseur — l’échec d’initiation est structurellement invisible à cet E2E |
| `FakeInternalApiClient.php:7-66` (auth/catalogue) | Idempotence par clé rejouée en mémoire `:36-45,51-62` — c’est elle qui rend les asserts de crédits crédibles (`EscrowFinancialFlowTest.php:216-226`) | **Article toujours existant** : `getArticle:19` renvoie l’article demandé quel que soit l’ID, donc article introuvable/vendu/prix changé intestables au checkout. Montants en `float` avec tolérance `+0.005` `:55` — masque les écarts d’arrondi que la SPEC interdit (entiers). `getUser` toujours « Acheteur Test » `:27` sauf exception injectée `:23-25` ; **aucune injection d’échec sur `creditWallet`** : une libération quand auth/wallet est down (état conservé ? retry ? double crédit au rejeu ?) n’a aucun test. La clé d’idempotence n’est pas scopée utilisateur/montant `:37` |
| `FakeTransactionConsultationService.php:13-33` | Permet le 503 sans casser PostgreSQL : `AdminTransactionsConsultationTest.php:95-118` | Le 503 est prouvé à la frontière **interne** du service (exception levée dans le service de consultation), pas sur une vraie indisponibilité (base coupée, timeout réel) — l’endpoint de production peut diverger |
| `FakeBrevoNotificationService.php:11-30` | Compte `pinEmails`/`litiges` sans stocker le PIN (conforme à l’esprit SPEC) | Ne prouve ni le destinataire ni le contenu ; l’E2E contourne par une classe anonyme qui capture le PIN en mémoire (`EscrowParcoursE2ETest.php:40-54`, usage test uniquement, acceptable mais à ne pas reproduire en log) |
| `FakeEventPublisher.php:7-18` | Journalise les événements, permet les asserts « sans PIN » | Toujours `true` : Redis down / publish en échec non simulés ; les asserts `assertStringNotContainsString('pin', …)` (`PinValidationBruteForceTest.php:78`, `GeniusPayWebhookTest.php:67`) sont un proxy faible (le sous-chaîne `pin` peut apparaître légitimement, un PIN réel sous autre forme passerait) |

Point positif transversal : `TestCase.php:20-23` injecte les fakes événements/API interne pour tous les tests Feature, et 4 fichiers posent `Http::preventStrayRequests()` — un appel réseau non déclaré échouerait plutôt que passer en silence.

## 5. Dette de tests

- **Lenteur** : 134 tests en 9-16 s — acceptable, pas de `sleep` (0). Le coût vient de `RefreshDatabase` par test ; les runs varient presque du simple au double sans échec, signe d’amorce plutôt que de flaky.
- **Dépendance d’ordre** : faible. `Random` maîtrisé (IP aléatoire mais clé `RateLimiter::clear` `PinValidationBruteForceTest.php:115-117` ; UUID/`Str::random` partout). L’horodatage de `WebhookFiabiliteTest.php:229-257` a des marges larges (3600 s vs tolérance 300 s). Deux runs complets identiques corroborent.
- **Skipped/TODO** : 0. Mais trois tests n’ont **aucun** `$this->assert*` explicite et reposent sur `expectException` (`PinValidationBruteForceTest.php:50-57,89-110`, `DisputedEscrowStatusTest.php:32-43`) — PHPUnit les compte, ce n’est pas un défaut, mais ils ne vérifient aucun effet de bord.
- **Asserts faibles ciblés** : constante tautologique `DisputedEscrowStatusTest.php:14-17` ; payload webhook tautologique `ContractTest.php:81-86` (valide un tableau construit à la main, l’endpoint n’est jamais appelé — un rejet du vrai format resterait vert) ; `StartupSecretCheckTest.php:68-80` se termine par `expectNotToPerformAssertions()` ; `SouhaitMatchInternalTest.php:48-61` asserte `sent=true` + URL Brevo sans vérifier destinataire résolu ni contenu (titre/URL/article) ; `GeniusPayConsultationTest.php:66-74` n’asserte que l’URL envoyée ; signature invalide et référence manquante en statut seul (`GeniusPayWebhookTest.php:31-40`) sans assert « aucune ligne `WebhookLog`, aucun changement d’état ».
- **Endpoints sans aucun test** (grep = 0 sur `tests/`) alors qu’ils existent dans `routes/api.php` : `GET /transactions/{id}/receipt` `:15` (document financier — risque fuite à risque zéro test), alias historiques `:27-31`, proxy webhook interne `:34`, `GET /internal/escrow/stats` `:38`, `POST /internal/escrow/checkout` `:39`, `GET /internal/escrow/transactions/{id}` `:40`, `POST …/hold` `:41`, `POST …/payout` `:46` (argent !), `POST /internal/escrow/webhooks/log` `:47`. Seuls `release` (cas livreur 403 uniquement, `RemiseLivraisonTest.php:111-123`), `remise-requise/confirmee`, `refund` interne et `souhait-match-email` sont exercés côté interne. Le chemin nominal de `release` interne et de `hold` n’a donc aucune preuve.

## 6. Constats classés

### Bloquant (critère d’acceptation SPEC non prouvable en l’état)

- **B1 — Double libération concurrente non testée** (SPEC §11, §13.8). Aucun test à deux connexions ; seuls des rejeux séquentiels (`EscrowFinancialFlowTest.php:146-158`). Le risque central de la matrice (deux `verify-pin`/webhooks simultanés créditant deux fois) n’a aucune preuve.
- **B2 — Verrouillage PIN après 5 échecs non prouvé** (SPEC §4, §13.5). `PinValidationBruteForceTest.php:50-57` part du compteur déjà au maximum et attend 423 ; ni la séquence 1→5, ni `disputed`/`pin_verrouille`, ni les notifications, ni la 6ᵉ tentative en HTTP ne sont assertés.
- **B3 — Arbitrage de litige non testé (et sans route dédiée)** (SPEC §8, §13.11). Les délais créent `disputed` (`DelaisEscrowTest.php:70-163`) mais aucune décision admin `released|refunded` motivée et journalisée n’est exercée ; `routes/api.php:19-23` n’expose que refund/payout génériques.
- **B4 — Garde `PIN_PEPPER` au démarrage non testée** (SPEC §4, §13.1). `StartupSecretCheckTest.php:40-80` couvre clé interne et secret webhook, jamais un pepper absent ou < 32 caractères en production.

### Majeur

- **M1 — Pannes fournisseur hors consultation** : échec/timeout à l’initiation checkout, refund distant 500→inconnu, réponses malformées, devise incohérente, signature webhook absente — absents (preuves §2-3). Seuls payout-500 (`WalletRegistreUniqueTest.php:108-138`) et consultation 404/500 (`GeniusPayConsultationTest.php:76-95`) couvrent l’indisponibilité.
- **M2 — Endpoints internes/argent sans preuve** : `receipt`, `stats`, `checkout`, `hold`, `getTransaction`, `payout` interne, `webhooks/log`, alias — 0 test (routes citées §5). Le happy-path de `release` interne n’est pas non plus couvert.
- **M3 — Fake interne trop permissif** : article toujours trouvé, montants `float` tolérés, aucun échec `creditWallet` injectable (`FakeInternalApiClient.php:19,33-63`). Les chemins « auth/catalogue down au checkout/libération » sont intestables avec ce fake.
- **M4 — Matrice de transitions interdites incomplète** (§13.7) : cas épars, pas de garde base de transition prouvée (`DisputedEscrowStatusTest.php:19-43`).
- **M5 — PIN : limites et fuites partielles** : limite par compte absente ; compteur HTTP non asserté essai par essai ; fuites prouvées seulement en messages d’erreur/événements/admin, jamais dans les **logs** ni dans la réponse de libération vue par l’autre partie (`PinValidationBruteForceTest.php:59-67`).
- **M6 — Bornes financières non prouvées** : tout à 20 000 FCFA ; pas de minimum commission Pro, pas de livraison impaire, pas de prix extrêmes au checkout. La répartition livraison figée par `LivraisonCheckoutTest.php:48-55` diverge du partage moitié-moitié de la SPEC §10.2 — à trancher métier, les tests actuels ne peuvent pas le détecter.
- **M7 — Mode de remise non distingué** (§2, §13.2-3) : aucun test acheteur-en-livreur / vendeur-en-main-propre ; le test E2E et celui de livraison font valider le vendeur et documentent l’écart FR-57 (`LivraisonCheckoutTest.php:108-110`) au lieu de le verrouiller.
- **M8 — Fenêtre timestamp webhook** : payload **sans horodatage accepté** (`WebhookFiabiliteTest.php:241-247`) — la protection anti-rejeu dépend alors uniquement de l’unicité `event_id`.
- **M9 — Étranger/auth sur les écritures** : l’étranger 403/404 n’est prouvé qu’en lecture admin (`AdminTransactionsConsultationTest.php:82-93`) ; `verify-pin` par un tiers (et non-incrément de ses tentatives), checkout sans `X-User-Id`, article inexistant : 0 test.

### Mineur

- **m1** Asserts faibles listés §5 (constante, payload tautologique, `expectNotToPerformAssertions`, statut seul sur signature/référence, e-mail de matching sans destinataire/contenu).
- **m2** Rejeu `payment.completed` escrow non isolé : le rejeu de `GeniusPayWebhookTest.php:42-51` couvre `DJASSA-PRO-*`, pas un `held`. Idem `test_reversement_en_attente_est_aligne` (`ReconcilierEscrowTest.php:229-245`) à assert unique.
- **m3** `ContractTest.php:23-56` : validateur maison ignorant `additionalProperties`, formats et bornes, `default => ok` sur type inconnu `:33` — un champ excédentaire ou hors bornes resterait vert.
- **m4** Signature interne **invalide** (vs absente) jamais testée ; seule l’absence l’est (remise/refund/souhait).
- **m5** `EscrowParcoursE2ETest.php:119` asserte le crédit via le fake (`20000.0` en float) sans contre-épreuve du solde final ni de la commission/livreur sur ce parcours — couvert ailleurs (`EscrowFinancialFlowTest.php:114-144`), à ne pas lire comme preuve E2E complète de distribution.

### Conforme vérifié (preuves fraîches à l’appui)

- **C1** Suite complète verte deux fois : 134 tests / 611 assertions, exit 0 (§1), base de test isolée (`phpunit.xml:13`, `tests/bootstrap.php:6-10`), `Http::preventStrayRequests()` dans les fichiers HTTP.
- **C2** Parcours nominal complet de bout en bout avec garde de remise : `EscrowParcoursE2ETest.php:57-122` (montants JSON+base, 409 avant remise `:100-104`, `held` sans PIN publié `:91-93`, libération `:110-121`).
- **C3** Invariant d’argent et non-double-déduction des frais : `EscrowFinancialFlowTest.php:114-144,101-112` ; `RemboursementReversementTest.php:139-182`.
- **C4** Idempotence séquentielle payout/refund/webhook et compensation wallet unique : `WalletRegistreUniqueTest.php:42-158` (comptes d’appels HTTP assertés), `RemboursementReversementTest.php:124-137,254-271`, `WebhookFiabiliteTest.php:44-153`.
- **C5** Délais → litige sans libération automatique, PIN intact, notifications, idempotence du second passage : `DelaisEscrowTest.php:56-201`.
- **C6** Réconciliation conservatrice (dry-run, critique jamais corrigé, montants incohérents bloqués) : `ReconcilierEscrowTest.php:59-181`.
- **C7** Isolation admin/lecture et 503-sans-500 en consultation : `AdminTransactionsConsultationTest.php:38-130` ; admin seul sur webhooks : `AdminWebhooksTest.php:29-63` ; refund admin-only et interne signé : `RemboursementReversementTest.php:290-327`.
- **C8** Conversions/payloads en centimes au contrat près : `Unit/GeniusPayConversionTest.php:19-60`, `GeniusPayInitiatePayloadTest.php:31-36`, `WalletRegistreUniqueTest.php:194-208`.
- **C9** Moteur PIN (pepper) et limite IP en service : `PinValidationBruteForceTest.php:81-132` ; hash absent des réponses admin : `AdminTransactionsConsultationTest.php:120-130`.

## 7. Correctifs recommandés (non appliqués)

Ordre proposé, chaque item = tests d’abord (rouge prouvé), puis correction si le test révèle un défaut :

1. **P0 — Concurrence 2 connexions** (B1) : transaction `held`, deux exécutions parallèles de `verify-pin` (processus séparés ou 2ᵉ connexion vérifiant le verrou + `lock_timeout`/55P03), répétées (≥ 20 itérations) : exactement 1 événement `escrow.released`, crédits = parts une seule fois, second appel en 409/423. Même schéma pour deux webhooks `payment.completed` simultanés (même `event_id`).
2. **P0 — PIN 5 échecs en HTTP** (B2) : boucle 5 PIN faux via l’endpoint, assert compteur 1→5, 5ᵉ → `disputed` motif `pin_verrouille` + 2 notifications + événement, 6ᵉ (même bon PIN) refusée ; limite par compte testée après la limite IP.
3. **P0 — Arbitrage litige** (B3) : décider la route (ou verrouiller refund/payout sur `disputed` comme chemin d’arbitrage), puis tests : non-admin 403, motif absent 422, `released`/`refunded` + journal d’audit, décision sur statut non-disputed refusée.
4. **P0 — Garde pepper au démarrage** (B4) : cas prod pepper absent et 31 caractères → exception ; 32 → passe (paramétrer avec les deux secrets déjà couverts dans `StartupSecretCheckTest.php:40-66`).
5. **P1 — Modes de remise** (M7) : matrice `livreur` (acheteur seul) / `main_propre` (vendeur seul) / tiers / livreur 403 sur `verify-pin`, en HTTP, avec non-incrément des tentatives pour les tiers.
6. **P1 — Pannes fournisseur** (M1) : `Http::fake` 500, timeout (`ConnectionException`), JSON malformé, réponse sans référence sur initiate/refund/payout/consult ; webhook : signature absente, devise ≠ XOF, `amount` chaîne/négatif, `event_id` absent, JSON invalide → assert systématique « 0 `WebhookLog` ou motif explicite + état inchangé ».
7. **P1 — Endpoints internes/recu** (M2) : pour chaque route de `routes/api.php:15,27-49`, signature absente/invalide/valide + rôle ; `receipt` : mêmes contrôles de propriété que `show` + absence de `pin_hash`.
8. **P1 — Fakes durcis** (M3) : `FakeInternalApiClient` configurable (article introuvable, échec `creditWallet`/`debitWallet` injectable, montants en centimes entiers), avec un test « wallet auth down à la libération » (état conservé, rejeu sans double crédit).
9. **P2 — Bornes financières en dataProviders** (M6) : prix 1/99/100/101/999999999, commission Pro sous le minimum 100, livraison impaire (999/1001) avec répartition SPEC tranchée, invariant asserté sur chaque ligne ; arbitrage métier préalable sur la divergence `LivraisonCheckoutTest.php:48-55`.
10. **P2 — Nettoyage asserts** (m1-m4) : supprimer ou renforcer les tests tautologiques (`ContractTest.php:81-86` → appeler l’endpoint avec le payload du schéma et asserter l’effet ; `DisputedEscrowStatusTest.php:14-17` → fusionner dans le test de contrainte), asserts d’absence d’effet sur signature/référence, destinataire+contenu de l’e-mail de matching, signature interne invalide, rejeu `payment.completed` escrow isolé.

## 8. Limites de cet audit

- Lecture des tests + exécution seulement : le code de production n’a été lu que pour les routes (`routes/api.php`) ; aucun verdict « le code est faux » n’est prononcé — les constats Bloquant/Majeur portent sur l’**absence de preuve** au regard de la SPEC.
- La concurrence réelle n’a pas été exercée (mission lecture seule sur le code, exécution de la suite existante uniquement).
- L’arbre contenait déjà des modifications non commitées dans `tests/` au moment de l’audit (relevées par `git status`) ; aucune n’est imputable à cette mission, et aucun commit n’a été fait.
