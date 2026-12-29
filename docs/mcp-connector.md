# Claude connector

One endpoint, `POST /api/mcp`, that Claude connects to as a custom connector.
It cannot reach past what the person who owns it can open in the app, and it
only reads until a company admin lets that one connector make changes.

## How the permissions work

A connector token is **not** a principal with rights of its own. It names a
`User` and a `Company`, and every tool re-asks the same questions the HTTP
routes ask about that person:

1. Is the module switched on for this company? (`EnsureFeatureAccess::moduleEnabledForCompany`)
2. Does the person hold the `CompanyUserModule` grant for it?
3. Where the matching controller checks a Spatie permission — `reports.financial.view`
   for the GL reports, `tax.return.view` for VAT — does the person hold that too?

So a connector shows Claude exactly what its owner would see in the browser, and
taking a grant away takes it away from Claude in the same breath. There is
deliberately no second permission model: one would drift from
`CompanyUserModule` the first time a module was added, in the direction of
showing too much.

Tools are filtered twice — once when `tools/list` is answered, and again when
one is called. The second is the one that matters, because a client may call
whatever it likes and a grant withdrawn five minutes ago has to bite now.

## Issuing one

### From the browser

**Settings → Claude.** Give it a name, press Issue connector. The token is shown
once, with a copy button and the `claude mcp add` line already filled in, and
underneath it the list of tools that connector can actually answer.

Anyone with access to the company can issue one **for themselves**. That is not
a privilege: a connector carries the access of the person it names and not one
permission more, so being handed your own access in another shape escalates
nobody. The user is taken from the session and never from the request — a field
naming somebody else would be a way to mint a credential that acts as them.

Revoking is a POST, not a DELETE: nothing is deleted. `is_active` goes false
and the row stays, so a revoked connector is still on the list with the date it
was last used.

You see and revoke your own. A company admin sees and can revoke everybody's,
because these are long-lived bearer tokens on their books: unlike a browser
session they do not expire and do not stop at 2FA, so somebody has to be able
to see the list and end one.

### From a shell


```bash
php artisan mcp:connection issue \
  --user=someone@example.com \
  --name="Amit's laptop"
```

`--company` is only needed when that person belongs to more than one, and it
takes part of the name as happily as a UUID (`--company=packrs`). Where the
name is ambiguous the command prints the choices rather than leaving you to go
and look one up. It only ever matches companies that person belongs to — a
connector for one they cannot open would answer nothing anyway.

The token is printed once; only its SHA-256 hash is stored. The command also
prints the two ways to add it.

It then prints the tools that connector will actually offer, and for the rest,
which of the three gates closed:

```
Tools this connector will offer (6 of 8):
  yes trial_balance
  yes staff_directory
  ...
  no  cod_report — the "dms_sync" module is switched off for this company
  no  vat_return — missing the "tax.return.view" permission (carried by the
      Owner, Accountant, Bookkeeper and Viewer roles)
```

That matters because a connector carries its owner's access and nothing more,
so one issued to somebody without the grants is **empty, not broken** — and from
Claude's end the two look identical. Which gate closed decides whose job the fix
is: a module switch, a module grant, or a permission the screens never used.

The reason is never served over the wire. The connector tells Claude what it may
call, never what it may not and why — that would be handing a model a map of the
permissions it does not have.

```bash
php artisan mcp:connection list                 # who has one, and when it was last used
php artisan mcp:connection revoke --id=<uuid>   # stops working on its next request
```

The person must already have access to the company. Issuing a connector grants
nothing — it carries whatever access they have — so one issued for somebody with
none would list no tools and answer nothing, which looks configured and is not.

## Adding it

Each company has its own address, `/api/mcp/<company-name>`, because Claude takes
one address only once. The name is a label: the token says whose books, and
connectors on the plain `/api/mcp` keep working.

**Claude Code**

