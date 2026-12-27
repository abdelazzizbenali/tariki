FROM php:8.3-apache

# PHP extensions required by the Tariki APIs.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Keep the server implementation and configuration outside Apache's document root.
WORKDIR /var/www/app
ENV COMPOSER_ALLOW_SUPERUSER=1
ENV TARIQI_APP_ROOT=/var/www/app

# Install PHPMailer before copying the application source for better caching.
COPY composer.json ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

COPY src ./src
COPY config ./config
COPY scripts ./scripts

# Copy only browser files and public API wrappers into the clean web root.
# The repository-root index.html is therefore the deployed entry point too.
WORKDIR /var/www/html
COPY index.html 404.html ./
COPY api ./api
COPY customer ./customer
COPY agency ./agency
COPY station ./station
COPY admin ./admin
COPY shared ./shared

COPY docker/apache-entrypoint.sh /usr/local/bin/tariki-apache
RUN chmod +x /usr/local/bin/tariki-apache

EXPOSE 8080
CMD ["/usr/local/bin/tariki-apache"]
