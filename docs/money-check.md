# The nightly money check

Bank Reconciliation > **Money Check** puts the DMS, the riders' entries, Fonepay and the bank side by side every night
at nine, on the company's clock, and lists only what does not agree.

It is **off until an admin presses Switch on**. It reads rows this app already
has: nothing is asked of the DMS, Fonepay or a bank while it checks, no entry is
written, changed or approved, and it uses no AI. Its own two tables are
`money_check_settings` and `money_check_gaps`. The payments and statements it
reads come in by the feeds below, each with a switch of its own.

| Check | Agrees when | Otherwise |
|---|---|---|
| Riders (`handover`) | COD delivered in the DMS equals what the rider handed in, within Re 1 | short, over, no entry, no delivery |
| Riders' Fonepay (`fonepay`) | a rider's Fonepay is among Fonepay's mails, or on the statement less the bank's Rs 5 for each payment | not arrived, different amount, cash and Fonepay swapped, paid with no entry |
| Fonepay into the bank (`settled`) | a payment Fonepay mailed is on the statement, by its payment number | not in the bank, short, over |
| Transfers (`transfer`) | a transfer entered into the bank is on its statement | not in the bank |
| Cashouts (`cashout`) | settlement number and amount agree with a payment (`StatementMatcher`) | paid twice, different amount, no payment |
| CorporatePAY (`payout`) | a payment that was started leaves the bank within five days, and one that failed is sent again | failed, not in the bank |

## Dates

The DMS puts a parcel on the day its status last changed, often the morning
after the delivery, and some riders hand in two days together. So
`RiderHandovers` matches the money first and lets the dates be a day or two
apart. Rider COD Check compares strictly by date, so it shows more differences.

A difference counts after two days. Before that it is only counted as waiting.
Every night looks back 30 days, or to the oldest open difference, 120 at most.

## When it can't tell

- No bank account or statement: the bank checks say so and list nothing.
- Days a statement does not cover are never called unpaid.
- Days the DMS was not read for riders are left out.

## Where the error is

The panel on top names the two places each check compares and says which has the
most differences. **Where is the error?** on a line opens its explanation
(`frontend/src/lib/moneyCheckWhere.ts`):

- **The two places** and what each says, and what is wrong between them. This is known.
- **What the records show** about the reason. For a rider `RiderClues` looks for a
  parcel for exactly what is missing, a parcel for exactly what is extra that the
  DMS marks cancelled or paid online, an entry the office rejected, and a second
  entry for the same money. The page adds two digits that changed places, and
  another line on the list for the same money. Where they show nothing, it says so.
- **It can be one of these**: usual reasons, never said as a fact.
- **Look here first**, with a link when the person may open that page.
  Daily Cash opens on that rider and day (`frontend/src/lib/dailyCashLink.ts`).
  For a payment with no entry it opens on the days the entry can be on: four
  before the payment to the day after. Submissions waiting for approval are
  narrowed the same way. A line on top says what is shown, with Show all beside it.

Lines found before this was added get their facts at the next check.

## The list

Lines are numbered and go by name: riders, other staff, vendors, then bank and
transfers, which are about no person. Each person's oldest line is first. The
filters are the person, vendor or whole section, the place, and money missing or
extra. They only hide lines on the page: the totals on top count everything.

- One seen again keeps the night it was first seen. One that agrees now goes away.
- **Explain** writes a reason and moves the line under Explained. It comes back
  if its amounts change. The entry itself is not touched.
- Seeing the list needs Bank Reconciliation, view. Explaining needs edit, and
  the switch needs a company admin.
- The connector reads it as `cash_and_bank`, view `money_check`.

## Where it reads from

Each source below is off until an admin starts it on the Money Check page.

**Fonepay's and CorporatePAY's mails** (`fonepay`, `corporatepay`). *Set up*
gives a Google Apps Script with a new key inside. The owner of the mailbox
pastes it at script.google.com and runs `start`; from then on it sends the text
of those mails, and no others, to `POST /api/payment-mails` every fifteen minutes.
A new script ends the old key, and only a hash of the key is kept.

- One row for each payment (`payment_mails`), by Fonepay's own number, or the
  batch number of a failed payment. The same mail twice is one payment.
- A payment that has both a mail and a statement line is one payment.
- Only days with mails around them count. A silence of more than 28 hours means
  the mails stopped, and nobody is called late for those days.
- CorporatePAY's mail says that a payment was *started*. It never counts as
  paid: only the statement can say so. A failed one is listed until a later try
  or a statement line shows it.
- A bulk transfer reaches the statement as one line for each person, so its
  total stays under waiting.

**Bank statements CorporatePAY mails** come with the same `corporatepay` script,
to `POST /api/payment-mails/statements`. CorporatePAY sends one as an attachment
when somebody asks for it there; it does not send them by itself. The script
names the ones it sees, and sends only those not read before. Each goes the same
way as one from Slack, below, and is refused for the same reasons.

- **Its account** is the one whose number is in the PDF's heading. When the app
  does not have it, it is added with the heading's name, number, type and branch
  and the bank in the mail's subject, if the holder is this company by its name or
  legal name. Any other statement waits, and is read once its account is here.
- **Its heading** in the books is the payment method that account stands for.
  It is found from the bank's name in the mail's subject and from the entries its
  lines were matched to: at least 20, nine in ten under one heading. Where these
  disagree, or two headings fit, or none, the page asks. An account whose bank is
  not known takes the heading's name. This moves no entry and changes no balance;
  *Account balances* then also shows what the bank last said beside the heading.
- **Its lines** are matched when they are certain: the settlement number and the
  amount, a day's NCM transfers, a payment the bank sent back. It is the same
  note a person makes under Suggested Matches, shown as *by itself*. Anything
  less stays a suggestion. *Undo* takes one back, and it is not made again.
- No cash-out, income, expense or transfer is written, approved or changed.

**Bank statements from Slack** (`slack`). `money:statements` looks at one
channel every five minutes and reads each statement file once (PDF, Excel or
CSV), also one sent as a reply. It goes the same way as an upload under Bank
Reconciliation, so a line that is already there is not added again, and *Take
back* removes what a file brought. It refuses, and says why under the file:

- one whose balances do not add up from line to line,
- one it can't tell the bank account of, or can't open.

The bot needs `channels:history` (or `groups:history` for a private channel),
`files:read` and `chat:write`, and an invitation to the channel. Its token is
stored encrypted and never sent back to the page. Answers in Slack give days and
counts, never amounts.
