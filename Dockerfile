# Smart Queue - PHP 8.4 + Apache
# The database is a separate MariaDB container (see docker-compose.yml).

FROM php:8.4-apache

# pdo_mysql is required by the application; mbstring handles UTF-8 names.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring \
    && rm -rf /var/lib/apt/lists/*

# Production-friendly PHP defaults. The application also sets these at runtime.
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-smartqueue.ini

# Block source files, SQL dumps and dotfiles from being downloaded over HTTP.
COPY docker/apache-security.conf /etc/apache2/conf-available/smartqueue-security.conf
RUN a2enconf smartqueue-security \
    && echo "ServerName localhost" >> /etc/apache2/apache2.conf

WORKDIR /var/www/html
COPY . .

# docker/ is only needed during the build; keep it out of the served tree.
# The application is read-only for Apache: no write permission is granted.
RUN rm -rf /var/www/html/docker /var/www/html/.git \
    && chmod -R a+rX /var/www/html

EXPOSE 80
