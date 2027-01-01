<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Push new/changed COD cashouts to the external marketing site. No-ops until
// MARKETING_SYNC_URL is set, so it is safe to leave scheduled before go-live.
// Requires the system cron to run `php artisan schedule:run` every minute.
Schedule::command('marketing:sync-cod-cashouts')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Pull DMS deliveries and reconcile them against rider daily collections.
//
// Hourly rather than daily: re-syncing a date is idempotent (the service
// rewrites that date's rows), so the day's figures stay current as deliveries
// land instead of only being right after midnight.
//
// The run is a headless login + paged HTML fetch against the DMS, so
// withoutOverlapping matters — a slow DMS must not stack runs on top of each
// other. Skipped entirely unless DMS_SCHEDULE_ENABLED and DMS_LIVE_SYNC_ENABLED
// are both on, and the command itself no-ops when no company is configured.
Schedule::command('dms:sync')
    ->hourly()
    ->withoutOverlapping(30)
    ->skip(fn () => ! config('services.dms.schedule_enabled') || ! config('services.dms.live_sync'));

// Re-fetch the parcels that have not finished moving.
//
// `dms:sync` above works one date at a time, so a parcel booked on Sunday and
// still in transit on Wednesday belongs to no date being synced and its status
// froze where it was. "Ongoing" and "COD not settled yet" are exactly the
// parcels that live across dates, so on the hourly run they were the one thing
// that never moved.
//
// Offset half an hour from `dms:sync` rather than run alongside it: both are
// headless logins against the same DMS, and stacking them doubles the load at
// the top of every hour for no gain.
Schedule::command('dms:refresh-open')
    ->hourlyAt(30)
    ->withoutOverlapping(30)
    ->skip(fn () => ! config('services.dms.schedule_enabled') || ! config('services.dms.live_sync'));

// Every parcel of the shops ticked under DMS Sync, for their own order sheets.
// Kathmandu's clock. The sheet checks at 2, 8 and 11 PM want a reading under three hours old.
Schedule::command('dms:follow-parcels')
    ->timezone('Asia/Kathmandu')
    ->cron('35 9,13,19,21 * * *')
    ->withoutOverlapping(30)
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.schedule_enabled') || ! config('services.dms.live_sync'));

// The parcels customers may track by mobile number on the website. Nothing is
// read until a tracking link is made under DMS Sync. Offset from the other
// readings, because each is a sign-in at the same DMS.
Schedule::command('dms:track-parcels')
    ->timezone('Asia/Kathmandu')
    ->hourlyAt(45)
    ->between('7:00', '23:00')
    ->withoutOverlapping(45)
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.schedule_enabled') || ! config('services.dms.live_sync'));

// The first reading, whatever the hour: until it is done the website tells every
// customer that they have no parcel. With no new link it reads one row and stops.
Schedule::command('dms:track-parcels', ['--new'])
    ->everyMinute()
    ->withoutOverlapping(45)
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.schedule_enabled') || ! config('services.dms.live_sync'));

// Which rider has which parcel, from the DMS Deliveries report, and each
// rider's day settled against what they handed in. Today and yesterday, so a
// late delivery or a late handover is picked up on the next hour.
//
// Offset from `dms:sync` (:00) and `dms:refresh-open` (:30) for the same reason
// they are offset from each other: each is a headless login against the DMS.
// Gated by the same two settings, so it does nothing until DMS sync is on.
//
// Reading a day takes the panel minutes (one search per rider), so the hourly
// run reads today only; a night run reads yesterday again to catch parcels
// delivered late. A day asked for on the Rider COD check page is picked up
// within the minute.
Schedule::command('dms:sync-riders')
    ->hourlyAt(15)
    ->withoutOverlapping(30)
    // Minutes long: kept off the line so the rest of the schedule still runs on time.
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.schedule_enabled') || ! config('services.dms.live_sync'));

Schedule::command('dms:sync-riders', ['--days' => 2])
    ->dailyAt('03:30')
    ->withoutOverlapping(30)
    // Minutes long: kept off the line so the rest of the schedule still runs on time.
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.schedule_enabled') || ! config('services.dms.live_sync'));

Schedule::command('dms:sync-riders', ['--requested'])
    ->everyMinute()
    ->withoutOverlapping(30)
    // Minutes long: kept off the line so the rest of the schedule still runs on time.
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.live_sync'));

// The seven days before yesterday, read again. An amount lowered after the rider
// handed in, or a status changed late, is otherwise never seen: nothing else
// reads a day once it is two days old. Rider COD Check marks what it finds.
Schedule::command('dms:sync-riders', ['--recheck'])
    ->dailyAt('04:30')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.schedule_enabled') || ! config('services.dms.live_sync'));

// A rider who asked for their own day again while handing in their collection.
// Nothing waiting, nothing read.
Schedule::command('dms:check-riders')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.live_sync'));

