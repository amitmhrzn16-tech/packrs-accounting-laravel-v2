# Sorting parcels to riders, and cover for leave

New inside-valley parcels are read from the DMS once an hour from 9 AM to 7 PM.
Each gets a rider and a reason. **Nothing here writes to the DMS**, and nobody
who receives a parcel is messaged. No AI is used, so it costs nothing to run.

| Result | When |
|---|---|
| Own rider | the address clearly belongs to an area whose rider is in |
| Cover | that rider is away: the relief rider first, then the covers set by hand, then the nearest areas |
| Waits | every rider nearby is full. It goes first the next day, even past the limit |
| Pick by hand | the address could be two areas. The reason names both |

An address is matched to an area by the places typed on the area and by where
past parcels went (`dms_rider_assignments`, 75 days, older ones count less).
Tried on 2,719 parcels of 15 to 23 December 2026: about 6 in 10 were sorted
without a person, and 9 in 10 of those to the rider who really had them.

A rider can hold several areas. One that has no rider in is covered whole, and
a rider's limit is for all their areas together.

## Learning each rider's places

The rider sync keeps what riders carry from the day it was switched on, 20
December 2026, which is too little to know a city by. **Learn from November and
December** on Parcel Sorting (it names last month and this one) reads the
inside-valley packages booked in those months from the DMS, one rider and half a
month at a time, between 9 PM and 6 AM. Only delivered ones are kept, as parcel
number, rider, address and day (`rider_lessons`), and only for riders on the
staff list. They teach the sorter and the **Fill in areas and riders** button,
count towards nobody's cash, and are deleted after 75 days.

Press it before filling in the areas, so riders get the area they really serve.

## The Delivery Areas page

Every area with its parcels over the last year, a day now, the change against
the 90 days before, its places and its riders. Riders and places are added and
removed there, and saved at once. A place is in one area: added to another, it
moves there and takes its year with it.

**Count the last year** reads the DMS between 9 PM and 6 AM, a day of parcels at
a time and the newest first, so a year takes about two nights. After that it
reads one day a night. Only counts are kept (`delivery_place_days`: day, place,
parcels, amount), never an address. About 9 in 10 addresses name a place we
know. The rest are shown as such.

Who holds an area is `rider_area_periods` with no last day. `staff.delivery_area_id`
is no longer read.

## Setting it up

1. Delivery Areas: press **Fill in areas and riders**. It adds the 20 areas in
   `config/delivery_areas.php` with their covers, and gives each rider the area
   most of their parcels went to. It works once.
2. On the same page: set the riders the button named, and give the places in no
   area to one. Press **Count the last year**.
3. Parcel Sorting: tick **Sort new parcels every hour**.
4. For the 1:30 PM Slack post: the bot token is the one under Settings > DMS
   status report. Invite the bot to the channel, type the channel id, tick the box.

Riders see their own parcels in the app under Call List, with a place to note
the answer. Approving a leave shows who covers and how many parcels would wait.

## Practising automatic dispatch

Off until an admin ticks **Practise** on Parcel Sorting. Each hourly sort then
marks the surest parcels (sureness and a daily limit are set there) as ones the
app would have given to the area's own rider by itself. Nothing reaches the
DMS. The page shows how many the team gave to the same rider, and each one
where they did not.

On 4,461 parcels of 8 to 22 December 2026, sureness 0.95 with a place seen five
times or more picked 32% of parcels, 91% of them the right rider; 0.80 picked
56%, 87% right. A stricter bar helps less than it costs, so a real dispatch
needs its own check and undo as well.

Assigning in the DMS itself is not built: its request has to be tried on one
parcel first.
