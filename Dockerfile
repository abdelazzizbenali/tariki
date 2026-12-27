FROM php:8.3-apache

# PHP extensions required by the Tariki APIs.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
ENV COMPOSER_ALLOW_SUPERUSER=1

# Install PHPMailer before copying the application source for better caching.
COPY composer.json ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

# Keep server implementation and configuration outside the Apache document root.
COPY public ./public
COPY src ./src
COPY config ./config
COPY scripts ./scripts

# Serve only public/ and honor Render's dynamically assigned PORT.
RUN sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/*.conf
COPY docker/apache-entrypoint.sh /usr/local/bin/tariki-apache
RUN chmod +x /usr/local/bin/tariki-apache

EXPOSE 8080
CMD ["/usr/local/bin/tariki-apache"]
