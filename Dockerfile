
FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    libcurl4-openssl-dev \
    libonig-dev \
    ca-certificates \
    && docker-php-ext-install pdo_mysql curl mbstring \
    && a2enmod rewrite headers \
    && update-ca-certificates \
    && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/html

RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

COPY apache-render.conf /etc/apache2/conf-available/render.conf

RUN a2enconf render

COPY index.php /var/www/html/index.php

EXPOSE 10000

CMD ["bash", "-c", "printf 'Listen %s\\n' \"${PORT:-10000}\" > /etc/apache2/ports.conf && exec apache2-foreground"]
