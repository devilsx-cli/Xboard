#!/bin/sh
set -eu

[ -f artisan ] && [ -f composer.lock ] || { echo '请进入 Xboard 目录执行。' >&2; exit 1; }
if [ -s .env ]; then
    echo '站点已有配置，请先检查安装状态。已有站点请使用迁移或更新流程。' >&2
    exit 1
fi
if [ "$(id -u)" = 0 ] && [ -d .git ] && [ "$(stat -c %U .git)" = www ]; then
    exec runuser -u www -- env PATH="$PATH" sh ./init.sh
fi
sh scripts/install-dependencies.sh
php artisan xboard:install
if [ "$(id -u)" = 0 ] && [ -e /etc/init.d/bt ]; then
    chown www:www .env
    chown -R www:www storage bootstrap/cache plugins .docker/.data
fi
