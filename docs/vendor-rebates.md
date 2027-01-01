# Vendor rebates

A vendor gets part of a month's delivery charges back, by how many parcels it sent. Page: Vendor Rebates, grant `vendor_rebates`. Off until somebody with Approve switches it on.

- `vendors:rebates` runs every minute and reads the DMS's invoices only when due: this month and the last one every 12 hours, and a month when somebody presses Read now. It only reads.
- A parcel counts in the month its invoice was made. Delivery charge = inside plus outside charge. Pickup charges and cancelled and returned parcels are left out. The DMS keeps charges per invoice, so the charge of a parcel is an average.
- The month's number of parcels picks the line of the list, and its amount (Rs a parcel, or percent of the charges) counts for all of that month's parcels. Never more than the charges. A vendor can have its own amount, or 0 for none.
- Approving is possible once the month is over and has been read since. An approved month keeps its figures; "given" is a note of the day.
- Nothing here makes an entry, changes a cashout, pays anybody or tells a vendor.

## Marketing

The amounts are kept here and nowhere else. Marketing reads `GET /api/marketing/rebates` and sets them with `PUT …/rebates/amounts` and `PUT …/rebates/vendor`, with the same key as the vendor figures. Each change raises `version`; who sends an old one gets 409 with the amounts as they are now.

Marketing also reads `GET /api/marketing/vendor-activity`: when every vendor last sent a parcel, and its parcels of the last 7 days, the last 30, the 30 before and ever. `vendors:activity` reads that from the DMS's COD report between 8 AM and 10 PM, only while marketing asks.
