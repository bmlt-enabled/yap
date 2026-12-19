# Staging install for php artisan yap:rehearse (#1685): yap from a release
# zip, on PHP 8.3 + Apache with mod_rewrite, the way shared hosting runs it.
# Nothing of yap is baked in; entrypoint.sh unpacks the zip it is given.
# Build context: docker/rehearsal/.
FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip mariadb-client curl \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql \
    && a2enmod rewrite expires headers \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'memory_limit = 256M\nlog_errors = On\nerror_log = /dev/stderr\nmax_execution_time = 120\n' > "$PHP_INI_DIR/conf.d/zz-rehearsal.ini"

COPY apache.conf /etc/apache2/sites-available/000-default.conf
COPY robot/ /opt/yap-rehearsal/robot/
COPY write-config.php /usr/local/bin/yap-rehearsal-write-config.php
COPY entrypoint.sh /usr/local/bin/yap-rehearsal-entrypoint
COPY sanitize.php /usr/local/bin/yap-rehearsal-sanitize
# Set modes here: COPY keeps the checkout's, which a umask of 077 makes
# unreadable to www-data.
RUN chmod 0644 /etc/apache2/sites-available/000-default.conf /opt/yap-rehearsal/robot/*.php \
    && chmod 0755 /opt/yap-rehearsal/robot /usr/local/bin/yap-rehearsal-entrypoint /usr/local/bin/yap-rehearsal-sanitize \
    && chmod 0644 /usr/local/bin/yap-rehearsal-write-config.php \
    && mkdir -p /var/tmp/yap-rehearsal-robot \
    && chown www-data:www-data /var/tmp/yap-rehearsal-robot

EXPOSE 80
CMD ["yap-rehearsal-entrypoint"]
