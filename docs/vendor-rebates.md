# Vendor rebates

A vendor gets part of a month's delivery charges back, by how many parcels it sent. Page: Vendor Rebates, grant `vendor_rebates`. Off until somebody with Approve switches it on.

- Only vendors picked by name get one. Accounting and marketing pick from the same list.
- `vendors:rebates` runs every minute and reads the DMS's invoices only when due: this month and the last one every 12 hours, and a month when somebody presses Read now. It only reads.
- Then it reads the picked vendors' parcels, 50 seconds at a time and one page after another, because the DMS takes no more. Each parcel is opened once: its own page for the log, and outside the valley the edit page (never sent) for the town and for branch or home. A vendor shows no rebate until all its parcels of the month are read.
- A parcel counts in the month its invoice was made, when it was delivered. One whose last step is a return or a cancellation doesn't count, also when it is on a normal invoice.
- There are three amounts: inside the valley, outside to NCM's branch ("Express Branch" and "Normal"), and outside to the door. Each is Rs a parcel, percent of the charge, or a fixed delivery rate, and never more than the parcel's own charge. With a fixed rate the vendor gets back what a parcel was charged above it (charged 120, fixed 100: 20). One charged less gives nothing, 0 means no fixed rate for that kind, and the fixed rate is for the whole parcel, extra kilos included.
- The first line's number of parcels is the minimum for a month. Below it there is no rebate; from it on all parcels count. More lines give bigger months other amounts. These are the standard amounts. Each vendor can have its own set instead, with its own minimum and bigger months.
- The charge outside the valley is in the parcel's log ("1 170" is 1 kg, Rs 170). Inside the valley the DMS keeps it for the invoice only, so its parcels share it equally. The file says which one it was, and whether an invoice's parcels add up to it. A parcel whose page cannot be read gets its part of the invoice too, so the others still count; the month is not approved until it is read.
- Approving is possible once the month is over, has been read since, and all the vendor's parcels are read. An approved month keeps its figures; "given" is a note of the day.
- `GET …/vendor-rebates/download?month=` makes the Excel file: vendors, invoices, and every parcel with its charge, rebate rate, rebate, customer and invoice. Made while parcels are still being read, it has "so-far" in its name, the rates that are set, and "Not read yet" in place of what isn't known; no cell about charge, rate or rebate is ever empty. It needs the edit grant, because customers' phones are in it, and marketing can't ask for it.
- Nothing here makes an entry, changes a cashout, pays anybody or tells a vendor.

## Marketing

The amounts are kept here and nowhere else. Marketing reads `GET /api/marketing/rebates` and sets them with `PUT …/rebates/amounts` and `PUT …/rebates/vendor`, with the same key as the vendor figures. Each change raises `version`; who sends an old one gets 409 with the amounts as they are now.

Marketing also reads `GET /api/marketing/vendor-activity`: when every vendor last sent a parcel, and its parcels of the last 7 days, the last 30, the 30 before and ever. `vendors:activity` reads that from the DMS's COD report between 8 AM and 10 PM, only while marketing asks.