```bash
claude mcp add --transport http packrs https://<host>/api/mcp/<company-name> \
  --header "Authorization: Bearer packrs_mcp_..."
```

**claude.ai** — Settings, Connectors, Add custom connector, with the URL
`https://<host>/api/mcp/<company-name>` and the token as the credential.

Three header spellings are accepted: `Authorization: Bearer`, `X-Api-Key` and
`X-Auth-Token`. A token in the query string is **not** read — a URL is written
to every access log between Claude and here.

## The tools

| Tool | Needs |
|---|---|
| `trial_balance`, `income_statement`, `balance_sheet`, `cash_flow` | `general_ledger` + `reports.financial.view` |
| `vat_return` | `general_ledger` + `tax.return.view` |
| `profit_and_loss` | `reports` (the same gate as the Profit & Loss page) |
| `cod_cashouts` | `cod_cashout` |
| `cod_report` | `dms_cod_report` |
| `expense_vouchers`, `pending_expense_vouchers` | `expense_vouchers` |
| `staff_directory` | `staff` (pay only with `salary`) |
| `income_entries` | `income` |
| `expense_entries` | `expenses` |
| `cod_position` | `dms_sync` |
| `hr_overview` | `hr` |
| `attendance_summary` | `attendance` |
| `daily_cash` | `daily_cash` |
| `advances_outstanding` | `advances` |

These answer the questions people ask most, each with its own arithmetic or
its own totals. Everything else the app has a screen for is behind nine more,
one for each part of the business, with a `view` to choose the list:

| Tool | Views |
|---|---|
| `vendors_and_payables` | vendors, a vendor's statement, dues, scheduled payments, loans and payables |
| `cash_and_bank` | balances, bank accounts and lines, what each line looks to be for, contra, cash counts, intercompany |
| `cod_and_daily_cash` | rider collections, daily cash, cashouts one by one, payment calendar, COD flow, penalties |
| `people_and_pay` | attendance, leave, corrections, punches, riders out, performance, salaries, letters, complaints |
| `dms_and_ncm` | parcels, every parcel's status for the followed shops, DMS vendors, rider COD check, sync history, NCM orders and transfers, NCM against the books, exchange orders, vendor shops, integrations |
| `ledger_books` | accounts, journal, one account's ledger, fiscal years, sales and purchase books |
| `management_reports` | dashboard, income and expense, COD reconciliation, delivery profitability, vehicle costs, riders' usual expenses |
| `billing_stock_assets` | customers, invoices, bills, payments, ageing, items, stock, assets |
| `records_and_history` | categories, a voucher's history, audit log, deleted entries |

There are 177 reads in this API and a model picks badly from a list that long,
which is why they are gathered. Each view answers from the screen's own route
through `AppRoute`, which runs that route's own gates, so a view costs exactly
what its screen costs and `ScreenView` repeats none of it. A person is told only
of the views they could open. A new screen needs one `ScreenView` line in
`ScreenReads`.

Left out on purpose: people's logins, roles and sessions, connector and
integration secrets, DMS and NCM credentials, chat, uploaded files, the text of
HR letters and complaints, and where a rider is on the map. `PrivateDetails`
strips phones, emails, addresses, account and ID numbers, tokens and links from
whatever is left, by the shape of the key, so a new `customer_phone` column is
covered the day it is added.

`hr_overview`, `attendance_summary` and `advances_outstanding` call the same
controllers their screens call, so the arithmetic — `AttendancePay`'s paid
days, for one — has one implementation, and they pass what those screens
accept (`per_page` at most 100). Whatever such a screen nests, the registry
strips before it leaves: email, phone, address, bank and citizenship details,
login IPs and times, and the salary on a nested staff record, which has its
own grant. A model needs none of these to answer a question about money.

`attendance_summary` gives pay only for exactly one calendar month. Pay is a
monthly salary spread over the days of the window, so one day would be paid
as a month and two months as one; other windows keep the counts and say why
the pay is missing.

