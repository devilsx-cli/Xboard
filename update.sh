#!/bin/sh
# Run from the existing Linux installation as the site owner.
set -eu

fail() { printf '%s\n' "$1" >&2; exit 1; }

[ -f artisan ] && [ -f composer.lock ] && [ -s .env ] ||
    fail '请在已安装的 Xboard 目录执行，并检查原站 .env。'
command -v git >/dev/null 2>&1 || fail '请先安装 Git。'
command -v php >/dev/null 2>&1 || fail '请先配置 PHP CLI。'

# aaPanel commonly owns the checkout as www, even when the terminal is root.
if [ "$(id -u)" = 0 ] && [ -d .git ] && [ "$(stat -c %U .git)" = www ]; then
    exec runuser -u www -- env PATH="$PATH" sh ./update.sh
fi

prefix=$(git rev-parse --show-prefix) || fail '请检查仓库目录和执行账号。'
[ -z "$prefix" ] || fail '请进入 Xboard 仓库根目录执行。'
[ "$(git branch --show-current)" = master ] || fail '当前分支不是 master，请先核对更新来源。'
git diff --quiet --ignore-submodules=untracked HEAD -- ||
    fail '发现本地源码或后台改动。请用 git status 核对并保留修改后再更新。'
git fetch origin master
git merge-base --is-ancestor HEAD FETCH_HEAD ||
    fail '当前版本无法快进到目标版本。请核对提交历史，原有代码已保留。'
git merge --ff-only FETCH_HEAD
sh scripts/install-dependencies.sh
php artisan xboard:update
if [ "$(id -u)" = 0 ] && [ -e /etc/init.d/bt ]; then
    chown -R www:www storage bootstrap/cache plugins
fi
