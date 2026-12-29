# SPDX-License-Identifier: GPL-3.0-or-later
FROM composer:2 AS composer
FROM roundcube/roundcubemail:1.7.7-apache@sha256:b8aacdf414af64f9d5dd457189fbbca24421f85560a03113ccb22289cc9b595d
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /suite
COPY composer.* ./
RUN composer install --no-interaction --no-scripts --no-plugins --no-dev
ENTRYPOINT ["php"]
