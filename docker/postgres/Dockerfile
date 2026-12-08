# Djassa Online - image PostgreSQL de production.
# Les scripts d'initialisation (création des bases/rôles par service) sont bakés
# dans l'image : plus aucun bind-mount de l'hôte en production.
FROM postgres:16-alpine

COPY database/init/01-create-databases.sql /docker-entrypoint-initdb.d/01-create-databases.sql
COPY database/init/02-set-role-passwords.sh /docker-entrypoint-initdb.d/02-set-role-passwords.sh
COPY database/schemas /docker-entrypoint-initdb.d/schemas

RUN chmod 0755 /docker-entrypoint-initdb.d/02-set-role-passwords.sh
