FROM php:8.2-apache

# SQLite + rewrite + larger uploads for result files
RUN apt-get update && apt-get install -y libsqlite3-dev && rm -rf /var/lib/apt/lists/* && docker-php-ext-install pdo_sqlite && a2enmod rewrite && printf 'upload_max_filesize=64M\npost_max_size=64M\nmemory_limit=256M\n' > /usr/local/etc/php/conf.d/uploads.ini

# Allow .htaccess rewrites (/v1 -> api.php, /admin -> admin.php)
RUN sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
    && grep -A2 '<Directory /var/www/>' /etc/apache2/apache2.conf

COPY index.php api.php admin.php .htaccess /var/www/html/

# Data dir (SQLite db, uploads, results) — outside web root, writable by Apache.
# NOTE: Render free filesystem is ephemeral: data is lost on redeploy/restart.
RUN mkdir -p /var/www/ai-api-data/uploads /var/www/ai-api-data/results \
    && chown -R www-data:www-data /var/www/ai-api-data /var/www/html

# Render gives $PORT (default 10000); Apache must listen on it.
ENV PORT=10000
RUN printf '#!/bin/sh\nset -e\nsed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf\nsed -i "s/<VirtualHost \\*:.*>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf\nexec apache2-foreground\n' > /usr/local/bin/start.sh \
    && chmod +x /usr/local/bin/start.sh

EXPOSE 10000
CMD ["/usr/local/bin/start.sh"]
