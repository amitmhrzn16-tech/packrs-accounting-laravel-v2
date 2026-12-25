#!/bin/sh
#
# Runs on the production host in a step of its own, after a deploy has finished.
#
# Sets up the onboarding system (packrs-onboarding-funnel) beside this app: its
# own folder, its own database, its own settings. This app's database and .env
# are not read or changed. All it adds here is public/onboarding-server, a small
# folder that hands requests to it. After the first run it updates itself from
# its own repo, by cron.
#
# The step may fail without failing the deploy: this app is already up by then.

set -eu

REPO="git@github.com:amitmhrzn16-tech/packrs-onboarding-funnel.git"
FIRST="https://frontend-peach-alpha-40.vercel.app" # where Vercel publishes the pages
OWN="https://jobs.packrscourier.com.np"            # the same pages under our own name
MINE="https://accounts.packrscourier.com.np" # vercel.json there names it too
HERE="$(cd "$DEPLOY_PATH" && pwd)"
DOOR="$HERE/public/onboarding-server"
[ -f "$HERE/artisan" ] || { echo "Onboarding: DEPLOY_PATH is not the accounting app."; exit 1; }

# Our own name, from the first run that finds the pages under it. Kept after that,
# so a name that does not answer for a minute does not send new links back.
FILE="$HERE/storage/app/private/onboarding-set-up.json"
PAGES="$FIRST"
if grep -qF "\"pages\":\"$OWN\"" "$FILE" 2>/dev/null \
  || curl -s --max-time 20 "$OWN/login" 2>/dev/null | grep -qF '<title>Packrs Onboarding</title>'; then
  PAGES="$OWN"
fi
echo "Onboarding's pages: $PAGES"

# Outside anything the web server shows. Kept once chosen.
APP=""
for place in "$HERE/../private_html" "$HERE/.." "$HOME"; do
  [ -d "$place" ] || continue
  place="$(cd "$place" && pwd)"
  [ -f "$place/packrs-onboarding/artisan" ] && { APP="$place/packrs-onboarding"; break; }
done
if [ -z "$APP" ]; then
  for place in "$HERE/../private_html" "$HERE/.." "$HOME"; do
    [ -d "$place" ] && [ -w "$place" ] || continue
    APP="$(cd "$place" && pwd)/packrs-onboarding"
    break
  done
fi
[ -n "$APP" ] || { echo "Onboarding: no folder to put it in."; exit 1; }

if [ ! -f "$APP/artisan" ]; then
  if ! GIT_TERMINAL_PROMPT=0 git clone -q --branch main "$REPO" "$APP"; then
    # GitHub ties a deploy key to one repo, so this one may need its own.
    KEY="$HOME/.ssh/packrs_onboarding"
    mkdir -p "$HOME/.ssh" && chmod 700 "$HOME/.ssh"
    [ -f "$KEY" ] || ssh-keygen -q -t ed25519 -N "" -C "onboarding server, read only" -f "$KEY"
    SSH="ssh -i $KEY -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new"
    if ! GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND="$SSH" git clone -q --branch main "$REPO" "$APP"; then
      echo "Onboarding: this server may not read its repo yet. Add this key there"
      echo "(Settings > Deploy keys, leave write access off), then run Deploy again:"
      cat "$KEY.pub"
      exit 1
    fi
    git -C "$APP" config core.sshCommand "$SSH"
  fi
else
  git -C "$APP" checkout -q -- .
  git -C "$APP" pull -q --ff-only origin main
fi

ONBOARDING_URL="$PAGES" ADMIN_EMAIL="${ONBOARDING_ADMIN_EMAIL:-}" ADMIN_PASSWORD="${ONBOARDING_ADMIN_PASSWORD:-}" \
  sh "$APP/deploy/server.sh"

# The door. SCRIPT_NAME is set by hand because it is what tells Laravel to leave
# /onboarding-server out of the path, wherever this server's web root is.
mkdir -p "$DOOR"
cat > "$DOOR/index.php" <<PHP
<?php
\$_SERVER['SCRIPT_NAME'] = \$_SERVER['PHP_SELF'] = '/onboarding-server/index.php';
\$_SERVER['SCRIPT_FILENAME'] = __FILE__;
require '$APP/public/index.php';
PHP
cp "$APP/public/.htaccess" "$DOOR/.htaccess"
ln -sfn "$APP/storage/app/public" "$DOOR/storage"

# Answers only if the folder, the web server's rights and the database all work.
# The sign-in is made up: 401 or 422 means it looked, 500 means it could not save.
ask() { curl -s -o /tmp/onboarding.$$ -w '%{http_code}' --max-time 20 -H 'Accept: application/json' "$@" || true; }
FORM="$(ask "$MINE/onboarding-server/api/form-schema")"
head -c 1 /tmp/onboarding.$$ 2>/dev/null | grep -q '[[{]' || FORM="$FORM, not from onboarding"
SIGN="$(ask -X POST -d 'email=nobody@example.com&password=check' "$MINE/onboarding-server/api/auth/login")"
rm -f /tmp/onboarding.$$
case "$FORM/$SIGN" in
  200/401|200/422) echo "Onboarding answers at $MINE/onboarding-server" ;;
  *)
    rm -rf "$DOOR"
    echo "Onboarding does not answer properly (form: $FORM, sign-in: $SIGN), so its address was taken away again."
    exit 1 ;;
esac

# What HR > Onboarding here signs a set-up with (App\Services\Hr\OnboardingSetUp).
# For the web server's group and nobody else. Never print it: these logs are read.
KEY="$(sed -n 's/^SETUP_KEY=//p' "$APP/.env")"
if [ -n "$KEY" ] && (umask 077; printf '{"server":"%s","pages":"%s","was":["%s"],"key":"%s"}' "$MINE/onboarding-server" "$PAGES" "$FIRST" "$KEY" > "$FILE.new") \
  && chgrp www-data "$FILE.new" && chmod 640 "$FILE.new"; then
  mv -f "$FILE.new" "$FILE"
  echo "Onboarding can be set up from HR, Onboarding."
else
  rm -f "$FILE.new"
  echo "Onboarding can not be set up from HR, Onboarding: its key could not be handed over."
fi
