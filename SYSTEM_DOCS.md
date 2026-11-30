# ATech Aircon — API System Documentation

**Version:** 0.2.0

## Overview
Vanilla PHP 8.4+ (`strict_types=1`) + MySQL/MariaDB REST API for the ATech Aircon Multi-Tenant Sales & Servicing SaaS Platform. Production: Hostinger, `https://api.aircon.dm3system.com/v1`.

## Layout
- `public/` — web root (`index.php` front controller, `.htaccess` rewrite)
- `src/` — application code (PSR-4 `App\`)
- `database/migrations/` — `NNN_up.sql` / `NNN_down.sql` pairs
- `tests/` — PHP CLI test suite
- `storage/logs/` — runtime logs (git-ignored)

- `bin/` — CLI tools (`migrate.php`, `bootstrap.php` autoloader + `.env` loader)

## Environment Setup
1. Copy `.env.example` to `.env` and set DB credentials.
2. Apply migrations: `php bin/migrate.php up` (also `down [steps]`, `status`). Creates `DB_NAME` if missing.
3. Local dev server: `php -S localhost:8000 -t public`

## Tests
`php tests/run.php` — PHP CLI suite. Schema tests build and drop a throwaway `DB_TEST_NAME` database (must end in `_test`).

## Database (Phase 1, migration 001)
Engine InnoDB, `utf8mb4_unicode_ci`, MySQL 8.0.16+ / MariaDB 10.4+. All `DATETIME` values are stored in Asia/Manila; every connection runs `SET time_zone = '+08:00'`. Money is `DECIMAL(12,2)`. Coordinates are `DECIMAL(10,7)`.

| Table | Purpose | Tenant scope |
| :--- | :--- | :--- |
| `businesses` | Tenants: slug, status, subscription, branding, timezone, currency, `settings` JSON | is the tenant |
| `users` | Accounts with role `super_admin` / `business_admin` / `staff`, MFA + lockout fields | `business_id` (NULL only for `super_admin`, enforced by CHECK) |
| `user_tokens` | SHA-256 hashed bearer tokens, expiry, revocation | `user_id`, `business_id` |
| `inquiries` | Public web leads with RA 10173 consent record | `business_id` |
| `customers` | CRM records with geotag (`latitude`, `longitude`) | `business_id` |
| `customer_units` | Individual aircon units per customer | `business_id` |
| `service_logs` | Service history/schedule per unit, technician, freon, `next_pms_due_date` | `business_id` |
| `invoices` | Job orders / invoices with AR totals (`amount_paid`, `balance_due`) | `business_id` |
| `invoice_items` | Lines: `unit_sale`, `service`, `parts`, `other` | `business_id` |
| `payments` | Cash / GCash / bank transfer postings, OR number, `idempotency_key` | `business_id` |
| `expenses` | `cogs_parts` / `fuel_field_ops` / `overhead`, receipt metadata (jpeg/png/webp, <= 5MB) | `business_id` |
| `audit_logs` | Append-only, hash-chained (`prev_hash`, `row_hash`) event log, ms timestamps | `business_id` nullable |

### Integrity rules
- **Tenant isolation in the schema:** each tenant table has `UNIQUE (business_id, id)`; child rows reference parents through composite FKs `(business_id, parent_id)`, so a row cannot point at another tenant's record even if application code has a bug.
- **Soft delete + audit columns** (`created_by/at`, `updated_by/at`, `is_deleted`, `deleted_at/by`) on every primary table. `user_tokens` (revoked, not deleted) and `audit_logs` (append-only) are exempt.
- **Composite indexes** lead with `business_id` (then `is_deleted`, status/date) to match `WHERE business_id = :business_id AND is_deleted = 0` queries.
- **Uniqueness:** business `slug` (global, lowercase `a-z0-9-`); user email unique among non-deleted users per tenant (generated `email_active_key`); `(business_id, invoice_number)`; `(business_id, idempotency_key)` on payments.
- **CHECK constraints:** non-negative money, positive payment/expense amounts, valid lat/lng, web inquiries need `consent_given = 1`.
- Rollback: `001_down.sql` drops all tables (dev/test only, or after a verified backup).
