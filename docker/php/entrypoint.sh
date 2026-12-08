#!/bin/sh
# Djassa Online - entrypoint de l'image PHP-FPM de production.
# Mode web (php-fpm) : contrôles d'environnement, répertoires d'écriture, lien
# /var/www/html vers le service du conteneur, puis exec php-fpm.
# Mode CLI (workers) : exec direct de la commande artisan, sans pool FPM.
set -eu

# --- Garde-fous communs (aucun secret affiché) ---
case "${APP_ENV:-}" in
	local|development|testing)
		echo "djassa-entrypoint: APP_ENV='${APP_ENV}' refusé par l'image de production" >&2
		exit 1
		;;
esac

if [ "${APP_DEBUG:-false}" = "true" ]; then
	echo "djassa-entrypoint: APP_DEBUG=true refusé par l'image de production" >&2
	exit 1
fi

for variable in APP_KEY; do
	eval "value=\${${variable}:-}"
	if [ -z "$value" ]; then
		echo "djassa-entrypoint: variable obligatoire manquante: ${variable}" >&2
		exit 1
	fi
done

# --- Mode CLI : workers, scheduler, commandes artisan ---
if [ "${1:-}" != "php-fpm" ]; then
	exec "$@"
fi

# --- Mode web : pool FPM ---
service="${DJASSA_SERVICE:-}"
if [ -z "$service" ]; then
	echo "djassa-entrypoint: DJASSA_SERVICE requis en mode php-fpm" >&2
	exit 1
fi

app_dir="/var/www/services/${service}"
if [ ! -d "$app_dir" ]; then
	echo "djassa-entrypoint: service inconnu: ${service}" >&2
	exit 1
fi

# Laravel écrit dans storage/ et bootstrap/cache : ils doivent rester accessibles
# à l'utilisateur non-root du conteneur, même si un volume les remplace un jour.
mkdir -p \
	"$app_dir/bootstrap/cache" \
	"$app_dir/storage/app/private" \
	"$app_dir/storage/app/public" \
	"$app_dir/storage/framework/cache/data" \
	"$app_dir/storage/framework/sessions" \
	"$app_dir/storage/framework/views" \
	"$app_dir/storage/logs"

# Chemin FastCGI constant côté gateway : /var/www/html/public/index.php.
# L'image PHP officielle crée /var/www/html en répertoire : on le remplace par
# un lien vers le service du conteneur (jamais l'inverse, jamais un lien imbriqué).
rm -rf /var/www/html
ln -s "$app_dir" /var/www/html

exec php-fpm --nodaemonize
