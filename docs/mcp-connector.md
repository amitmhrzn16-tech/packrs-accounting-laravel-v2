# Claude connector

One endpoint, `POST /api/mcp`, that Claude connects to as a custom connector.
It is read-only, and it cannot reach past what the person who owns it can open
in the app.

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

**Claude Code**

```bash
claude mcp add --transport http packrs https://<host>/api/mcp \
  --header "Authorization: Bearer packrs_mcp_..."
```

**claude.ai** — Settings, Connectors, Add custom connector, with the URL
`https://<host>/api/mcp` and the token as the credential.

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
| `cod_report` | `dms_sync` |
| `expense_vouchers`, `pending_expense_vouchers` | `expense_vouchers` |
| `staff_directory` | `staff` (pay only with `salary`) |
| `income_entries` | `income` |
| `expense_entries` | `expenses` |
| `cod_position` | `dms_sync` |
| `hr_overview` | `hr` |
| `attendance_summary` | `attendance` |
| `daily_cash` | `daily_cash` |
| `advances_outstanding` | `advances` |

Fifteen, and that is close to the ceiling on purpose. There are 177 reads in
this API; a model picks badly from a list that long, so these are the
questions people actually ask rather than one tool per endpoint.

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

## Why read-only

The things worth automating here — approving a voucher, paying a salary run,
posting a journal — are the things that move money, and a mistaken one is a
payment somebody has to chase back. The value is in the reading anyway: the
questions people actually ask are "what is owed to vendors", "what did we spend
on petrol last month".

## Not built yet

- **Attendance summary.** Its paid-days and per-day-rate arithmetic lives in
  `AttendanceController::summary`, and a second copy of money maths is how the
  two drift. It wants extracting to a service first.
- **Writes.** See above.
