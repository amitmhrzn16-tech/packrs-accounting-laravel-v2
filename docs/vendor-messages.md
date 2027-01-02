# WhatsApp and SMS to vendors

Messages go to vendors only, at the number on their own record in the DMS
(User Management > All Users). People who receive parcels get none: every send
in the code takes a vendor, not a phone number.

| Message | When | Cost |
|---|---|---|
| Evening report | 7 PM, one per vendor with news that day | one message |
| COD paid | 10 minutes after a cash-out is completed | one message |
| Follow-up from marketing | a vendor that agreed and stopped or sends less | one marketing message, about Rs 11 |
| Answers on WhatsApp | after the team has had 2 minutes to answer | WhatsApp's 1,000 free replies a month come first |

Pickups and parcels that need a decision are inside the evening report, not
messages of their own, because each message costs money.

## The evening count

The report has its own count, because the accounting app's copy of the DMS is
made for the books. It has no prepaid parcels, and none that Nepal Can Move
delivered: the DMS sets those to Verified by itself and writes no delivery date.

- At 5:52 PM the count reads the DMS, and again at 6:22 PM if that failed. It
  takes about ten minutes. A report goes out only on a count of the same day.
- A parcel counts as delivered when the DMS has a delivery date, when a parcel
  that was open is now Verified or Invoiced, or when NCM's own record says
  delivered and the DMS is behind. Each parcel counts once, on the first evening
  it is seen, and the report says from which evening it counts.
- COD is NCM's amount for a parcel NCM delivered and the DMS amount for others.
  Online payments count as delivered with no COD.
- No report goes out when NCM was not read in the last three hours, or when more
  than 5% of the COD parcels NCM delivered (and more than two) fit no vendor.
- The first count only learns what is there. **Live** is refused with the evening
  report on until there are two counts, so leave it on in Practice for two
  evenings. After a gap of more than three days it starts again.

## Late parcels

The evening report names up to five parcels that haven't changed status for two
days, with the status. The SMS gives their number, and REPORT lists up to 15.
Only parcels made in the last 14 days count, and the first names come two days
after the first count. For a parcel the DMS calls "In Transit", NCM's status is
used. One that NCM is bringing back or doesn't know is not called late.

## How they go out

WhatsApp goes first. An SMS follows only when it has not arrived after 45
minutes. "SMS only" is a choice on the card.

The answers are fixed words, with no AI. A change of bank account, a complaint,
a pickup, a COD question and a decision on a parcel all go to a person.
A number that is not on a vendor's record is neither answered nor stored.

## Setting it up

Everything is under Settings > Integrations > WhatsApp and SMS to vendors.

1. WhatChimp: Settings > Integrations > API keys > Create API key. Under *What
   it's for* choose "Send order updates and alerts", which may send messages and
   read templates. Copy the key, which begins with `wc_live_`, into the card.
   It needs no phone number ID. (An older key, from the API Developer Console,
   still works and does need it.)
2. Aakash SMS: copy the auth token from the dashboard into the card.
3. Fill in the WhatsApp number that is on WhatChimp and your own number, then
   press **Save and check connection**. Nothing is sent.
4. WhatChimp: Settings > Integrations > Webhooks. Add the card's Incoming address
   and choose `message.incoming` and `message.outgoing`. (With an older key: Bot
   Manager > the number > Configuration > Webhook URL, both addresses.)
5. WhatChimp: make the two templates below and submit them.
6. Press **Read vendor numbers from the DMS**. It takes a few minutes.
7. Switch on the messages you want. In **Practice** the card lists what would
   have gone. The evening report needs two evenings in Practice first. **Test**
   reaches only your own number. **Live** reaches vendors.

## Templates to submit

Category Utility, language English (`en`). The words must stay the same as in
`Notices::text()`.

`packrs_vendor_day`

> Namaste {{1}}, your Packrs Courier report for {{2}}. Since the evening of {{3}}: new parcels {{4}}, delivered {{5}}, COD collected {{6}}. Parcels waiting for your answer: {{7}}. No change for 2 days: {{8}}. Reply REPORT to see them all, or send a parcel number and what we should do. Reply STOP to get no more reports.

Samples: Sample shoes, 23 Dec, 22 Dec, 12, 20, Rs 25,000, 3, AB12CD34 (at our office), 4KD82MZQ (at the delivery branch) and 2 more

`packrs_vendor_paid`

> Namaste {{1}}, Packrs Courier has paid your COD: {{2}} on {{3}}, settlement {{4}}. If anything looks wrong, reply here. Reply STOP to get no more reports.

Samples: Sample shoes, Rs 12,500, 23 Dec, CO-1024

## Follow-ups from marketing

Marketing (Vendors > Follow-ups) decides which vendors that stopped or send less
are written and when, and only ones whose agreement is noted there. It asks here
for each message, and this side sends it once: with the words below, to the
number on the vendor's DMS record, between 10 AM and 6 PM, and only when the card
is on **Live**. No SMS follows. STOP ends these too, and marketing is told.

They are offers in WhatsApp's eyes, so submit them in WhatChimp as category
**Marketing**, language English (`en`), with the words of `FollowUps::WORDS`.
Sample for {{1}}: Sample shoes

`packrs_vendor_less`

> Namaste {{1}}, this is Packrs Courier. You sent fewer parcels with us this month than the month before. If something is not right with pickup, delivery or COD, reply here and our team will look at it with you. Reply STOP to get no more of these.

`packrs_vendor_back`

> Namaste {{1}}, this is Packrs Courier. We have not had a parcel from you for a while. If something went wrong, reply here and our team will call you. To send again, reply PICKUP. Reply STOP to get no more of these.

`packrs_vendor_last`

> Namaste {{1}}, this is Packrs Courier. This is our last message about this. Whenever you need a delivery again, reply PICKUP and we will come. Reply STOP to get no more of these.

## Two kinds of WhatChimp key

A key that begins with `wc_live_` goes to `api.whatchimp.com/v1` in a header
(`NewWhatChimp`). Any other goes to `app.whatchimp.com/api/v1` as before
(`WhatChimp`). Each address turns the other's keys away as unauthenticated. With
a newer key the message goes out from the WhatsApp number on the card.

## Not confirmed yet

- What the older webhooks look like: WhatChimp doesn't document them. If one
  can't be read, the card shows its field names, never what was in them.
- Whether Aakash's Rs 0.67 includes tax.
