# Riders' own parcels, and collections that match the DMS

## What a rider sees

- **My Parcels** (`/r/parcels`): the parcels the DMS has under their name, by
  date. A parcel sits on the day the DMS last changed its status. Today also
  lists what is still out from earlier days. Prepaid parcels are read with one
  extra search per active rider in the hourly sync.
- **My month** on the dashboard: days counted and pay so far (the salary
  screen's own sum), SSF and net pay once the office has entered the salary,
  advances left to repay, COD collected and handed in. The app never works SSF
  out; it shows the deduction line labelled SSF.

Every `/api/rider/*` read is for the signed-in rider. No request takes a staff
id.

## A collection has to match

Off until an admin ticks **Riders' collections have to match the DMS** on Rider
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

## Vouchers

A ready-made particular (Settings > Expense Voucher Particulars) can have an
amount **per parcel**. It then comes to that times the parcels the DMS shows
delivered on the voucher's date. More than that, or more than the rider usually
claims in a day, needs a reason and an admin.
