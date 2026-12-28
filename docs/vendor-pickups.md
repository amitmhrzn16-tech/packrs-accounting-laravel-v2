# Vendor pickups

DMS > Pickups in accounting. Each morning the vendors who send parcels are asked
whether they have a pickup. A yes becomes a pickup with a rider, or with the
backup when that rider is away. Everything is off until an admin switches it on.

## The morning

| Time | What happens |
|---|---|
| 8:00 | First message |
| 9:30 | Second message, only to vendors who said nothing |
| 10:00 | The list for the pickup scheduler, in Slack |
| 12:00 | Closing: the rest count as "no answer", and the list goes out once more |

The times are settings. Saturdays are left out unless switched on.

## How vendors are asked

| Way | What it costs | How the answer comes back |
|---|---|---|
| Their own link | nothing | They tap Yes or No on their page. Pin the link in their WhatsApp group once: it works every day |
| WhatsApp, one to one | one message each time | A button or a few words, read by fixed rules |
| SMS | one SMS each time | The link in the SMS |

WhatsApp's own rules keep this out of the vendor groups: its Groups API takes
eight people a group, needs an Official Business Account and has no buttons
(developers.facebook.com, WhatsApp Groups). The office can also press the answer
on the page when a vendor writes it in the group or says it on the phone.

Messages leave through the vendor Outbox (docs/vendor-messages.md), so Practice
and Test, the daily limits and STOP hold for them too. Raise the daily limits
under Integrations before asking 300 vendors.

## Reading an answer

`AnswerReader` knows the words vendors write in English and Nepali. "Ok",
"hajur", "bholi" and anything that says both yes and no go to a person, marked
"Read it". A number with two shops on it also goes to a person.

## Who goes

The first of these who is in: the vendor's rider, the vendor's backup, the
area's pickup rider, the area's backup, whoever delivers the area, whoever
delivers the areas that cover it, a relief rider. A rider is away on an approved
leave, when marked absent, or on their weekly day off. A leave approved later
moves the pickup. One chosen by hand stays.

Riders and backups can be pasted from a sheet: vendor, rider, backup, area.

## The rider

"My pickups" in the rider portal lists today's vendors. The rider writes the
parcels inside and outside the valley, and the office checks it. The phone app
shows the page after its next release.

## Vendor Pickup in the DMS

The DMS has its own list (Vendor Pickup > Today's Pickup), typed by hand after
each pickup: vendor, morning or afternoon, rider, parcels inside and outside.
`pickups:dms` writes it there instead, every ten minutes, for each pickup the
rider has filled in and the office has checked. Off until an admin chooses
Practice (looks everything up, writes nothing) or live under Settings.

- The DMS takes today's pickups only, takes the same one twice, and its list
  shows no way to correct one. So only checked pickups go, on the same day, and
  the DMS's list is read for that shop and day before and after each one.
- One typed there by hand is left alone. Other figures there, a shop or rider it
  can't tell, or a sending without an answer go to a person, with the reason
  beside the pickup.
- "Verified by" in the DMS shows the account that DMS Sync signs in with, which
  needs access to the Vendor Pickup pages.

## Template to submit in WhatChimp

`packrs_pickup_ask`, category Utility, language English (`en`). Marketing would
cost about twenty times as much. The words must stay the same as in
`PickupDay::text()`.

> Namaste {{1}}, good morning from Packrs Courier. Do you have a pickup today, {{2}}? Reply MORNING, AFTERNOON, BOTH or NO.

Buttons (quick reply): `Yes, morning`, `Yes, afternoon`, `No pickup today`.
Samples: Sample shoes, 26 Dec

## Not confirmed yet

- How WhatChimp posts a pressed button. Its words are read the same way as typed
  ones, and one that can't be read shows on the vendor messages card.
- Whether WhatsApp approves the template as Utility.
