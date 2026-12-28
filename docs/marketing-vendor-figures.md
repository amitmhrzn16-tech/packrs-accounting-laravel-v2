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
