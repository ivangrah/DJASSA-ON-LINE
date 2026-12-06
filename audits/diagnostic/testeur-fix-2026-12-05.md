# Boucle de remédiation round 1 — diagnostic tests (2026-12-05)

> Périmètre de correction respecté : `test/run-all.sh`, `audits/vegapunk-arcane/tests/test_vegapunk_arcane.py` (+ son README). Aucun service, aucun `phpunit.xml` touché par ce lot (isolation DB traitée en parallèle par le dba — vérifiée en lecture seule, §5). Aucun commit/push, aucun secret introduit.
> Glossaire : recherche préalable `run-all faux vert propagation échec` (docs) → aucun résultat.
> Méthode : 2 boucles de correction/re-vérification (corrections → preuves → résiduel corrigeable dans le périmètre → durcissements → re-preuves), plafonnées à 3.

## 1. P0 faux vert — `test/run-all.sh` réécrit (avant/après)

**Avant** (36 lignes) : chaque suite en `|| echo "ÉCHEC: …"`, aucune accumulation, script terminé par un `log` → **exit 0 systématique**, même avec des suites rouges. Le dernier bloc ne pouvait pas échouer.

**Après** : accumulateur par étape (`run_step`) conservant le même ordre (auth → catalogue → escrow → chat → troc → lint web → build web → **smoke web ajouté** → sécurité) :

- chaque étape journalise sa sortie, extrait ses compteurs PHPUnit (`OK (N tests, M assertions)` / `Tests: … Errors/Failures: …`) et alimente un récapitulatif `PASS|FAIL <étape> — compteurs` ;
- **exit 1 si au moins une étape échoue**, 0 seulement si tout passe ;
- garde-fous boucle 2 : refus du « succès creux » si aucune étape n'a tourné ; smoke web **non lancé sur un dist périmé** si le build a échoué (étape marquée FAIL explicite) ; `RUN_ALL_SUITES=""` = aucune suite (au lieu du défaut complet) ;
- filtres bornés documentés en tête de script : `RUN_ALL_SUITES`, `RUN_ALL_FRONTEND=0`, `RUN_ALL_SECURITY=0` ; sonde de propagation `RUN_ALL_SIMULATE_FAILURE=<étape>` (échec simulé exit 42, sans casser de test réel) ;
- `TEST_DB_PASSWORD` paramétré (défaut historique conservé à valeur inchangée — résiduel §5).

### Preuves (sorties exactes, codes de sortie)

**Preuve négative** — `RUN_ALL_SUITES="troc-engine-service" RUN_ALL_FRONTEND=0 RUN_ALL_SECURITY=0 RUN_ALL_SIMULATE_FAILURE=troc-engine-service ./test/run-all.sh` :

```
FAIL troc-engine-service (exit 42)
Terminé avec échecs : 1 étape(s) en échec : troc-engine-service
NEGATIVE_EXIT:1
```

**Preuve réelle bornée** — `RUN_ALL_SUITES="notification-chat-service troc-engine-service" RUN_ALL_FRONTEND=0 RUN_ALL_SECURITY=0 ./test/run-all.sh` (avant chaque run, `printenv DB_DATABASE` dans les conteneurs avec override forcé : `djassa_troc_test`, `djassa_chat_test` vérifiés) :

```
PASS notification-chat-service — OK (20 tests, 58 assertions)
PASS troc-engine-service — OK (9 tests, 21 assertions)
Terminé : tout passe.
REAL_EXIT:0
```

**Run complet n°1** — `./test/run-all.sh` (les 5 suites + lint/build/smoke web + sécurité) :

```
PASS auth-subscription-service — OK (100 tests, 389 assertions)
PASS catalog-boutique-service — OK (24 tests, 120 assertions)
FAIL escrow-payment-service (exit 2) — Tests: 125, Assertions: 577, Errors: 1.
PASS notification-chat-service — OK (20 tests, 58 assertions)
PASS troc-engine-service — OK (9 tests, 21 assertions)
PASS frontend-web lint
PASS frontend-web build
PASS frontend-web smoke
FAIL sécurité (exit 1)
Terminé avec échecs : 2 étape(s) en échec : escrow-payment-service sécurité
FULL_EXIT:1
```