`income_entries`, `expense_entries` and `daily_cash` read their own records:
uncapped totals by status, category and source (or person), then the rows
with names only, 200 at a time with `offset`. Borrowing the screens sent one
page of whole rows — too large for a month of COD service charges, and the
first hundred passed off as the lot. `daily_cash` asks for one date because
its screen has no range; with none it gives the latest day that has entries.

`cod_position` answers from the side the company is on. A vendor portal gets
its COD page's card. The courier gets what its pending COD cashouts owe each
vendor: the vendor-portal sum, asked of the courier, set the parcels the DMS
feed happens to hold against every cashout ever and came out tens of millions
below zero.

Dates are parsed strictly. `Carbon::parse` reads "last Tuesday" and "+1 week"
quite happily, so a tool promising YYYY-MM-DD and parsing loosely would
answer about a date nobody asked for instead of saying it could not.

Every tool takes an explicit `from`/`to` date range. The lists run to tens of
thousands of rows, a client caps results near 150,000 characters, and this app's
date filters are sargable — an open-ended scan would miss the index and answer a
different question than the one asked.

`cod_report` reads the **stored** `dms_cod_report_rows` and says when they were
synced. It never triggers a live DMS scrape: that signs into a courier panel and
walks it page by page under a four-minute budget of its own, which is longer
than a tool call gets. Those rows are written only by the refresh button under
DMS Sync → COD report, never by the daily sync, so an empty answer says so and
points at `cod_cashouts`.

### Posted ledger versus the records

The five statements and `vat_return` read journal entries, and journal entries
are written only by the nightly `accounting:backfill` run (03:00). Income,
expense and COD cashouts saved since its last run are in the app but not yet in
the ledger, so a statement can read zero for a month the Profit & Loss page
shows full. Each statement now carries `not_yet_in_ledger`: what the next run
would post for the same dates, and the latest record date the ledger has.

`profit_and_loss` reads what the Profit & Loss page reads, through the same
class (`ProfitLossReport`): income entries plus the service charges on every COD
cashout that is not cancelled — commission, inside and outside valley, banking,
cancellation and additional. That is where COD income comes from: the DMS sync
drafts a `pending` cashout per vendor per day, and saving it with a payment
method writes an `approved` income entry with source `cod_cashout` for the
charges. The page excludes those mirror entries and counts the charges once,
from the cashout, and so does this. The tool also cuts the money by the app's
statuses — entries `pending`/`approved`/`rejected`, cashouts
`pending`/`completed`/`cancelled` — with `approved_only` the signed-off part.

`expense_vouchers` totals every voucher by stage, using the voucher's `status`
(`pending`/`approved`/`rejected`) and `verification_status`
(`pending`/`verified`/`failed`). Approving a voucher writes an expense entry
that itself starts `pending`, so `approved_by_transaction_status` shows those.
Lists are capped at 200 rows; totals are not, and `offset` pages the list.

## Protocol notes

- Streamable HTTP, JSON-RPC 2.0. The older HTTP+SSE transport is not built —
  clients still support it, but it is being deprecated.
- Stateless: no `Mcp-Session-Id`, nothing held between calls. Nothing here
  streams, and a session store would have to be shared across web workers.
- Methods: `initialize`, `ping`, `tools/list`, `tools/call`. A notification
  (no `id`) is answered with `202` and no body.
- `initialize` echoes back the client's own `protocolVersion`. This server
  speaks three methods that have not changed across revisions, so naming a
  version of its own would only create a disagreement it has no reason to have.
- A tool that fails returns `isError: true` with the reason, not a JSON-RPC
  error — so the model can read it and try something else, rather than the
  client deciding the server is broken.

## Adding and approving

Off by default. `mcp_connections.can_write` is false on every connector, old and
new, until a company admin presses **Allow changes** beside it in Settings →
Claude. That is one connector at a time, it is written to the audit log, and
either the admin or the connector's owner can turn it off. The token does not
change. Claude lists tools when it connects, so it may need the connector
refreshed, or a new chat, before it offers the new ones.

