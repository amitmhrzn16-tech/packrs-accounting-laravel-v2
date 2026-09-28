#!/bin/sh
#
# Runs on the production host, shipped there by appleboy/ssh-action.
#
# This lives in a file rather than inline in deploy.yml so the workflow can
# invoke it twice — a transient SSH failure gets one retry, and duplicating an
# 80-line script inside the YAML to achieve that would be far worse.
#
# Every step must therefore be safe to run twice in a row. It already is: the
# git reset/pull, composer, npm, migrate and cron steps are all idempotent, and
# a half-finished first attempt that left the app in maintenance mode is
# repaired by the second attempt running through to `php artisan up`.

set -eu

cd "$DEPLOY_PATH"

if [ ! -f artisan ]; then
  echo "DEPLOY_PATH must point to the Laravel project root."
  exit 1
fi

# Does this server's PHP satisfy what the release needs?
#
# Asked first, before anything else touches the box, because of how #283
# actually failed: five deploys in a row died deep inside composer with a
# platform_check stack trace, after `artisan down` had already thrown one of
# its own, and the reason — the server was on 8.2 while the release wanted
# 8.3 — was four screens into the log. This says it in one line, before the
# app is put down and before a pull half-updates the checkout.
#
# Run through PHP itself rather than the shell so composer.json is parsed
# properly, and without touching vendor/ so it still works when vendor is
# exactly the thing that is broken. A constraint it cannot read is not a
# reason to block a deploy, so anything unparseable just skips the check.
required_php=$(php -r '
$file = "composer.json";
if (! is_readable($file)) { exit; }
$json = json_decode((string) file_get_contents($file), true);
if (! is_array($json)) { exit; }
$wanted = [];
// The floor the code declares, e.g. "^8.2" or ">=8.2 <8.5".
if (preg_match("/(\d+\.\d+(\.\d+)?)/", (string) ($json["require"]["php"] ?? ""), $m)) {
    $wanted[] = $m[1];
}
// And the platform the lock was resolved against, which is the stricter of
// the two whenever it is set: packages may have been chosen for it.
if (preg_match("/(\d+\.\d+(\.\d+)?)/", (string) ($json["config"]["platform"]["php"] ?? ""), $m)) {
    $wanted[] = $m[1];
}
usort($wanted, "version_compare");
echo end($wanted) ?: "";
' 2>/dev/null || true)

if [ -n "${required_php:-}" ]; then
  running_php=$(php -r 'echo PHP_VERSION;')
  if ! php -r 'exit(version_compare(PHP_VERSION, $argv[1], ">=") ? 0 : 1);' "$required_php"; then
    echo "==============================================================="
    echo " Deploy stopped before changing anything."
    echo ""
    echo " This release needs PHP >= ${required_php}."
    echo " This server is running PHP ${running_php}."
    echo ""
    echo " Nothing has been pulled, installed or migrated, and the app is"
    echo " still serving whatever was deployed before."
    echo ""
    echo " Fix it in one of two ways:"
    echo "   - raise the server's PHP to ${required_php} or newer"
    echo "     (Cloudways: Settings & Packages -> Packages -> PHP), then"
    echo "     re-run this deploy; or"
    echo "   - lower the floor in composer.json and composer.lock to a"
    echo "     version this server has, and deploy that."
    echo ""
    echo " Worth knowing which one moved: if the code's floor did not change"
    echo " recently, the server's PHP did."
    echo "==============================================================="
    exit 1
  fi
  echo "PHP ${running_php} satisfies the required ${required_php}."
fi

php artisan down --retry=60 || true

cleanup() {
  php artisan up || true
}
trap cleanup EXIT

git fetch --prune origin
git checkout main

# Previous deploys ran `npm run build` on this server, so the
# tracked `public/build/` files end up modified-in-place vs
# git's HEAD, and any new commit that touches build artifacts
# makes `git pull --ff-only` refuse to overwrite them. Discard
# those local diffs and any untracked build leftovers (chunks
# from previous hash-named outputs) before pulling so the pull
# always fast-forwards cleanly.
git checkout -- .
git clean -fd public/build || true

git pull --ff-only origin main

composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

cd frontend
npm ci
npm run build
cd ..

php artisan migrate --force
php artisan storage:link || true

# Relocate any legacy public-disk attachments to private storage and
# backfill their company_id. Idempotent: only un-migrated rows are
# processed, so this is a no-op once everything has moved. Non-fatal
# — a hiccup here must never abort the deploy.
php artisan attachments:secure-legacy || true

# Files written by this deploy user (e.g. by secure-legacy) default
# to 0600, which php-fpm (www-data) can't read — attachment
# downloads then 500. Make private storage readable by the web user.
chmod -R u+rwX,go+rX storage/app/private 2>/dev/null || true

# The server's .env isn't tracked, so flipping CACHE_STORE in the
# repo doesn't reach production on its own. The file store keeps
# its data on Cloudways network block storage, where concurrent
# php-fpm workers race between is_file() and fopen() and spray
# "Failed to open stream" warnings every time a rate-limiter or
# spatie.permission.cache entry expires. Move to the database
# store — atomic, and `migrate --force` above guarantees the
# `cache` table exists. Idempotent: the grep guard makes this a
# no-op once the line has been rewritten.
if grep -q '^CACHE_STORE=file[[:space:]]*$' .env; then
  sed -i 's/^CACHE_STORE=file[[:space:]]*$/CACHE_STORE=database/' .env
  echo "Switched CACHE_STORE from file to database in .env"
fi

# Rebuild the compiled artefacts, but deliberately NOT the application cache.
# This was `optimize:clear`, which also runs `cache:clear` and empties the whole
# store on every deploy — including the scheduler's withoutOverlapping mutexes.
# Moving the store to the database above is what ends the fopen race; dropping
# the blanket clear stops the churn that rode along with it.
#
# A deploy needs fresh config, routes and views, not an empty data cache.
# `config:cache` and `view:cache` clear before rebuilding, so the only thing
# dropped is what genuinely went stale. If a release ever does need the data
# cache emptied, run `cache:clear` for that release rather than making every
# deploy pay for it.
php artisan clear-compiled
php artisan route:clear || true
php artisan event:clear || true
php artisan config:cache
php artisan view:cache
php artisan queue:restart

# Ensure the Laravel scheduler runs every minute via cron, so
# scheduled jobs (e.g. marketing:sync-cod-cashouts) actually fire.
# Idempotent: our managed line is tagged with a marker and replaced
# in place, so repeated deploys never stack duplicates. Non-fatal —
# a locked-down crontab must never abort the deploy.
if command -v crontab >/dev/null 2>&1; then
  APP_DIR="$(pwd)"
  PHP_BIN="$(command -v php)"
  CRON_MARKER="# packrs-laravel-scheduler"
  CRON_LINE="* * * * * cd \"$APP_DIR\" && \"$PHP_BIN\" artisan schedule:run >> /dev/null 2>&1 $CRON_MARKER"
  if { crontab -l 2>/dev/null | grep -vF "$CRON_MARKER" || true; echo "$CRON_LINE"; } | crontab -; then
    echo "Scheduler cron ensured: $CRON_LINE"
  else
    echo "WARNING: could not install scheduler cron (crontab not permitted for this user?)."
  fi
else
  echo "WARNING: crontab not available on host; install the scheduler cron manually."
fi

php artisan up
trap - EXIT
