#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
set -eu
cd "$(dirname "$0")"
umask 077
dir=${MP_SECRET_DIR:-secrets}
mkdir -p "$dir"
set -C
for role in mp_web mp_admin mp_cleanup_worker; do
    if [ ! -e "$dir/$role-password" ]; then
        openssl rand -hex 32 > "$dir/$role-password"
    fi
done
