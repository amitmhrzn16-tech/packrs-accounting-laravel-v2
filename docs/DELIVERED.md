# Packrs Accounting — Rebuild Delivered

**Status:** Week 1–12 backend complete. 52 feature tests pass (190 assertions). `migrate:fresh --seed` green.
**Frontend rebuild:** deferred by explicit agreement — architecture preserved, API contract stable.

## What the system does now

A true double-entry, accrual-basis accounting system with per-company module subscriptions.

### Core engine (always on)
- **General Ledger** — Chart of Accounts (hierarchical, 5 templates: Service / Retail / Manufacturing / Logistics / Blank), balanced journal entries, period locking, immutable-once-posted with reversing-entry workflow, BigDecimal precision (`brick/math`, 4dp tolerance), multi-currency with FX conversion to base.
- **Financial Statements** — Trial Balance, Income Statement (P&L), Balance Sheet (with auto-computed Current Year Earnings), Cash Flow (direct method, reconciled to net change in cash), Ledger by account with running balance.
- **Tax / VAT** — default VAT 13% + No VAT rates provisioned; VAT Return (output − input = net payable), Sales Book, Purchase Book for IRD-style filing.
- **Multi-currency** — NPR + USD/INR/EUR/etc. seeded; every JE line stores both transaction and base-currency amounts.

### Opt-in modules (per-company)
| Module | What it gives you |
|---|---|
| `ar` | Customers, invoices (VAT/abbreviated/non-VAT), payment collection + allocation, AR aging |
| `ap` | Vendors, bills, vendor payment + allocation, AP aging |
| `inventory` | Items (inventory/non-inventory/service), warehouses, weighted-avg costing, stock adjustments, valuation report, auto-COGS on outbound |
| `banking` | Bank accounts, statement import, match bank lines ↔ journal lines, reconciliation with book/statement balance check |
| `payroll` | Staff (legacy preserved), batch payroll runs that post one consolidated JE per month |
| `fixed_assets` | Categories, assets, straight-line depreciation schedule + monthly posting, disposal with gain/loss JE, asset register |

Modules hide their endpoints when disabled (`module:<key>` middleware → 404). Data is preserved — re-enable and it's back.

## Security

- **Auth:** Sanctum SPA cookie mode (no bearer tokens), CSRF, session regeneration on login, httpOnly encrypted session cookies.
- **2FA:** TOTP (pragmarx/google2fa) — enrolment with QR code, recovery codes (10 single-use, hashed), verified sign-in gate middleware (browser session and phone token). See `docs/two-factor.md`.
- **RBAC:** spatie/permission in teams mode (team_id = company_id). 88 permissions catalogued. 5 default roles auto-provisioned per company: Owner / Accountant / Bookkeeper / Cashier / Viewer.
- **Audit:** spatie/activitylog on all money-touching models; user + IP + before/after payload.
- **Multi-tenant:** global `BelongsToCompany` scope on every tenanted model + `EnsureCompanyAccess` middleware; cross-tenant query blocked at ORM layer.
- **Rate limits:** `auth` 5/min, `api-write` 60/min, `api-read` 300/min, `reports` 10/min.
- **Headers:** CSP, HSTS (prod), X-Frame-Options DENY, X-Content-Type-Options nosniff, Referrer-Policy.
- **Passwords:** min 12 chars, complexity, backoff lockout after 5 fails, bcrypt cost 12.
- **Sessions:** per-device tracking, "sign out other devices" endpoint.
- **Encryption at rest:** `totp_secret` via Laravel `encrypted` cast.

## API surface (summary)

All under `/api/companies/{id}/…` (company-scoped) unless marked global.

