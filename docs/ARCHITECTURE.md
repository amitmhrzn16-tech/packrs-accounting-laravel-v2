# Packrs Accounting — Architecture & Rebuild Plan

**Status:** Draft v1 — awaiting sign-off
**Scope:** Rebuild the current single-entry expense tracker into a full, double-entry, accrual-basis accounting system with per-company module subscriptions, full Nepal localization, multi-currency support, and hardened security.
**Estimated effort:** 12 weeks core + 2 weeks buffer/UAT.

---

## 1. Executive summary

The current product is a single-entry expense tracker against which a Laravel 13 / React 18 SPA is wired. It correctly tracks income/expense rows but is not an accounting system — there is no chart of accounts, no journal, no balanced debits/credits, no financial statements, no invoicing, and no period lock.

This document defines a rebuild that keeps every piece of existing data, preserves the packaging/logistics-specific features (COD cashout, DMS sync, daily cash, chat, recurring entries), and layers a full double-entry engine underneath. Modules (AR, AP, Inventory, Banking, Payroll, Fixed Assets, Tax, Financial Statements, RBAC) are opt-in per company, toggled at company creation and editable later.

The product is built for Nepali small and mid-sized businesses: VAT 13%, Bikram Sambat date support, English + नेपाली UI, multi-currency with NPR as base.

---

## 2. Product principles

1. **Double-entry, always.** Every business event that moves money posts a balanced journal entry. UI surfaces the bookkeeping gently — users see invoices and bills, the system writes the debits and credits.
2. **Preserve existing data.** Nothing the user has already entered is lost. `transactions` rows migrate into journal entries against a default Chart of Accounts.
3. **Modular.** A small business with no inventory should not see inventory UI, APIs, or schema noise. A company's enabled module set drives sidebar, API gates, and the CoA seed.
4. **Nepal first, multi-currency ready.** Dual BS/AD dates, VAT-compliant invoicing, Shrawan–Ashadh fiscal year default, but the currency and reporting engine handle USD/INR/etc. from day one.
5. **Secure by default.** httpOnly cookie sessions, CSRF, field-level RBAC, TOTP 2FA, append-only audit log, encrypted sensitive fields.
6. **Calm, dense, fast UI.** Xero-inspired clarity on top of Ant Design 5 muscle. Keyboard-first, command palette everywhere.

---

## 3. Module catalog

Modules are rows in `company_modules` that gate routes, sidebar items, API endpoints, and CoA seeds.

### Core (always on)
| Key | Name | Purpose |
|---|---|---|
| `gl` | General Ledger | Chart of Accounts, Journal Entries, Trial Balance |
| `fin_stmt` | Financial Statements | P&L, Balance Sheet, Cash Flow |
| `multi_currency` | Multi-currency | FX rates, FX gain/loss |
| `tax` | Tax & VAT | VAT 13% on sales/purchases, VAT return |

### Opt-in (selectable at company creation, toggleable later)
| Key | Name | Depends on |
|---|---|---|
| `ar` | Sales / Invoices / AR | — |
| `ap` | Purchases / Bills / AP | — |
| `inventory` | Inventory & COGS | `ar` or `ap` (usually both) |
| `banking` | Banking & reconciliation | — |
| `payroll` | Payroll (staff, salary, advances) | — |
| `fixed_assets` | Fixed Assets & depreciation | — |
| `rbac` | Custom roles & permissions | — (base role assignment always works) |

### Already-present domain features (preserved, modernized)
- **COD cashout** — packaging/courier payout tracking. Integrated as a specialized bank deposit flow under `banking`.
- **Daily cash** — small cash float management. Integrated under `banking` (cash account reconciliation).
- **DMS sync** — delivery management system import. Kept as an integration; the imported rows will post to journal entries rather than raw `transactions`. Now pulls per-package detail and per-vendor COD (`dms_packages`, `dms_vendor_accounts`, `dms_vendor_ledger_entries`); COD principal is held as a vendor payable, not booked as income, and settles against COD cashouts.
- **Chat, comments, attachments, entry logs, recurring entries** — kept, refactored to reference journal entries where relevant.

### Company creation flow
1. Basic info (name, legal name, PAN, VAT-registered y/n, fiscal year start month, base currency).
2. **Module selection** — checkbox list with short descriptions.
3. Chart of Accounts template selection: *Service Business* / *Retail* / *Manufacturing* / *Logistics / Packaging* / *Blank*.
4. Opening balances entry (optional, can defer).
5. Initial user role assignments.

---

## 4. Tech stack

