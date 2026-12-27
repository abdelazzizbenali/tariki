# MySQL 8 private service, following Render's official MySQL template.
FROM mysql/mysql-server:8.0.24

# Listen on Render's private network and retain the template's authentication
# compatibility setting for the application's PDO MySQL driver.
COPY docker/mysql/config/user.cnf /etc/mysql/my.cnf

# Keep the non-secret installation SQL available for a one-time import through
# the paid MySQL service's Render Shell. The web image does not copy this directory.
COPY database /opt/tariki/database
