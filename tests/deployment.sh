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
echo "$*" >> "$CALLS"
if [ "$1" = artisan ]; then exit "${MIGRATE_STATUS:-0}"; fi
SH
chmod +x "$tmp/bin/php"
export PATH="$tmp/bin:$PATH" CALLS="$tmp/calls"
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
