#!/bin/sh
# Run from the project root. All Git operations use disposable local repositories.
set -eu
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
export GIT_AUTHOR_NAME=Test GIT_COMMITTER_NAME=Test
export GIT_AUTHOR_EMAIL=test@example.invalid GIT_COMMITTER_EMAIL=test@example.invalid
mkdir "$tmp/bin"
cat > "$tmp/bin/php" <<'SH'
#!/bin/sh
if [ "$1" = -r ]; then echo true; exit 0; fi
echo "$*" >> "$CALLS"
if [ "$1" = artisan ]; then exit "${MIGRATE_STATUS:-0}"; fi
if [ "$1" = ./www/artisan ]; then
    echo "drivers $CACHE_DRIVER $QUEUE_CONNECTION $SESSION_DRIVER" >> "$CALLS"
    exit "${MIGRATE_STATUS:-0}"
fi
SH
chmod +x "$tmp/bin/php"
export PATH="$tmp/bin:$PATH" CALLS="$tmp/calls"
# Run the image's entrypoint in a disposable root without changing host ownership.
sed -e 's|/www|./www|g' -e 's|/proc/meminfo|./meminfo|g' -e '/^chown /d' .docker/entrypoint.sh > "$tmp/entrypoint.sh"
(
    cd "$tmp"
    echo 'MemAvailable: 1048576 kB' > meminfo
    mkdir -p www/storage/logs
    printf '%s\n' '#!/bin/sh' 'echo PONG' > bin/redis-cli
    chmod +x bin/redis-cli
    sh entrypoint.sh touch uninstalled >/dev/null
    test -e uninstalled
    test ! -e "$CALLS"
    echo INSTALLED=1 > www/.env
    sh entrypoint.sh touch started >/dev/null
    test -e started
    grep -Fxq './www/artisan xboard:update --no-interaction' "$CALLS"
    grep -q '^drivers array sync array$' "$CALLS"
    echo REDIS_HOST=redis >> www/.env
    CACHE_DRIVER=redis QUEUE_CONNECTION=redis SESSION_DRIVER=redis sh entrypoint.sh true >/dev/null
    grep -q '^drivers redis redis redis$' "$CALLS"
    status=0
    MIGRATE_STATUS=20 sh entrypoint.sh touch failed >/dev/null || status=$?
    test "$status" = 20
    test ! -e failed
    test "$(grep -c '^./www/artisan xboard:update' "$CALLS")" = 3
    echo 'Docker entrypoint checks passed.'
)
git init -q -b master "$tmp/upstream"
cp update.sh "$tmp/upstream/"
mkdir "$tmp/upstream/scripts"
cp scripts/install-dependencies.sh "$tmp/upstream/scripts/"
touch "$tmp/upstream/artisan" "$tmp/upstream/composer.lock"
git -C "$tmp/upstream" add .
git -C "$tmp/upstream" commit -qm baseline
git clone -q "$tmp/upstream" "$tmp/site with spaces"
cd "$tmp/site with spaces"
echo INSTALLED=1 > .env
echo fixture > composer.phar
echo upstream > "$tmp/upstream/artisan"
git -C "$tmp/upstream" commit -qam upgrade
sh update.sh
test "$(cat artisan)" = upstream
test "$(cat .env)" = INSTALLED=1
grep -q '^scripts/prepare-admin.php$' "$CALLS"
grep -q '^artisan xboard:update$' "$CALLS"
sh update.sh
status=0
MIGRATE_STATUS=20 sh update.sh || status=$?
test "$status" = 20
echo custom > artisan
if sh update.sh; then exit 1; fi
test "$(cat artisan)" = custom
git add artisan
git commit -qm custom
if sh update.sh; then exit 1; fi
test "$(cat artisan)" = custom
echo 'Native update checks passed.'
