# EcoCollect – production image (used automatically by Railway when present)
FROM php:8.3-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends libxml2-dev \
 && docker-php-ext-install pdo_mysql mysqli soap \
 && a2enmod rewrite headers \
 && rm -rf /var/lib/apt/lists/*

# Web root = public/ ; /api routing is configured here so it works even without public/.htaccess
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && printf '<Directory /var/www/html/public>\n    AllowOverride All\n    Require all granted\n    RewriteEngine On\n    RewriteRule ^api(/.*)?$ api/index.php [L,QSA]\n</Directory>\nServerName localhost\n' \
      > /etc/apache2/conf-available/ecocollect.conf \
 && a2enconf ecocollect \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY . /var/www/html/
RUN chown -R www-data:www-data /var/www/html

# Railway provides $PORT; listen on it (defaults to 80 elsewhere)
# Railway provides $PORT. Also make sure only one Apache MPM is enabled (avoids AH00534 on some hosts).
CMD ["sh", "-c", "rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.* && a2enmod -q mpm_prefork >/dev/null && sed -i \"s/^Listen 80$/Listen ${PORT:-80}/\" /etc/apache2/ports.conf && sed -i \"s/<VirtualHost \\*:80>/<VirtualHost *:${PORT:-80}>/\" /etc/apache2/sites-available/000-default.conf && exec apache2-foreground"]
