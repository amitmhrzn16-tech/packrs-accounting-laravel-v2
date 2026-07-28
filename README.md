# Packrs Courier Accounting System

A multi-tenant financial accounting and HR management system for courier companies, built with **Laravel 13** (API backend) and **React + Vite** (frontend).

## Features

- Multi-company support with role-based access control
- Income/expense transaction management with approval workflows
- Bank account management and reconciliation
- Staff/rider management with payroll
- Salary payments, advance tracking and recovery
- Daily cash expense tracking
- COD (Cash on Delivery) cashout management
- Vendor/supplier management
- Financial reporting with charts
- Category management (hierarchical)
- Transaction comments and audit logging
- PIN lock security
- Slack integration for approval notifications
- DMS (Delivery Management System) sync
- Chat/messaging between users

## Tech Stack

| Layer | Technology |
|-------|-----------|
| Backend | Laravel 13, PHP 8.2+ |
| Auth | Laravel Sanctum (token-based) |
| Database | MySQL 8.0+ |
| Frontend | React 18, TypeScript, Vite |
| Styling | Tailwind CSS, shadcn/ui components |
| Charts | Recharts |
| Icons | Lucide React |

## Project Structure

```
packrs-accounting/
├── app/
│   ├── Http/Controllers/Api/   # 22 API controllers
│   └── Models/                 # 21 Eloquent models (UUID primary keys)
├── database/migrations/        # 7 migration files covering 25+ tables
├── routes/api.php              # All API routes with Sanctum middleware
├── config/                     # Laravel configuration
├── frontend/                   # React SPA
│   ├── src/
│   │   ├── components/         # UI primitives + dashboard layout
│   │   ├── pages/              # Auth (4) + Dashboard (13) pages
│   │   ├── contexts/           # Auth context (login/logout/token)
│   │   └── lib/                # API client (Axios) + utilities
│   ├── package.json
│   └── vite.config.ts          # Proxies /api to Laravel backend
└── SETUP.md
```

## Prerequisites

- PHP 8.2 or higher
- Composer 2.x
- Node.js 18+ and npm
- MySQL 8.0+

### macOS (Homebrew)

```bash
brew install php composer mysql node
brew services start mysql
```

### Ubuntu/Debian

```bash
sudo apt update
sudo apt install php8.3 php8.3-fpm php8.3-mysql php8.3-xml php8.3-curl php8.3-zip php8.3-mbstring mysql-server nodejs npm unzip
sudo systemctl start mysql
```

## Local Development Setup

### 1. Clone and install dependencies

```bash
git clone https://github.com/amitmhrzn16-tech/packrs-accounting-laravel.git
cd packrs-accounting-laravel
composer install
```

### 2. Configure environment

```bash
cp .env.example .env
php artisan key:generate
```

Edit `.env` and set your database credentials:

```
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=packrs_accounting
DB_USERNAME=root
DB_PASSWORD=

SESSION_DRIVER=file
FRONTEND_URL=http://localhost:5173
```

### 3. Create database and run migrations

```bash
mysql -u root -e "CREATE DATABASE packrs_accounting"
php artisan migrate
```

### 4. Set up storage link

```bash
php artisan storage:link
```

### 5. Install frontend dependencies

```bash
cd frontend
npm install
```

### 6. Start development servers

Open two terminal windows:

**Terminal 1 — Laravel API:**
```bash
php artisan serve
# Runs at http://localhost:8000
```

**Terminal 2 — React Frontend:**
```bash
cd frontend
npm run dev
# Runs at http://localhost:5173
```

### 7. Open the app

Visit **http://localhost:5173** in your browser.

Register the first account — it is automatically promoted to **super_admin**.

## API Overview

All API routes are prefixed with `/api` and require `Authorization: Bearer <token>` header (except auth routes).

### Authentication
| Method | Endpoint | Description |
|--------|----------|-------------|
| POST | `/api/auth/login` | Login with email/password |
| POST | `/api/auth/register` | Register new user |
| POST | `/api/auth/logout` | Logout (revoke token) |
| GET | `/api/auth/me` | Get current user |
| POST | `/api/auth/change-password` | Change password |
| POST | `/api/auth/forgot-password` | Request password reset |
| POST | `/api/auth/reset-password` | Reset password with token |

