ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-cli

# PIE (successor of PECL, which PHP 8.6 images no longer ship) installs Xdebug.
COPY --from=ghcr.io/php/pie:bin /pie /usr/local/bin/pie

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libtool libpq-dev netcat-openbsd socat $PHPIZE_DEPS \
    && docker-php-ext-install pdo pdo_pgsql \
    # No stable Xdebug supports PHP 8.6 yet (3.5 stops at 8.5): use the pre-release there.
    && if php -r 'exit(PHP_VERSION_ID >= 80600 ? 0 : 1);'; then \
        pie install 'xdebug/xdebug:@alpha'; \
      else \
        pie install xdebug/xdebug; \
      fi \
    && { \
        echo "xdebug.mode=debug,develop"; \
        echo "xdebug.start_with_request=yes"; \
        echo "xdebug.client_host=host.docker.internal"; \
        echo "xdebug.client_port=9003"; \
      } > /usr/local/etc/php/conf.d/99-xdebug.ini \
    && curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer \
    && curl -sS https://get.symfony.com/cli/installer | bash \
    && mv "$(find /root/.config/symfony-cli /root/.symfony5 /root/.symfony -path '*/bin/symfony' -type f 2>/dev/null | head -n1)" /usr/local/bin/symfony \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/* /root/.symfony* /root/.config/symfony-cli

WORKDIR /app

COPY symfony-entrypoint.sh /usr/local/bin/symfony-entrypoint.sh
RUN chmod +x /usr/local/bin/symfony-entrypoint.sh

CMD ["/usr/local/bin/symfony-entrypoint.sh"]
