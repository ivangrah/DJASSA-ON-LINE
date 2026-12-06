# Diagnostic frontend — Djassa Online (web React/Vite + mobile Expo)

- **Date** : 2026-12-05 · **Domaine** : frontend · **Nature** : diagnostic lecture seule (aucune modification de code).
- **Référentiels** : `AGENTS.md` (design system + règles frontend 1–13), charte active (#780000, Space Grotesk/DM Sans auto-hébergées, `border-none`, tokens), skill `formation-frontend`.
- **Méthode** : greps frais sur tout `frontend/web/src` et `frontend/mobile/src`, lecture des routeurs et des contextes, `npm run build` web (41,77 s, exit 0, `dist/` gitignored) et `npm run lint` web (oxlint, exit 0, **35 warnings**). Smoke test web **non rejoué** (il démarre un serveur preview) ; aucun test unitaire n’existe ni web ni mobile (voir §2).

## 1. État actuel

### 1.1 Web (`frontend/web/`, React 19 + Vite 8, port 5199)

- **24 pages fichiers = 24 pages routées**, toutes en `React.lazy` (`src/App.jsx:13-36`) : marketplace (Feed, ProductDetail, BoutiquePage, Souhaits, Cart, Messages, Publish, Login, Register, ChoisirOffre, NotFound, Maintenance), espace particulier (`/dashboard`), pro (`/dashboard-pro` + 4 sous-pages) et admin (`/admin` + 5 sous-pages), gardes par rôle dans `src/components/RouteGuards.jsx`. Aucune page placeholder de routage : chaque fichier est monté.
- **Navigation** : les 18 cibles internes littérales extraites (`to=`/`href="`) se résolvent toutes sur une route réelle (écart `/boutique/:id` vs route `:slug` = nom de paramètre seulement). Redirections de compatibilité `/moi` et `/pro/dashboard` présentes (`App.jsx:62`). Limite : les liens construits par variables ne sont pas couverts par cette extraction.
- **Scripts** (`package.json`) : `dev`, `build`, `lint` (oxlint), `preview`, `smoke` (`scripts/smoke.mjs`, Node stdlib + preview, garde-fous charte). **Aucun script `test`** : ni Vitest, ni Jest, ni Playwright dans les dépendances.
- **Compteurs charte revérifiés (frais)** :

| Contrôle | Résultat | Preuve |
|---|---|---|
| `backdrop-blur` / `backdrop-filter` | **0** | grep sur `src` |
| `blur-2xl` / `blur-[…px]` | **0** | grep sur `src` |
| Textes < 12px | **1** | `src/lib/adminPdf.js:26` (`fontSize: 8` jsPDF — texte du PDF généré, pas écran) ; scan précis px/rem/fontSize sur tout `src` |
| Icônes < 16px (prop `size`) | **0** | grep `size={8..15}` |
| Icônes < 16px (classes h/w) | **0** (heuristique composants) | scan `<Composant className="h-3.5…">` ; les `h-3` restants sont des barres de squelettes décoratives (ex. `AdminPublicites.jsx:247`) |
| `window.confirm` appels | **0** (1 mention en commentaire, `components/ui.jsx:206`) | grep `confirm(` = 0 appel |
| `#E11D48` / `#E60023` | **0** | grep `src` + `index.html` |
| Google Fonts distantes | **0** | `@font-face` auto-hébergées `src/index.css:2-21`, aucun `googleapis` |
| Accent `#780000` | 189 occurrences | grep `src` + `index.html` |

### 1.2 Mobile (`frontend/mobile/`, Expo 58 + React Navigation, pas d’expo-router)

- **10 écrans** (`src/screens/`) : Feed, ProductDetail, Souhaits, Publish, Messages, Thread, MonDjassa, ProDashboard, Login, Register. Navigation : pile native + 5 onglets (Accueil, Souhaits, Publier, Messages avec badge non-lus pollé toutes les 12 s, Mon Djassa) + deep links déclarés (`RootNavigator.js`, préfixes `djassa://`, `djassaonline.ci`, `127.0.0.1:8099`).
- **Scripts** : `start`/`android`/`ios`/`web` uniquement — **ni test, ni lint**. Aucun dossier `__tests__`, aucun framework de test en dépendances.
- **API** : client axios (`src/api.js`), jeton en `expo-secure-store` (bon point), timeout 20 s, déconnexion forcée sur 401. Base par défaut `10.0.2.2:8899` (Android) / `127.0.0.1:8899` (iOS) — **pas le port gateway 8080** : hors surcharge `EXPO_PUBLIC_API_URL`, le mobile dev ne pointe pas sur la stack habituelle.
- **Rôles** : modèle à 3 rôles (`particulier`/`vendeur_pro`/`admin`) sur le web (`RouteGuards.jsx:60-62,86-88,105`). « Livreur » n’existe que comme **libellé d’affichage** du partenaire en messagerie web (`Messages.jsx:94-95`), absent des gardes des deux plateformes et du mobile (0 occurrence) : le rôle livreur n’est pas implémenté côté client.

## 2. Manques fonctionnels prouvés

### P0 — bloquant ou trompeur

1. **Mobile : les vendeurs pro ne sont pas reconnus pro.** `frontend/mobile/src/context/AuthContext.js:101` calcule `isPro: user?.role === 'pro_seller'`, alors que le rôle canonique backend/web est `vendeur_pro` (`App.jsx:50`, `RouteGuards.jsx:60`) et que le web normalise l’ancien schéma (`context/AuthContext.jsx:11` : `pro_seller` → `vendeur_pro`) — normalisation **absente** côté mobile. Conséquence code : badge « PARTICULIER » au lieu de « VENDEUR PRO » et bouton Dashboard Pro masqué (`{isPro && …}`, `MonDjassaScreen.js:123`) pour un vrai compte pro. Le mobile envoie même encore `pro_seller` à l’inscription Google (`RegisterScreen.js:56`).
2. **Admin : deux écrans sont des façades.** `AdminUtilisateurs.jsx` affiche uniquement le compte connecté (« nécessite un endpoint dédié côté backend (à venir) ») et `AdminSecurite.jsx` ne contient que deux textes renvoyant aux logs service — aucun appel API, aucune donnée. Les 4 autres écrans admin sont réels (API/query).

### P1 — important

3. **Erreurs réseau silencieuses sur trois écrans web** : `Souhaits.jsx` (requête sans `isError`, `data?.data ?? []` l.52-60), `DashboardParticulier.jsx` (4 requêtes sans `isError`, l.90-114) et la liste des conversations de `Messages.jsx` (`data` seul, `data?.conversations ?? []` l.134-139) affichent un état « vide » indiscernable d’une panne serveur. Les mutations, elles, toastent leurs erreurs.
4. **Contraste insuffisant sur des libellés web** : les eyebrows `text-xs` en `#bcb8b1` sur fond clair (`pages/pro/ui.jsx:63`, token documenté `index.css:38`) sont très en dessous de 4,5:1 ; même gris en placeholder quasi invisible (`AdminDashboard.jsx:551`). Non mesuré au spectrophotomètre : calculé sur les hex — l’écart est massif, pas marginal.
5. **Mobile hors charte à grande échelle** : **119 lignes** `fontSize` < 12 (onglets à 9, chips à 10, labels 9.5 en capitales), polices Inter/PlusJakartaSans au lieu de Space Grotesk/DM Sans (`theme.js`), splash `#ED0F02` hors token (`RootNavigator.js:212`, rouge vif + wordmark noir dessus). Le web, lui, est à 1 occurrence (PDF).
6. **Mobile : authentification obligatoire pour voir le feed** (`RootNavigator.js` : non connecté → seul l’écran Auth est monté), alors que le web expose le catalogue en public (`App.jsx:108`). Écart de parcours majeur entre plateformes.
7. **Mode démo paiement présent dans le bundle de production** : branche `session.mock` du checkout (bouton « Simuler le paiement réussi (dev) », `CheckoutModal.jsx:116-135` ; auto-simulation webhook côté `Cart.jsx:54-61` ; même branche mobile `ProductDetailScreen.js:422`) et lien Mailpit `http://127.0.0.1:8025` codé en dur dans l’étape « held » (`CheckoutModal.jsx`, fin de fichier). Dépend de la réponse serveur, mais l’UI de démo est livrée telle quelle.
8. **Aucun test automatisé** ni web (lint + smoke seulement, smoke non rejoué ici) ni mobile (rien) : toute régression de navigation ou de charte n’est détectée qu’à la main.

### P2 — à renforcer

9. **Fallback de chargement par loader plein écran GSAP** plutôt que squelette : `DjassaPageLoader` sur toutes les routes lazy (`App.jsx:59`), animé en boucle (reduced-motion respecté, `role="status"` — bien), alors que les listes ont de vrais squelettes (43 occurrences `skeleton`). Le loader embarque GSAP dans le chunk initial évalué à chaque route.
10. **Re-renders** : un seul `memo()` dans tout `src` (`Feed.jsx:16`, `ProductCardWide`) malgré 30 `useMemo` ; oxlint signale des dépendances instables dans `DashboardParticulier.jsx:128,133` (« changes every render ») et 35 warnings au total (exit 0). Virtualisation présente sur Souhaits (`useVirtualizer`) seulement — le mismatch annoncé (tests de layout) reste impossible sans Playwright.
11. **Réseau** : timeout 20 s et déduplication GET en vol (`lib/api.js:24-43`) sont là, mais aucun retry, aucune file hors-ligne (le bandeau hors-ligne `ErrorPages.jsx:27` informe seulement), 401 → redirection dure `/login` par `window.location` (`api.js:74-81`, perd le contexte), et **fallback jeton en `localStorage`** hérité (`api.js:44-48`) à côté du cookie HttpOnly — dette de sécurité XSS à résorber.
12. **Charte `border-none` partielle** : les champs de `index.css:137,140` portent encore `border-[0.5px]` (quasi invisible, mais pas le token cible) ; CSP en meta autorise `'unsafe-eval'`/`'unsafe-inline'` (`index.html`) — nécessaire à Three/Rive visiblement, à durcir côté gateway.
13. **Mobile : erreurs avalées** — `catch` vides (`FeedScreen.js:74` flux flash, `MessagesScreen.js:24,38`), spinners `ActivityIndicator` comme composants d’état vide (Souhaits, visuellement erreur = chargement). Pas de panier mobile (aucun écran Cart) : l’achat passe par la fiche produit.

## 3. Robustesses confirmées (ce qui tient)

- **Performance web** : code-splitting par route complet (24 `lazy`), `manualChunks` fins (three/pdf/charts/confetti/rive isolés — build frais : `index` 136 kB, `react-vendor` 234 kB, `three-core` 767 kB et `pdf` 812 kB en chunks différés, hors payload initial), images `loading="lazy"` 45/66 (les logos eager sont les bons), `decoding="async"`, `fetchpriority` présent (5), 30 WebP publics. Point de vigilance : le build signale `vite:build-html` à 87 % du temps (36,4 s) — lenteur d’outil, pas de l’app.
- **Accessibilité web** : 130 `aria-label`, focus visible global (`index.css:217`) et `focus-within` correct sur la recherche Feed (le `outline-none` du champ est compensé par l’anneau du conteneur), cibles 44px vues sur les chips/boutons icônes (ex. `Feed.jsx` effacer-recherche `-my-1.5` compensé), modale maison confirmée (`ui.jsx:206`), états vides présents sur les écrans principaux.
- **Messagerie** : polling React Query 8 s/4 s web, 12 s mobile (pas de WebSocket — assumé, le bridge SSE est celui de l’agence, pas du produit).
- **États d’erreur web** : Feed, ProductDetail, BoutiquePage et DashboardPro déstructurent `isError` et affichent un état d’erreur ; 404 dédiée, maintenance dédiée pilotée par le 503 explicite du backend (`api.js:68-73`).

## 4. Écart web ↔ mobile (synthèse)

| Sujet | Web | Mobile |
|---|---|---|
| Découverte avant login | Feed public | Mur d’authentification (P1.6) |
| Rôle pro | `vendeur_pro` normalisé (`AuthContext.jsx:11`) | `pro_seller` brut, non normalisé (P0.1) |
| Polices | Space Grotesk/DM Sans auto-hébergées | Inter/PlusJakartaSans (P1.5) |
| Textes < 12px | 1 (PDF) | 119 lignes |
| Panier | Écran dédié + checkout multi-articles | Aucun écran panier |
| Tests/lint | oxlint (35 warnings) + smoke | Aucun script |

## 5. Limites du diagnostic

Pas de parcours clavier réel ni de mesure de contrastes outillée (constats sur hex), pas de Lighthouse/Core Web Vitals terrain, pas de rejeu du smoke ni d’appels API réels contre la stack (constats de code + build/lint frais seulement), liens/noms de routes extraits statiquement (liens dynamiques non couverts), mobile non exécuté (pas d’émulateur dans cet environnement) : les constats mobile sont du code lu, pas du comportement observé.
