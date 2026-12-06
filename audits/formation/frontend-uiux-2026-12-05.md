# Formation frontend-uiux — 2026-12-05

Agent FRONTEND & DESIGN UI/UX Djassa Online. Sources consultées en ligne le 2026-12-05 (documentation officielle d’abord), erreurs des lots 5 précédents transformées en règles, installations bornées effectuées, propositions en attente d’arbitrage du chef. Aucune dépendance installée, aucun commit.

## 1. Sources

| Sujet | URL |
|---|---|
| React 19 (stable 05/12/2024) : Actions, `useActionState`, `useOptimistic`, `useFormStatus`, `use()`, `ref` en prop, métadonnées, preload | https://react.dev/blog/2024/12/05/react-19 |
| React 19 Upgrade Guide (breaking changes, `forwardRef` déprécié) | https://react.dev/blog/2024/04/25/react-19-upgrade-guide |
| WCAG 2.2 — SC 2.5.8 Target Size (Minimum), AA = 24px, exceptions et renvoi à 2.5.5 (44px, AAA) | https://www.w3.org/WAI/WCAG22/Understanding/target-size-minimum.html |
| WCAG 2.2 — nouveaux critères AA (2.4.11 Focus Not Obscured, 2.5.7, 2.5.8, 3.3.8…) | https://www.w3.org/WAI/standards-guidelines/wcag |
| Core Web Vitals (LCP ≤2,5s, INP ≤200ms, CLS ≤0,1, p75 ; INP remplace FID en mars 2024 ; TBT proxy labo) | https://web.dev/articles/vitals |
| Seuils officiels LCP/INP/CLS au p75 | https://web.dev/articles/defining-core-web-vitals-thresholds |
| Throttling Lighthouse mobile (4× CPU simulé, réseau lent de type Fast 3G ≈ 1,6 Mbit/s / 150 ms RTT) | https://github.com/GoogleChrome/lighthouse/blob/main/docs/throttling.md |
| Vite — Performance (barrel files à éviter, imports explicites avec extension, `server.warmup`, imports dynamiques des grosses dépendances) | https://vite.dev/guide/performance.html |
| Vitest — Getting Started (Vite ≥6.4, Node ≥22.12 ; lit `vite.config`) | https://vitest.dev/guide/ |
| Playwright — Installation (binaires navigateurs, `webServer`, émulation mobile native) | https://playwright.dev/docs/intro |
| OpenCode — Skills (`.opencode/skills/<id>/SKILL.md`, frontmatter `name`/`description`, découverte et précédence) | https://opencode.ai/docs/skills/ |

Constats dépôt (vérifiés en local) : React `^19.3.1`, Vite `^8.3.6`, Node `v22.21.1`, `oxlint` seul outil qualité + `scripts/smoke.mjs` ajouté au Lot 5 (Node stdlib + `vite preview`, 16 PASS). Ni Vitest ni Playwright dans `frontend/web/package.json` ; `test/e2e/` ne contient qu’un README de cadrage.

## 2. Découvertes applicables au dépôt

- **React 19 déjà en place** : `ref` en prop pour les nouveaux composants (`forwardRef` déprécié), `useOptimistic`/`useActionState` pour favoris/panier avec rollback (règle n°9 du référentiel projet), `use()` uniquement sur promesses mises en cache par Suspense — React avertit explicitement contre les promesses créées dans le rendu. RSC/Server Actions : inapplicables dans cette SPA Vite sans framework, non proposés.
- **WCAG 2.2** : le minimum AA (2.5.8) est de 24px ; la charte Djassa (44px) correspond au niveau AAA 2.5.5 et à la recommandation W3C de viser plus grand pour les contrôles importants — ne jamais « optimiser » les cibles à 24px. Nouveauté fréquemment oubliée : 2.4.11 (AA) impose un focus clavier **non masqué** — pertinent chez nous avec headers sticky et bottom-bar mobile. Contraste texte normal ≥4,5:1 (1.4.3) inchangé.
- **Performance terrain** : seuils au p75 réel (CrUX/RUM), jamais au desktop non throttlé. En labo bas de gamme : Lighthouse mobile = 4× CPU simulé + réseau lent (~1,6 Mbit/s, 150ms RTT) ; INP ne se mesure pas en labo (pas d’interaction) — le TBT sert de proxy. Attention : PageSpeed Insights a réduit son throttling CPU simulé (4×→1,2×, déc. 2024), ses scores ne sont donc pas comparables au labo local 4×.
- **Vite** : les barrel files forcés le transform de tous leurs fichiers à l’import — le dépôt importe déjà en direct ; les imports sans extension paient jusqu’à 6 vérifications filesystem en résolution (gain réel mais faible, voir proposition P5). Les chunks lourds sont déjà isolés (`manualChunks` + `React.lazy`).
- **Tests** : Vitest réutilise `vite.config` ; jsdom ne calcule **aucun layout** (rects à 0) — les tests de cibles 44px y sont impossibles, seuls Playwright (navigateur réel, émulation mobile) ou les greps statiques peuvent les prouver.

