#!/bin/sh
# Shared by the Linux installer and updater. Keep Composer's temporary files
# outside the web root, including on aaPanel hosts without a home for www.
set -eu
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
if [ -z "${COMPOSER_HOME:-}" ] && ! [ -w "${HOME:-/nonexistent}" ]; then
    export COMPOSER_HOME="$work/home"
fi

if [ ! -s composer.phar ] && ! command -v composer >/dev/null 2>&1; then
    wget -qO "$work/installer" https://getcomposer.org/installer
    wget -qO "$work/signature" https://composer.github.io/installer.sig
    expected=$(cat "$work/signature")
    actual=$(php -r 'echo hash_file("sha384", $argv[1]);' "$work/installer")
    [ "$actual" = "$expected" ] || { echo 'Composer 安装程序校验失败。' >&2; exit 1; }
    php "$work/installer" --2 --install-dir=. --filename=composer.phar
fi

if [ -s composer.phar ]; then
    php composer.phar install --no-interaction --prefer-dist
else
    composer install --no-interaction --prefer-dist
fi
git submodule update --init --recursive
php scripts/prepare-admin.php