- **Global:** `/auth/*` (login, register, me, logout, 2fa/*, sessions/*), `/companies` (CRUD), `/users`, `/sanctum/csrf-cookie`.
- **GL (always):** `/accounts`, `/accounts/tree`, `/journal-entries[?from,to,posted]`, `.../post`, `.../reverse`, `/fiscal-years`, `/fiscal-periods/{id}/lock|unlock`.
- **Reports:** `/reports/{trial-balance,income-statement,balance-sheet,cash-flow,vat-return,sales-book,purchase-book,ar-aging,ap-aging,stock-valuation,asset-register,ledger/{accountId}}`.
- **Modules:** `/modules`, `/modules/{key}` (toggle), `/customers`, `/invoices[,/post,/void]`, `/customer-payments`, `/vendors`, `/bills[,/post,/void]`, `/vendor-payments`, `/items`, `/warehouses`, `/stock-adjustments`, `/stock-movements`, `/bank-statements/import`, `/bank-matches`, `/bank-reconciliations[,/complete]`, `/fixed-assets[,/run-depreciation,/dispose]`, `/payroll-runs`.

Full route list: `php artisan route:list --path=api`.

## CLI

- `php artisan accounting:backfill --company=<id>` — converts legacy `transactions`/`salary_payments`/`advances`/`daily_cash`/`cod_cashouts` into balanced journal entries. Idempotent, `--dry-run` supported.
- `php artisan db:seed --class=Database\\Seeders\\DemoCompanySeeder` — spins up a fully-wired demo company with CoA, one paid invoice, one open bill.

## Demo login

After `php artisan migrate:fresh --seed && php artisan db:seed --class=Database\\Seeders\\DemoCompanySeeder`:

- Email: `demo@packrs.test`
- Password: `DemoPass!234`

Start the server (`php artisan serve`) and poke at the API with curl or Postman.

## Test inventory

```
tests/Feature/
  AuthFlowTest.php              (6 tests — SPA cookie auth, lockout, weak password reject)
  GeneralLedgerTest.php         (9 tests — posting, balance, period lock, reversal, FX, trial balance)
  BackfillAndStatementsTest.php (5 tests — legacy → JE migration, P&L, BS, CF, source link)
  CompanyCreationAndModulesTest (7 tests — wizard, opening balances, module toggle, core-protection)
  ArInvoiceFlowTest.php         (5 tests — VAT invoice, partial payment, overallocation, void, aging)
  ApBillFlowTest.php            (3 tests — VAT bill, partial payment, AP aging)
  InventoryFlowTest.php         (5 tests — weighted avg, outbound=avg, insufficient stock, COGS posting)
  BankReconciliationTest.php    (4 tests — statement import, book balance, close guard, zero-diff close)
  PayrollRunTest.php            (1 test  — batch payroll posts one consolidated JE)
  FixedAssetsTest.php           (3 tests — straight-line schedule, run depreciation, disposal gain/loss)
  VatReturnAndLedgerTest.php    (3 tests — VAT net, sales/purchase book totals, ledger running balance)

Total: 52 tests, 190 assertions. Full run ≈ 8-10s.
```

Run: `php artisan test`

## Chart of Accounts (Logistics template)

```
1000 Assets
  1100 Current Assets
    1110 Cash on Hand           (control: cash)
    1120 Bank Accounts          (control: bank)
    1130 Accounts Receivable    (control: ar)
    1140 VAT Input Receivable   (control: vat_input)
    1150 Advances to Staff
    1160 Prepaid Expenses
    1171 Packaging Materials    (control: inventory)
    1300 COD Receivable
  1500 Non-Current Assets
    1510 Property, Plant & Equipment
    1520 Accumulated Depreciation
2000 Liabilities
  2100 Current Liabilities
    2110 Accounts Payable       (control: ap)
    2120 VAT Output Payable     (control: vat_output)
    2130 Salaries Payable
    2140 Accrued Expenses
3000 Equity
  3100 Owner's Capital
  3200 Retained Earnings
  3300 Current Year Earnings
4000 Income
  4100 Delivery Revenue
  4110 Packaging Revenue
  4120 COD Commission
  4900 Other Income
  4910 FX Gain
5000 Direct Delivery Costs (COGS)
  5100 Inside Valley Charges
  5200 Outside Valley Charges
  5300 Courier Cancellation Charges
  5400 Banking Charges (COD)
6000 Operating Expenses
  6100 Salary Expense
  6110 Staff Bonus
  6200 Rent
  6300 Utilities
  …
7900 FX Loss
```

## Posting rules (canonical)

| Event | Debit | Credit |
|---|---|---|
| Sales invoice (VAT) | AR | Revenue + VAT Output |
| Customer payment | Cash/Bank | AR |
| Purchase bill (VAT) | Expense + VAT Input | AP |
| Vendor payment | AP | Cash/Bank |
| Stock inbound | Inventory | (balancing: misc or AP via bill) |
| Stock outbound | COGS | Inventory |
| Salary run (batch) | Salary Expense + Bonus Expense | Deductions + Advances (recovered) + Bank |
| Depreciation | Depreciation Expense | Accumulated Depreciation |
| Asset disposal | Cash + Accum. Dep. + Loss? | Asset + Gain? |
| Opening balances | (per-account) | Owner's Capital (balancing) |
| Reversal | (flipped original) | (flipped original) |

## What's explicitly not in this delivery

Deferred by the build plan (frontend / reporting fidelity):
- Full SPA rebuild (Ant Design 5, command palette, Xero-inspired polish) — architecture is pinned; API surface is stable for when frontend work resumes.
- PDF/XLSX export of reports — endpoints return structured JSON ready to render; PDF templates can be layered in without API changes.
- BS (Bikram Sambat) date conversion — backend stores AD; frontend will layer BS display via `nepali-date-converter`.
- Nepali (नेपाली) UI translations — `react-i18next` namespaces ready, copy deck not populated.
- Item-level auto-COGS on invoice post (currently manual via `/stock-adjustments`) — upgrade path documented in `InvoicePostingService`.

## Architecture reference

- `docs/ARCHITECTURE.md` — full design (12-week plan, data model, posting rules, security model, phased plan).
- `docs/DELIVERED.md` — this file (what actually shipped).

## How to run

```bash
# One-time setup
brew install php@8.3 composer mysql
brew services start mysql
mysql -u root -e "CREATE DATABASE IF NOT EXISTS packrs_accounting"
composer install
cp .env.example .env
php artisan key:generate

# Build DB + demo data
php artisan migrate:fresh --seed
php artisan db:seed --class=Database\\Seeders\\DemoCompanySeeder

# Start server
php artisan serve

# Regression
php artisan test

# Backfill legacy data into the new ledger for an existing company
php artisan accounting:backfill --company=<uuid> --template=logistics
```