// Pull Nepal Can Move vendor orders and reconcile released COD against the
// company's COD cashouts.
//
// Hourly with a 30-day lookback: re-pulling a range is idempotent (orders are
// refreshed in place by NCM order id), and NCM releases COD days after
// delivery, so a narrow window would never see the payment land.
//
// Off by default — both NCM_SCHEDULE_ENABLED and NCM_LIVE_SYNC_ENABLED must be
// set before this contacts NCM at all.
Schedule::command('ncm:sync')
    ->hourly()
    ->withoutOverlapping(30)
    ->skip(fn () => ! config('services.ncm.schedule_enabled') || ! config('services.ncm.live_sync'));

// NCM transfers for dates somebody asked for on the NCM page. A month is dozens
// of statements read a moment apart, which is longer than a web request may
// take. Nothing asked for means nothing sent to NCM.
Schedule::command('ncm:pull-transfers')
    ->everyMinute()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->skip(fn () => ! config('services.ncm.live_sync'));

// Pull from every connection that has it switched on. Each connection is a row
// somebody created in Settings, so there is nothing to gate on env here — a
// company with no connections makes this a no-op query and nothing else.
//
// Every fifteen minutes to match the marketing push, and withoutOverlapping
// because a slow partner must not stack runs.
Schedule::command('integrations:pull')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Drain the vendor-shop webhook outbox — package movements and settlements the
// shops have not been told about yet.
//
// Every five minutes rather than every fifteen: a shop's ledger is stale from
// the moment a parcel is handed over, and this is the only path that closes
// that gap. Cheap when idle — one indexed query returning nothing.
//
// Nothing to gate on env. The work exists only where somebody switched a
// connection's webhook on, and withoutOverlapping keeps a slow shop from
// stacking runs.
Schedule::command('vendor-shop:deliver-webhooks')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Read the vendor shops back: orders, purchases, suppliers, stock and the
// shop's own ledger.
//
// Hourly, not every five minutes. None of this moves like a parcel — a purchase
// bill or a stock count is worth knowing today, and the shop's admin API is a
// full app being asked for several paginated lists, so a tighter schedule buys
// nothing and costs the shop real work.
//
// Reads only, and never into the ledger: everything it writes is reference data
// (see VendorShopPuller). Nothing to gate on env — the work exists only where
// somebody stored a shop token and switched the pull on.
Schedule::command('vendor-shop:pull')
    ->hourly()
    ->withoutOverlapping();

// Close off yesterday's attendance: office staff who never checked in are
// marked absent. After 02:00 so a late-evening check-out still lands on the day
// it belongs to, and withoutOverlapping because a slow run must not stack.
// The command only ever adds rows — anything already marked is left alone.
Schedule::command('attendance:mark-missing')
    ->dailyAt('02:00')
    ->withoutOverlapping();

// Keep the double-entry books in step with the company's own records.
//
// The two sides were built separately: a transaction, a salary payment, an
// advance, a day's cash and a COD settlement are all saved without posting a
// journal entry, so the trial balance only knows what has been converted. This
// is that conversion, nightly, and it is why the books are no longer frozen at
// whenever somebody last ran the command by hand.
//
// Safe to run every night: BackfillService skips any row already linked to an
// entry by source_type/source_id, so a run with nothing new posts nothing.
// After 03:00 so it follows the attendance sweep rather than competing with it,
// and withoutOverlapping because a large first run must not stack.
Schedule::command('accounting:backfill')
    ->dailyAt('03:00')
    ->withoutOverlapping(60);

// The DMS status report to Slack, 10:00 and 18:00 on the company's clock.
//
// Every minute because the times are the company's, not the server's, and a
// failed report is tried again a few minutes later. With nothing due it is one
// query. Nothing to gate on env: it is off until an admin switches it on under
// Settings → Integrations.
//
// A report reads the DMS page by page for several minutes, so it runs in the
// background, and never two at once.
Schedule::command('dms:status-report')
    ->everyMinute()
    ->withoutOverlapping(45)
    ->runInBackground();

// New parcels sorted to riders by area. Nothing to gate on env: it is off for
// a company until an admin switches it on, and then reads the DMS once an hour
// in the day. In the background, and never two at once.
Schedule::command('dms:sort-parcels')
    ->everyFiveMinutes()
    ->withoutOverlapping(45)
    ->runInBackground();

// Parcels entered in the DMS from the labels read in WhatsApp, every half hour
// of the working day. Off for a company until an admin switches it on. It must
// never run twice at once: that is one of the things that keeps a parcel from
// being entered twice.
Schedule::command('dms:enter-labels')
    ->everyFiveMinutes()
    ->withoutOverlapping(60)
    ->runInBackground();

// Vendors an admin approved in marketing, made here and in the DMS. Off for a
// company until an admin switches it on, and never twice at once.
Schedule::command('vendors:make-new')
    ->everyMinute()
    ->withoutOverlapping(30)
    ->runInBackground();

