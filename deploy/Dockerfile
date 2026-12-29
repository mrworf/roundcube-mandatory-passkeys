# SPDX-License-Identifier: GPL-3.0-or-later
FROM composer:2 AS build
WORKDIR /extension
COPY composer.* ./
RUN composer install --ignore-platform-req=ext-pdo_pgsql --no-dev --no-interaction --no-plugins --no-scripts
COPY bin/passkeys.php bin/
COPY localization localization
COPY src src
COPY LICENSE passkeys.php client.js style.css ./
FROM roundcube/roundcubemail:1.7.7-apache@sha256:b8aacdf414af64f9d5dd457189fbbca24421f85560a03113ccb22289cc9b595d
COPY --from=build /extension /usr/src/roundcubemail/plugins/passkeys
COPY deploy/check.php /opt/check.php
COPY deploy/guard.conf /etc/apache2/conf-enabled/guard.conf
COPY deploy/config.php /var/roundcube/config/security.php
ENV PASSKEYS_CONFIG=/etc/passkeys/settings.php
RUN printf 'display_errors=Off\nzend.exception_ignore_args=On\nsession.cookie_httponly=On\n' > /usr/local/etc/php/conf.d/mandatory.ini
# Native Roundcube URLs can include request tokens. Exclude queries and referrers.
RUN sed -i 's@^\s*CustomLog .*@CustomLog /proc/self/fd/1 "%t %m %U %>s"@' /etc/apache2/sites-available/000-default.conf
COPY deploy/host.php /opt/mp-host.php
COPY deploy/database.php /opt/mp-database.php
COPY deploy/prepare-web.sh /entrypoint-tasks/pre-setup/10-passkeys
COPY deploy/protect-web.sh /entrypoint-tasks/post-setup/90-passkeys
ARG SOURCE_REVISION
LABEL org.opencontainers.image.source="https://github.com/mrworf/roundcube-mandatory-passkeys" \
      org.opencontainers.image.revision="$SOURCE_REVISION"
