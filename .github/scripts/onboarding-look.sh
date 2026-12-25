#!/bin/sh
# Reads only. Is the folder of onboarding.packrscourier.com.np within reach of
# this user? These logs are public: no paths, names, settings or data in them.
set -u
HERE="$(cd "$DEPLOY_PATH" && pwd -P)"
yes() { "$@" >/dev/null 2>&1 && echo yes || echo no; }
echo "server user: $(case "$(id -un)" in master_*) echo master ;; *) echo one application ;; esac), in www-data: $(id -nG | tr ' ' '\n' | grep -qx www-data && echo yes || echo no)"
echo "folder depth: $(echo "$HERE" | tr -cd / | wc -c), home is inside applications: $(case "$HOME" in */applications*|*cloudwaysapps*) echo yes ;; *) echo no ;; esac)"
n=0
for d in "$HERE"/../../*/public_html "$HERE"/../../*/public_html/* "$HOME"/applications/*/public_html "$HOME"/applications/*/public_html/* \
         /home/master/applications/*/public_html /home/*/*/public_html /home/*/*/public_html/*; do
  [ -f "$d/artisan" ] || continue
  d="$(cd "$d" 2>/dev/null && pwd -P)" || continue
  case " ${SEEN:-} " in *" $d "*) continue ;; esac; SEEN="${SEEN:-} $d"
  [ "$d" = "$HERE" ] && continue
  if [ -f "$d/database/seeders/LeadStageSeeder.php" ] || [ -f "$d/app/Models/Lead.php" ] || grep -qi onboarding "$d/index.html" 2>/dev/null; then
    n=$((n + 1))
    echo "copy $n: Laravel app of the onboarding kind"
    echo "  can write: $(yes test -w "$d")  can read settings: $(yes test -r "$d/.env")  has git: $(yes test -d "$d/.git")  mine: $(yes test -O "$d")"
    [ -d "$d/.git" ] && echo "  version: $(git -c safe.directory='*' -C "$d" rev-parse --short HEAD 2>/dev/null || echo unreadable), changed files: $(git -c safe.directory='*' -C "$d" status --porcelain --untracked-files=no 2>/dev/null | wc -l)"
    echo "  database kind: $(sed -n 's/^DB_CONNECTION=//p' "$d/.env" 2>/dev/null | tr -cd a-z)  built pages: $(yes test -f "$d/public/spa/index.html")  packages: $(yes test -d "$d/vendor")"
    grep -q 'onboarding.packrscourier.com.np' "$d/.env" 2>/dev/null && echo "  its settings name onboarding.packrscourier.com.np"
  fi
done
echo "copies found: $n (not counting any folder it may not enter)"
echo "other applications visible: $(ls -d "$HERE"/../../*/public_html 2>/dev/null | wc -l)"
echo "tools: node $(node -v 2>/dev/null || echo none), npm $(npm -v 2>/dev/null || echo none), mysqldump $(yes command -v mysqldump), php $(php -r 'echo PHP_VERSION;')"
