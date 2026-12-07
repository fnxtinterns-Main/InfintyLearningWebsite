FROM php:8.2-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        libonig-dev \
        unzip \
    && docker-php-ext-install pdo_mysql mbstring \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public_html
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf

WORKDIR /var/www/html
COPY infinitylearning/ ./infinitylearning/
COPY public_html/ ./public_html/

RUN php infinitylearning/composer.phar install --working-dir=infinitylearning --no-dev --optimize-autoloader --no-interaction

EXPOSE 80
