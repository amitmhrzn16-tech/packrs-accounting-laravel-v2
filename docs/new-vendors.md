# New vendors from marketing

A shop is typed once in the marketing system, an admin approves it there, and
it is made here as a vendor and in the DMS as a user with the role Vendor.
The page is **New Vendors**, under DMS. It is **off** until a company admin
switches it on. Practice shows what would be made and makes nothing.

## Never twice

- The same 10-digit mobile number is the same vendor. One that is there already
  is linked, and its name and details stay as they are.
- Both places are looked at right before anything is sent.
- A step is kept as `sending` before the form goes out. When no answer comes,
  the DMS's list is read: found there it counts as made, otherwise a person
  looks. Nothing is sent a second time by itself.
- A step that is done stays done. When the DMS is down, only its step is tried
  again, after 2, 10 and 30 minutes, and then a person is asked.

A close name with another number is shown to the admin in marketing before the
approval. It is never decided here.

## In the DMS

A vendor there is a user, so making one also makes a sign-in. The form's first
role is Admin: the role is looked up by its name, and without exactly one
"Vendor" nothing is sent. The same goes for city, branch and status, and for a
form that has lost a field. SMS and the daily report start off.

## COD days, bank and KYC

- COD days, bank and PAN typed in marketing come along with the vendor. The days
  go into the vendor's payment days, which COD Cashout already reads, so there is
  one set of days. On a vendor that was here before only blanks are filled, and a
  bank account is never mixed or changed.
- A KYC an admin checked in marketing (`POST …/{ref}/kyc`) goes to the DMS's own
  KYC form as verified, after its vendor is there. One that is there stays as it is.
- Both are kept encrypted. The KYC and its picture are deleted once the DMS has them.

## Setting it up

1. Marketing needs `ACCOUNTING_NEW_VENDORS_URL` (this app's
   `/api/marketing/new-vendors`) and a key: `MARKETING_API_TOKEN`, or the secret
   the two sites share already (`MARKETING_SYNC_SECRET` here).
2. New Vendors: press **Practice**. The first run reads the DMS's cities and
   branches, which marketing's form then offers.
3. Look at some practice vendors. Then press **Live**.

## Where things are

`app/Services/Vendors/NewVendor/`: `VendorFlow` decides and knows no database.
`BooksVendors`, `DmsUsers` and `DmsKyc` are the places, `DmsPanel` how the DMS is read; `DmsUsers` is the only class
that makes a user in the DMS. `NewVendorRunner` puts them together
(`vendors:make-new`, every minute). Marketing asks through
`MarketingNewVendorController`.
