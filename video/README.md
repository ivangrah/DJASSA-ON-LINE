# video — production vidéo

Contenu déplacé depuis `video-promo/` (aucun fichier perdu).

| Élément | Description |
|---|---|
| `djassa-promo/djassa-ad.mp4` | **Seule vidéo de pub officielle** (20,05 s, 1080×1920, fournie par l'utilisateur) |
| `djassa-promo/` | Sources HyperFrames (`index.html`, `SPEC.md`, `STORYLINES.md`, `REVIEW.md`) — anciens rendus supprimés |
| `BRIEF.md`, `STORYBOARD.md` | Brief créatif et découpage |
| `capture/`, `capture2/` | Captures d'écran et notes de tournage |

## Rendu

```bash
cd djassa-promo && npm install && npx hyperframes render
```

Cette commande régénère un projet HyperFrames de démonstration ; elle ne remplace pas `djassa-ad.mp4`, qui est la pub officielle et ne doit pas être écrasée. Les dépendances Playwright/ffmpeg sont nécessaires pour les captures. Ne pas committer de clés d'API de services d'image.
