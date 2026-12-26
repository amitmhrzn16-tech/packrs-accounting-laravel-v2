# Vendors' parcels and COD for the marketing site

`GET /api/marketing/vendor-figures`, with the same key as the other marketing links. Read only.

- One line per vendor in the DMS's COD report, for the last 30 days: parcels, cancelled, on the way, late, COD paid out, on the way and delivered, and delivery charges due.
- `vendors:figures` runs every 15 minutes and reads the DMS about every six hours, only while the marketing site asks. Two days without a question and it stops by itself. An hour passes before a failed read is tried again, and the last good figures stay.
- `late` comes from the evening count and is null until that has two days of its own.
- A phone is sent only when a name has one number. Two shops with one name get none, so nobody's money shows under another shop.
- Nothing is written to the books or the DMS.
