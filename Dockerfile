FROM php:8.4-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        libonig-dev \
        libpng-dev \
        unzip \
    && docker-php-ext-install pdo_mysql mbstring gd \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public_html
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf \
    && printf '<Directory /var/www/html/public_html>\n    AllowOverride All\n</Directory>\n' > /etc/apache2/conf-available/infinitylearning.conf \
    && a2enconf infinitylearning

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY shared/ ./shared/
COPY aiverse/ ./aiverse/
COPY quizwiz/ ./quizwiz/
COPY bpsc/ ./bpsc/
COPY chess/ ./chess/
COPY futurenxt/ ./futurenxt/
COPY infinity/ ./infinity/
COPY public_html/ ./public_html/

RUN composer install --working-dir=shared --no-dev --optimize-autoloader --no-interaction

EXPOSE 80
