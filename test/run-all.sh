#!/usr/bin/env bash
# Lance les suites de test (5 microservices, frontend web, sécurité) et
# accumule les codes de sortie de CHAQUE étape :
#   - récapitulatif par étape (PASS/FAIL + compteurs PHPUnit si disponibles) ;
#   - sortie 1 si au moins une étape échoue, 0 seulement si tout passe.
# (L'ancien comportement « || echo ÉCHEC » masquait les échecs : exit 0 final
# même avec des suites rouges — corrigé le 2026-12-05.)
#
# Ordre des étapes (inchangé) : auth, catalogue, escrow, chat, troc,
# lint frontend web, build frontend web, smoke frontend web, audit sécurité.
#
# Filtres optionnels (défaut = tout) :
#   RUN_ALL_SUITES="troc-engine-service"   limiter les suites PHPUnit (mots séparés)
#   RUN_ALL_FRONTEND=0                     sauter lint/build/smoke frontend web
#   RUN_ALL_SECURITY=0                     sauter l'audit de sécurité
# Sonde de propagation (preuve négative, sans casser de test réel) :
#   RUN_ALL_SIMULATE_FAILURE=<service>     remplace l'étape nommée par un échec
#                                          simulé (exit 42) pour vérifier que le
#                                          script sort bien en 1. Défaut : aucune.
# Autres variables :
#   TEST_DB_PASSWORD                       mot de passe du postgres de test.
#                                          Défaut : POSTGRES_PASSWORD du .env
#                                          racine (le mot de passe « djassa_dev »
#                                          historique ne correspondait plus au
#                                          secret réel : les 5 suites échouaient
#                                          en erreur d'authentification).
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

log() { printf '\n\033[1;36m==> %s\033[0m\n' "$1"; }

ALL_SERVICES=(auth-subscription-service catalog-boutique-service escrow-payment-service notification-chat-service troc-engine-service)
declare -A TEST_DB=(
  [auth-subscription-service]=djassa_auth_test
  [catalog-boutique-service]=djassa_catalog_test
  [escrow-payment-service]=djassa_escrow_test
  [notification-chat-service]=djassa_chat_test
  [troc-engine-service]=djassa_troc_test
)

read -r -a SERVICES <<< "${RUN_ALL_SUITES-${ALL_SERVICES[*]}}"
RUN_ALL_FRONTEND="${RUN_ALL_FRONTEND:-1}"
RUN_ALL_SECURITY="${RUN_ALL_SECURITY:-1}"
RUN_ALL_SIMULATE_FAILURE="${RUN_ALL_SIMULATE_FAILURE:-}"
TEST_DB_PASSWORD="${TEST_DB_PASSWORD:-}"
if [[ -z "$TEST_DB_PASSWORD" ]]; then
  # Lecture du .env racine SANS l'afficher (jamais de secret dans les logs).
  if [[ -f "$ROOT/.env" ]]; then
    TEST_DB_PASSWORD="$(grep -E '^POSTGRES_PASSWORD=' "$ROOT/.env" | head -1 | cut -d= -f2- | tr -d '"'"'"' ')"
  fi
fi
if [[ -z "$TEST_DB_PASSWORD" ]]; then
  echo "! Mot de passe postgres de test introuvable (définir TEST_DB_PASSWORD ou POSTGRES_PASSWORD dans .env)." >&2
  exit 1
fi

TMP_LOG_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_LOG_DIR"' EXIT
STEP_INDEX=0
declare -a RESULTS=()
declare -a FAILED_STEPS=()

# run_step <nom-affiche> <commande...> : exécute, journalise, accumule.
run_step() {
  local name="$1"; shift
  STEP_INDEX=$((STEP_INDEX + 1))
  local logfile="$TMP_LOG_DIR/step-${STEP_INDEX}.log"
  log "$name"

  local code=0
  if [[ -n "$RUN_ALL_SIMULATE_FAILURE" && "$RUN_ALL_SIMULATE_FAILURE" == "$name" ]]; then
    printf 'RUN_ALL_SIMULATE_FAILURE=%s : échec simulé (sonde de propagation)\n' "$name" >"$logfile"
    code=42
  else
    "$@" >"$logfile" 2>&1 || code=$?
  fi
  cat "$logfile"

  local detail=""
  detail="$( (grep -E '^(OK \(|FAILURES!|ERRORS!|Tests: [0-9]+, Assertions:)' "$logfile" || true) | tail -n 1)"
  if [[ "$code" -eq 0 ]]; then
    if [[ -n "$detail" ]]; then
      RESULTS+=("PASS $name — $detail")
    else
      RESULTS+=("PASS $name")
    fi
  else
    FAILED_STEPS+=("$name")
    if [[ -n "$detail" ]]; then
      RESULTS+=("FAIL $name (exit $code) — $detail")
    else
      RESULTS+=("FAIL $name (exit $code)")
    fi
  fi
  return "$code"
}

log "Microservices — suites PHPUnit"
for svc in "${SERVICES[@]}"; do
  if [[ -z "${TEST_DB[$svc]:-}" ]]; then
    RESULTS+=("FAIL $svc (exit 1) — service inconnu dans RUN_ALL_SUITES")
    FAILED_STEPS+=("$svc")
    continue
  fi
  # Bases de test isolées : DB_DATABASE est forcé à <service>_test pour chaque
  # suite, jamais la base dev du conteneur.
  run_step "$svc" docker compose exec -T \
    -e DB_DATABASE="${TEST_DB[$svc]}" -e DB_HOST=postgres -e DB_PORT=5432 -e DB_USERNAME=postgres \
    -e DB_PASSWORD="$TEST_DB_PASSWORD" -e CACHE_STORE=array \
    "$svc" ./vendor/bin/phpunit
done

if [[ "$RUN_ALL_FRONTEND" != "0" && -f frontend/web/package.json ]]; then
  run_step "frontend-web lint" bash -c "cd \"$ROOT/frontend/web\" && npm run lint"
  run_step "frontend-web build" bash -c "cd \"$ROOT/frontend/web\" && npm run build"; build_code=$?
  # Smoke web : requiert le dist/ produit par le build ci-dessus. Sans build
  # vert, ne jamais le lancer sur un dist périmé : étape marquée FAIL.
  if [[ "$build_code" -eq 0 ]]; then
    run_step "frontend-web smoke" bash -c "cd \"$ROOT/frontend/web\" && npm run smoke"
  else
    RESULTS+=("FAIL frontend-web smoke (exit 1) — non lancé : build frontend en échec (dist périmé proscrit)")
    FAILED_STEPS+=("frontend-web smoke")
  fi
fi

if [[ "$RUN_ALL_SECURITY" != "0" && -x security/scripts/run-security-audit.sh ]]; then
  run_step "sécurité" ./security/scripts/run-security-audit.sh
fi

log "Récapitulatif"
for line in "${RESULTS[@]}"; do
  printf '%s\n' "$line"
done

if [[ "${#RESULTS[@]}" -eq 0 ]]; then
  printf '\nAucune étape exécutée (filtres vides) : refus de déclarer un succès creux.\n'
  exit 1
fi

if [[ "${#FAILED_STEPS[@]}" -gt 0 ]]; then
  printf '\nTerminé avec échecs : %s étape(s) en échec : %s\n' "${#FAILED_STEPS[@]}" "${FAILED_STEPS[*]}"
  exit 1
fi

printf '\nTerminé : tout passe.\n'
exit 0
