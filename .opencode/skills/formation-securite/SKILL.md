---
name: Formation Sécurité
description: Audit défensif pré-commit Djassa en lecture seule — secrets masqués dans gabarits et historique, PIN/OTP fail-closed (bcrypt+pepper), ordre de vérification webhook HMAC/idempotence, séparation fait vérifié / hypothèse fournisseur. À utiliser avant tout commit touchant secrets, PIN, webhooks, .env, compose ou CI.
---

# Formation Sécurité — audit défensif pré-commit (Djassa)

Lecture seule par défaut. Rapport d'abord ; correction seulement après accord explicite.
Ne jamais afficher la valeur d'un secret : nom de variable + présent/vide (+ égalité oui/non) uniquement.

## Workflow

1. Inventaire : `git ls-files` filtré `.env*`, `git check-ignore -v` sur les `.env` réels,
   `git status` pour repérer diff + untracked committables (hors artefacts vidéo/binaires).
2. Gabarits suivis (`.env.example`, `.env.docker`) : pour chaque variable sensible,
   statut présent/vide en masqué ; comparer en interne l'égalité avec les `.env` locaux
   ignorés et les défauts compose. Un sensible non vide dans un gabarit = NO-GO du lot
   tant qu'il n'est pas vidé ou justifié « dev seulement » par écrit. Rappel : un `.env.docker`
   chargé en `env_file` par compose est un défaut réel, pas un exemple.
3. Diff + untracked : motifs masqués (clés privées, tokens connus, affectations sensibles,
   fallbacks littéraux `env(..., '...')`, PIN en clair). Les fixtures de test se classent
   à part (valeur triviale connue, fichier de test) — jamais confondues avec un secret réel,
   jamais utilisées pour affaiblir un contrôle.
4. Historique : ajouts de vrais `.env` (`git log --diff-filter=A`) et ajouts de lignes
   sensibles dans les gabarits, par noms de variables seulement. Secret déjà committé =
   compromis : révoquer/rotater d'abord, réécriture d'historique ensuite si nécessaire.

## Contrôles PIN / OTP (fail-closed)

- Vérifier mint ET verify sur la même source de pepper ; pepper absent/vide ⇒ rejet toujours.
  Test automatisé requis : « pepper vide → vérification refusée » vert avant GO.
  Aucun repli « sans pepper » toléré, même temporaire (erreur historique `checkPin`).
- bcrypt + pepper, jamais de PIN en clair en base, log, e-mail ou réponse API.
- Limitation par transaction ET par IP (IP hachée dans la clé), verrouillage après 5 échecs,
  tentatives journalisées sans PIN ni IP en clair ; OTP : pepper, expiration courte, usage unique.

## Contrôles webhook (ordre imposé)

1. Corps brut → HMAC-SHA256, comparaison à temps constant, rejet 401 générique si absent/invalide.
2. Fraîcheur : timestamp authentifié si le fournisseur le signe — tolérance bornée > 0, horloge NTP ;
   tolérance à 0 = protection désactivée, refusé.
3. Idempotence durable (clé d'événement unique persistée) AVANT tout effet de bord ;
   rejeu authentifié déjà traité = 200 sans double effet. Ne pas supposer l'ordre de livraison :
   en cas de doute, relire l'état courant chez le fournisseur.
4. Montant + devise comparés à la transaction ; transitions d'état refusées par l'application ET la base.
5. Rotation : compromission = révocation immédiate ; planifiée = fenêtre double signature puis révocation ;
   un secret par endpoint/service.

## Discipline de preuve

- Toute affirmation sur un format fournisseur (champs, en-têtes, tolérance) est étiquetée :
  [vérifié `fichier:ligne`] ou [hypothèse — documentation fournisseur à contrôler].
- « Scan vert = sûr » est interdit : les règles locales actuelles ont des angles morts connus
  (pepper, gabarits `.env`, comparaison de signature). Lister explicitement ce qui n'a pas
  pu être vérifié.
- Aucun outil nouveau (scanner, règle CI, MCP) n'est installé sans arbitrage du chef :
  proposer bénéfice, risque, coût et procédure exacte, puis attendre.

## Interdits

- Envoyer secret, PIN, clé ou code sensible du dépôt sur un service web externe.
- Outil offensif, scan ou test sur un environnement non possédé sans accord explicite écrit.
- Affaiblir un contrôle (pepper, HMAC, rate limiting) pour faire passer un test ou un commit.