### Companies (requires auth)
| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/companies` | List user's companies |
| POST | `/api/companies` | Create company |
| GET | `/api/companies/{id}` | Get company with totals |
| PUT | `/api/companies/{id}` | Update company |

### Company-Scoped Resources
All routes below are prefixed with `/api/companies/{companyId}/`:

| Resource | Endpoints |
|----------|-----------|
| Transactions | GET, POST, PUT `/{id}`, DELETE `/{id}`, POST `/batch-delete` |
| Categories | GET, POST |
| Staff | GET, POST, PUT `/{id}`, DELETE `/{id}` |
| Salary Payments | GET, POST + GET `/payroll-summary` |
| Advance Payments | GET, POST, POST `/{id}/recover` |
| Daily Cash | GET, POST, PUT `/{id}` |
| COD Cashouts | GET, POST |
| Vendors | GET, POST, PUT `/{id}` |
| Bank Accounts | GET, POST |
| Bank Reconciliation | GET, POST `/import` |
| Payment Balances | GET, POST |
| Reports | GET (with date filters) |
| DMS Sync | GET/PUT `/config`, GET `/logs`, POST `/run` |
| NCM (Nepal Can Move) | GET/PUT `/ncm/config`, POST `/ncm/test-connection`, POST `/ncm/sync`, GET `/ncm/orders`, `/ncm/summary`, `/ncm/reconciliation`, `/ncm/logs` |

## NCM (Nepal Can Move) Integration

Pulls vendor orders from the NCM API and reconciles released COD against the
company's COD cashouts. **Read-only** — nothing is created or modified inside
NCM.

Each order is classified into a payment bucket from its NCM delivery status:

| Bucket | Meaning |
|--------|---------|
| `in_transit` | Moving; COD not collected yet, so not receivable |
| `cod_pending` | Delivered — NCM is holding the money |
| `released` | Paid out by NCM; this is what reconciles against a cashout |
| `cancelled` | Cancelled / returned; never becomes receivable |
| `unknown` | Status wording we don't recognise — surfaced, never counted as owed |

Reconciliation is per settlement date, because NCM releases COD in batches
rather than per order: the day's released total is compared with the COD
cashouts recorded for the same day, and any gap is flagged.

### Setup

1. Enable the `ncm` module for the company and grant users `ncm` view/edit.
2. Open **NCM** in the sidebar, pick the environment (start with **Demo**),
   paste the API token, and save. The token is encrypted at rest and is never
   returned to the browser.
3. Set `NCM_LIVE_SYNC_ENABLED=true`, then press **Test Connection**. If it
   reports a wrong path, correct it in the same form — every endpoint path is
   configuration, not code.
4. Press **Sync Now** for a manual pull, and set `NCM_SCHEDULE_ENABLED=true`
   to have `ncm:sync` run hourly.

```bash
php artisan ncm:sync                          # last 30 days, every enabled company
php artisan ncm:sync --from=2026-07-01 --to=2026-07-28
php artisan ncm:sync --company=<uuid> --force # --force ignores the live-sync switch
```

| Variable | Default | Purpose |
|----------|---------|---------|
| `NCM_LIVE_SYNC_ENABLED` | `false` | Master switch — off means the app never contacts NCM |
| `NCM_SCHEDULE_ENABLED` | `false` | Hourly scheduled pull (also requires the switch above) |
| `NCM_LOOKBACK_DAYS` | `30` | How far back each scheduled run re-pulls |

Credentials live per company in `ncm_configs`, not in `.env`.

## User Roles

| Role | Scope | Permissions |
|------|-------|-------------|
| `super_admin` | Global | Full access to everything |
| `company_admin` | Per-company | Manage company, users, all modules |
| `accountant` | Per-company | Create/edit transactions, view reports |
| `viewer` | Per-company | Read-only access |

## Production Deployment (VPS)

### 1. Server setup (Ubuntu)

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install php8.3 php8.3-fpm php8.3-mysql php8.3-xml php8.3-curl php8.3-zip php8.3-mbstring nginx mysql-server nodejs npm unzip git certbot python3-certbot-nginx -y
```

### 2. Deploy code

```bash
cd /var/www
git clone <your-repo-url> packrs-accounting
cd packrs-accounting

composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
# Edit .env with production DB credentials, APP_URL, FRONTEND_URL

php artisan migrate --force
php artisan storage:link

cd frontend
npm install
npm run build
```

### 3. Nginx configuration

```nginx
server {
    listen 80;
    server_name accounts.packrscourier.com.np;

    # React frontend (built files)
    root /var/www/packrs-accounting/frontend/dist;
    index index.html;

    # API routes -> PHP-FPM
    location /api {
        root /var/www/packrs-accounting/public;
        try_files $uri $uri/ /index.php?$query_string;

        location ~ \.php$ {
            fastcgi_pass unix:/run/php/php8.3-fpm.sock;
            fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
            include fastcgi_params;
        }
    }

    # Sanctum CSRF cookie
    location /sanctum {
        root /var/www/packrs-accounting/public;
        try_files $uri $uri/ /index.php?$query_string;

        location ~ \.php$ {
            fastcgi_pass unix:/run/php/php8.3-fpm.sock;
            fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
            include fastcgi_params;
        }
    }

    # React SPA fallback
    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

### 4. SSL certificate

```bash
sudo certbot --nginx -d accounts.packrscourier.com.np
```

### 5. Set permissions

```bash
sudo chown -R www-data:www-data /var/www/packrs-accounting/storage
sudo chown -R www-data:www-data /var/www/packrs-accounting/bootstrap/cache
sudo chmod -R 775 /var/www/packrs-accounting/storage
sudo chmod -R 775 /var/www/packrs-accounting/bootstrap/cache
```

## Environment Variables

| Variable | Description | Example |
|----------|-------------|---------|
| `APP_URL` | Backend URL | `https://accounts.packrscourier.com.np` |
| `FRONTEND_URL` | Frontend URL | `https://accounts.packrscourier.com.np` |
| `DB_CONNECTION` | Database driver | `mysql` |
| `DB_DATABASE` | Database name | `packrs_accounting` |
| `DB_USERNAME` | MySQL user | `root` |
| `DB_PASSWORD` | MySQL password | `secret` |
| `MAIL_HOST` | SMTP host | `smtp.gmail.com` |
| `MAIL_USERNAME` | SMTP user | `noreply@packrscourier.com.np` |
| `MAIL_PASSWORD` | SMTP password | `app-password` |
| `SLACK_BOT_TOKEN` | Slack bot token | `xoxb-...` |

## License

Private — Packrs Courier Pvt. Ltd.
