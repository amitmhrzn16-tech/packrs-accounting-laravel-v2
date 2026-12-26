# Cashouts from DMS invoices

COD Cashout can make its own pending cashouts from the invoices the DMS raises, so nobody types the figures again. It is off until someone with approve rights presses **Switch on** on the COD Cashout page. Paying and approving stay with the team.

## What a reading does

`dms:fill-cashouts` runs every minute and does nothing unless it is due: once an hour from 9 AM to 9 PM, company time, or when someone presses **Read now**. It only reads the DMS. It never marks an invoice paid, makes one or deletes one.

For each invoice from the day it was switched on:

| The invoice | What happens |
| --- | --- |
| New, with something left to pay | A pending cashout: COD, inside and outside valley charges, pickup as an extra charge, and the usual bank charge |
| Already typed into a cashout by hand | Linked to that one; its figures are left alone |
| Charges as much as the COD, or a vendor left out | No cashout. It is listed on the page, with a button to make one |
| Its cashout was deleted here | Not made again, unless someone asks for it |
| Changed in the DMS while the cashout is pending and untouched | The cashout follows |
| Deleted in the DMS | The cashout stays, with a badge |

A cashout is dated the day its invoice was made in the DMS, so a day has only that day's invoices, also when the reading comes later. While the reading is on, DMS Sync's **Draft COD cashouts** makes none: those hold what was delivered that day, which the invoices bring in again. Drafts already made are left for a person.

A cashout is tied to its invoice by `reference_no`, the DMS's own invoice number. Several in one are written `27039/27037`. Cancelled and return invoices have a separate numbering that overlaps, so they are never read here.

## On the page

- **Invoice** under a vendor's name opens the invoice beside the cashout's figures, and the DMS's own PDF. The PDF is fetched when opened and kept nowhere.
- **Differs from invoice** means the COD or a delivery charge isn't what the invoice says.
- **Extra charges** can be added as named lines until the cashout is approved. A charge found later goes on the vendor's next cashout.
- **Pay together with** puts a vendor's waiting invoices into one cashout, with one bank charge.
- A cashout made this way has no payment method, and can't be approved until one is chosen.

## Delivery bills: vendors with zero COD

A vendor whose parcels are prepaid has an invoice with charges and no COD, so no cashout comes of it and nobody asks for the money. **Delivery bills** on the same page lists them. It has its own switch, off, and needs the invoice reading above to be on.

- **To bill**: DMS invoices of the last 30 days whose charges are more than their COD, that are in no cashout and on no bill. Zero COD and "charges above its COD" are named apart. Where there was some COD, only the difference is billed.
- **Beside the COD report**: once a day (and on Read now) the DMS's COD report for the last 30 days is read too. Its pending delivery charges are held against the invoices here. More in the report usually means return invoices, which are numbered apart and not read, so a person adds them as an extra charge.
- **Zero COD, no DMS invoice yet**: delivered parcels the report shows as left for invoice. The DMS has to raise the invoice first.
- **A bill** is made by a press, never by itself, and nothing sends it. **Copy bill** gives the text to paste.
- **Closed by** a payment, which writes one pending income entry under Delivery charges, or by taking it off a waiting cashout as a named charge. If that entry is rejected or deleted, or the line leaves the cashout, the bill is open again.
- **Never twice**: an invoice is on one bill or in one cashout. A cashout for a billed invoice is refused until the bill is cancelled.

The COD report page (DMS Sync) has the same vendors behind **Zero COD, still to bill**, and its Excel follows the button.

## Where it is

`app/Services/Dms/Invoices/` reads and makes them, `CashoutInvoiceController` serves the page, `frontend/src/components/cashouts/` draws it. `VendorBills` and `VendorBillController` are the bills. Tests: `CashoutsFromInvoicesTest`, `DmsCodReportTest`, `cashoutInvoices.test.ts`, `vendorBills.test.ts`.
