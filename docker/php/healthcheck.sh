#!/bin/sh
# Djassa Online - healthcheck FastCGI réel (pas seulement un port ouvert).
# Envoie une requête CGI à php-fpm sur 127.0.0.1:9000, vérifie le statut HTTP
# et le corps attendu. Mode web uniquement : DJASSA_SERVICE sélectionne le /up
# du service du conteneur.
set -eu

service="${DJASSA_SERVICE:-}"
if [ -n "$service" ]; then
	script="/var/www/services/${service}/public/index.php"
	uri="/up"
	expected="Application up"
else
	script="/var/www/health.php"
	uri="/"
	expected="ok"
fi

if [ ! -f "$script" ]; then
	echo "djassa-healthcheck: script introuvable: $script" >&2
	exit 1
fi

response=$(
	SCRIPT_FILENAME="$script" \
	SCRIPT_NAME=/index.php \
	REQUEST_METHOD=GET \
	REQUEST_URI="$uri" \
	QUERY_STRING="" \
	SERVER_PROTOCOL=HTTP/1.1 \
	GATEWAY_INTERFACE=CGI/1.1 \
	SERVER_NAME=127.0.0.1 \
	cgi-fcgi -bind -connect 127.0.0.1:9000 2>&1
) || {
	echo "djassa-healthcheck: php-fpm injoignable sur 127.0.0.1:9000" >&2
	exit 1
}

# php-fpm n'émet la ligne Status que pour un statut explicite : sans ligne,
# le statut CGI implicite est 200.
status=$(printf '%s\n' "$response" | sed -nE 's/^Status: ([0-9]{3}).*/\1/p' | head -n1)
if [ -n "$status" ] && [ "$status" != "200" ]; then
	echo "djassa-healthcheck: statut FastCGI ${status}" >&2
	exit 1
fi

printf '%s\n' "$response" | grep -q "$expected" || {
	echo "djassa-healthcheck: corps inattendu pour ${uri}" >&2
	exit 1
}
