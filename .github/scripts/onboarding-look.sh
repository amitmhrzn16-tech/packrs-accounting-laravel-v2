#!/bin/sh
# Reads only: why the last update of the onboarding site stopped, and whether
# the site is whole. These logs are public: no full paths, names or settings.
set -u
HERE="$(cd "$DEPLOY_PATH" && pwd -P)"
CLONE="$(cd "$HERE/../private_html/packrs-onboarding" && pwd -P)"
for d in "$HERE"/../../*/public_html "$HERE"/../../*/public_html/*; do
  [ -f "$d/artisan" ] && [ -f "$d/app/Models/Lead.php" ] || continue
  grep -q '^APP_URL=.*//onboarding\.packrscourier\.com\.np' "$d/.env" 2>/dev/null || continue
  SITE="$(cd "$d" && pwd -P)"
done
KEEP="$(cd "$SITE/../private_html" && pwd -P)/onboarding-backups"
hide() { sed "s#$SITE#SITE#g; s#$KEEP#KEEP#g; s#$CLONE#CLONE#g; s#$HOME#HOME#g" | cut -c1-160; }
U=https://onboarding.packrscourier.com.np
for p in /login /api/form-schema /api/hr-link/summary; do echo "$p $(curl -s -o /dev/null -w '%{http_code}' --max-time 15 -H 'Accept: application/json' "$U$p")"; done
[ -e "$SITE/storage/framework/down" ] && echo "In maintenance." || echo "Not in maintenance."
echo "--- what it said"; grep -v 'npm\|rowsers' "$KEEP/last.err" | hide | sort | uniq -c | sort -rn | head -25
TO="$(ls -1d "$KEEP"/2*-* | tail -1)"
echo "--- backup"; for f in database.sql.gz code.tar.gz env; do [ -s "$TO/$f" ] && echo "$f is there" || echo "$f MISSING"; done
echo "--- code against the backup"; tar -dzf "$TO/code.tar.gz" -C "$SITE" 2>/dev/null | grep -i 'contents differ\|size differs' | sed 's/:.*//' | grep -v '^\./vendor' | head -40
echo "missing:"; tar -tzf "$TO/code.tar.gz" | grep -v '/$' | while read -r f; do [ -e "$SITE/$f" ] || [ -L "$SITE/$f" ] || echo "$f"; done | head
echo "new: $(cd "$CLONE" && git ls-files | grep -v '^storage\|^\.github' | while read -r f; do [ -e "$SITE/$f" ] && ! tar -tzf "$TO/code.tar.gz" "./$f" >/dev/null 2>&1 && echo "$f"; done | wc -l)"
cd "$SITE"; echo "--- database steps: $(php artisan migrate:status 2>/dev/null | grep -c Ran)"
