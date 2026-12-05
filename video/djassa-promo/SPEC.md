# SPEC — Djassa Online Promo (v1)

GOAL:    Faire ressentir au viewer que « troquer un objet d’occasion » est simple, sûr et
         passionnant, et le pousser vers l’action (acheter / vendre / troquer) en 30 s.
OUTPUT:  HyperFrames, 1080 × 1920 (9:16), 30 fps, 30.5 s.
TIME:    30.5 s → 915 frames @30 fps. Beat grid implicite : chaque shot ≈ 1 beat de ~4 s.
LOOK:    ground = papier gris très clair (gris laiteux `#E8E6E3` façon papier offset), ink = encre
         bordeaux `#121212`, accent = rouge Djassa `#780000` (un seul mot mis en valeur par shot).
         Display = Space Grotesk 800, body = DM Sans 500-700. Medium = écrans réels stylisés en
         cartes / reçus, sur fond uni lisse. Lumière : clé directionnelle douce + ombre portée
         0.55, pas de glow.
OBJECTS:  un reçu (preuve de transaction), une carte produit, une carte escrow (fond #121212),
         le logo (D + Djassa Online), une carte boutique Pro vérifiée, le CTA final.
MOTION:  arrivées longues queues (expo.out / power4.out), hero move par shot, chevauchenment
         des éléments, sorties plus courtes que les entrées (0.5×).
SHOTS:  1) Hook 0–3 s : reçu balayé par une main, le reçu « djassa » reste (escrow/PIN).
         2) Logo 3–5.5 s : mark + wordmark.
         3) Escrow/PIN 5.5–9.5 s : carte sombre, HOLD.
         4) Vente flash 9.5–14 s : carte produit −15 %, prix barré.
         5) Troc mixte 14–18 s : carte troc (+ soulte FCFA).
         6) Price drop 18–21 s : carte flash, prix s’écrase en rouge.
         7) Boutique Pro 21–25 s : carte boutique vérifiée.
         8) CTA 25–28 s : carte rouge, télécharge.
         9) Outro 28–30.5 s : wordmark + tagline.
BANNED:  fond sombre/noir avec éléments flottants ; glow/bloom/orbs ; particules décoratives ;
         dégradés violets/bleus ; verre (glass) ; fond crème papier + serif + mono caps + pill ;
         tout centré + fade+slide ; titres qui dérivent après l’atterrissage ; bordures/corners HUD ;
         trois cartes côte à côte ; logo en corner.
QA:      frames t=0.5, 3.5, 7, 11, 15, 18, 22, 26 ; chaque titre lisible ≥ 28 px @1080 (portrait :
         ≥ 28 px sur 1920 ≈ taille disons 64 px pour les hero), held ≥ 0.5 s + 0.3 s/mot.

# Creative decisions (v1 draft)

- Aspect portrait 9:16 pour TikTok/Reels/Shorts : chaque shot = 1 idée, titre hero ≤ 2 lignes.
- 1 hero move / shot ; les éléments secondaires partent à 50-70 % de l’hero.
- Le même « carrier » visuel traverse les shots : la carte produit / le reçu qui change.
- Sound : BGM local `assets/corporate-music.mp3` (30.5 s) ; effets sur les actions (clic escrow,
  pop flash, whoosh coupure). Bed entré au meilleur endroit.
