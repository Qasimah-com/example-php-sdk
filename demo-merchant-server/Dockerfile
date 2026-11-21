# Build from the repository root (docker-compose.yml does this): the image needs the SDK in
# sdks/php and the shared catalogue in sdks/demo-catalogue.json.
FROM composer:2 AS build
ENV COMPOSER_MIRROR_PATH_REPOS=1
WORKDIR /repo/sdks/php/examples/demo-merchant-server
COPY sdks/php/composer.json /repo/sdks/php/composer.json
COPY sdks/php/src /repo/sdks/php/src
COPY sdks/php/examples/demo-merchant-server/composer.json ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-autoloader
COPY sdks/php/examples/demo-merchant-server/server.php ./
COPY sdks/php/examples/demo-merchant-server/public ./public
COPY sdks/php/examples/demo-merchant-server/src ./src
RUN composer dump-autoload --no-dev --optimize

FROM php:8.3-cli-alpine
COPY --from=build /repo/sdks/php/examples/demo-merchant-server /repo/sdks/php/examples/demo-merchant-server
COPY sdks/demo-catalogue.json /repo/sdks/demo-catalogue.json
WORKDIR /repo/sdks/php/examples/demo-merchant-server
ENV HOST=0.0.0.0 PORT=4300
USER www-data
EXPOSE 4300
CMD ["php", "server.php"]
