#!/bin/sh
set -eu
install -d -m 0750 -o root -g www-data /run/mp
install -m 0440 -o root -g www-data /run/secrets/mp_password /run/mp/web-password
