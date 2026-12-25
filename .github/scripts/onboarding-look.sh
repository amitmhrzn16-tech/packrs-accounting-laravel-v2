#!/bin/sh
# Gives the real onboarding site the connection to accounting that the second,
# empty system beside accounting has, and tests it there. These logs are
# public: no paths, names, settings or counts.
set -eu
HERE="$(cd "$DEPLOY_PATH" && pwd -P)"
CLONE="$(cd "$HERE/../private_html/packrs-onboarding" && pwd -P)"
SITE="$(sed -n 's/^PUBLISH_TO=//p' "$CLONE/.env" | tr -d '"')"
grep -q '^APP_URL=.*//onboarding\.packrscourier\.com\.np' "$SITE/.env" || { echo "The site was not found."; exit 1; }
cat > "$SITE/../private_html/onboarding-backups/connect.php" <<'PHP'
<?php
// php connect.php <app folder> give|take
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\AccountingLink; use App\Services\AccountingApp; use Illuminate\Support\Facades\Http;
$own = 'https://onboarding.packrscourier.com.np';
if ($argv[2] === 'give') {
    $l = AccountingLink::current();
    echo $l ? json_encode(['url' => $l->url, 'key' => $l->key, 'empty' => ! App\Models\Lead::exists() && ! App\Models\JoiningLink::exists() && ! App\Models\HiringLink::exists()]) : '';
    exit;
}
$in = json_decode((string) stream_get_contents(STDIN), true);
if (! $in) { fwrite(STDERR, "The second system has no connection.\n"); exit(1); }
echo 'The second system holds nothing of its own: '.($in['empty'] ? 'yes' : 'NO')."\n";
if (AccountingLink::current()) { echo "The site has a connection already. It was left alone.\n"; }
else { AccountingLink::connect(base64_encode(json_encode(['url' => $in['url'], 'key' => $in['key']])), $own); echo "The site has the connection now.\n"; }
$l = AccountingLink::current();
foreach (['summary', 'links', 'jobs'] as $p) {
    $t = (string) time(); $path = "api/hr-link/$p";
    $r = Http::timeout(20)->withHeaders(['Accept' => 'application/json', AccountingApp::TIME_HEADER => $t, AccountingApp::SIGNATURE_HEADER => AccountingApp::signature($l->key, $t, 'GET', $path, '')])->get("$own/$path");
    echo "Asked the way accounting asks, $p: {$r->status()}\n";
}
PHP
C="$SITE/../private_html/onboarding-backups/connect.php"
umask 002
php "$C" "$CLONE" give 2>/dev/null | php "$C" "$SITE" take 2>&1 | grep -v ' at /' | cut -c1-160
echo "Version: $(cut -c1-7 "$SITE/storage/app/version")"
