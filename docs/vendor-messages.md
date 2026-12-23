# WhatsApp and SMS to vendors

Messages go to vendors only, at the number on their own record in the DMS
(User Management > All Users). People who receive parcels get none: every send
in the code takes a vendor, not a phone number.

| Message | When | Cost |
|---|---|---|
| Evening report | 7 PM, one per vendor with news that day | one message |
| COD paid | 10 minutes after a cash-out is completed | one message |
| Answers on WhatsApp | after the team has had 2 minutes to answer | WhatsApp's 1,000 free replies a month come first |

Pickups and parcels that need a decision are inside the evening report, not
messages of their own, because each message costs money.

## Late parcels

The evening report names up to five parcels that haven't changed status for two
days, with the status. The SMS gives their number, and REPORT lists up to 15.

- The DMS is asked at 6:07 PM which COD parcels of the last 14 days are open, and
  again at 6:37 PM if that failed. A report set to go out before then, or on a
  day when both failed, says "not checked today" instead of "none".
- The first names come two days after the first of these reads, because the DMS
  list doesn't say since when a parcel has its status.
- For a parcel the DMS calls "In Transit", Nepal Can Move's status is used. The
  DMS keeps saying "In Transit" after NCM has delivered. One that NCM has
  delivered, is bringing back or doesn't know is not called late.
- The report's delivered count and COD still come from the DMS alone, so parcels
  that NCM delivered are missing from them.

## How they go out

WhatsApp goes first. An SMS follows only when it has not arrived after 45
minutes. "SMS only" is a choice on the card.

The answers are fixed words, with no AI. A change of bank account, a complaint,
a pickup, a COD question and a decision on a parcel all go to a person.
A number that is not on a vendor's record is neither answered nor stored.

## Setting it up

Everything is under Settings > Integrations > WhatsApp and SMS to vendors.

1. WhatChimp: Settings > API Developer Console. Copy the API key and the phone
   number ID into the card.
2. Aakash SMS: copy the auth token from the dashboard into the card.
3. Fill in the WhatsApp number that is on WhatChimp and your own number, then
   press **Save and check connection**. Nothing is sent.
4. WhatChimp: Bot Manager > the number > Configuration > Webhook URL. Paste the
   card's Incoming and Outgoing addresses, switch both on and save.
5. WhatChimp: make the two templates below and submit them.
6. Press **Read vendor numbers from the DMS**. It takes a few minutes.
7. Switch on the messages you want. In **Practice** the card lists what would
   have gone. **Test** reaches only your own number. **Live** reaches vendors.

## Templates to submit

Category Utility, language English (`en`). The words must stay the same as in
`Notices::text()`.

`packrs_vendor_day`

> Namaste {{1}}, your Packrs Courier report for {{2}}: new parcels {{3}}, delivered {{4}}, COD collected {{5}}. Parcels waiting for your answer: {{6}}. No change for 2 days: {{7}}. Reply REPORT to see them all, or send a parcel number and what we should do. Reply STOP to get no more reports.

Samples: Kaapa footwear, 23 Dec, 12, 20, Rs 59,449, 3, 09LYELP7 (at our office), 4KD82MZQ (at the delivery branch) and 2 more

`packrs_vendor_paid`

> Namaste {{1}}, Packrs Courier has paid your COD: {{2}} on {{3}}, settlement {{4}}. If anything looks wrong, reply here. Reply STOP to get no more reports.

Samples: Kaapa footwear, Rs 12,500, 23 Dec, CO-1024

## Not confirmed yet

- What WhatChimp's posts look like: it doesn't document them. If one can't be
  read, the card shows its field names, never what was in them.
- Whether Aakash's Rs 0.67 includes tax.
