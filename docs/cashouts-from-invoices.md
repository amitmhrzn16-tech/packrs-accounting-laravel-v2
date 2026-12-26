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

## Only with an invoice

While the reading is on, a cashout typed by hand needs its DMS invoice too. The number is looked up in what was read, and otherwise asked of the DMS live, on the form as it is typed and again when it is saved.

- The form fills in the vendor, the day, the COD and the charges from the invoice. When the invoice is for another shop it says so, but doesn't refuse: the books and the DMS spell some shops differently.
- No such invoice, or a reference that isn't an invoice number: refused, with the reason. A DMS that doesn't answer is refused with its own message.
- Cancelled and return invoices are numbered apart and don't count. Their charge goes under **Cancellation Charges** of the vendor's next cashout.
- Cashouts already made stay as they are. The check comes only when somebody changes their reference.

## When a vendor is due

**Vendor payments due** follows the invoices (`PaymentsDue`):

- **Due** the day the DMS makes the invoice, with its amount. Several invoices in one cashout are due once, with the last of them.
- **Late** when it is still unpaid the next day. Today's list keeps showing it for 14 days.
- **Expected** on the vendor's usual days, before there is an invoice. There is no amount and no Pay button yet.

It has a page of its own beside the cashouts, with the number, the amount and how many are late at the top. A drop-down shows only the late, due, expected or paid ones.

The usual days are learnt (`UsualInvoiceDays`), at the first reading and then once a week, from the DMS's invoices of the last 26 weeks. A weekday counts when the vendor had an invoice on at least 60% of such days, three times at the least, and on one of the last three. Days with hardly any invoices, like holidays, are left out of the count. Held against 26 November to 25 December 2026, four of five expected days had their invoice. A vendor without a habit gets no days and is due when its invoice is made.

Payment days set by a person on the Vendors page win over the learnt ones. **Show payment days** lists every vendor with its days and the next one.

## Making a DMS invoice from here

Off until somebody who can approve cashouts switches it on, under Ready to invoice. The list there is the DMS's COD report, read once a day and with Read now: vendors with parcels left to invoice, those whose invoice is late or due today first.

- When a vendor's invoice is due (`NextInvoice`): the first of its usual days after its last invoice. Days set by hand win. A vendor without a usual day is likely due when as many days have passed as usually do between two of its invoices. That is a rough guess, so it is never called late: held against 26 November to 25 December 2026, that was within three days four times in ten. One with fewer than four invoices in six months has no due day.
- For the vendors late, due today or likely due, the day's reading also asks the DMS for their Verified parcels and keeps the count, the COD and the charges in `dms_ready_vendors`. For the others the list shows the COD report's own figures, which count parcels not verified yet too.
- The parcel dates are the DMS page's own From and To: the day a parcel was created.
- Opening a vendor asks the DMS for its Verified parcels at that moment. Names and addresses are shown and not kept.
- Each parcel shows its number and the day it was created. The day comes from the DMS's parcel list, which is slower, so it fills in a little later, and the oldest then move to the top. An invoice doesn't wait for it.
- The vendor's cancelled and return invoices that the DMS calls Unpaid are listed too, with their charges (`CancelledCharges`). The ticked ones come off this payment as its cancellation charge. Their COD never came in, so it is not counted.
- The DMS leaves them Unpaid after a cashout took their charge, until somebody presses Paid there. So the numbers taken here are kept in `cashout_cancelled_invoices` and not offered again, unless that cashout is rejected, deleted or has its cancellation charge lowered. Those from the day of the vendor's last cashout with a cancellation charge typed by hand, or before, start unticked.
- A person unticks what should stay out, can hold part of the COD, and presses Generate, then confirms. It is one vendor and one invoice at a time. Nothing schedules it.
- The parcels are read once more before anything is sent. If one is not waiting any more, it stops.
- The press is written to `dms_invoice_requests` first, and the DMS is asked once. Whether the invoice exists is read off the DMS's own invoice list, never off its answer.
- If nobody can tell, it says so, and the same vendor can't be tried again for ten minutes.
- The invoice's cashout is made the way a reading makes it: pending, with no payment method.

## Holding part of a payment

A hold keeps back part of a waiting cashout's COD, with a reason. The amount comes off that cashout's own COD, so no report takes it for a charge or for income, and the vendor's ledger still shows it as owed.

- Release makes a waiting cashout for the held amount, with the reference "27758 hold" and no charges. It is paid and approved like any other.
- Put back returns the amount to the cashout it came off, while that one is still waiting.
- When the cashout is rejected or deleted, its hold ends. When the releasing cashout is, the money is held again.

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

`app/Services/Dms/Invoices/` reads and makes them, `CashoutInvoiceController` serves the page, `frontend/src/components/cashouts/` draws it. `InvoiceLookup` answers whether the DMS has an invoice. `VendorBills` and `VendorBillController` are the bills. `GenerateForm`, `InvoiceMaker` and `ReadyToInvoiceController` make a DMS invoice; `VendorHolds` and `VendorHoldController` are the holds. Tests: `CashoutsFromInvoicesTest`, `MakeDmsInvoiceTest`, `DmsCodReportTest`, `cashoutInvoices.test.ts`, `vendorBills.test.ts`, `readyInvoices.test.ts`.
