# Remédiation sécurité round 2 — 2026-12-05 (Semgrep DDL catalogue + vulns npm)

Entrées : rapport R1 `audits/diagnostic/cybersecurite-fix-2026-12-05.md`, rapport testeur
`audits/diagnostic/testeur-fix-2026-12-05.md` §4.2 (run-all désormais exit 1 honnête :
2 findings Semgrep bloquants + vulns npm web/mobile).
Glossaire cherché avant (« semgrep DDL catalogue npm audit vulnérabilités », domaine securite) :
aucun résultat. Aucun commit/push, aucun secret réel (noms de paquets/patterns seulement).

## 1. Semgrep « DDL constant » catalogue — FAUX POSITIF, règle précisée

**Reproduction (avant)** : `semgrep scan --config security/semgrep/djassa-rules.yml --error` sur le
dépôt → exactement 2 findings, règle `djassa-raw-sql-avec-entree-utilisateur` :

- `services/catalog-boutique-service/database/migrations/2026_12_05_000001_add_integrity_checks_to_articles_souhaits_publicites.php:20`
- même fichier `:29`

**Cause racine** : la règle matche `DB::statement($INPUT)` avec
`metavariable-regex: .* (request|input|query|post|get) .*` — sans bornes de mots.
Les lignes 20 et 29 contiennent `budget_max` / `souhaits_budget_max_check` : la sous-chaîne
« **get** » de « bud**get** » déclenche le motif. Les 6 autres `DB::statement` du fichier
(lignes 19, 21, 22, 27, 28, 30) ne sont pas matchés pour la même raison.

**Décision : faux positif.** Les 8 DDL sont des constantes statiques en migration
(additif documenté en tête de fichier, lignes 6-13 : CHECK `prix_flash >= 0`,
`budget_max >= 0`, fenêtres `publicites`, borne `ordre >= 0`), aucune entrée utilisateur,
aucune interpolation. Correction du **code catalogue : aucune** (migration inchangée au diff).

**Correctif (ciblé, règle non désactivée)** : `security/semgrep/djassa-rules.yml` —
le `metavariable-regex` devient
`(?i)(\$(request|input|query|post|get)\b|::(request|input|post|get)\s*\(|\b(request|input)\s*\()`
(accès requête réels : `$request`, `::input(`, `request(`…), avec commentaire de justification
dans la règle (faux positif `budget`/`get`, 2026-12-05). Aucun `nosemgrep` nécessaire.

**Preuves (après)** :
- Test synthétique hors dépôt : `DB::statement('... budget_max ...')` → aucun hit ;
  `DB::statement($request->input('q'))` → toujours détecté (règle restée active).
  Limite inchangée : une variable intermédiaire (`$q = request('q')` puis concaténation) n'est pas couverte.
- Scan complet : `semgrep scan --config security/semgrep/djassa-rules.yml --exclude vendor
  --exclude node_modules --error .` → **0 findings, exit 0** (3 règles, 2428 fichiers).
- Tests catalogue concernés : `PubliciteTest|MatchingSouhaitsTest` → **OK (10 tests, 81 assertions)**
  (migration inchangée ; vérification de non-régression).

## 2. Vulnérabilités npm — tableau avant/après

`npm audit fix` **sans `--force`** appliqué dans les deux dossiers (lockfiles régénérés ;
`package.json` intacts — seuls `package-lock.json` web/mobile sont modifiés au `git status`).

| Dossier | Avant (total) | Après (total) | Corrigés sans breaking |
|---|---|---|---|
| `frontend/web` | 4 — 1 critical, 2 high, 1 moderate | **2 — 1 high, 1 moderate** | `cross-spawn` critical (×2 web, ×3 mobile dans `changed` : 2 packages web), `dompurify` high (web) |
| `frontend/mobile` | 6 — 1 critical, 4 moderate, 1 low | **3 — 3 moderate** | `cross-spawn` critical, `terser` moderate, `node-forge` low (mobile : 3 packages changés) |

**Résiduels différés (fix = changement majeur, NON appliqués ce round)** :

- **Web — `react-router-dom` (direct, installé ≤7.17.0) / `react-router` (transitif)** :
  high (open redirect via backslash ; constructor injection SSR hydration) + moderate.
  Cible npm : `react-router-dom@7.18.7`, `isSemVerMajor: true`. Risque : upgrade routeur à
  traiter en lot frontend dédié avec tests de navigation ; l'avis SSR s'applique-t-il à notre
  SPA Vite ? À évaluer dans ce lot (non tranché ici).
