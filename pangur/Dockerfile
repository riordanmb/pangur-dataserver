# The dataserver as Pangur runs it: the official PHP image with Apache, the
# extensions the dataserver needs, Zend Framework 1 and Zotero's note cleaner.
# Build from the root of this repository, with the zotero-schema submodule
# checked out:  docker build -f pangur/Dockerfile .
FROM php:8.4-apache

RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        libmemcached-dev zlib1g-dev libssl-dev libicu-dev libzip-dev \
        mariadb-client nodejs npm git unzip curl ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && ln -sf /usr/bin/mariadb /usr/local/bin/mysql

RUN docker-php-ext-install -j"$(nproc)" mysqli pdo_mysql intl zip pcntl \
    && pecl install igbinary msgpack redis \
    && pecl install --configureoptions 'enable-memcached-igbinary="yes" enable-memcached-msgpack="yes" enable-memcached-json="yes"' memcached \
    && docker-php-ext-enable igbinary msgpack redis memcached

# Short open tags because the dataserver's code uses `<?`. opcache does not
# look for changed files, so rebuild the image to change code.
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && { \
        echo 'short_open_tag = On'; \
        echo 'memory_limit = 1G'; \
        echo 'max_execution_time = 300'; \
        echo 'display_errors = Off'; \
        echo 'error_reporting = E_ALL & ~E_NOTICE & ~E_STRICT & ~E_DEPRECATED'; \
        echo 'session.upload_progress.enabled = 0'; \
        echo 'expose_php = Off'; \
        echo 'opcache.enable = 1'; \
        echo 'opcache.validate_timestamps = 0'; \
    } > "$PHP_INI_DIR/conf.d/zz-zotero.ini"

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

RUN a2enmod headers rewrite && a2dissite 000-default
COPY pangur/zotero.conf /etc/apache2/sites-available/
RUN a2ensite zotero

COPY . /var/www/zotero/
RUN cd /var/www/zotero && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --optimize-autoloader

# Zend Framework 1 (New BSD licence), which the dataserver expects in include/Zend
RUN curl -fsSL https://github.com/zendframework/zf1/archive/refs/tags/release-1.12.20.tar.gz \
    | tar -xz -C /var/www/zotero/include --strip-components=2 zf1-release-1.12.20/library/Zend

# Zotero's note cleaner, unmodified
RUN git clone -q https://github.com/zotero/tinymce-clean-server.git /var/www/tinymce-clean-server \
    && cd /var/www/tinymce-clean-server \
    && git checkout -q 5be2a0d367133b728872bee9975beed1c9e74898 \
    && npm install --omit=dev --no-audit --no-fund

# The Debian client checks TLS by default, and MySQL here is plain on a private network
RUN mkdir -p /etc/mysql/conf.d && printf '[client]\nskip-ssl\n' > /etc/mysql/conf.d/zotero.cnf

RUN cp /var/www/zotero/pangur/config.inc.php /var/www/zotero/pangur/dbconnect.inc.php /var/www/zotero/include/config/ \
    && mkdir -p /var/www/zotero/errors /var/www/zotero/tmp \
    && chown -R www-data:www-data /var/www/zotero/errors /var/www/zotero/tmp

EXPOSE 80/tcp
ENTRYPOINT ["/var/www/zotero/pangur/entrypoint.sh"]
