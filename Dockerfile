# The cloud website (docs/CLOUD_DEPLOYMENT.md): PHP 8.3 with Apache, the same as XAMPP runs.
# Build: docker build -t sarisari .      The web host (render.yaml) builds it from GitHub by itself.
# Holds no passwords: the database settings come from the web host's environment variables.
FROM php:8.3-apache

# PHP extensions the system uses: PDO for MySQL/TiDB, and bcmath for exact peso amounts.
RUN docker-php-ext-install -j"$(nproc)" pdo_mysql bcmath opcache \
    && a2enmod headers deflate filter expires \
    && a2dismod -f autoindex status \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY deploy/cloud/php.ini "$PHP_INI_DIR/conf.d/zz-sarisari.ini"
COPY deploy/cloud/apache.conf /etc/apache2/conf-enabled/zz-sarisari.conf
COPY deploy/cloud/docker-entrypoint.sh /usr/local/bin/sarisari-entrypoint

WORKDIR /var/www/html
COPY --chown=root:root . /var/www/html
# The cloud settings (passwords from environment variables) become app/config.php. The folders the
# system writes to (temporary backups, logs) belong to Apache's user; nothing else is writable.
RUN cp app/config.cloud.php app/config.php \
    && rm -rf .git tests docs/qa-evidence storage/backups/* storage/logs/* storage/sessions/* uploads/products/* \
    && mkdir -p storage/backups storage/logs storage/sessions \
    && chown -R www-data:www-data storage \
    && chmod +x /usr/local/bin/sarisari-entrypoint

# Render sends web traffic to the port in $PORT (10000 unless set otherwise).
ENV PORT=10000
EXPOSE 10000
ENTRYPOINT ["sarisari-entrypoint"]
CMD ["apache2-foreground"]
