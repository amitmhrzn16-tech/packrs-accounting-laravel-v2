#!/bin/sh
# Corrects the salary on the rider job, once, then reads the job posts. Printed sealed, because
# these logs are public. Run again to compare the posted salary with the ad.
set -eu
HERE="$(cd "$DEPLOY_PATH" && pwd -P)"
CLONE="$(cd "$HERE/../private_html/packrs-onboarding" && pwd -P)"
SITE="$(sed -n 's/^PUBLISH_TO=//p' "$CLONE/.env" | tr -d '"')"
for w in site:"$SITE" second:"$CLONE"; do
echo "== ${w%%:*}"
cat <<'PHP' | (cd "${w#*:}" && php 2>/dev/null) || echo "It did not finish."
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\JobPost; use App\Models\HiringLink; use App\Models\AccountingLink;
$job = JobPost::whereHas('hiringLink', fn ($q) => $q->where('slug', 'delivery-rider-hiyey4'))->first();
if ($job && substr_count($job->details, 'salary is 17000') === 1) { $job->update(['details' => str_replace('salary is 17000', 'salary is 30000', $job->details)]); }
$r = ['jobs' => JobPost::with('hiringLink')->latest('id')->limit(10)->get()->map(fn ($j) => [$j->details, $j->words(), $j->title, $j->role, $j->place, $j->last_date?->toDateString(), $j->is_open, $j->ad_state, $j->ad_budget, $j->created_via, (string) $j->created_at, $j->hiringLink?->slug, $j->hiringLink?->opens])->all(),
  'links' => HiringLink::count(), 'admins_on' => App\Models\User::where('role','admin')->where('is_active',true)->count(), 'joining' => App\Models\JoiningLink::count(), 'from_job' => App\Models\Lead::whereNotNull('hiring_link_id')->count(), 'connected' => (bool) AccountingLink::current(), 'last_ok' => (string) AccountingLink::current()?->last_ok_at];
foreach (str_split(json_encode($r), 200) as $part) { openssl_public_encrypt($part, $out, <<<'KEY'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAjWHRrOHuEW5WHyAZjFJN
5FET9iImhj91StVIoBBvnxW4x2I2e4hDZtSL5JdCNdOJCcZURmZzLDtf3lUOh0lq
/U2D4RlqiJf+fsbisKRyqdEA/5sir/bdMCZXJ0ICdtpHnDfbYQd3HfINh2z9GU7+
ep9g3JUV1neCGyuTZrOktEAyUJr0zPMp+oAb89mIP3Jj21m06q1U75yJkEC8X6E3
7/TsrcfaRC4xRcMpFCU83nyHomBj3BBpn6GQQ0wAgtMvu3JYmxfx+VVG6iJCui0/
mndnEUjPFXHld6EksoUMfbICrYBN+miRouaCeavZ8oe/17bqJV9f3qPJiLd4gvdX
XwIDAQAB
-----END PUBLIC KEY-----
KEY); echo 'sealed: '.base64_encode($out)."\n"; }
PHP
done
