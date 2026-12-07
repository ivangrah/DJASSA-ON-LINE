#!/bin/sh
# Djassa Online — mots de passe des rôles dédiés PostgreSQL (installation neuve)
# Exécuté par l'image postgres via /docker-entrypoint-initdb.d APRÈS
# 01-create-databases.sql (ordre lexicographique).
#
# Aucun secret en dur : chaque mot de passe vient d'une variable
# d'environnement DJASSA_DB_PASSWORD_* (fournie par docker-compose depuis le
# .env racine local / le secret manager). Variable absente ou vide = étape
# ignorée pour ce rôle (no-op propre, code de retour 0) ; sur une installation
# correctement provisionnée (variables fournies), les mots de passe littéraux
# change_me_* de 01-...sql sont immédiatement remplacés.
set -eu

PSQL_USER="${POSTGRES_USER:-postgres}"
PSQL_DB="${POSTGRES_DB:-postgres}"

set_role_password() {
	role="$1"
	var_name="$2"
	eval "pw=\${${var_name}:-}"
	if [ -z "$pw" ]; then
		echo "02-set-role-passwords: ${var_name} absente, rôle ${role} inchangé (no-op)"
		return 0
	fi
	# psql -c n'interpole pas les variables : passer la commande par stdin
	# (expansion :'pw' active, mot de passe protégé par le quoting psql).
	printf "ALTER ROLE %s PASSWORD :'pw';\n" "$role" | \
		psql -v ON_ERROR_STOP=1 -U "$PSQL_USER" -d "$PSQL_DB" -v pw="$pw" >/dev/null
	echo "02-set-role-passwords: mot de passe du rôle ${role} défini depuis ${var_name}"
}

set_role_password djassa_auth DJASSA_DB_PASSWORD_AUTH
set_role_password djassa_catalog DJASSA_DB_PASSWORD_CATALOG
set_role_password djassa_troc DJASSA_DB_PASSWORD_TROC
set_role_password djassa_escrow DJASSA_DB_PASSWORD_ESCROW
set_role_password djassa_chat DJASSA_DB_PASSWORD_CHAT
