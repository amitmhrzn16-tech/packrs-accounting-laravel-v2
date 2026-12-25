#!/bin/sh
# Backs up and updates onboarding.packrscourier.com.np from the onboarding
# system's own folder on this server, and has it do that by itself from now on.
# These logs are public: no paths, names, settings or counts.
set -eu
HERE="$(cd "$DEPLOY_PATH" && pwd -P)"
CLONE="$(cd "$HERE/../private_html/packrs-onboarding" && pwd -P)"
SITE=""
for d in "$HERE"/../../*/public_html "$HERE"/../../*/public_html/*; do
  [ -f "$d/artisan" ] && [ -f "$d/app/Models/Lead.php" ] || continue
  grep -q '^APP_URL=.*//onboarding\.packrscourier\.com\.np' "$d/.env" 2>/dev/null || continue
  SITE="$(cd "$d" && pwd -P)"
done
[ -n "$SITE" ] && [ "$SITE" != "$CLONE" ] || { echo "The site was not found."; exit 1; }
KEEP="$(cd "$SITE/../private_html" && pwd -P)/onboarding-backups"

cd "$CLONE"
flock -w 240 storage/logs/update.lock sh -c 'git checkout -q -- . && git pull -q --ff-only origin main' 2>/dev/null || { echo "The newest version could not be fetched."; exit 1; }
[ -f deploy/site.sh ] || { echo "The newest version is not here."; exit 1; }
echo "Starting with $(git rev-parse --short HEAD)."

people() { (cd "$SITE" && php artisan tinker --execute='echo "n=".Illuminate\Support\Facades\DB::table("leads")->count()."/".Illuminate\Support\Facades\DB::table("users")->count();' 2>/dev/null) | grep -o 'n=[0-9/]*'; }
BEFORE="$(people)"; [ -n "$BEFORE" ] || { echo "The site's data could not be read. Nothing was changed."; exit 1; }

mkdir -p "$KEEP"; chmod 700 "$KEEP"
sh deploy/site.sh "$SITE" "$KEEP" 2>"$KEEP/last.err" || { echo "It stopped. What it said:"; grep -v "npm\|rowsers" "$KEEP/last.err" | sed "s#/[^ ]*/##g" | cut -c1-120 | sort | uniq | head -8; exit 1; }
[ "$(people)" = "$BEFORE" ] && echo "Applicants and accounts: the same as before." || echo "Applicants or accounts: not the same as before (somebody may have applied meanwhile)."

grep -q '^PUBLISH_TO=' .env || printf 'PUBLISH_TO="%s"\nPUBLISH_BACKUPS="%s"\n' "$SITE" "$KEEP" >> .env
sh deploy/server.sh >"$KEEP/server.log" 2>&1 && echo "From now on it updates from GitHub by itself." || echo "The update works, but the automatic updates were not set up."
crontab -l 2>/dev/null | grep '# packrs-onboarding' | grep -qF "$SITE" && echo "The minute-by-minute job runs for this site." || echo "The minute-by-minute job does not run for this site."
