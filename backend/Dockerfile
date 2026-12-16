# Backend image for staging/production container hosts such as Azure App Service (build context: `backend`).
# Apache + mod_php; listens on $PORT (the host sets it, e.g. WEBSITES_PORT on Azure). No secrets are baked in: configuration comes from environment variables.
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts

FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends libicu-dev libzip-dev unzip openssh-server \
    && docker-php-ext-install pdo_mysql bcmath intl zip pcntl \
    && a2enmod rewrite headers remoteip \
    && rm -rf /var/lib/apt/lists/*
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && sed -ri 's!AllowOverride None!AllowOverride All!' /etc/apache2/apache2.conf
WORKDIR /var/www/html
COPY --from=vendor /app /var/www/html
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache
# SSH for Azure App Service (console access to run artisan commands). Azure signs in with this fixed documented root password through its
# own authenticated tunnel on port 2222; the port is not reachable from the internet. Do not publish 2222 elsewhere.
RUN echo "root:Docker!" | chpasswd && mkdir -p /run/sshd
COPY docker/sshd_config /etc/ssh/sshd_config
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh
EXPOSE 8080 2222
ENTRYPOINT ["entrypoint.sh"]
