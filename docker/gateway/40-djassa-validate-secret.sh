#!/bin/sh
# Djassa Online - génère l'include nginx du secret de validation JWT.
# Exécuté par l'entrypoint de l'image nginx officielle avant le démarrage.
# Le fichier produit est inclus UNIQUEMENT dans la location /_validate :
# le secret n'est jamais transmis aux autres routes ni aux autres services.
set -eu

secret="${DJASSA_GATEWAY_VALIDATE_SECRET:-}"
if [ -z "$secret" ]; then
	echo "40-djassa-validate-secret: DJASSA_GATEWAY_VALIDATE_SECRET manquant" >&2
	exit 1
fi

# Secret attendu : hexadécimal (même format que backend/gateway/validate-secret.inc).
case "$secret" in
	*[!0-9a-fA-F]*)
		echo "40-djassa-validate-secret: secret invalide (hexadécimal attendu)" >&2
		exit 1
		;;
esac

umask 077
printf 'set $gateway_validate_secret "%s";\n' "$secret" > /etc/nginx/djassa-validate-secret.conf