- **Mobile — `expo` (direct, 53.x canary) / `@expo/fingerprint` / `minimatch` (transitifs)** :
  3 moderate (DoS globparts / `minimatch.escape()`). Cible npm : `expo@52.0.49`,
  `isSemVerMajor: true` = **downgrade** SDK majeur. Risque : régression runtime mobile ;
  lot mobile dédié requis, pas un simple `audit fix`.

**Vérifications web** : `npm run lint` exit 0 (warnings préexistants seulement),
`npm run build` exit 0, `npm run smoke` **SMOKE OK** (routes SPA 200). Mobile : audit seul
(aucun build/test mobile requis ce round).

## 3. Script d'audit bloquant + boucle complète

État avant : `set -euo pipefail` (`run-security-audit.sh:4`) et Semgrep `--error` **sans**
`|| true` (`:31-32`) → Semgrep bloquant déjà effectif (d'où le FAIL honnête du testeur).
Les `|| true` subsistaient sur composer (`:17`) et npm (`:25`).

Changement appliqué (finding catalogue résolu, condition de la mission remplie) :
étape JS rendue bloquante — chaque `npm audit --omit=dev` alimente `npm_failed`,
les deux dossiers sont audités, puis le script sort en **exit 1 en fin de run** si un audit
a échoué (après Semgrep/lint/build, pour ne pas masquer leurs résultats).
Composer laissé en `|| true` et documenté : l'audit complet du run rapporte
**32 advisories / 4 packages** (×5 services ; échantillon escrow : `laravel/framework` ×27
dont 3 high, `symfony/http-kernel|mailer|routing` ×5) — correction = mise à jour framework
en lot backend dédié ; rendre ce step bloquant maintenant mettrait le script en rouge
permanent sur un résiduel hors périmètre round 2.

**Run complet de contrôle** — `./security/scripts/run-security-audit.sh` :
exit **1**, uniquement à cause du drapeau npm final (« Audit JS en échec : vulnérabilités
restantes » = résiduels breaking ci-dessus). Étapes atteintes et vertes dans le même run :
Semgrep **0 findings**, lint PHP **OK**, build frontend **OK** (composer audit informatif §3).
Cible de boucle atteinte : plus aucun finding Semgrep DDL, plus aucune vuln npm corrigeable
sans breaking ; le seul blocage restant est le résiduel breaking explicitement documenté ci-dessus.

**Boucle 2 (résiduel dans le périmètre)** : re-scan Semgrep vert, re-audit npm après fix
(compatible tableau §2), `git status` limité aux 4 fichiers attendus
(`djassa-rules.yml`, `run-security-audit.sh`, 2 lockfiles ; migration catalogue et
`package.json` intacts). Aucun autre résiduel corrigeable sans sortir du périmètre.

## Preuves (commandes → résultats)

| Commande | Résultat |
|---|---|
| semgrep direct avant (fichier migration) | 2 hits `djassa-raw-sql...` lignes 20, 29 |
| semgrep scan complet avant | 2 results (repo entier, vendor/node_modules exclus) |
| semgrep synthétique après correctif règle | hit sur `$request->input()` seul ; `budget_max` constant non matché |
| semgrep scan complet après | `Ran 3 rules … 0 findings`, exit 0 |
| phpunit catalogue (`PubliciteTest\|MatchingSouhaitsTest`) | OK (10 tests, 81 assertions) |
| `npm audit --json` avant | web 4 (1C/2H/1M), mobile 6 (1C/4M/1L) |
| `npm audit fix` (sans `--force`) | web `changed 2 packages` ; mobile `changed 3 packages` |
| `npm audit --json` après | web 2 (1H/1M react-router), mobile 3 (3M chaîne expo/minimatch) |
| web `lint` / `build` / `smoke` | exit 0 / exit 0 / SMOKE OK |
| `./security/scripts/run-security-audit.sh` | exit 1 (npm résiduel documenté) ; Semgrep 0, PHP OK, build OK dans le même run |

## Non vérifié

- Applicabilité réelle des advisories react-router SSR à la SPA Vite (lot frontend dédié).
- Runtime mobile (aucun build/test mobile exécuté ce round) et comportement des corrections
  `cross-spawn`/`dompurify`/`terser`/`node-forge` au-delà du build/smoke web.
- Détail des 32 advisories composer au-delà de l'échantillon escrow (comptages par package/sévérité seulement).
- Effet du script bloquant dans `test/run-all.sh` complet (étape sécurité) : sera FAIL tant
  que les résiduels breaking npm web/mobile ne sont pas traités par leurs lots dédiés — comportement voulu et documenté ici.
