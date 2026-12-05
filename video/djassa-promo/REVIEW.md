# REVIEW — Djassa Online Promo v1

## Verdict

**Pub officielle unique livrée.** `djassa-ad.mp4`, fournie par l'utilisateur, est enregistrée comme la seule vidéo de publicité du projet. Les anciens rendus HyperFrames ont été supprimés. Les contrôles techniques détaillés ci-dessous (check, contraste, audio, gates) sont **historiques** : ils documentent la maquette HyperFrames qui a servi au développement, pas la vidéo livrée.

## Fichier livré

- `djassa-ad.mp4` (unique pub officielle)
- 1080 × 1920 (9:16) · 30 fps · 20,053 s
- H.264 (vidéo) + AAC 48 kHz stéréo (audio) · 11 220 020 octets (~11 Mo)
- SHA-256 : `a022645a8e32c3fdb613b3c55546e75d86f7247fb44e14880abb3d031b38dd22`
- Source externe : `/home/aizen/Téléchargements/files(3)/djassa-ad.mp4` (copie conforme)
- Anciens rendus supprimés : `output-with-music.mp4` et `renders/djassa-promo_*.mp4` (maquettes HyperFrames)

## Chaîne de validation (historique — maquette HyperFrames)

> Ces contrôles ont été exécutés sur l'ancien rendu HyperFrames, aujourd'hui supprimé. Ils ne s'appliquent pas à `djassa-ad.mp4`.

| Étape | Résultat |
|---|---|
| `npm run check` (v0.9.81) | **ok: true** — 0 erreur, rapport `552b7cf5-b363-40e6-9cc2-a160eb88df74.json` |
| lint | 0 erreur / 11 warnings |
| runtime | 0 erreur |
| layout | 0 erreur / 3 warnings / 3 infos |
| motion | 0 erreur |
| contrast | **46/46 textes passent WCAG AA** |
| craft | 0 erreur / 1 warning (`text_below_floor`) |
| audio (check) | 0 erreur / 0 warning |
| `snapshot --review` | 18 beats + 8 seams + sheets phone/beats générés |
| `npm run render` | terminé — 915/915 frames, audio intégré (`hasAudio: true`) |
| `hyperframes audio` (MP4) | `music` confiance 0,9 · onset 0,125 s · peak 25,75 s · fin 30,48 s |
| Analyse audio | −20,1 LUFS · sample peak −18,9 dB · 0 clipping · aucun silence · 48 kHz stéréo |
| `ffprobe` | h264 + aac · 30,500 s · 4 199 934 octets |

## Gate — encarts critiques (lisibilité verticale)

| Encart | Fenêtre | Contraste | Verdict |
|---|---|---|---|
| Escrow / PIN (montant `85 000 FCFA`) | 5,5 – 9,5 s | `#E53935` sur `#121212` (≥ 3:1) + lignes blanches AA | ✅ lisible ; 2 warnings `outside_safe_zone` sur les lignes du reçu (bord droit TikTok) |
| Troc article + soulte FCFA | 14 – 18 s | AA sur tous les textes | ✅ lisible |
| Boutique Pro vérifiée | 21 – 25 s | AA sur tous les textes (étoile `#b45309`) | ✅ lisible |

Les titres hero font 80 – 150 px (≥ 28 px requis par la SPEC), maintenus ≥ 0,5 s.

## Gate — fidélité charte

- Accent `--red: #780000` (token du tailwind.config.js frontend), `--red-dark: #5C0000`.
- Encre `--ink: #121212`, blanc `--white: #FFFFFF`, surfaces gris laiteux.
- Typographie : **Space Grotesk** (titres/display) + **DM Sans** (corps) chargées via Google Fonts.
- Anciens tokens `#ED0F02`, `#C1112E`, `#b80b00`, `#ff5a3c`, `#E11D48`, `#E60023` : **0 occurrence**.
- GSAP sobre, un hero move par shot, aucune animation aléatoire (deterministic).

## Avertissements non bloquants restants (connus et assumés en v1)

1. **lint (11)** : 1 média dupliqué détecté, timeline dense (27 éléments), 9 shots imbriqués → candidats à des sous-compositions pour une v2.
2. **layout (3 warnings + 3 infos)** : `outside_safe_zone` sur le hook et deux lignes de la carte escrow (bord droit Shorts/TikTok) ; `escaped_container` sur `#wordmark`/`#tagline` ; `text_box_overflow` mineur sur `#strikePrice`.
3. **craft (1)** : 53 petits textes < 28 px (labels secondaires de cartes, « texture ») — les titres lisibles sont conformes.
4. **hdr** : 1 image Unsplash distante non inspectée (aucune promotion HDR).
5. **Review visuelle** : snapshots générés, lecture visuelle non effectuée par l'agent → validation humaine avant publication.

## Correctifs appliqués au cours du cycle

- z-index des reçus au-dessus de la main ; repositionnement des reçus (chevauchements + débordement).
- Couleurs escrow/étoile/ligne Wave corrigées pour le contraste.
- Ajout du BGM `<audio>` (absence de son initiale).
- Alignement charte : rouge `#780000`, Space Grotesk, dégradés `#780000 → #5C0000`.
- Montant escrow sur fond sombre porté à `#E53935` pour passer AA (46/46).
- CLI du projet bumpé `0.9.71 → 0.9.81`.
