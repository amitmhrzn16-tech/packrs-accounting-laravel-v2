# Vendors' parcels and COD for the marketing site

`GET /api/marketing/vendor-figures`, Read only. The key is `MARKETING_API_TOKEN`, or `MARKETING_SYNC_SECRET`, which the two sites share already for the cash-outs. With the second it answers for the company in `MARKETING_API_DEFAULT_COMPANY_ID`, or else the only one with the courier's own DMS connection. The other marketing links don't take it.

- One line per vendor in the DMS's COD report, for the last 30 days: parcels, cancelled, on the way, late, COD paid out, on the way and delivered, and delivery charges due.
- `vendors:figures` runs every 15 minutes and reads the DMS about every six hours, only while the marketing site asks. Two days without a question and it stops by itself. An hour passes before a failed read is tried again, and the last good figures stay.
- `late` comes from the evening count and is null until that has two days of its own.
- A phone is sent only when a name has one number. Two shops with one name get none, so nobody's money shows under another shop.
- Nothing is written to the books or the DMS.

## Problems raised in the WhatsApp groups

WhatsApp shows groups to no server, so the label reader on the Mac looks
through them (`packrs-labels/problems.js` beside it). It sorts the messages by
the same words as marketing, on that Mac, and hands in group, kind, how often,
when and parcel numbers. What anybody wrote never leaves the Mac.

- `labels_to_read` asks for it with `read_problems`, about every four hours and
  beside the 12, 3 and 6 PM checks, and only while marketing asked in the last
  two days (`?problems=1` on the figures link). Marketing's switch "Problems in
  WhatsApp chats" is therefore the only switch.
- `add_group_problems` takes the lines with a checksum, so a line that was
  copied wrong is refused.
- A group's vendor is the DMS client chosen for it on WhatsApp Labels. Groups
  without one are listed by name for marketing.
- Kept 45 days (`group_problems`).

## One parcel, a vendor's parcels, COD and months

Behind the same key, and only read:

- `GET /api/marketing/parcels/{number}`: what was entered, the log, the partner courier's steps and the comments, as the DMS's own page has them, with the COD from its list. `GET /api/marketing/parcels?vendors[]=&from=&to=&page=`: one page of 50. Both ask the DMS at that moment, one reading at a time, and nothing is kept, because customers are in them. Marketing decides who there sees customers and money.
- When the DMS doesn't answer, one parcel comes back as 503 with `known`: what accounting had of it, without the customer.
- `GET /api/marketing/vendor-cod?vendors[]=`: 180 days of cashouts, and the DMS invoices without one. **The cashout decides what is paid**: completed is paid. The DMS's Paid mark is set late or not at all, so where the two differ the line says so. Return invoices have numbers of their own that overlap, so an invoice is only matched with the vendor's name.
- `GET /api/marketing/vendor-months?vendors[]=`: parcels made in each of the last 13 months (`vendor_months`). `vendors:activity` reads one month in a run where it had nothing else to read, past months once, and only while marketing asks. Null is a month not read yet, never none.
