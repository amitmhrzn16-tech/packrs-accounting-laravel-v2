# Riders' own parcels, and collections that match the DMS

## What a rider sees

- **My Parcels** (`/r/parcels`): the parcels the DMS has under their name, by
  date. A parcel sits on the day the DMS last changed its status. Today also
  lists what is still out from earlier days. Prepaid parcels are read with one
  extra search per active rider in the hourly sync.
- **Days to hand in** on the dashboard: see below.
- **My month** on the dashboard: the COD totals (see below), days counted and pay
  so far (the salary screen's own sum), SSF and net pay once the office has
  entered the salary, advances left to repay. The app never works SSF out; it
  shows the deduction line labelled SSF.

Every `/api/rider/*` read is for the signed-in rider. No request takes a staff
id.

## A collection has to match

Off for a company until an admin ticks **Riders' collections have to match the DMS** on Rider
COD Check. It then applies to collections from that day on.

- Picking the date fills in total parcels, parcel amount, delivered, returned
  and returned amount. The rider enters cash and Fonepay. A parcel still out
  (Ready to Deliver, Postponed, Call Not Received, Location Change) is on a
  line of its own and in none of those figures.
- Cash plus Fonepay has to equal the COD the DMS shows delivered that date. A
  parcel the DMS shows on a day close by can be ticked to go with it.
- **Check again** reads that rider's day from the DMS within a minute or two
  (`dms:check-riders`, every minute, only when somebody asked).
- A different amount needs a reason. It waits as pending, only an admin can
  approve it, and nothing reaches the daily cash before that.
- A parcel handed in once is marked with its collection. Rejecting the
  collection lets it go again.

The phone app from before this has no box for a reason: its Notes are taken as
the reason.

## Days to hand in

`App\Services\Dms\RiderHandIn` lists the days up to yesterday, 60 back at most,
for which the DMS shows cash and nothing was handed in. **Fill in** opens the
collection form for that day with the parcels from the DMS; the rider adds cash,
Fonepay and any mistake. A submission that does not add up needs the mistake
written and an admin, also while the match below is off.

A day is one of:

- **Missed**: older than yesterday. Only these are in the missed amount.
- **Due today**: yesterday, since riders hand in on the day after.
- **Not read yet**: the DMS was not read after that day ended (on the company's
  clock), so its amount may be too low. It is not counted and cannot be sent
  until it is read: by the rider up to seven days back, by the office on Rider
  COD Check after that.

A day is not missed when its money came in another way. Two days handed in
together, an entry dated a day off and cash typed in by the office are matched
as Money Check matches them (`RiderHandovers`), and an entry of the same date
always answers for that date. Where an entry close by is over by half the day's
money or more, the rider is told before sending it again. The server refuses a
missed day that is already handed in.

Nothing before the first day read for riders is judged. Reading older days on
Rider COD Check moves that day back.

### The COD totals

For the month picked, all for the signed-in rider:

- **COD transferred**: cash and Fonepay in submissions, approved or waiting, and
  COD the office typed in for the rider. Rejected ones are left out. The same rule
  as Rider COD Check.
- **DMS collection**: COD of the parcels the DMS shows delivered. Online Pay and
  prepaid parcels bring no cash and are not in it.
- **Parcels delivered**: every delivered parcel, prepaid ones too.
- **Rejected submissions**: what was rejected, also when it was sent again.
- **Missed submissions**: the DMS amount of the missed days. A rejected day that
  was not sent again is in this one too, so the two are not added together.

## Rider COD Check

**Day** and **Month** show the same figures, one day or the month added up.

- **Parcels submitted**: what the rider entered, out of the parcels the DMS has as
  Delivered, Online Pay, Online Pay (Vendor), Cancelled or paid before delivery.
  Parcels still out are in neither number.
- **Check again**: the DMS lowered a parcel's amount after it was counted as the
  rider's cash, or now calls it paid. The new amount is stored as always, so a
  day can turn to Matched only because an amount went away. The amount before is
  kept beside it (`earlier_amount`, `later_amount`, `amount_changed_at`).
  Nothing is corrected by itself. Changes from before this was added can be seen
  only where the package list still held the old amount.
- The seven days before yesterday are read again each night (`--recheck`), or a
  later change would never be seen.
- **Fetch whole month** reads a month day by day in the background, one day per
  run of `dms:sync-riders --requested`. Days older than the first one riders are
  counted from are only shown (`riders_counted_from`): riders are not asked to
  hand them in, no entry is drafted and the ledger starts where it did. A single
  older day fetched from the Day view still moves that day back.

## Vouchers

A ready-made particular (Settings > Expense Voucher Particulars) can have an
amount **per parcel**. It then comes to that times the parcels the DMS shows
delivered on the voucher's date. More than that, or more than the rider usually
claims in a day, needs a reason and an admin.

On Expense Vouchers, a voucher above usual (or sent over its limit with a
reason) shows the rider's deliveries under the notice when it is checked,
decided or its history is opened: the parcels delivered and returned on that day
and on the ten days before with a claim or parcels, the claim for each, and the
usual parcels and amount per parcel. The usual is the middle value of the days
in the last 90 that have both, from five such days on. It is a rough guide and
decides nothing. A day the DMS was not read for says so. The list of that day's
parcels, with addresses and COD, needs the **Rider COD Check** permission.

## Telling riders about a change

Riders get a popup once, when they open the portal, with what changed. "What's
new" in the menu opens it again. The entries are in
`frontend/src/lib/riderNews.ts`: add one at the top with a new id, and set `dms`
when it is only for companies whose deliveries come from the DMS. What a rider
has closed is kept on that phone or computer. The phone app has its own copy of
the screens, so an entry reaches it with the next app release.

## Alerts

`App\Services\Riders\RiderAlerts` tells a rider of:

| Alert | When |
|---|---|
| New pickup | a pickup of today gets this rider |
| Pickup no longer yours | it moved or was called off, and the rider had seen it |
| Submission rejected | the office rejects it, with the reason |
| Days to hand in | 10:00 each morning, once a day, while a day is missed or due |

They show in three places: a pop-up and the bell in the rider portal (looked for
every minute while it is on screen), and, from phone app 1.5.3, a phone
notification with the app closed. The phone app asks for them in the answer to
its location posts, so they need no push service. That works only while the
rider's shift is on: before the app is opened in the morning and after check-out
the phone hears nothing, and the alert waits in the portal. Reaching a phone off
shift would need Firebase.
