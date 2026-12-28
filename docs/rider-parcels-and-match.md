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

## Vouchers

A ready-made particular (Settings > Expense Voucher Particulars) can have an
amount **per parcel**. It then comes to that times the parcels the DMS shows
delivered on the voucher's date. More than that, or more than the rider usually
claims in a day, needs a reason and an admin.