## 3. Erreurs des lots précédents → règles préventives ajoutées

1. **Audit par échantillon au lieu de grep exhaustif.** Le premier passage Lot 5 n’avait audité que feed/auth : il a laissé 26 `backdrop-blur` dans 15 fichiers, 475 textes <12px et 134 icônes <16px dans le reste de `src`. → Règle : greps de contrôle à compteurs sur **tout** `src` avant chaque livraison (section ajoutée à l’agent + skill `formation-frontend` §1).
2. **Greps naïfs qui sous-comptent.** `text-[8.5px]`/`9.5px` (décimales), `0.625rem`, `fontSize` inline des charts, icônes dimensionnées par classes (`h-3.5`), boutons sans classe de padding : tous ont échappé aux premiers patterns. → Règle : patterns larges par construction (px décimaux + rem + inline + classes), jamais l’inverse.
3. **Cibles jugées à l’icône seule.** Une icône 20px en `p-0.5` fait une cible de 24px ; les conteneurs contraints (chip, ligne profil, header) invitaient à « ne pas toucher ». → Règle : estimer la boîte (icône + paddings) et porter à 44px avec marges négatives compensées (`-my-3.5 -mr-5` sur les chips Feed, `-my-1.5` en ligne profil). Corollaire vécu : supprimer un élément JSX peut laisser un conditionnel vide (`{dark && ()}` dans `pro/ui.jsx`, lint EXIT 1 un passage) → lint+build après chaque suppression groupée.

## 4. Installations effectuées (bornées, ce périmètre uniquement)

- `.opencode/agents/frontend-uiux.md` : section finale **`## Apprentissages (formation 2026-12-05)`** ajoutée (13 règles issues des lectures et des erreurs ci-dessus).
- `.opencode/skills/formation-frontend/SKILL.md` : **créé** — skill autonome « Checklist pré-livraison frontend Djassa » (frontmatter `name`/`description` conforme à la doc OpenCode : ID dérivé du chemin `formation-frontend`, découverte automatique depuis `.opencode/skills`). Contenu : greps à 0, technique marges négatives pour cibles 44px en conteneur contraint, motion/perf/React 19, séquence lint→build→smoke.
- Le présent rapport : `audits/formation/frontend-uiux-2026-12-05.md`.

Aucune dépendance npm, aucun plugin, aucune modification des autres agents ni de la config globale OpenCode.

## 5. Propositions (non installées — arbitrage du chef)

### P1. Vitest + Testing Library — tests composants
- **Bénéfice** : tests réels des comportements (piège de focus des modales, états vides/erreur, `aria-pressed`, formulaires) ; réutilise la config Vite ; rapide en local/CI.
- **Risque** : jsdom sans layout → ne prouve ni les 44px ni les débordements ; mocks nécessaires (`matchMedia`, GSAP, IntersectionObserver) ; `matchMedia` absente en jsdom casse les composants animés sans garde.
- **Coût** : 5 devDependencies (`vitest`, `@testing-library/react`, `@testing-library/user-event`, `@testing-library/jest-dom`, `jsdom`) ; Node v22.21.1 du dépôt satisfait le ≥22.12 requis ; Vite 8.3 ≥6.4 requis.
- **Procédure exacte** :
  ```bash
  cd frontend/web
  npm install -D vitest @testing-library/react @testing-library/user-event @testing-library/jest-dom jsdom
  # vitest.config.js : plugins [react()], test.environment 'jsdom', globals true,
  # setupFiles ['./src/test/setup.ts']  (import '@testing-library/jest-dom/vitest' + mock matchMedia)
  # package.json scripts : "test": "vitest", "test:run": "vitest run"
  npm run test:run
  ```

