FROM php:8.3-apache
RUN docker-php-ext-install pdo_mysql \
 && sed -ri 's!/var/www/html!/app/public!g' /etc/apache2/sites-available/000-default.conf \
 && printf '<Directory /app/public>\n  Require all granted\n  AllowOverride None\n</Directory>\nServerName localhost\nServerTokens Prod\n' > /etc/apache2/conf-enabled/app.conf \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && mkdir -p /audit && chown www-data /audit
COPY . /app
WORKDIR /app
