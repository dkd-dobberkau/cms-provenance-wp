#!/usr/bin/env bash
# Prepare an official php:<version>-cli image (Debian) for the CI jobs:
# system packages, PHP extensions, Composer, WP-CLI and uv.
# Usage: ci/prepare-php-image.sh [--with-site]   (--with-site: also WP-CLI, mysqli, uv)

set -euo pipefail

WITH_SITE=0
[ "${1:-}" = "--with-site" ] && WITH_SITE=1

export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq --no-install-recommends git unzip curl ca-certificates libicu-dev libzip-dev >/dev/null
rm -rf /var/lib/apt/lists/*

# mbstring, sodium and dom ship with the official images; intl and zip do not.
docker-php-ext-install -j"$(nproc)" intl zip >/dev/null
[ "$WITH_SITE" = 1 ] && docker-php-ext-install -j"$(nproc)" mysqli >/dev/null

curl -sSfL https://getcomposer.org/installer | php -- --quiet --install-dir=/usr/local/bin --filename=composer

if [ "$WITH_SITE" = 1 ]; then
    curl -sSfLo /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
    chmod +x /usr/local/bin/wp
    curl -sSfL https://astral.sh/uv/install.sh | env UV_INSTALL_DIR=/usr/local/bin UV_NO_MODIFY_PATH=1 sh >/dev/null
fi

php -v | head -1
php -m | grep -Ei '^(dom|intl|mbstring|sodium|mysqli)$' | tr '\n' ' '; echo
