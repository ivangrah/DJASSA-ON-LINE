# Djassa Online - image du service de sauvegarde PostgreSQL (`db-backup`).
# Le script de sauvegarde est BAKÉ dans l'image : en production, aucun fichier
# de l'hôte n'est monté dans le conteneur (seul le volume nommé pgbackups).
FROM postgres:16-alpine@sha256:f2f98726820d0342055351c6e9d36e705f5bfffb3dd53ff556325114b08afb6d

COPY database/backups/backup_loop.sh /usr/local/bin/backup_loop.sh
RUN chmod 0755 /usr/local/bin/backup_loop.sh

ENTRYPOINT ["sh", "/usr/local/bin/backup_loop.sh"]