### P2. Playwright — parcours critiques + layout réel
- **Bénéfice** : seul outil capable de prouver les boîtes réelles (cibles 44px, débordements 320px, focus non masqué 2.4.11), émulation mobile native, `webServer` intégré (preview du build), traces en cas d’échec. Le README existant de `test/e2e/` esquisse déjà cette config.
- **Risque** : téléchargement des navigateurs (~150–300 Mo, cache CI à prévoir) ; dépendance au backend pour les parcours authentifiés → mocker les routes API (`page.route`) ou page publique seulement ; suites plus lentes que Vitest.
- **Coût** : 1 devDependency (`@playwright/test`) + binaires ; Node 22.x requis (conforme ici).
- **Procédure exacte** :
  ```bash
  cd frontend/web
  npm install -D @playwright/test
  npx playwright install chromium        # --with-deps seulement en CI Linux
  # playwright.config.js : testDir './e2e', use.baseURL 'http://127.0.0.1:5199',
  # webServer { command: 'npm run build && npm run preview', url, reuseExistingServer: true },
  # projects: chromium desktop + Mobile Chrome (device 'Pixel 5')
  # package.json script : "test:e2e": "playwright test"
  npx playwright test
  ```

### P3. Axe automatisé via Playwright (`@axe-core/playwright`)
- **Bénéfice** : détection rapide contrastes/`aria`/labels sur les pages clés, complément des greps.
- **Risque** : ne couvre qu’une partie des critères WCAG (~un tiers), faux positifs possibles ; jamais suffisant seul.
- **Coût** : 1 devDependency, quelques lignes par spec.
- **Procédure exacte** :
  ```bash
  npm install -D @axe-core/playwright   # dans frontend/web, après P2
  # dans chaque spec a11y : const r = await new AxeBuilder({ page }).analyze(); expect(r.violations).toEqual([])
  ```

### P4. Budgets perf : Lighthouse en CI (`@lhci/cli`) + RUM `web-vitals`
- **Bénéfice** : régressions LCP/CLS/TBT (proxy INP) bloquées en CI sous conditions bas de gamme simulées ; RUM `web-vitals` pour le p75 réel.
- **Risque** : bruit labo (le throttling simulé a changé côté PSI), seuils à calibrer sur 2–3 runs ; RUM exige un endpoint de collecte côté backend (décision hors périmètre frontend).
- **Coût** : `@lhci/cli` devDependency + job CI ; `web-vitals` dépendance runtime (~1 Ko gzip).
- **Procédure exacte** :
  ```bash
  # d'abord sans rien installer : DevTools > Lighthouse, mode Mobile, throttling simulé
  # (4x CPU + réseau lent) sur preview du build — relever LCP/CLS/TBT par route clé.
  npm install -D @lhci/cli   # seulement si le chef veut le gate CI
  # lighthouserc.js : ci.collect { startServerCommand: 'npm run preview', url: [...routes clés...] },
  # ci.assert { assertions: { 'largest-contentful-paint': ['error',{maxNumericValue:2500}], 'cumulative-layout-shift': ['error',{maxNumericValue:0.1}] } }
  npx lhci autorun
  ```

### P5. Imports explicites avec extension (zéro dépendance)
- **Bénéfice** : supprime jusqu’à 6 vérifications filesystem par résolution Vite en dev (doc Vite Performance) ; coût quasi nul.
- **Risque** : diff large et cosmétique ; à faire dans un lot dédié, jamais mélangé à un correctif.
- **Procédure** : script de réécriture des imports relatifs (`from '../lib/api'` → `'../lib/api.js'`), puis lint+build+smoke verts avant/après.

### Écartés explicitement
- **Playwright MCP / outils agents navigateur** : puissants mais lourds en contexte et en surface d’attaque pour un dépôt à secrets (PIN/paiement) ; P2 suffit.
- **Migration RSC/Server Actions ou React Compiler** : suppose un framework full-stack absent d’une SPA Vite ; gain non démontré ici, risque élevé.
- **`content-visibility: auto`** sur longues listes admin : gain scroll potentiel, mais perturbations find-in-page/barre de défilement à valider en navigateur réel — à n’arbitrer qu’avec P2 en place.

## 6. Règles ajoutées (récapitulatif)

Les 3 erreurs du §3 sont converties en règles vérifiables dans `.opencode/agents/frontend-uiux.md` (section *Apprentissages*) et dans le skill `.opencode/skills/formation-frontend/SKILL.md` : greps à compteurs obligatoires sur tout `src`, patterns larges (décimales/rem/inline/classes), estimation de boîte réelle pour les cibles, technique des marges négatives compensées, lint+build après toute suppression JSX groupée, seuils CWV/p75 et labo 4× CPU pour juger la perf.
