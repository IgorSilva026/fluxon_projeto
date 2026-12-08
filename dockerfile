FROM php:8.4-apache

# pdo_pgsql fica instalado para o app rodar já, sem mexer no código,
# enquanto as consultas são migradas para a API REST aos poucos.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev \
 && docker-php-ext-install pdo_pgsql pgsql \
 && rm -rf /var/lib/apt/lists/* \
 && a2enmod rewrite headers

# php.ini de produção (não mostra erros na tela)
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# Bloqueia acesso web a pastas e arquivos que não devem ser públicos
COPY security /etc/apache2/conf-available/security-extra.conf
RUN a2enconf security-extra

COPY . /var/www/html/
RUN chown -R www-data:www-data /var/www/html

EXPOSE 80
