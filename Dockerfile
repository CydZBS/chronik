# Chronik server: PHP 8.4 with Apache, the docroot on server/public only.
# X-Forwarded-For is only read from the proxies listed in CHRONIK_TRUSTED_PROXIES (see the entrypoint).
FROM php:8.4-apache

RUN docker-php-ext-install pdo_mysql \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && a2enmod rewrite headers remoteip \
 && sed -ri 's#DocumentRoot /var/www/html#DocumentRoot /var/www/html/server/public#' /etc/apache2/sites-available/000-default.conf \
 && printf '<Directory /var/www/html/server/public>\n    AllowOverride All\n</Directory>\nServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/zz-chronik.conf \
 && a2enconf zz-chronik \
 && printf "expose_php = Off\n" > "$PHP_INI_DIR/conf.d/chronik.ini"

COPY server /var/www/html/server
COPY docker/entrypoint.sh /usr/local/bin/chronik-entrypoint

ENTRYPOINT ["chronik-entrypoint"]
CMD ["apache2-foreground"]