L'ancien script aurait affiché les mêmes lignes « ÉCHEC »… puis sorti en **0**. Le nouveau sort en **1** : le faux vert est supprimé, les deux échecs réels sont désormais visibles (analyse §4).

**Re-vérifications boucle 2** (après durcissements) :

```
# RUN_ALL_SUITES="" RUN_ALL_FRONTEND=0 RUN_ALL_SECURITY=0 → EMPTY_EXIT:1 (aucune étape, garde-fou)
# sonde d'échec troc rejouée → NEG_EXIT:1 ; troc réel rejoué → REAL_EXIT:0 (9 tests, 21 assertions)
# RUN_ALL_SUITES="" RUN_ALL_SECURITY=0 (frontend seul, branche build→smoke) →
PASS frontend-web lint / PASS frontend-web build / PASS frontend-web smoke — FRONT_EXIT:0
```

## 2. Harnais agence virtuelle — aligné sur la décision utilisateur

Avant : 2 FAIL permanents sur la copie projet absente (`241 PASS / 2 FAIL, exit 1` au diagnostic). Après (décision « l'agence appartient à OpenCode, pas au projet ») : l'autorité est le **template global** `~/.config/opencode/agence-virtuelle/` ; la copie projet est un runtime régénéré, **absente-ou-présente tolérée** (jamais FAIL sur ce seul fait). Quatre contrôles remplacent les deux anciens (+2 nets) :

```
[PASS] non-régression — agence virtuelle globale server.js existe (template OpenCode)
[PASS] non-régression — agence virtuelle globale public/ existe (template OpenCode)
[PASS] non-régression — copie projet agence server.js tolérée absente-ou-présente — absente (état normal, template global fait foi)
[PASS] non-régression — copie projet agence public/ tolérée absente-ou-présente — absente (état normal, template global fait foi)
```

README du harnais mis à jour dans le même sens. **Re-run final : 245 PASS / 0 FAIL / 0 EN ATTENTE, exit 0** (`--phase all`).

## 3. Smoke frontend branché au run-all

Faisable proprement, donc fait ce round : étape `frontend-web smoke` (`npm run smoke`, `scripts/smoke.mjs` existant : dist présent, routes du SPA via `vite preview`, garde-fous charte) après lint+build, dans le même accumulateur, avec garde build-vert (§1). Preuves : PASS au run complet n°1 et au run frontend seul boucle 2. Mobile : toujours aucun test (aucun script de test dans `frontend/mobile/package.json`) — lot suivant.

## 4. Résiduels révélés par les preuves (hors périmètre de ce lot)

1. **Escrow — échec d'abord, vert ensuite (correction parallèle)** : au run complet n°1, `StartupSecretCheckTest::test_le_controle_de_demarrage_passe_en_production_avec_des_secrets_suffisants` en erreur (`PIN_PEPPER` exigé ≥ 32 caractères en production, `AppServiceProvider.php:75`) car le test ne fixait pas `services.security.pin_pepper`. Le test isolé passait (pollution d'ordre/contexte de suite complète). **Pendant la boucle**, le test a été corrigé par le lot responsable (il fixe désormais le pepper, `str_repeat('c', 32)`) : re-run escrow via le nouveau `run-all.sh` → `OK (125 tests, 577 assertions)`, exit 0 ; puis un second passage complet des 5 suites (run sécurité isolé, §4.2) confirme les 5 services verts. Résiduel clos par le propriétaire, vérifié ici.
2. **Sécurité — FAIL persistant (exit 1)** : l'audit de sécurité échoue sur (a) **2 findings semgrep bloquants** `djassa-raw-sql-avec-entree-utilisateur` dans `services/catalog-boutique-service/database/migrations/2026_12_05_000001_add_integrity_checks_to_articles_souhaits_publicites.php:20,29` (`DB::statement` DDL en constantes, sans entrée utilisateur — faux positif probable de la règle, ou exception à documenter) ; (b) des vulnérabilités `npm audit` (web : 4 dont 1 critique ; mobile : 6 dont 1 critique) comptées par le script d'audit. Propriétaires : catalogue (règle/exception semgrep) et frontend (dépendances). Le nouveau `run-all.sh` les rend visibles au lieu de les masquer ; **le run-all complet reste donc en exit 1 tant que la sécurité n'est pas traitée** — c'est le comportement voulu.
3. **`TEST_DB_PASSWORD`** : la valeur de dev historique reste codée par défaut dans `run-all.sh` (paramétrable via l'env, inchangée pour ne pas casser les runs du chef). À substituer par un secret hors dépôt (env de CI) dans un lot dédié.

## 5. Isolation DB (dba, parallèle) — vérification lecture seule

État relevé après livraison du dba : chat et troc ont désormais `force="true"` sur `DB_DATABASE` (`*_test`) dans leur `phpunit.xml` **et** le forçage dans leur `bootstrap.php` — alignés auth/escrow. Catalogue : `force="true"` + `<server>` déjà présents, bootstrap toujours sans forçage (partiel, risque couvert par phpunit). Tous les runs de ce lot sont passés par `docker compose exec` avec `-e DB_DATABASE=<…_test>` explicite (vérifié par `printenv` avant run) : **aucune suite n'a tourné contre une base dev**.

## 6. Tests à écrire en lots suivants (priorisés, non implémentés ce round)

| Priorité | Lot | Angle mort visé |
|---|---|---|
| P1 | E2E réel front(web/mobile) ↔ gateway ↔ services (Playwright, `test/e2e` n'est qu'un README) | Aucun parcours bout-en-bout exercé ; adaptations de rôle/plan et parcours d'achat non prouvés |
| P1 | Tests gateway (nginx `auth_request`, injection `X-User-Id`/`X-User-Role`, refus des headers client) | Point d'entrée unique sans aucun test |
| P1 | Contrats d'API catalogue/chat/troc (+ auth) sur le modèle du `ContractTest` escrow (3 méthodes) | Schémas `models/schemas` non validés pour 4 services |
| P1 | Concurrence PostgreSQL à 2 connexions hors auth (escrow double libération/payout, catalogue, troc) sur le modèle `LivraisonAttributionSuspensionTest` (55P03) | Protections de concurrence du cœur financier non prouvées |
| P1 | Traitement sécurité : faux positif semgrep DDL catalogue (règle ou exception tracée) + vulnérabilités npm web/mobile | `run-all.sh` complet reste exit 1 |
| P2 | Tests frontend web (composants/utils) et mobile (aucun script de test) ; a11y automatisée (axe) | Couche UI sans filet autre que le smoke |
| P2 | Perf/charge k6 sur les seuils déjà proposés dans `test/performance/README` | Aucune mesure, seuils non instrumentés |
| P2 | `tests/Unit` auth/catalogue/chat/troc (logique pure : conversions, transitions) | Tout passe par Feature+base de test |

## 7. Bilan des boucles

- **Boucle 1** : accumulateur + smoke + filtres/sonde (§1), harnais agence (§2) → harnais **245/0 exit 0**, négatif **exit 1**, borné réel **exit 0**, run complet **exit 1** (escrow puis sécurité, §4).
- **Boucle 2** : escrow re-vérifié vert après correction parallèle (125/577, exit 0) ; durcissements garde-fous (aucune étape, smoke sans build vert, `RUN_ALL_SUITES=""`) re-prouvés ; frontend seul vert ; harnais final **245/0 exit 0**.
- **Résiduel corrigeable dans le périmètre : aucun.** Restent hors périmètre : sécurité (§4.2), mot de passe par défaut du script (§4.3), et les lots de tests §6.
