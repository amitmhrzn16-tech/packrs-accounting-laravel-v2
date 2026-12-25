#!/bin/sh
#
# Runs on the production host in a step of its own, after a deploy has finished.
#
# Brings the onboarding system (packrs-onboarding-funnel) up to date. The site
# people use, OWN below, is an application of its own on this server and not a
# git checkout. So a checkout is kept beside this app, and its deploy/server.sh
# puts each new version on that site, after a backup. By cron too, so it does
# not need this step to stay up to date. This app's database and .env are not
# read or changed.
#
# The step may fail without failing the deploy: this app is already up by then.

set -eu

REPO="git@github.com:amitmhrzn16-tech/packrs-onboarding-funnel.git"
OWN="https://onboarding.packrscourier.com.np"
FIRST="https://frontend-peach-alpha-40.vercel.app" # where its pages were before; forwards to OWN
HERE="$(cd "$DEPLOY_PATH" && pwd -P)"
[ -f "$HERE/artisan" ] || { echo "Onboarding: DEPLOY_PATH is not the accounting app."; exit 1; }
FILE="$HERE/storage/app/private/onboarding-set-up.json"

# The site is known by its code and its own address.
SITE=""
for d in "$HERE"/../../*/public_html "$HERE"/../../*/public_html/*; do
  [ -f "$d/artisan" ] && [ -f "$d/app/Models/Lead.php" ] || continue
  grep -q '^APP_URL=.*//onboarding\.packrscourier\.com\.np' "$d/.env" 2>/dev/null || continue
  SITE="$(cd "$d" && pwd -P)"
done
[ -n "$SITE" ] || { echo "Onboarding: its site was not found on this server. Nothing was changed."; exit 1; }
KEEP="$(cd "$SITE/../private_html" && pwd -P)/onboarding-backups"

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

[ ! -f "$APP/.env" ] || grep -q '^PUBLISH_TO=' "$APP/.env" || printf 'PUBLISH_TO="%s"\nPUBLISH_BACKUPS="%s"\n' "$SITE" "$KEEP" >> "$APP/.env"
# What it says can name folders, and these logs are public.
if ! ONBOARDING_URL="$OWN" sh "$APP/deploy/server.sh" > "$APP/storage/logs/deploy.log" 2>&1; then
  echo "Onboarding: the update stopped, and its site keeps the version it had. The reason is on the server."
  exit 1
fi

# Answers only if the folder, the web server's rights and the database all work.
# The sign-in is made up: 401 or 422 means it looked, 500 means it could not save.
ask() { curl -s -o /tmp/onboarding.$$ -w '%{http_code}' --max-time 20 -H 'Accept: application/json' "$@" || true; }
FORM="$(ask "$OWN/api/form-schema")"
head -c 1 /tmp/onboarding.$$ 2>/dev/null | grep -q '[[{]' || FORM="$FORM, not from onboarding"
SIGN="$(ask -X POST -d 'email=nobody@example.com&password=check' "$OWN/api/auth/login")"
rm -f /tmp/onboarding.$$
case "$FORM/$SIGN" in
  200/401|200/422) echo "Onboarding answers at $OWN" ;;
  *) echo "Onboarding does not answer properly (form: $FORM, sign-in: $SIGN)."; exit 1 ;;
esac

# The way in from before, through this app's own address. Nothing uses it now.
DOOR="$HERE/public/onboarding-server"
rm -f "$DOOR/index.php" "$DOOR/.htaccess" "$DOOR/storage"
[ ! -d "$DOOR" ] || rmdir "$DOOR"

# What HR > Onboarding here signs a set-up with (App\Services\Hr\OnboardingSetUp).
# For the web server's group and nobody else. Never print it: these logs are read.
KEY="$(sed -n 's/^SETUP_KEY=//p' "$SITE/.env")"
if [ -n "$KEY" ] && (umask 077; printf '{"server":"%s","pages":"%s","was":["%s"],"key":"%s"}' "$OWN" "$OWN" "$FIRST" "$KEY" > "$FILE.new") \
  && chgrp www-data "$FILE.new" && chmod 640 "$FILE.new"; then
  mv -f "$FILE.new" "$FILE"
  echo "Onboarding can be set up from HR, Onboarding."
else
  rm -f "$FILE.new"
  echo "Onboarding can not be set up from HR, Onboarding: its key could not be handed over."
fi