// A pending COD cashout for each new DMS invoice. Every minute so that Read now
// answers soon; otherwise it reads once an hour in the day. Off for a company
// until an admin switches it on. Never two at once: one invoice, one cashout.
Schedule::command('dms:fill-cashouts')
    ->everyMinute()
    ->withoutOverlapping(15)
    ->runInBackground();

// The DMS, riders' entries, Fonepay and the bank side by side, at nine in the
// evening on the company's clock. Every minute so that Check now answers soon.
// Off for a company until somebody switches it on, and it reads stored rows
// only: nothing is asked of the DMS or a bank, and no entry is changed.
Schedule::command('money:check')
    ->everyMinute()
    ->withoutOverlapping(15)
    ->runInBackground();

// Bank statements people drop in a Slack channel. Off for a company until an
// admin gives it a channel and switches it on.
Schedule::command('money:statements')
    ->everyFiveMinutes()
    ->withoutOverlapping(15)
    ->runInBackground();

// Past parcels counted by day (Busy Days), read by rider (Parcel Sorting) and
// counted by place (Delivery Areas). Each is off for a company until an admin
// switches it on. The long reading is done at night, a few minutes at a time;
// by day only today's count is read, once an hour.
Schedule::command('dms:count-places')
    ->everyFiveMinutes()
    ->withoutOverlapping(45)
    ->runInBackground();

// Exchange order photos go seven days after the entry. The entry stays.
//
// Daily, so a photo is gone within a day of its seventh. The files cannot be
// brought back; services.exchange_photos.auto_delete stops it.
// Run the command by hand without --write to see what it would delete.
Schedule::command('exchange-orders:delete-old-photos', ['--write'])
    ->dailyAt('02:30')
    ->withoutOverlapping(60)
    ->skip(fn () => ! config('services.exchange_photos.auto_delete'));

// Whenever that is switched off: count what it would delete, for the card admins
// see on the Exchange Orders page. Reads only.
Schedule::command('exchange-orders:delete-old-photos', ['--keep'])
    ->everyTenMinutes()
    ->withoutOverlapping(30)
    ->skip(fn () => (bool) config('services.exchange_photos.auto_delete'));

// WhatsApp and SMS to vendors: answers, the evening report, COD payments.
//
// Every minute because a vendor waits two minutes for the team and then gets
// the automatic reply. Off, and in practice mode, until an admin changes that
// under Settings → Integrations. Never two at once, or somebody hears it twice.
Schedule::command('vendors:messages')
    ->everyMinute()
    ->withoutOverlapping(15)
    ->runInBackground();

// The count behind the evening report, at 17:52 in Kathmandu, and again at 18:22
// if that failed. About 35 pages one after the other, so it takes some ten
// minutes. Skips itself once the day is counted, and while the switches are off.
foreach (['12:07', '12:37'] as $time) {
    Schedule::command('vendors:messages', ['--count'])
        ->dailyAt($time)
        ->withoutOverlapping(30)
        ->runInBackground()
        ->skip(fn () => ! config('services.dms.live_sync'));
}

// The vendors' own numbers, once a day at 06:40 in Kathmandu. Skips itself while all the
// switches are off, so the DMS isn't read for nothing.
Schedule::command('vendors:messages', ['--phones'])
    ->dailyAt('00:55')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.live_sync'));

// Each vendor's parcels and COD for the marketing site, about every six hours. Reads
// nothing until the marketing site asks, and stops two days after it last did.
Schedule::command('vendors:figures')
    ->everyFifteenMinutes()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.live_sync'));

// Who stopped sending and who sends less, for the marketing site. Like the line above,
// nothing is read until it asks. The last week is read hourly in the day, the rest less often.
Schedule::command('vendors:activity')
    ->everyFifteenMinutes()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.live_sync'));

// Vendors' parcels and delivery charges by month, for their rebates. Off until an admin
// switches it on. Every minute because Read now waits for it; it reads only what is due.
Schedule::command('vendors:rebates')
    ->everyMinute()
    ->withoutOverlapping(15)
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.live_sync'));

// The morning question to vendors, the second one, and each yes made a pickup
// with a rider. Off until an admin switches it on under DMS > Pickups.
Schedule::command('pickups:run')
    ->everyMinute()
    ->withoutOverlapping(15)
    ->runInBackground();

// Pickups the office has checked, into the DMS's own pickup list. Off until an
// admin switches it on, and it asks the DMS nothing while there is none.
Schedule::command('pickups:dms')
    ->everyTenMinutes()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->skip(fn () => ! config('services.dms.live_sync'));

// Days a rider still has to hand in, once a morning. Late enough that the
// office has yesterday's money in, and that riders are on the road with the app on.
Schedule::command('riders:remind-missed')
    ->timezone('Asia/Kathmandu')
    ->dailyAt('10:00')
    ->withoutOverlapping(30)
    ->runInBackground();
