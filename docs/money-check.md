# The nightly money check

Bank Reconciliation > **Money Check** puts four things side by side every night
at nine, on the company's clock, and lists only what does not agree.

It is **off until an admin presses Switch on**. It reads rows this app already
has: nothing is asked of the DMS, Fonepay or a bank, no entry is written,
changed or approved, and it uses no AI. Its own two tables are
`money_check_settings` and `money_check_gaps`.

| Check | Agrees when | Otherwise |
|---|---|---|
| Riders (`handover`) | COD delivered in the DMS equals what the rider handed in, within Re 1 | short, over, no entry, no delivery |
| Fonepay (`fonepay`) | a rider's Fonepay is on the statement, less the bank's Rs 5 for each payment | not arrived, different amount, cash and Fonepay swapped, paid with no entry |
| Transfers (`transfer`) | a transfer entered into the bank is on its statement | not in the bank |
| Cashouts (`cashout`) | settlement number and amount agree with a payment (`StatementMatcher`) | paid twice, different amount, no payment |

## Dates

The DMS puts a parcel on the day its status last changed, often the morning
after the delivery, and some riders hand in two days together. So
`RiderHandovers` matches the money first and lets the dates be a day or two
apart. Rider COD Check compares strictly by date, so it shows more differences.

A difference counts after two days. Before that it is only counted as waiting.
Every night looks back 30 days, or to the oldest open difference, 120 at most.

## When it can't tell

- No bank account or statement: the three bank checks say so and list nothing.
- Days a statement does not cover are never called unpaid.
- Days the DMS was not read for riders are left out.

## The list

- One seen again keeps the night it was first seen. One that agrees now goes away.
- **Explain** writes a reason and moves the line under Explained. It comes back
  if its amounts change. The entry itself is not touched.
- Seeing the list needs Bank Reconciliation, view. Explaining needs edit, and
  the switch needs a company admin.
- The connector reads it as `cash_and_bank`, view `money_check`.

## Not here yet

Fonepay's own payment messages are not stored in the app, so Fonepay is checked
against the bank statement only, once it is uploaded.
