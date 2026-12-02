#!/bin/bash

rm -rf composer.phar
wget https://github.com/composer/composer/releases/latest/download/composer.phar -O composer.phar || exit 1
php composer.phar install -vvv || exit 1
git submodule update --init --recursive --force && php scripts/prepare-admin.php || exit 1
php artisan xboard:install || exit 1

if [ -f "/etc/init.d/bt" ] || [ -f "/.dockerenv" ]; then
  chown -R www:www $(pwd);
fi

if [ -d ".docker/.data" ]; then
  chmod -R 777 .docker/.data
fi
