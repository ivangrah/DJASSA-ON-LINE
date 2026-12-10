# Djassa Online - image de la gateway nginx de production.
# La configuration FastCGI est bakée dans l'image : aucun bind-mount de code.
# Le secret de validation JWT vient de l'environnement et est écrit au démarrage
# dans /etc/nginx/djassa-validate-secret.conf (inclus seulement par /_validate).
#
# Multi-stage : le front React/Vite est buildé dans un étage node jetable et
# seul son `dist/` entre dans l'image nginx finale (/usr/share/nginx/html,
# servi par le root du serveur public de nginx.prod.conf). Aucun secret en
# ARG/ENV de build : VITE_API_URL est une URL publique relative (/api/v1).
#
# Pourquoi un contexte nommé `frontend-src` plutôt qu'un COPY du contexte
# principal ? Le .dockerignore racine exclut `frontend/` du contexte racine
# (vérifié : `COPY frontend/web/package.json` y échoue). Le contexte nommé,
# dont la racine EST frontend/web, contourne cette exclusion sans toucher au
# .dockerignore (hors périmètre de ce lot). Il est fourni par :
#   - docker-compose.prod.yml : build.additional_contexts (frontend-src: ./frontend/web)
#   - CI / build manuel       : docker build --build-context frontend-src=frontend/web ...
# BuildKit/buildx est donc requis pour builder cette image.
# Correctif définitif différé (lot séparé, .dockerignore) : réinclure
# frontend/web dans le contexte racine puis revenir à un COPY classique.
# La liste explicite ci-dessous évite aussi d'embarquer node_modules/, dist/
# ou un éventuel .env.local de l'hôte dans l'étage de build : à garder
# synchronisée avec les fichiers racine réellement lus par `vite build`.

FROM node:22-alpine AS frontend-build

WORKDIR /app

COPY --from=frontend-src package.json package-lock.json ./
RUN npm ci

COPY --from=frontend-src index.html vite.config.js postcss.config.js tailwind.config.js ./
COPY --from=frontend-src public ./public
COPY --from=frontend-src src ./src

ARG VITE_API_URL=/api/v1
ENV VITE_API_URL=${VITE_API_URL}

RUN npm run build

FROM nginx:1.27-alpine

COPY docker/gateway/nginx.prod.conf /etc/nginx/conf.d/default.conf
COPY docker/gateway/djassa-fastcgi.conf /etc/nginx/djassa-fastcgi.conf
COPY docker/gateway/40-djassa-validate-secret.sh /docker-entrypoint.d/40-djassa-validate-secret.sh
COPY --from=frontend-build /app/dist /usr/share/nginx/html

RUN chmod 0755 /docker-entrypoint.d/40-djassa-validate-secret.sh \
 && mkdir -p /var/log/djassa-gateway
