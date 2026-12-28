FROM php:8.3-apache

# PHP extensions required by the Tariki APIs.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev libpq-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql mbstring \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers

# Keep the server-only PHP implementation outside Apache's document root.
WORKDIR /var/www/app
ENV TARIQI_APP_ROOT=/var/www/app
COPY src ./src

# Copy only browser files and public API wrappers into the web root.
WORKDIR /var/www/html
COPY .htaccess index.html 404.html favicon.ico ./
COPY api ./api
COPY customer ./customer
COPY agency ./agency
COPY station ./station
COPY admin ./admin
COPY shared ./shared

# Allow the supplied .htaccess rules in the public directory.
RUN printf '<Directory /var/www/html>\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/tariki.conf \
    && a2enconf tariki

COPY docker/apache-entrypoint.sh /usr/local/bin/tariki-apache
RUN chmod +x /usr/local/bin/tariki-apache

EXPOSE 8080
CMD ["/usr/local/bin/tariki-apache"]