| Tool | Needs |
|---|---|
| `add_expense_voucher` | `expense_vouchers` add |
| `check_expense_voucher` | `expense_vouchers` verify |
| `decide_expense_voucher` | `expense_vouchers` approve |
| `add_income_entry`, `add_expense_entry` | `income` / `expenses` add |
| `decide_income_entry`, `decide_expense_entry` | `income` / `expenses` approve |
| `add_rider_cash`, `decide_daily_cash`, `decide_rider_collection` | `daily_cash` add / approve |
| `add_staff_advance`, `decide_staff_advance` | `advances` add / approve |
| `add_leave_request`, `decide_leave_request` | `attendance` add / approve |
| `decide_attendance_correction`, `decide_overtime` | `attendance` approve |
| `decide_exchange_order` | `exchange_orders` approve |

Each one presses the button the screen presses. `AppRoute` runs the same route
with the same middleware, so the module switch, the grant, the role cap, the
two-person rule on vouchers, the funds check, the advance limit and any rule
added to a controller later all still decide. What `WriteTools` adds is only
ever stricter:

- a new entry is always pending;
- an approval names the amount (or the person) it is approving, and is refused
  when the record has changed since, or was already decided;
- an entry like one already there is refused, naming it. A real second one
  goes in with `separate_from` set to that reference, so a request sent twice
  still finds the first one's entry;
- staff, categories and payment methods are matched whole, never guessed;
- a payment method has to be one the app knows, because the funds check skips
  one it does not;
- a staff member's expense has to be a voucher. A plain expense or a cash entry
  that names one is refused, so a voucher's checks cannot be stepped round;
- a voucher marked above what its rider usually claims is refused once, with the
  figures, before an admin can approve it.

One company's writes run one at a time. Every tool carries MCP's `annotations`:
reads say `readOnlyHint: true`, these say false, and Claude asks the person
before each call to one of these. That prompt is Claude's and its owner can turn
it off there, which is why none of the rules above rely on it.

The entry log says `via: mcp` and names the connector beside the person, for
these as for everything else.

### A person's own books

A company whose kind is **Personal finances** (Settings, Company Info) starts
from the bank: nobody enters a payment beforehand, so there is nothing for a
line to be matched to. Its connector is offered three more, which no other
company sees or can call:

| Tool | Needs |
|---|---|
| `add_bank_lines` | `bank_recon` add |
| `sort_bank_lines` | `bank_recon` edit |
| `undo_bank_lines` | `bank_recon` delete |

`add_bank_lines` skips a line that is there already, by the same test as the
statement upload (`StatementLines`). `sort_bank_lines` turns every open line
that fits into income, expense or a transfer. Called without `lines` and
`total` it only says what fits; with them it does it, and refuses if either
figure is no longer right. A transfer is written once, whichever of the two
accounts is sorted first. A line that looks like an entry typed in by hand is
left open. `undo_bank_lines` takes back one sort or one import whole, reversing
in the ledger whatever the nightly run had posted.

The bank account needs a payment method linked to it, where its balance is kept.

Slack does not offer these: `/packrs report` reads `ToolRegistry`, and writes
live in `WriteTools`.

### A connector for one job

Issued with the scope `hr_agent`, a connector has the few tools in
`HrAgentTools` and can call no others: see `docs/hr-onboarding.md`. With
`label_reader` it has the two in `LabelTools`: see `docs/label-entry.md`. A scope this
version does not know has no tools at all.

## Not built, on purpose

- **Deleting and editing.** Neither, but for taking back bank lines in a person's own books.
- **Posting to the ledger.** Journals, invoices, bills and depreciation.
- **Anything that marks money as gone.** Paying a salary, completing a COD
  cashout, contra transfers, loan repayments, bank matching. Those stay on their
  screens, where the person doing it can see the whole of it.
