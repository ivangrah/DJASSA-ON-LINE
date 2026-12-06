---
name: formation-frontend
description: Checklist pré-livraison frontend Djassa (charte #780000, WCAG 2.2, cibles 44px, textes ≥12px, icônes ≥16px, greps de contrôle). À charger avant de livrer tout changement dans frontend/web.
license: MIT
---

# Formation frontend — checklist pré-livraison Djassa

À utiliser avant de rendre la main sur tout lot `frontend/web`. Charte : accent `#780000`, encre `#121212`, blanc, surfaces plates `#F6F6F6/#EFEFEF`, Space Grotesk (titres) + DM Sans (corps), `border-none`, Lucide seul, aucun glow/glassmorphism/dégradé violet-bleu.

## 1. Greps de contrôle (compteurs à 0, sur tout `frontend/web/src`)

```bash
grep -rnE "backdrop-blur|backdrop-filter" src                         # flou d'arrière-plan interdit
grep -rnE "blur-2xl|blur-\[[0-9]+px\]" src                            # orbes/glow décoratifs
grep -rnE "text-\[(?:[0-9]|1[01](\.[0-9]+)?)px\]|text-\[0\.(5|5625|625|6875)rem\]" src   # textes <12px (décimales + rem inclus)
grep -rnE "size=\{\s*(8|9|1[0-5])\s*\}" src                           # icônes <16px (prop)
grep -rn "window.confirm" src                                         # modale maison obligatoire
```

Classes dimensionnant une icône (`h-3.5 w-3.5`, `w-[13px]`) : mêmes limites que la prop `size` (≥16px). Ne pas oublier les `fontSize` inline des librairies (charts) lisibles à l’écran.

## 2. Cibles tactiles ≥44px

- Estimer la boîte réelle : icône + paddings (`p-1.5` + icône 18px ≈ 30px = non conforme), jamais juger à l’icône seule.
- Bouton icône seule : `flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center`, icône 20px (24px si déjà en place).
- Conteneur contraint (chip, ligne, header) : marges négatives compensées (`-my-3.5 -mr-5` sur chip, `-my-1.5` sur ligne) pour garder la géométrie ; zone invisible sanctionnée.
- Rappel WCAG 2.2 : 2.5.8 (AA) exige 24px minimum, la charte Djassa retient 44px (2.5.5 AAA) — ne jamais descendre à 24px sous prétexte de conformité AA.

## 3. Textes, contrastes, focus

- Plancher texte lisible : `text-xs` (12px) ; corps 14–16px. Un `truncate` a toujours un `title` ; textes longs : `min-w-0` + `[overflow-wrap:anywhere]`.
- Contraste ≥4,5:1 (texte normal) ; `#780000` jamais en texte sur fond sombre ; erreur = icône + message, pas la couleur seule.
- Focus visible (`:focus-visible` global) et non masqué par les headers sticky/bottom-bar (WCAG 2.4.11) ; `outline-none` seulement avec ring équivalent ; modales : piège Tab + retour du focus.
- Micro-texte décoratif exempté seulement sans contenu textuel (barres de squelettes, pastille de présence) — tout libellé visible est ≥12px.

## 4. Motion et chargement

- `prefers-reduced-motion` coupe aussi le JS (GSAP, carrousels auto via `matchMedia`), pas seulement le CSS ; animer `transform`/`opacity` uniquement.
- Squelettes qui reproduisent la structure des cartes ; spinner toléré uniquement comme indicateur d’attente dans un bouton libellé, jamais comme chargeur de page/liste.
- Images : WebP/AVIF, `loading=lazy` + `decoding=async` hors LCP ; image LCP en eager/`fetchpriority=high`, dimensions explicites anti-CLS.

## 5. Performance terrain (bas de gamme)

- Seuils réels p75 : LCP ≤2,5s, INP ≤200ms, CLS ≤0,1. En labo : Lighthouse mobile 4× CPU + réseau lent, TBT comme proxy d’INP (INP n’existe pas sans interaction réelle).
- Vite : imports directs avec extension, pas de barrel files sur les chemins chauds ; chunks lourds (Three, charts, PDF) isolés et lazy (déjà en place dans `vite.config.js`).

## 6. React 19 (dépôt en 19.x)

- Nouveaux composants : `ref` en prop (plus de `forwardRef`).
- Mutations UI (favoris, panier, lecture) : `useOptimistic`/`useActionState` avec rollback plutôt que logique manuelle.
- `use()` uniquement sur des promesses mises en cache (Suspense), jamais créées dans le rendu.

## 7. Avant livraison

1. Greps ci-dessus à 0 (ou exceptions décoratives listées dans le rapport).
2. Balayage cibles icône seule : estimé <44px = 0.
3. `npm run lint` exit 0 (warnings préexistants tolérés, erreurs non), `npm run build` exit 0, `npm run smoke` 16 PASS.
4. Relire le diff fichier par fichier — une suppression d’élément JSX peut casser un conditionnel parent (`{cond && ()}`) : lint+build après chaque suppression groupée.
