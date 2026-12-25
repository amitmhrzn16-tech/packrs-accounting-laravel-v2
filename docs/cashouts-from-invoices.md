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

A cashout is tied to its invoice by `reference_no`, the DMS's own invoice number. Several in one are written `27039/27037`. Cancelled and return invoices have a separate numbering that overlaps, so they are never read here.

## On the page

- **Invoice** under a vendor's name opens the invoice beside the cashout's figures, and the DMS's own PDF. The PDF is fetched when opened and kept nowhere.
- **Differs from invoice** means the COD or a delivery charge isn't what the invoice says.
- **Extra charges** can be added as named lines until the cashout is approved. A charge found later goes on the vendor's next cashout.
- **Pay together with** puts a vendor's waiting invoices into one cashout, with one bank charge.
- A cashout made this way has no payment method, and can't be approved until one is chosen.

## Where it is

`app/Services/Dms/Invoices/` reads and makes them, `CashoutInvoiceController` serves the page, `frontend/src/components/cashouts/` draws it. Tests: `CashoutsFromInvoicesTest`, `cashoutInvoices.test.ts`.
