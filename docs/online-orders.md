# A shop's online sales into its books

A shop keeps its orders in a Google Sheet and is paid through Fonepay, which
mails it once for each payment. This reads both and enters each payment in
Income by itself, with the customer and the goods. The page is **Online Orders**,
under Transactions.

It is **off** until a company admin switches it on, and has three positions:

| | |
|---|---|
| Off | nothing is read or kept |
| Practice | orders and payments are read and matched. Nothing is entered |
| Live | each payment becomes one income entry, **pending** |

Live can only follow practice. Nothing here approves an entry.

## What reads the sheet and the mail

A small script on the shop's own Google account, on a timer every 30 minutes
(`resources/scripts/online-orders.gs`). The page makes it with a key inside, and
only the key's hash is kept here. It asks first whether to read and from which
day, so while the feature is off it reads nothing. It never writes to the sheet
or the mailbox, and leaves the address column behind. Of a phone number only the
first and last three digits are kept, which is what Fonepay shows.

A new script stops the old one.

## Whose payment it is

1. The same amount, and the ends of the phone number agree: certain.
2. What is left is lined up in order on the same amount within two days
   (`PaymentMatcher`). A name in the remark makes it certain, otherwise it is
   likely, the entry says so, and the page lists it.
3. No order after an hour: entered with "customer not found". The name is filled
   in when the order shows up, as long as the entry is pending and nobody wrote
   over the words.

## Never twice

- A payment is known by Fonepay's reference. Deleting its entry leaves the mark,
  so it is not made again. An entry somebody typed with that reference counts.
- An order keeps its identity when rows move. A corrected phone or date makes a
  new order and the old one goes.
- A tab that comes back with far fewer orders than before changes nothing, and
  the page says so.
- **The bank statement.** The bank pays Fonepay in lumps: from 3 PM on with the
  next day's first, before 10 AM, and 10 AM to 3 PM (`BankLumps`). A statement
  line that adds up to payments entered here is matched to them, and "Add as
  Income" on it is refused. A lump entered from the statement earlier is
  recognised, and its payments are not entered. The hours were seen on one
  shop's statement; a line that doesn't add up is left for a person.

## COD

Not an entry. An order the sheet calls delivered, verified or invoiced is owed by
the courier, and shown by the courier's invoice number. It is settled by the
courier's own completed cash-out with that number, or by a person's press, and
neither enters anything here. The income comes with the cash-out or the bank
line, as before.

## Refunds

The sheet only says in words that money goes back ("refund", "paid 500 extra"),
so such a payment is **not entered** until a person says how much on the page.
A figure right beside the word is suggested, never used by itself.

| | Entry, pending | Category |
|---|---|---|
| What the customer keeps buying | income | the usual one |
| What goes back | income, reference ending in `-R` | Customer money to pay back |
| The day it was paid back | expense, reference ending in `-P` | Paid back to customers |

The two parts add up to what the bank received, so the statement's lump still
matches. A refund found out later corrects the entry while it is pending and on
no bank line. After that the sale stays whole and only paying back is entered.
The page pays nobody.
