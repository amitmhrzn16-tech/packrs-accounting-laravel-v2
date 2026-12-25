#!/bin/sh
# On the onboarding site: an account that still has the demo password from the
# old sign-in page can no longer sign in, and is signed out. No account is
# removed. These logs are public, so the result is printed sealed.
set -eu
HERE="$(cd "$DEPLOY_PATH" && pwd -P)"
CLONE="$(cd "$HERE/../private_html/packrs-onboarding" && pwd -P)"
SITE="$(sed -n 's/^PUBLISH_TO=//p' "$CLONE/.env" | tr -d '"')"
grep -q '^APP_URL=.*//onboarding\.packrscourier\.com\.np' "$SITE/.env" || { echo "The site was not found."; exit 1; }
umask 002
cat <<'PHP' | (cd "$SITE" && php 2>/dev/null) || { echo "It did not finish."; exit 1; }
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\User; use Illuminate\Support\Facades\DB;
$old = User::orderBy('id')->get()->filter(fn ($u) => password_verify('password', $u->password));
DB::transaction(fn () => $old->each(function ($u) { $u->forceFill(['is_active' => false])->save(); $u->tokens()->delete(); }));
$left = User::where('is_active', true)->get();
$bad = $left->filter(fn ($u) => password_verify('password', $u->password))->count();
openssl_public_encrypt(json_encode(['blocked' => $old->countBy('role'), 'left' => $left->countBy('role'), 'missed' => $bad]), $out, <<<'KEY'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAjWHRrOHuEW5WHyAZjFJN
5FET9iImhj91StVIoBBvnxW4x2I2e4hDZtSL5JdCNdOJCcZURmZzLDtf3lUOh0lq
/U2D4RlqiJf+fsbisKRyqdEA/5sir/bdMCZXJ0ICdtpHnDfbYQd3HfINh2z9GU7+
ep9g3JUV1neCGyuTZrOktEAyUJr0zPMp+oAb89mIP3Jj21m06q1U75yJkEC8X6E3
7/TsrcfaRC4xRcMpFCU83nyHomBj3BBpn6GQQ0wAgtMvu3JYmxfx+VVG6iJCui0/
mndnEUjPFXHld6EksoUMfbICrYBN+miRouaCeavZ8oe/17bqJV9f3qPJiLd4gvdX
XwIDAQAB
-----END PUBLIC KEY-----
KEY);
echo 'Finished. Result, sealed: '.base64_encode($out)."\n";
PHP