### Backend (existing, upgraded in place)
- **PHP 8.3**, **Laravel 13**
- **Sanctum 4** — migrated from bearer-token mode to **SPA cookie mode** (stateful, httpOnly cookie, CSRF via `/sanctum/csrf-cookie`)
- **PostgreSQL** (kept; required by some raw SQL — we'll standardize on it)
- **spatie/laravel-permission** — RBAC
- **league/flysystem** — attachment storage (already present)
- **pragmarx/google2fa-laravel** — TOTP 2FA
- **spatie/laravel-activitylog** — upgrade from current `audit_logs` to a canonical package; retain existing table as legacy read.
- **brick/math** — precise decimal math for ledger sums (avoid float drift)
- **maatwebsite/excel** — XLSX export (in addition to PDF)
- **barryvdh/laravel-dompdf** — PDF export (likely already present; confirm)

### Frontend (existing, upgraded in place)
- **React 18**, **Vite 5**, **TypeScript strict**
- **Ant Design 5** — kept, theme tightened to Xero-inspired tokens
- **@tanstack/react-query** — *new*, replaces ad-hoc `axios` + `useState` patterns; enables caching, optimistic updates, and proper loading states
- **react-hook-form** + **zod** — *new*, replaces Ant `Form.useForm` for complex multi-step forms (journal entry, invoice, bill); simple forms keep AntD Form
- **react-i18next** — EN + नेपाली
- **dayjs** + **nepali-date-converter** — BS↔AD bidirectional conversion
- **recharts** — kept for charts
- **cmdk** — command palette (⌘K)
- **@ant-design/pro-components** — ProTable for data grids (gives us sorting/filtering/column customization for free)

### Tooling
- **Biome** or **ESLint + Prettier** — frontend lint/format
- **Laravel Pint** — backend format
- **Larastan (phpstan)** — static analysis level 6+
- **PHPUnit** + **Pest** — backend tests
- **Vitest** + **Playwright** — frontend unit + e2e
- **GitHub Actions** — CI pipeline (lint, types, test, migrate-fresh-seed on PR)

---

## 5. Data model — core accounting

### 5.1 Chart of Accounts
```
accounts
  id               bigint pk
  company_id       fk companies, indexed, composite-unique with code
  code             string(20)        # e.g. "1100", "4000-01"
  name_en          string
  name_ne          string nullable
  type             enum asset|liability|equity|income|expense
  subtype          enum current_asset|non_current_asset|current_liability|
                       non_current_liability|equity|operating_revenue|
                       other_revenue|cost_of_sales|operating_expense|other_expense
  normal_balance   enum debit|credit   # derived from type but stored for clarity
  parent_id        nullable fk accounts (self)
  currency_id      fk currencies        # account-level currency (most are base)
  is_active        boolean
  is_system        boolean              # protected defaults (e.g., FX Gain/Loss, Retained Earnings)
  is_control       boolean              # controlled by a subledger (AR, AP, Inventory, VAT)
  control_type     nullable enum ar|ap|inventory|vat_input|vat_output
  description      text nullable
  timestamps, softDeletes
  indexes: (company_id, code) unique, (company_id, type), (company_id, parent_id)
```

### 5.2 Journal entries
```
journal_entries
  id              bigint pk
  company_id      fk
  entry_no        string(20)        # company-scoped sequential, e.g. "JE-2082-00001"
  entry_date      date              # AD; BS derived
  fiscal_period_id fk fiscal_periods
  source_type     nullable string   # polymorphic: Invoice, Bill, Payment, SalaryPayment, etc.
  source_id       nullable bigint
  memo            text
  currency_id     fk currencies
  exchange_rate   decimal(20,10)    # to base currency at entry_date
  is_posted       boolean           # drafts allowed
  posted_at       timestamp
  posted_by       fk users
  is_reversed     boolean
  reversed_by_id  nullable fk journal_entries
  reverses_id     nullable fk journal_entries
  created_by      fk users
  timestamps, softDeletes
  indexes: (company_id, entry_date), (company_id, source_type, source_id)

journal_lines
  id              bigint pk
  journal_entry_id fk, indexed
  line_no         smallint
  account_id      fk accounts
  debit           decimal(20,4)     # in entry currency
  credit          decimal(20,4)
  debit_base      decimal(20,4)     # converted to company base currency
  credit_base     decimal(20,4)
  memo            string nullable
  analytic_tags   jsonb             # e.g., {"project": "...", "cost_center": "..."}
  # one of debit/credit must be zero; sum(debit)=sum(credit) per entry enforced at service
  indexes: (account_id, journal_entry_id)
```

### 5.3 Fiscal periods
```
fiscal_years
  id, company_id, name (e.g., "FY 2081/82"),
  start_date, end_date,           # AD dates
  is_closed, closed_at, closed_by

fiscal_periods
  id, fiscal_year_id, name (e.g., "Shrawan 2082"),
  period_no (1-12), start_date, end_date,
  is_locked, locked_at, locked_by
  # once locked, no new journal entries can post into this period
```

### 5.4 Currencies & FX
```
currencies                # global
  id, code (ISO 4217), name, symbol, decimals, is_active

exchange_rates
  id, from_currency_id, to_currency_id, rate decimal(20,10),
  rate_date date, source string,
  unique(from, to, rate_date)
  # daily rates; service picks latest <= given date
```

### 5.5 Companies (upgraded)
```
companies (existing, extended)
  + legal_name, pan (unique nullable), vat_number (unique nullable),
  + is_vat_registered boolean,
  + base_currency_id fk currencies,
  + fiscal_year_start_month tinyint,   # 1-12, default 4 (Shrawan)
  + date_preference enum ad|bs|both default both,
  + locale enum en|ne default en,
  + rounding_policy enum round_half_up|bankers default round_half_up,
  + logo_url, address, phone, email (existing)
```

### 5.6 Module subscriptions
```
company_modules
  id, company_id, module_key string,
  enabled boolean, enabled_at, enabled_by,
  settings jsonb,                  # module-specific config
  unique(company_id, module_key)
```

### 5.7 Audit & RBAC
```
# Replace existing audit_logs with spatie/laravel-activitylog
activity_log
  id, log_name, description, subject_type, subject_id,
  causer_type, causer_id, event, properties jsonb,
  batch_uuid, created_at
  indexes: (subject_type, subject_id), (causer_id), (log_name)

roles (spatie)
  id, name, guard_name, company_id (nullable for global)
permissions
  id, name, guard_name
model_has_roles, model_has_permissions, role_has_permissions
  # standard spatie pivots
# Permissions follow <module>.<resource>.<action>: "ar.invoice.create", "gl.journal.post"
```

### 5.8 Security-related tables
```
users (extended)
  + totp_secret_encrypted nullable,
  + totp_enabled_at nullable,
  + password_changed_at, failed_login_count, locked_until,
  + must_change_password boolean

user_sessions                       # track active sessions for "sign out other devices"
  id, user_id, token_hash, ip, user_agent,
  last_activity, expires_at, revoked_at

login_history
  id, user_id, ip, user_agent, success boolean, reason, created_at
```

---

## 6. Data model — modules

### 6.1 AR — Sales / Invoices
```
customers
  id, company_id, code, name, pan nullable, email, phone,
  billing_address, shipping_address, currency_id,
  payment_terms_days, credit_limit, opening_balance,
  tax_treatment enum vat|non_vat|exempt,
  default_ar_account_id fk accounts,     # usually the single "AR" control account
  is_active, timestamps, softDeletes

invoices
  id, company_id, customer_id, invoice_no (company-scoped sequential),
  issue_date, due_date,
  status enum draft|sent|partial|paid|overdue|void,
  currency_id, exchange_rate,
  subtotal, discount_total, tax_total, total,
  paid_total, balance,                   # denormalized, recomputed on payment
  invoice_type enum vat|abbreviated|non_vat,  # VAT invoice vs abbreviated vs non-VAT
  pan_of_customer, pan_of_company,       # snapshot for legal doc
  memo, terms,
  journal_entry_id nullable fk,          # set on post
  voided_at, void_reason,
  timestamps, softDeletes

invoice_lines
  id, invoice_id, line_no,
  item_id nullable fk items, description,
  qty, unit_price, discount_percent, discount_amount,
  tax_rate_id nullable, tax_amount,
  line_subtotal, line_total,
  revenue_account_id fk accounts        # for posting

payments                                 # used by both AR and AP
  id, company_id, payment_no, payment_date,
  party_type enum customer|vendor, party_id,
  method enum cash|bank_transfer|cheque|card|online|other,
  amount, currency_id, exchange_rate,
  bank_account_id nullable,
  reference_no, memo,
  journal_entry_id fk

payment_allocations
  id, payment_id,
  allocatable_type enum invoice|bill|advance,
  allocatable_id, amount_applied
```

### 6.2 AP — Purchases / Bills
Mirror of AR: `vendors` (already exists, extended), `bills`, `bill_lines`. Uses the same `payments` + `payment_allocations` tables.

### 6.3 Inventory
```
warehouses
  id, company_id, code, name, address, is_default

items
  id, company_id, code, name, description,
  type enum inventory|non_inventory|service,
  unit_of_measure,
  default_sales_price, default_purchase_price,
  sales_account_id, purchase_account_id,       # revenue / expense
  inventory_account_id nullable,                # asset account (for inventory type)
  cogs_account_id nullable,                     # COGS account
  tax_rate_id nullable,
  reorder_level, is_active, timestamps, softDeletes

stock_movements                                 # append-only
  id, company_id, item_id, warehouse_id,
  movement_date, qty (signed),
  unit_cost,                                    # weighted avg at time of movement
  source_type enum invoice|bill|adjustment|transfer|opening,
  source_id, journal_entry_id nullable,
  running_qty, running_avg_cost               # cached
  indexes: (item_id, warehouse_id, movement_date)

stock_adjustments
  id, company_id, adjustment_date, reason, journal_entry_id
stock_adjustment_lines
  id, adjustment_id, item_id, warehouse_id, qty_delta, unit_cost
```
**Costing:** Weighted average (simplest, most common for SMB). FIFO available as a future opt-in.

### 6.4 Banking
```
bank_accounts (existing, extended)
  + account_id fk accounts,                    # link to CoA asset account
  + account_number_encrypted,                  # encrypted-at-rest (not the plain existing column)
  + currency_id, is_active

bank_statements                                # imports
  id, bank_account_id, statement_date, opening_balance, closing_balance,
  file_url, imported_by, imported_at

bank_statement_lines                           # from existing bank_transactions, renamed clarity
  id, statement_id, txn_date, description, debit, credit,
  running_balance, reference, is_matched,
  matched_journal_line_id nullable

bank_reconciliations (existing, extended)
  + reconciled_journal_line_ids jsonb,
  + approved_by, approved_at,
  + difference_explanation
```
COD cashout and daily cash become specialized pre-posting flows that produce bank/cash journal entries.

### 6.5 Payroll (upgrade existing)
Existing tables `staff`, `salary_payments`, `advance_payments`, `advance_recoveries`, `daily_cash_payments` are kept; we add:
- Posting rules so each salary payment → journal entry (DR Salary Expense, CR Payable/Bank).
- Advance posting: DR Advances Receivable, CR Bank → on recovery, reclass.
- Period-level payroll run instead of per-staff inserts (batch salary).

### 6.6 Fixed assets
```
fixed_asset_categories
  id, company_id, name,
  default_useful_life_months,
  default_method enum straight_line|declining_balance,
  asset_account_id, accumulated_depreciation_account_id,
  depreciation_expense_account_id

fixed_assets
  id, company_id, category_id, code, name,
  acquisition_date, acquisition_cost, salvage_value,
  useful_life_months, method,
  in_service_date,
  current_book_value,                          # cached
  disposed_at, disposal_journal_entry_id,
  timestamps, softDeletes

depreciation_schedules
  id, asset_id, fiscal_period_id,
  scheduled_date, amount,
  is_posted, journal_entry_id nullable
```

### 6.7 Tax
```
tax_rates
  id, company_id, name (e.g., "VAT 13%"),
  rate decimal(7,4),
  type enum sales|purchase|both,
  payable_account_id, receivable_account_id,
  is_default, is_system, is_active

tax_transactions                               # recorded alongside journal posting
  id, company_id, journal_entry_id, journal_line_id,
  tax_rate_id, direction enum input|output,
  base_amount, tax_amount, tax_date
  # drives the VAT return report
```

---

## 7. Posting engine

The posting engine is the heart of the system. Every business event runs through a **service class** that:
1. Validates the event (amounts, dates, period is not locked, accounts exist).
2. Computes debit and credit lines.
3. Opens a DB transaction.
4. Creates the `journal_entries` + `journal_lines` rows.
5. Updates cached balances (invoice balance, inventory running cost, etc.).
6. Logs the activity.
7. Commits.

### Posting rules (canonical set)

| Event | Debit | Credit |
|---|---|---|
| Sales invoice posted (VAT) | AR | Sales; VAT Output Payable |
| Customer payment | Bank/Cash | AR |
| Purchase bill posted (VAT) | Expense / Inventory; VAT Input Receivable | AP |
| Vendor payment | AP | Bank/Cash |
| Stock sale | COGS | Inventory |
| Stock purchase | Inventory | AP |
| Stock adjustment (shrinkage) | Inventory Adjustment Expense | Inventory |
| Salary payment | Salary Expense | Bank/Salary Payable |
| Advance issued | Advances Receivable | Bank |
| Advance recovered | Salary Expense | Advances Receivable |
| Fixed asset acquired | Fixed Asset | Bank/AP |
| Depreciation | Depreciation Expense | Accumulated Depreciation |
| Fixed asset disposed | Accum. Dep.; Loss on Disposal; Bank | Fixed Asset; Gain on Disposal |
| FX revaluation | FX Gain/Loss | FX Gain/Loss (net) |
| Bank reconciliation difference | Suspense | Suspense |
| Manual journal | (user-defined) | (user-defined) |

### Reversal policy
Journal entries are **immutable once posted**. Corrections are posted as reversing entries (auto-created with negated amounts, linked via `reverses_id`). The UI surfaces this as "Void & rebook."

### Period lock enforcement
Every posting service checks `fiscal_periods.is_locked` for the entry's date. Locked periods reject new entries. Super-admin can unlock with a forced audit entry.

---

## 8. Localization

### 8.1 Nepali fiscal year
- `companies.fiscal_year_start_month` defaults to 4 (Shrawan in AD approx. Jul 16).
- Fiscal-year rollover job runs on day 1 of the start month, creates next year's periods.
- All reports accept FY context.

### 8.2 Dual calendar (BS + AD)
- Storage is **always AD** (`date` columns).
- A custom `<DateInput>` component toggles between BS and AD display; conversion via `nepali-date-converter`.
- Reports let the user pick output calendar per render.
- Exchange rates, period boundaries, audit logs: AD internally, BS displayed.

### 8.3 VAT
- VAT-registered companies get:
  - PAN on all invoices/bills (required).
  - Three invoice types: **VAT Invoice** (>= NPR 10,000 default threshold), **Abbreviated Invoice** (< threshold), **Non-VAT Invoice** (for non-VAT customers).
  - **Purchase Book** and **Sales Book** reports (IRD-format).
  - VAT Return (monthly, with input vs output, carry-forward/payable computation).
- Non-VAT companies hide the VAT module UI but still get `tax_rates` at 0% for future toggling.

### 8.4 i18n (EN + नेपाली)
- `react-i18next` with namespaced JSON files: `common`, `gl`, `ar`, `ap`, `inventory`, `reports`, etc.
- Backend validation messages also translated (Laravel `lang/ne/`).
- Number/currency formatter accepts locale: South-Asian grouping (`1,00,000`) vs international (`100,000`) driven by currency's home locale.
- `company.locale` sets the default; user preference overrides.

### 8.5 Multi-currency
- Every amount column is stored in transaction currency + base currency (snapshot at rate_date).
- Revaluation job posts FX gain/loss per fiscal period for open AR/AP/bank balances in non-base currencies.
- Exchange rate manual entry + optional daily auto-fetch from a configurable source (plug-in; not built in phase 1).

---

## 9. Security model

### 9.1 Authentication
- **Sanctum SPA mode** — stateful session cookie (httpOnly, SameSite=Lax, Secure in prod).
- Frontend hits `GET /sanctum/csrf-cookie` before login; subsequent mutating requests include `X-XSRF-TOKEN`.
- Login: email + password + (if enabled) TOTP code. Failed-attempt backoff: 5 fails → 15-min lockout.
- Password policy: min 12 chars, complexity, rotated 180 days for accountant+ roles, bcrypt cost 12.
- **No JWT, no bearer tokens, no localStorage auth state.** A one-time migration revokes all existing tokens; users re-login once.

### 9.2 TOTP 2FA
- `pragmarx/google2fa-laravel`. Secret encrypted at rest.
- Required for roles `super_admin`, `company_admin`, `accountant` (configurable).
- Recovery codes (10, single-use) issued at enrollment.

### 9.3 Sessions
- `user_sessions` tracks each cookie session. User can view active sessions and revoke others ("sign out other devices").
- Idle timeout 30 min, absolute timeout 12 h (configurable per company).

### 9.4 RBAC
- `spatie/laravel-permission` with company-scoped roles.
- Default roles per company: **Owner**, **Accountant**, **Bookkeeper**, **Viewer**, **Cashier** (+ global **Super Admin**).
- Permissions are `<module>.<resource>.<action>`: e.g., `ar.invoice.create`, `ar.invoice.void`, `gl.journal.post`, `gl.period.lock`, `settings.module.toggle`, `admin.user.invite`.
- Frontend and backend both check permission keys (frontend hides/disables; backend is source of truth).

### 9.5 Multi-tenant isolation
- Global scope `BelongsToCompany` on every company-scoped model — queries automatically filter by current company. Replaces today's manual filtering.
- Middleware `EnsureCompanyAccess` resolves `{companyId}` route param, sets `app('currentCompany')`, enforces `company_users` membership and role.

### 9.6 Audit log
- `spatie/laravel-activitylog` on every model that touches money, plus on permission/role changes.
- Immutable (revoke write access in DB grant; only append via Eloquent).
- Retention: 7 years (accounting standard).
- Exportable per company.

### 9.7 Encryption at rest
- `totp_secret`, `bank_account.account_number`, `dms_sync_config.dms_password`, `dms_sync_config.dms_api_key`, `dms_vendor_account.api_key`, `dms_vendor_account.password` — Laravel `encrypted` cast (libsodium). All are also `$hidden`, so no route can serialise them.
- Attachments: stored at rest via S3-compatible storage with SSE (server-side encryption); signed URLs with short TTL.

### 9.8 Rate limiting
- Per-route throttles via `RateLimiter::for`:
  - `auth:login` — 5/min/IP + 5/min/email
  - `api:write` — 60/min/user
  - `api:read` — 300/min/user
  - `reports` — 10/min/user (expensive)

### 9.9 Input & output hardening
- All endpoints use `FormRequest` classes (replaces inline `validate`).
- Mass-assignment: explicit `$fillable` on every model.
- Output filtering via API Resources; no raw model serialization.
- CSP headers, HSTS, X-Frame-Options.

### 9.10 Upload safety
- MIME sniffing + extension check, max 10 MB default.
- Virus scan hook (ClamAV) — optional, behind feature flag.
- Uploads stored outside web root, served via signed route.

### 9.11 Secrets & env
- `.env.example` documents every variable.
- Production secrets via Vercel env / host secrets manager (no `.env` in repo).

---

## 10. Frontend architecture

### 10.1 Shell & navigation
- Left sidebar (collapsible): **Global nav** (home, switch company) + **Company nav** (filtered by enabled modules).
- Top bar: breadcrumbs, global search, ⌘K command palette, notifications, user menu.
- Every list view: filter bar + ProTable (sortable columns, saved views, column visibility, CSV/XLSX export).
- Every form: keyboard-first, Enter=submit in modals, Esc=cancel, tab order validated.

### 10.2 Design tokens (Xero-inspired)
```
primary: #13b5ea     (calm teal-blue, not AntD default indigo)
success: #36b37e
warning: #ffab00
danger:  #de350b
neutral greys from AntD grey palette
font: Inter variable + "IBM Plex Sans Nepali" fallback for Nepali glyphs
radius: 6
spacing: 4 base unit
```

### 10.3 Data layer
- `@tanstack/react-query` for every fetch.
- Axios instance with CSRF cookie handling + 401 interceptor → redirect to login.
- Global error boundary + toast pipeline.

### 10.4 Forms
- `react-hook-form` + `zod` schemas for: invoice builder, bill builder, journal entry, payment allocation, salary run, reconciliation.
- Ant `Form` for simple CRUD modals (customers, vendors, items, categories).

### 10.5 Tables
- `@ant-design/pro-components` `ProTable` everywhere by default.
- Server-side pagination, sort, filter. Query params mirror state for shareable URLs.

### 10.6 Component library structure
```
src/
  app/            # routing, providers, bootstrap
  lib/
    api/          # axios + query hooks per module
    money/        # Decimal, formatting, rounding
    date/         # BS/AD utilities, DateInput component
    rbac/         # permission hook + <Can> guard
    i18n/
  modules/
    gl/           { pages, components, queries, types }
    ar/
    ap/
    inventory/
    banking/
    payroll/
    fixed-assets/
    tax/
    reports/
  ui/             # shared primitives (DataCard, StatCard, CommandK, etc.)
  pages/          # top-level routes
```

---

## 11. Migration strategy (zero data loss)

Order of migrations, one release per step:

1. **Introduce** `accounts`, `currencies`, `exchange_rates`, `fiscal_years`, `fiscal_periods`, `journal_entries`, `journal_lines`, `company_modules`, `module_settings`. Seed the default CoA templates.
2. For each existing company, create:
   - `company_modules` rows: `gl`, `fin_stmt`, `multi_currency`, `tax`, `banking`, `payroll` all enabled; `ar`, `ap`, `inventory`, `fixed_assets` disabled by default (they can enable later).
   - A default Chart of Accounts (Logistics / Packaging template).
   - Fiscal year covering the earliest transaction date through current.
3. **Migrate existing data:**
   - Each `transactions` row → one balanced journal entry:
     - Income: DR Cash/Bank (per `payment_method`) / CR Revenue (by `category`, mapped to a new revenue account auto-created from the category).
     - Expense: DR Expense (by `category`, mapped) / CR Cash/Bank.
   - `salary_payments` → DR Salary Expense / CR Bank.
   - `advance_payments` → DR Advances Receivable / CR Bank; recoveries reclass.
   - `cod_cashouts` → DR Bank / CR Revenue (+ charge expense lines).
   - `daily_cash_payments` → DR Expense / CR Cash.
   - `bank_transactions` — kept as-is; post-migration reconciliation UI matches them to the new journal lines.
4. Legacy `transactions` table: renamed to `transactions_legacy`, marked read-only, exposed to new journal view. No writes. Kept for 24 months for audit.
5. Auth migration: one-off deploy where all tokens revoked, users re-login (they'll see a notice).

A dry-run migration is mandatory on a staging DB before prod cutover. A diff report lists any rows that couldn't auto-migrate (user decides).

---

## 12. Phased plan (12 weeks core + 2 buffer)

Each week has a **DoD** (Definition of Done). Nothing ships until DoD checks pass.

### Week 1 — Foundation & security
- Sanctum SPA cookie migration, CSRF plumbing (BE + FE).
- `FormRequest` conversion for all existing controllers.
- `BelongsToCompany` global scope + `EnsureCompanyAccess` middleware.
- `spatie/laravel-permission` + `spatie/laravel-activitylog` installed; migrations run; existing role enums mapped.
- Rate limiters, CSP/HSTS headers, encrypted casts.
- TOTP 2FA enrollment UI + enforcement.
- CI pipeline green (lint, types, tests).
- **DoD:** all existing features still work; pen-test checklist (OWASP top 10) reviewed.

### Week 2 — GL skeleton
- Migrations: `currencies`, `exchange_rates`, `accounts`, `fiscal_years`, `fiscal_periods`, `journal_entries`, `journal_lines`, `company_modules`.
- Seeders for CoA templates (5 templates).
- Backend services: `PostingService`, `JournalEntryService`, `PeriodService`.
- REST endpoints for CoA, fiscal periods, manual journal entry.
- Frontend: CoA tree page (create, edit, tree view), Manual Journal Entry form (react-hook-form + zod, balanced by construction), Trial Balance report.
- **DoD:** can enter a manual balanced journal, see it in trial balance, lock a period.

### Week 3 — Data migration + Financial Statements
- Migration scripts for existing companies (backfill CoA + journal entries from `transactions`, `salary_payments`, etc.).
- Financial Statements: Trial Balance, P&L, Balance Sheet, Cash Flow (indirect method). PDF + XLSX export.
- BS/AD dual calendar `<DateInput>` shipped; period & report pickers use it.
- **DoD:** prod dry-run migration on copy of real DB completes cleanly with diff report ≤ 0.01 NPR drift.

### Week 4 — Module subscription + company creation redesign
- Company create wizard with module selection + CoA template picker + opening balances.
- Sidebar nav filters by enabled modules.
- Module toggle UI in company settings (with guardrails: can't disable `gl`, warnings for modules with data).
- **DoD:** a new company can be spun up with any module combination; disabling a module hides it and soft-blocks its API.

### Week 5 — AR (Sales / Invoices)
- `customers` CRUD, `invoices` + `invoice_lines` builder (line-item, tax, discount, totals).
- Three invoice types (VAT / Abbreviated / Non-VAT) with dedicated PDF templates.
- Posting rule: invoice → balanced JE.
- `payments` + `payment_allocations` (allocate across invoices).
- Aging report.
- **DoD:** create VAT invoice, record payment, see AR age correctly, PDF matches IRD format.

### Week 6 — AP (Purchases / Bills)
- `vendors` (upgrade existing), `bills` + `bill_lines`.
- Payment allocations to bills.
- Aging report.
- **DoD:** same flows as Week 5 but for bills.

### Week 7 — Inventory
- `warehouses`, `items`, `stock_movements`, `stock_adjustments`.
- Weighted-average costing.
- Invoice/bill lines linked to items update stock + COGS.
- Stock reports: on-hand, movement ledger, valuation.
- **DoD:** sell an item, see COGS post, quantity on hand decrement, valuation match ledger.

### Week 8 — Banking & reconciliation
- Rename/refactor existing `bank_transactions` → `bank_statement_lines`.
- Statement import (CSV/XLSX, mappable columns).
- Reconciliation UI: left pane bank lines, right pane unreconciled journal lines, drag-to-match; suspense handling.
- COD cashout and daily cash integrated as specialized bank entries with their existing forms preserved.
- **DoD:** import a statement, reconcile it fully, lock the reconciliation.

### Week 9 — Payroll upgrade
- Batch salary run per period (one screen to review & post all staff).
- Salary post → balanced JE; advance post → balanced JE; recovery reclass.
- Payslip PDF.
- **DoD:** monthly payroll run posts correctly; advances and recoveries net out; payslips issued.

### Week 10 — Fixed Assets
- Categories, assets, depreciation schedules.
- Monthly depreciation posting job + manual post.
- Disposal flow (gain/loss auto-computed).
- Asset register report.
- **DoD:** create asset, auto-generate schedule, run a month's depreciation, dispose an asset.

### Week 11 — Tax & Reports
- Tax rates management.
- VAT Return (Purchase Book + Sales Book in IRD format).
- Full report suite reviewed: P&L, BS, CF, TB, AR Aging, AP Aging, Inventory Valuation, Fixed Asset Register, VAT Return, Journal, Ledger by Account.
- Saved report views + scheduled email delivery.
- **DoD:** VAT Return for a period reconciles to ledger and matches IRD schema.

### Week 12 — i18n + polish + QA
- Full Nepali translations pass; glyph rendering QA on reports/PDFs.
- Keyboard shortcuts + ⌘K command palette (navigate, create anything, search).
- Dashboard rebuild (KPI cards driven by ledger, not raw transactions).
- Accessibility pass (axe-core 0 critical, 0 serious).
- Performance pass (Lighthouse ≥ 90, largest table < 200 ms server response).
- Full regression run + UAT.
- **DoD:** UAT sign-off + production deploy.

### Weeks 13–14 — Buffer, fixes, training materials
Used for inevitable slippage (usually Inventory / Reports).

---

## 13. Definition of "accounting system" — acceptance criteria

A third-party accountant should be able to:
1. Import a chart of accounts (or use a template) and post a balanced journal entry.
2. Raise a VAT invoice, record a partial payment, and see the customer aging.
3. Record a vendor bill with VAT, pay part of it, and see AP aging.
4. Do monthly depreciation on a fixed asset.
5. Import a bank statement and reconcile it to book balance.
6. Run payroll for a month and see all advances recovered.
7. Close a fiscal period, after which no backdated entries are accepted.
8. Produce, for any period: **Trial Balance**, **P&L**, **Balance Sheet**, **Cash Flow**, **VAT Return**, **Purchase Book**, **Sales Book** — and the numbers must tie.
9. See an **audit trail** for every change, including who, when, IP, before/after values.
10. Export any report to PDF and XLSX.

If any of these break, the system is not done.

---

## 14. Open questions (need your call)

1. **Rounding policy** — default `round_half_up` (simpler). Any reason to prefer banker's rounding?
2. **Invoice numbering** — per-company sequential (e.g., `INV-2082-00001`), or prefix configurable? And if VAT: Nepali FY year in the number? My default: configurable prefix, company-scoped sequence, FY included.
3. **Backdated entries** — allow by default (most Nepali SMBs do), with a company-level setting to restrict to current open period?
4. **Multi-location / multi-warehouse** from day 1 or phase 2? My default: model supports it from day 1, UI exposes multi-warehouse only if > 1 warehouse exists.
5. **Existing chat feature** — keep as-is? Or defer/archive to reduce surface area of the rewrite? My default: keep, it's already working.
6. **DMS sync feature** — it's company-specific. Keep, but mark as a premium integration? My default: keep, no change.
7. **Deployment target** — is this a Vercel deployment? Laravel needs a proper host (Forge / Render / Fly / Hetzner). Frontend can be Vercel. Confirm hosting plan.
8. **Database** — existing installs on **PostgreSQL** or **MySQL**? The raw `DATE_TRUNC` suggests Postgres but I should confirm.
9. **File storage** — S3 compatible? Local disk? What's the current attachment storage?
10. **Email provider** — what are we using for password reset / report delivery? SMTP / Mailgun / Resend?

Answer these and I finalize phase 1 migrations.

---

## 15. Out of scope (explicitly)

- CRM (leads, opportunities, quotes).
- E-commerce / POS front-end.
- Project accounting / time tracking.
- Consolidation across group companies.
- Full IFRS/NFRS disclosures (we produce the core statements; formal note disclosures are manual).
- Multi-language beyond EN + नेपाली.
- Mobile native app (responsive web only in this scope).

These can be future modules; the architecture doesn't preclude them.

---

**Sign-off needed on:** sections 2–4 (principles, modules, stack), section 7 (posting rules), section 11 (migration strategy), section 12 (phased plan), and answers to section 14 (open questions).

Once signed, I start **Week 1 — Foundation & security**.
