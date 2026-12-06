---
name: formation-backend
description: Checklist préventive backend Djassa (Laravel/PHP 8.4, PostgreSQL, Redis, microservices) issue de la formation du 2026-12-05 — saga wallet/payout, idempotence, centimes entiers, queues, Eloquent perf, tests de payload. À charger avant tout lot touchant argent, webhooks, jobs ou appels inter-services.
license: MIT
---

# Formation backend — checklist préventive (2026-12-05)

Contenu original, rédigé à partir de la documentation officielle citée dans
`audits/formation/backend-2026-12-05.md` et des erreurs des lots escrow/wallet.
Aucun code copié d’internet.

## Quand l’utiliser

- Tout mouvement d’argent inter-services (libération, payout, remboursement, compensation).
- Tout appel HTTP externe (GeniusPay) ou interne signé.
- Tout job de queue, webhook entrant, migration financière.

## Règles (vérifiables)

1. **Saga en 4 temps, aucun HTTP dans une tx PG ouverte** : intention committée
   (ligne unique par clé d’idempotence) → débit atomique local conditionnel
   (`UPDATE … WHERE solde >= ?` + écriture ledger, même tx) → appel externe
   avec la même clé → transition d’état en tx courte. Rejeu = reprise au stade marqué.
2. **`inconnu` ≠ `echoue`** : timeout/5xx = état incertain, zéro compensation,
   réconciliation ou webhook seuls tranchent. Compensation idempotente uniquement
   sur échec confirmé, bornée par une clé unique dédiée.
3. **Registre unique** : un droit ne se paie qu’une fois — wallet OU payout,
   jamais les deux. Le payout est un retrait du wallet, débité avant l’appel.
4. **Montants en centimes entiers** aux frontières inter-services ; conversion
   FCFA↔centimes à un seul endroit, testée sur le payload exact émis
   (montant, devise, référence, en-tête d’idempotence).
5. **Un seul paramètre vivant par tarif** : grep des appelants avant suppression
   (méthode + config + `.env.example`), test d’absence de l’ancien paramètre.
6. **Fakes fidèles** : références externes uniques par mouvement, ledger simulé
   dédupliqué par clé ; asserter les effets (soldes/écritures), pas les appels.
7. **Queues** : `->afterCommit()` après écriture en tx ; `ShouldBeUnique` /
   `WithoutOverlapping` pour les effets exclusifs ; `tries` + `backoff` explicites ;
   Horizon : `timeout` < `retry_after` (sinon double traitement).
8. **Eloquent** : resources en `whenLoaded`/`whenCounted` (anti N+1 à la
   sérialisation), `preventLazyLoading` hors production, `withoutRelations()`
   dans les payloads de jobs.
9. **Validation** : FormRequest `authorize()` + `rules()` ; argent = règle
   `integer` (centimes), jamais `numeric` flottant ; exploiter `validated()`.
10. **PHP 8.4 ciblé** : `public private(set)` et property hooks pour DTO purs,
    enum `RoundingMode` pour les arrondis monétaires nommés, `#[\Deprecated]`
    avant suppression d’un paramètre. Pas sur les modèles Eloquent.

## Preuves attendues à chaque lot

- Tests ciblés du pire cas (double payout, solde insuffisant sans appel externe,
  échec compensé une seule fois, `inconnu` non compensé, rejeu sans effet).
- Suite complète du service touché dans son conteneur, résultats exacts cités.
- Migration up **et** down prouvées sur base de test.
