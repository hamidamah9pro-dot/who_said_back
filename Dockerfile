FROM php:8.4-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev \
 && docker-php-ext-install pdo_pgsql \
 && rm -rf /var/lib/apt/lists/*

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && a2enmod rewrite

# Port imposé par l'hébergeur (variable PORT), 8080 par défaut
ENV PORT=8080
RUN echo 'Listen ${PORT}' > /etc/apache2/ports.conf
COPY apache.conf /etc/apache2/sites-available/000-default.conf

COPY index.php db.php /var/www/html/
EXPOSE 8080
