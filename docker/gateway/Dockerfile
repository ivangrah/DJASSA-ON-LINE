# Djassa Online - image de la gateway nginx de production.
# La configuration FastCGI est bakée dans l'image : aucun bind-mount de code.
# Le secret de validation JWT vient de l'environnement et est écrit au démarrage
# dans /etc/nginx/djassa-validate-secret.conf (inclus seulement par /_validate).
FROM nginx:1.27-alpine

COPY docker/gateway/nginx.prod.conf /etc/nginx/conf.d/default.conf
COPY docker/gateway/djassa-fastcgi.conf /etc/nginx/djassa-fastcgi.conf
COPY docker/gateway/40-djassa-validate-secret.sh /docker-entrypoint.d/40-djassa-validate-secret.sh

RUN chmod 0755 /docker-entrypoint.d/40-djassa-validate-secret.sh
