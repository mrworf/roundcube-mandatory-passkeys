# SPDX-License-Identifier: GPL-3.0-or-later
FROM composer:2 AS build
WORKDIR /extension
COPY composer.* ./
RUN composer install --ignore-platform-req=ext-pdo_pgsql --no-dev --no-interaction --no-plugins --no-scripts
COPY bin/passkeys.php bin/
COPY localization localization
COPY src src
COPY LICENSE passkeys.php client.js style.css ./
