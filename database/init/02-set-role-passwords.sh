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

# --- Propriété des objets du schéma public (correctif runtime) ---
# Les migrations historiques ont tourné en superuser postgres : les tables
# appartiennent à postgres et le rôle dédié (pourtant owner de la base) n'a
# aucun droit dessus (permission denied au login). On transfère donc la
# propriété de toutes les tables/vues et séquences du schéma public au rôle
# dédié de chaque base principale, et on lui donne tous les droits sur le
# schéma public (le rôle est déjà owner de la base, donc owner de public
# via pg_database_owner ; le GRANT explicite verrouille le contrat).
#
# Séquences : le transfert des tables entraîne celui de leurs séquences
# liées (OWNED BY) ; la seconde passe ne vise que les séquences libres et
# ignore proprement celles qui resteraient liées.
#
# Installation neuve : les migrations tournent désormais en rôle dédié via
# les compose, les nouvelles tables naissent donc chez le bon owner. Pour
# les objets encore créés par postgres (chargement de database/schemas par
# l'entrypoint, seeders hôte en superuser), ALTER DEFAULT PRIVILEGES FOR
# ROLE postgres donne automatiquement TOUS les droits au rôle dédié sur les
# tables/séquences créées ensuite par postgres dans le schéma public.
transfer_ownership() {
	db="$1"
	role="$2"
	if ! command -v psql >/dev/null 2>&1; then
		echo "02-set-role-passwords: psql absent, transfert de propriété ignoré pour ${db} (no-op)"
		return 0
	fi
	# NB : psql n'interpole pas :'role' dans un bloc $do$...$do$ ; le rôle
	# transite donc par set_config/current_setting (cf. test du 2026-12-07).
	psql -v ON_ERROR_STOP=1 -U "$PSQL_USER" -d "$db" -v role="$role" <<'SQL' >/dev/null
SET lock_timeout = '3s';
SELECT set_config('djassa.role', :'role', false);
GRANT ALL ON SCHEMA public TO :"role";
DO $do$
DECLARE r record;
BEGIN
	FOR r IN
		SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
		WHERE n.nspname = 'public' AND c.relkind IN ('r','p','v','m','f')
	LOOP
		EXECUTE format('ALTER TABLE %I.%I OWNER TO %I', 'public', r.relname, current_setting('djassa.role'));
	END LOOP;
	FOR r IN
		SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
		WHERE n.nspname = 'public' AND c.relkind = 'S'
	LOOP
		BEGIN
			EXECUTE format('ALTER SEQUENCE %I.%I OWNER TO %I', 'public', r.relname, current_setting('djassa.role'));
		EXCEPTION WHEN OTHERS THEN
			RAISE NOTICE 'sequence %.% non transférée (liée à une table)', 'public', r.relname;
		END;
	END LOOP;
END
$do$;
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public GRANT ALL ON TABLES TO :"role";
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public GRANT ALL ON SEQUENCES TO :"role";
SQL
	echo "02-set-role-passwords: propriété schéma public de ${db} transférée au rôle ${role}"
}

transfer_ownership djassa_auth_db djassa_auth
transfer_ownership djassa_catalog_db djassa_catalog
transfer_ownership djassa_troc_db djassa_troc
transfer_ownership djassa_escrow_db djassa_escrow
transfer_ownership djassa_chat_db djassa_chat
