FROM php:8.2-apache

# Ensure TLS root certificates (for TiDB Cloud), pdo_mysql, and mod_rewrite are available
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates \
    && docker-php-ext-install pdo_mysql \
    && update-ca-certificates \
    && a2enmod rewrite \
    && echo 'ServerName localhost' >> /etc/apache2/apache2.conf \
    && rm -rf /var/lib/apt/lists/*

# Populate $_ENV from container env vars and keep raw errors out of responses
RUN printf '%s\n' \
    'variables_order = "EGPCS"' \
    'display_errors = Off' \
    'log_errors = On' \
    > /usr/local/etc/php/conf.d/orpheus.ini

# Serve from public/ and bind dynamically to Render's injected $PORT
RUN printf '%s\n' \
    'Listen ${PORT}' \
    > /etc/apache2/ports.conf \
    && printf '%s\n' \
    '<VirtualHost *:${PORT}>' \
    '    DocumentRoot /var/www/html/public' \
    '    <Directory /var/www/html/public>' \
    '        AllowOverride All' \
    '        Require all granted' \
    '    </Directory>' \
    '    ErrorLog ${APACHE_LOG_DIR}/error.log' \
    '    CustomLog ${APACHE_LOG_DIR}/access.log combined' \
    '</VirtualHost>' \
    > /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/html

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY composer.json ./
COPY config/ ./config/
COPY public/ ./public/
COPY src/ ./src/
COPY workers/ ./workers/

ENV COMPOSER_ALLOW_SUPERUSER=1
RUN composer dump-autoload --optimize --no-interaction \
    && chown -R www-data:www-data /var/www/html/workers

EXPOSE 10000

CMD ["sh", "-c", "export PORT=\"${PORT:-10000}\" && exec apache2-foreground"]