FROM php:8.3-apache

# unzip for Composer dist downloads; pdo_mysql for the MySQL 8 container;
# mod_rewrite for Slim routing.
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql \
    && a2enmod rewrite

# Serve the PSR-4 public/ directory as the document root and honor its
# .htaccess (front-controller rewrite for Slim routing).
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
        /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' \
        /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && printf '<Directory %s>\n    AllowOverride All\n</Directory>\n' "$APACHE_DOCUMENT_ROOT" \
        >> /etc/apache2/apache2.conf

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install dependencies from the lockfile first so this layer caches.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction

COPY . .

RUN composer dump-autoload --optimize --no-interaction \
    && chown -R www-data:www-data /var/www/html

EXPOSE 80

# Local-only demo app: do not expose beyond the operator's machine.
CMD ["apache2-foreground"]
