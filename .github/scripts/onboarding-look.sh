#!/bin/sh
# Reads only. How onboarding.packrscourier.com.np is laid out. These logs are
# public: no paths, names, settings or data in them.
set -u
HERE="$(cd "$DEPLOY_PATH" && pwd -P)"
yes() { "$@" >/dev/null 2>&1 && echo yes || echo no; }
SITE=""
for d in "$HERE"/../../*/public_html "$HERE"/../../*/public_html/*; do
  [ -f "$d/artisan" ] && [ -f "$d/app/Models/Lead.php" ] || continue
  grep -q '^APP_URL=.*//onboarding\.packrscourier\.com\.np' "$d/.env" 2>/dev/null || continue
  [ -z "$SITE" ] || { echo "more than one"; exit 1; }
  SITE="$(cd "$d" && pwd -P)"
done
[ -n "$SITE" ] || { echo "none has it as APP_URL"; exit 1; }
cd "$SITE"
echo "is the web folder itself: $(yes test "$(basename "$SITE")" = public_html)"
UP="$(cd "$SITE" && while [ "$(basename "$PWD")" != public_html ] && [ "$PWD" != / ]; do cd ..; done; cd .. && pwd -P)"
echo "private folder: $(yes test -w "$UP/private_html")  git folder: $(yes test -d "$UP/git_repo/.git")  git version: $(git -c safe.directory='*' -C "$UP/git_repo" rev-parse --short HEAD 2>/dev/null || echo -)"
CLONE=""
for p in "$HERE/../private_html/packrs-onboarding" "$HERE/../packrs-onboarding" "$HOME/packrs-onboarding"; do [ -d "$p/.git" ] && CLONE="$(cd "$p" && pwd -P)" && break; done
echo "clone of the repo: $(yes test -n "$CLONE")"
if [ -n "$CLONE" ]; then
  for c in 98a1d25 e859d97 7bc869f 42ed1c0 3129739 eba308b 537d6f6 cafd217 9d13f50 0e7592e a067565; do
    n=0; for f in $(git -C "$CLONE" ls-tree -r --name-only "$c" -- app routes config database resources bootstrap public | grep -v ' '); do
      [ "$(git -C "$CLONE" rev-parse "$c:$f")" = "$(git hash-object "$f" 2>/dev/null)" ] || n=$((n + 1))
    done
    echo "  files unlike $c: $n"
  done
  echo "  files unlike 98a1d25, by name:"; for f in $(git -C "$CLONE" ls-tree -r --name-only 98a1d25); do [ "$(git -C "$CLONE" rev-parse "98a1d25:$f")" = "$(git hash-object "$f" 2>/dev/null)" ] || echo "    $f"; done | head -25
fi
echo "not writable: files $(find . -path ./node_modules -prune -o -type f ! -writable -print 2>/dev/null | wc -l), folders $(find . -path ./node_modules -prune -o -type d ! -writable -print 2>/dev/null | wc -l)"
echo "modes: $(stat -c '%a %G' . app public public/spa vendor storage | tr '\n' ';')"
echo "lock file as in the repo: $(yes sh -c "git -C '$CLONE' show main:composer.lock | cmp -s - composer.lock")"
echo "settings: $(grep -o '^[A-Z_]*=' .env | tr -d = | tr '\n' ' ')"
echo "cached settings: $(yes test -f bootstrap/cache/config.php)  storage link: $(yes test -L public/storage)"
echo "migrations: $(php artisan migrate:status --no-ansi 2>&1 | grep -c Ran) ran, $(php artisan migrate:status --no-ansi 2>&1 | grep -c Pending) waiting"
echo "has applicants: $(php artisan tinker --execute='echo App\Models\Lead::query()->exists() ? "yes" : "no";' 2>&1 | tail -1 | cut -c1-20)"
echo "free space MB: $(df -Pm . | awk 'NR==2{print $4}'), uploads MB: $(du -sm storage/app 2>/dev/null | cut -f1)"
echo "this user's cron: $(yes crontab -l), names it: $(crontab -l 2>/dev/null | grep -c "$SITE")"
