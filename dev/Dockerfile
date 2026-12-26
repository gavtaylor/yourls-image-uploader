# YOURLS as gav.link runs it: Apache with PHP-FPM, everything owned by root except the
# image folder, which is the only place PHP can write.
FROM php:8.5-fpm

# A release, or refs/heads/master for YOURLS's development version.
ARG YOURLS_REF=refs/tags/1.10.6

RUN apt-get update \
    && apt-get install -y --no-install-recommends apache2 \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql \
    && a2enmod rewrite headers proxy_fcgi \
    && a2dissite 000-default \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && rm -rf /var/www/html \
    && mkdir -p /var/www/yourls \
    && curl -fsSL "https://github.com/YOURLS/YOURLS/archive/${YOURLS_REF}.tar.gz" \
        | tar xz -C /var/www/yourls --strip-components=1 \
    && mkdir -p /var/www/yourls/i/ul \
    && chown -R root:root /var/www/yourls \
    && chown www-data:www-data /var/www/yourls/i/ul

COPY apache.conf /etc/apache2/sites-enabled/yourls.conf
COPY config.php /var/www/yourls/user/config.php
COPY user.ini /var/www/yourls/admin/.user.ini
COPY setup.php entrypoint.sh /opt/

EXPOSE 80
CMD ["sh", "/opt/entrypoint.sh"]
