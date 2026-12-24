FROM php:8.3-apache
RUN docker-php-ext-install pdo_mysql
COPY docker/php.ini /usr/local/etc/php/conf.d/app.ini
COPY docker/apache.conf /etc/apache2/conf-enabled/app.conf
COPY src /var/www/src
COPY public /var/www/html
