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

## Setting it up

1. Parcel Sorting: press **Fill in areas and riders**. It adds the 20 areas in
   `config/delivery_areas.php` with their riders and covers. It works once.
2. Staff & Riders: check each rider's area. Set the riders the button named.
3. Parcel Sorting: tick **Sort new parcels every hour**.
4. For the 1:30 PM Slack post: the bot token is the one under Settings > DMS
   status report. Invite the bot to the channel, type the channel id, tick the box.

Riders see their own parcels in the app under Call List, with a place to note
the answer. Approving a leave shows who covers and how many parcels would wait.
