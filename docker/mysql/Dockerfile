# Private MySQL 8 service for Render.
FROM mysql/mysql-server:8.0.24

COPY docker/mysql/config/user.cnf /etc/mysql/my.cnf

# Keep the non-secret installation SQL available for a manual, one-time import.
# It is not executed automatically and is not copied into the web image.
COPY database /opt/tariki/database
