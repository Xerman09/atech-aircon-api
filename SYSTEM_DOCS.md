# ATech Aircon — API System Documentation

**Version:** 0.25.0

## Overview
Vanilla PHP 8.4+ (`strict_types=1`) + MySQL/MariaDB REST API for the ATech Aircon Multi-Tenant Sales & Servicing SaaS Platform. Production: Hostinger, `https://api.aircon.dm3system.com/v1`.

## Layout
- `public/` — web root (`index.php` front controller, `.htaccess` rewrite)
- `src/` — application code (PSR-4 `App\`)
- `database/migrations/` — `NNN_up.sql` / `NNN_down.sql` pairs
- `tests/` — PHP CLI test suite
- `storage/logs/` — runtime logs (git-ignored)

- `bin/` — CLI tools (`migrate.php`, `create-super-admin.php`, `bootstrap.php` autoloader + `.env` loader)
- `src/App.php` — composition root: routes, CORS, security headers, error envelope
- `src/Http/` — `Request`, `Response`, `Router`, `Cors`, `HttpException`
- `src/Auth/` — `AuthService` (login/lockout), `TokenService`, `Guard` (auth / roles / tenant middleware), `PasswordHasher`, `AuthContext`
- `src/Security/` — `RateLimiter`, `Crypto` (AES-256-GCM); `src/Audit/AuditLogger.php`; `src/Support/` — `Input`, `Time`

## Environment Setup
1. Copy `.env.example` to `.env` and set DB credentials.
2. Set `APP_KEY` (see `.env.example`).
3. Apply migrations: `php bin/migrate.php up` (also `down [steps]`, `status`). Creates `DB_NAME` if missing.
4. Create the first super admin: `php bin/create-super-admin.php "Full Name" admin@example.com` (password read from STDIN; same policy as sign-up: 12+ characters with an uppercase letter, a lowercase letter, a number and a symbol, and not containing the admin's name or email).
5. Local dev server: `php -S localhost:8000 -t public public/index.php`

## HTTP API (Phase 2)
All responses use `{ success, data, meta, error }`; errors are `{ code, message, details? }` with `meta.request_id`. Timestamps are ISO 8601 with `+08:00`.

| Method | Path | Auth | Notes |
| :--- | :--- | :--- | :--- |
| GET | `/v1/health` | public | PHP, DB, storage checks; 503 when degraded |
| POST | `/v1/auth/login` | public | `{ email, password, business_slug?, remember_me? }`: tenant users send their slug, super admins omit it. Default 12h session or 720h (`30d`) when `remember_me` is true. Rate limit 10 / 15 min per IP. |
| GET | `/v1/auth/me` | bearer | Trimmed profile with effective timezone and business |
| POST | `/v1/auth/logout` | bearer | Revokes the current token |
| POST | `/v1/auth/logout-all` | bearer | Revokes all of the user's tokens |
| GET | `/v1/business` | bearer + tenant | Current tenant profile including storefront settings (`tagline`, `about`, `business_hours`, `coverage_areas`, `service_rates`, `ac_catalog`) |
| PATCH | `/v1/business/storefront` | bearer + business_admin/super_admin + tenant | Update branding colors, contacts, address, timezone, currency, coverage areas, service rates, and AC catalog; audit logged |
| POST | `/v1/business/logo` | bearer + business_admin/super_admin + tenant | Upload business logo (`multipart/form-data` field `logo`, magic-byte verified JPEG/PNG/WebP `<= 5MB`); audit logged |
| GET | `/v1/public/uploads/{business_id}/{name}.{ext}` | public | Serves uploaded tenant image assets with strict filename validation and `Cache-Control` |
| GET | `/v1/inquiries` | bearer + tenant | Paginated tenant inquiry queue (`q`, `status`, `service_type`, `page`, `per_page`) |
| PATCH | `/v1/inquiries/{id}/status` | bearer + tenant | Update inquiry status (`new`, `contacted`, `closed`, `spam`); audit logged |
| POST | `/v1/inquiries/{id}/convert` | bearer + tenant | 1-click convert inquiry into a customer record (`CUST-XXXX`), linking `converted_customer_id` and `source_inquiry_id` (idempotent, transactional, audit logged) |
| GET | `/v1/customers` | bearer + tenant | Paginated tenant customer CRM list (`q`, `city`, `geotagged=1|0`, `page`, `per_page`) with eager AC unit count |
| GET | `/v1/customers/{id}` | bearer + tenant | Single tenant customer detail |
| POST | `/v1/customers` | bearer + tenant | Manual customer registration with optional `latitude`/`longitude` geotag coordinates; audit logged |
| PATCH | `/v1/customers/{id}` | bearer + tenant | Update customer profile or geotag coordinates; audit logged |
| DELETE | `/v1/customers/{id}` | bearer + business_admin/super_admin + tenant | Soft-delete customer (`is_deleted = 1`); audit logged |
| GET | `/v1/customers/{customer_id}/units` | bearer + tenant | List AC units registered under a customer (`q`, `unit_type`, `status`) with eager service count and latest service/PMS dates |
| POST | `/v1/customers/{customer_id}/units` | bearer + tenant | Register a new AC unit (`brand`, `model`, `unit_type`, `horsepower`, `is_inverter`, `serial_number`, `room_location`, `install_date`, `warranty_until`, `status`, `notes`); audit logged |
| GET | `/v1/units/{id}` | bearer + tenant | Single AC unit detail |
| PATCH | `/v1/units/{id}` | bearer + tenant | Update AC unit attributes or status (`active`, `inactive`, `removed`); audit logged |
| DELETE | `/v1/units/{id}` | bearer + business_admin/super_admin + tenant | Soft-delete AC unit (`is_deleted = 1`); audit logged |
| GET | `/v1/service-logs` | bearer + tenant | Paginated tenant service history (`q`, `service_type`, `status`, and automated PMS due filter `pms_due=due_30d|overdue|upcoming`) with customer & unit details |
| GET | `/v1/units/{unit_id}/service-logs` | bearer + tenant | Chronological service history for a single AC unit |
| POST | `/v1/units/{unit_id}/service-logs` | bearer + tenant | Log a service entry (`service_date`, `service_type`, `status`, `technician_user_id`, `technician_name`, `parts_used`, `freon_type`, `freon_used_kg`, `remarks`, `next_pms_due_date`); audit logged |
| PATCH | `/v1/service-logs/{id}` | bearer + tenant | Update a service log entry; audit logged |
| DELETE | `/v1/service-logs/{id}` | bearer + business_admin/super_admin + tenant | Soft-delete a service log (`is_deleted = 1`); audit logged |
| GET | `/v1/invoices` | bearer + tenant | Paginated tenant job orders & invoices (`q`, `document_type`, `status`, `customer_id`, `page`, `per_page`) with `meta.summary` (`total_billed`, `total_paid`, `total_balance_due`, `open_invoices`) |
| GET | `/v1/invoices/{id}` | bearer + tenant | Single job order / invoice detail with customer contact details and ordered `items` (`unit_sale`, `service`, `parts`, `other`) |
| POST | `/v1/invoices` | bearer + tenant | Transactional job order / invoice creator combining `unit_sale`, `service`, `parts`, and `other` line items; computes `subtotal`, `discount_amount`, `tax_amount`, `total_amount`, and initial `balance_due`; audit logged |
| PATCH | `/v1/invoices/{id}/status` | bearer + tenant | Issue a `draft` bill (`status: "issued"`) or void an unpaid bill (`status: "void"`, `business_admin`/`super_admin` only); zeros `balance_due` on void; audit logged |
| GET | `/v1/payments` | bearer + tenant | Paginated tenant AR payment ledger (`q`, `method`, `status`, `invoice_id`, `customer_id`, `page`, `per_page`) with `meta.summary` (`total_posted`, `payment_count`, `cash_total`, `gcash_total`, `bank_transfer_total`) |
| GET | `/v1/invoices/{invoice_id}/payments` | bearer + tenant | Chronological payments posted to a single invoice |
| POST | `/v1/invoices/{invoice_id}/payments` | bearer + tenant | Transactional payment posting (`payment_date`, `amount`, `method` in `cash|gcash|bank_transfer|other`, `reference_number`, `or_number`, `notes`, plus `Idempotency-Key` header or `idempotency_key` body); locks invoice row (`FOR UPDATE`), auto-updates `amount_paid`, `balance_due`, and `status` (`partially_paid`/`paid`), replays idempotently (`200 OK`), and writes `payment.posted` audit log |
| GET | `/v1/expenses` | bearer + tenant | Paginated tenant categorized expenses (`q`, `category`, `date_from`, `date_to`, `page`, `per_page`) with `meta.summary` (`total_expenses`, `cogs_parts_total`, `fuel_field_ops_total`, `overhead_total`, `expense_count`) |
| GET | `/v1/expenses/{id}` | bearer + tenant | Single tenant expense detail |
| POST | `/v1/expenses` | bearer + tenant | Create categorized expense (`cogs_parts`, `fuel_field_ops`, `overhead`); audit logged |
| PATCH | `/v1/expenses/{id}` | bearer + tenant | Update expense fields; audit logged |
| DELETE | `/v1/expenses/{id}` | bearer + business_admin/super_admin + tenant | Soft-delete expense (`is_deleted = 1`); audit logged |
| POST | `/v1/expenses/{id}/receipt` | bearer + tenant | Upload supplier receipt image (`multipart/form-data` field `receipt`, magic-byte verified JPEG/PNG/WebP `<= 5MB`); audit logged |
| GET | `/v1/dashboard` | bearer + tenant | Tenant command center aggregates: KPIs (`today_jobs_count`, `pending_inquiries_count`, `due_pms_count`, `total_customers`, `total_units`, `month_sales_billed`, `month_collections`, `month_expenses`, `outstanding_ar_balance`), `today_jobs`, `pending_inquiries`, `due_pms`, and `geotagged_customers` pins |
| GET | `/v1/reports/ar-aging` | bearer + tenant | Date-filtered Accounts Receivable Aging report (`as_of`, `bracket=current|1_30|31_60|60_plus`, `q`) computing as-of unpaid balances grouped into `Current`, `1–30 days`, `31–60 days`, and `60+ days` overdue brackets |
| GET | `/v1/reports/financials` | bearer + tenant | Date-filtered Sales (Unit Sales vs. Servicing vs. Parts), Expense (by category: COGS/Parts, Fuel/Field Ops, Overhead), and Profit & Loss (`Gross Sales - Total Expenses = Net Income`) with `basis=accrual|cash` toggle |
| GET | `/v1/public/providers` | public | Directory of active businesses. Query: `q` (name), `city`, `barangay` (address or `settings.coverage_areas`), `page`, `per_page` (max 50). Meta: `page, per_page, total, total_pages`. 120 req/min per IP. |
| GET | `/v1/public/slugs/{slug}` | public | `{ slug, available, reason }` for the registration form. 60 req/min per IP. |
| POST | `/v1/public/register` | public | Creates a `pending` business and its first `business_admin` (one transaction). Accepts `application/json` or `multipart/form-data` with optional `logo` image (`JPEG`/`PNG`/`WebP <= 5MB`). Password: 12+ characters with an uppercase letter, a lowercase letter, a number and a symbol, and no 3+ letter word from the owner's name or email (`PasswordHasher::policyError`). Owner name as `owner_first_name`, optional `owner_middle_name`, `owner_last_name`, optional `owner_suffix` (Jr., Sr., II, III, IV, V), or a single legacy `owner_name`. Returns 201 with `login_path` and `logo_path`. Limit `RATE_LIMIT_REGISTER_PER_HOUR` per IP. |
| GET | `/v1/public/businesses/{slug}` | public | Storefront profile for active or pending businesses (404 otherwise); public fields + storefront settings |
| POST | `/v1/public/businesses/{slug}/inquiries` | public | Submit a customer booking/inquiry lead tagged with `business_id`; requires RA 10173 `consent_given: true`, rate-limited (`RATE_LIMIT_INQUIRY_PER_HOUR`, default 20/hr), optional Turnstile check, audit logged |
| GET | `/v1/public/providers/locations` | public | Cities with barangays (from addresses + coverage areas of active tenants) for searchable filters |
| GET | `/v1/public/plans` | public | Active SaaS subscription plan definitions (`free`, `starter`, `pro`, `enterprise`) and the 11-module catalog |
| GET | `/v1/super-admin/metrics` | bearer + super_admin | Platform counts: businesses by status, subscriptions by status, plans, tenant users, 30-day registrations |
| GET | `/v1/super-admin/businesses` | bearer + super_admin | Paginated list of non-deleted businesses with owner summary and user counts (`q`, `status`, `plan`, `subscription_status`, `page`, `per_page`) |
| GET | `/v1/super-admin/businesses/{id}` | bearer + super_admin | Single business detail with approval/suspension metadata and owner summary |
| PATCH | `/v1/super-admin/businesses/{id}/status` | bearer + super_admin | Update status (`pending`, `active`, `suspended`, `closed`) + optional `reason`; suspending/closing immediately revokes active tenant tokens; audit logged |
| PATCH | `/v1/super-admin/businesses/{id}/subscription` | bearer + super_admin | Update `subscription_plan`, `subscription_status`, and optional `subscription_expires_at`; audit logged |
| GET | `/v1/super-admin/plans` | bearer + super_admin | Configurable plan tiers (`plan_definitions`), live business counts per tier, and module entitlement catalog |
| PATCH | `/v1/super-admin/plans/{plan}` | bearer + super_admin | Update plan display name, tagline, optional PHP price, max users, custom branding/subdomain flags, and per-module toggles; audit logged |
| GET | `/v1/super-admin/audit-logs` | bearer + super_admin | Paginated, filterable platform audit event viewer (`q`, `action`, `page`, `per_page`) with actor & business metadata |
| GET | `/v1/super-admin/system-health` | bearer + super_admin | Runtime diagnostics (`php_version`, `database`, `storage_writable`), active token count, and table totals |
| GET | `/v1/super-admin/subscription-billing` | bearer + super_admin | Subscription fee profit summary, monthly profit logs, unpaid/overdue client business ranking, billing invoices, and collected payment logs |
| POST | `/v1/super-admin/subscription-invoices` | bearer + super_admin | Issue a platform SaaS subscription fee invoice for a client business; audit logged |
| GET | `/v1/super-admin/subscription-reminders/due-soon?days=7` | bearer + super_admin | Open subscription invoices due between today and today + `days` (1-60), soonest first, with recipient emails (active business admins, then the business contact email), `days_until_due`, `reminder_count`, `last_reminded_at` and the last attempt's status/error. `meta.mail_driver` shows which mail driver is active. Max 100 rows. |
| POST | `/v1/super-admin/subscription-invoices/{id}/reminders` | bearer + super_admin | Email a payment reminder for one invoice now (201). 409 `reminder_recently_sent` within 10 minutes of the last successful send, 422 `invoice_settled` / `no_recipient_email`, 502 `mail_delivery_failed` (attempt still logged). Rate limit 60 sends per super admin per hour; audit logged without email addresses. |
| POST | `/v1/super-admin/subscription-reminders/send-due-soon` | bearer + super_admin | `{ days }`: remind every invoice in the due-soon window that has not had a reminder today; returns `sent`, `failed`, `skipped` and per-invoice results. |
| POST | `/v1/super-admin/subscription-invoices/{id}/payments` | bearer + super_admin | Record partial/full subscription fee payment idempotently, updating invoice balance and extending paid business entitlement. A retry with the same `Idempotency-Key` replays the original payment (200, `meta.idempotent_replay: true`); the same key on a different invoice is 409 `idempotency_key_conflict`. |

### Plan module entitlements (enforced since 0.23.0)
`Guard::module($key)` runs after tenant scoping and returns 403 `module_not_in_plan` (with `details.module`) when the business's `subscription_plan` row in `plan_definitions` switches the module off. Super admins acting on a tenant are exempt. A plan with no active definition row gets every module, so a missing seed never locks a tenant out.

| Module | Routes |
| :--- | :--- |
| `inquiry_queue` | `/v1/inquiries*` |
| `customer_crm` | `/v1/customers`, `/v1/customers/{id}` |
| `ac_registry` | `/v1/customers/{id}/units`, `/v1/units/{id}` |
| `service_history` | `/v1/service-logs*`, `/v1/units/{id}/service-logs` |
| `invoicing` | `/v1/invoices`, `/v1/invoices/{id}`, `/v1/invoices/{id}/status` |
| `ar_payments` | `/v1/payments`, `/v1/invoices/{id}/payments` |
| `expense_tracker` | `/v1/expenses*` |
| `financial_reports` | `/v1/reports/*` |
| `brand_customizer` | `POST /v1/business/logo`; changing `primary_color` / `accent_color` via `PATCH /v1/business/storefront` |

`/v1/dashboard`, `/v1/business` and contact/catalog fields of the storefront stay open on every plan. `GET /v1/business` returns `modules` so the tenant app can hide locked modules.

### Subscription payment reminders (0.24.0)

- **Who gets the email:** every active `business_admin` of the business plus `businesses.email`, de-duplicated, at most 5 addresses. Replies go to `BILLING_SUPPORT_EMAIL`.
- **Wording by timing:** "due in N days" before the due date, "due today" on it, "N days past due" after it. Amounts are formatted as pesos (`₱1,999.00`), dates as `Dec 11, 2026`. The email includes `SUBSCRIPTION_PAYMENT_INSTRUCTIONS` (use a literal `\n` for line breaks) and a link to the shop's admin workspace: `{TENANT_SITE_URL}/admin` when `TENANT_SITE_URL` holds a `{slug}` pattern (e.g. `https://{slug}.aircon.atech.com`, for wildcard subdomains), otherwise `{TENANT_APP_URL}/sites/{slug}/admin`; no link when neither is set.
- **Log:** every attempt, sent or failed, is a row in `subscription_reminders` (migration 006) and an audit entry `super_admin.subscription_reminder.sent|failed`.
- **Automatic reminders:** run `php bin/send-subscription-reminders.php` once a day from cron (for example `0 8 * * *`, server time Asia/Manila). It reminds invoices exactly `REMINDER_DAYS_BEFORE` days before the due date (default `7,3,1`), on the due date, and `REMINDER_DAYS_AFTER` days after it (default `1,7,14`). Each invoice gets at most one reminder per day, so re-running is safe. Exit code 1 when any send failed.
- **Mail drivers (`MAIL_DRIVER`):** `smtp` sends through `MAIL_HOST`/`MAIL_PORT` with `MAIL_ENCRYPTION` `ssl` (465), `tls` (STARTTLS, 587) or `none`, authenticating with `MAIL_USERNAME`/`MAIL_PASSWORD` (Hostinger: `smtp.hostinger.com`, 465, `ssl`). `log` writes `.eml` files to `storage/mail/` (or `MAIL_LOG_DIR`) for local previews. With `APP_ENV=production` the `log` driver is disabled and every send fails with a clear error, so a misconfigured server never looks like it sent mail.

### Invoice status changes lock the invoice
`PATCH /v1/invoices/{id}/status` runs in a transaction with `SELECT ... FOR UPDATE` on the invoice (the same lock payment posting takes), so a void can never overwrite a payment that commits concurrently. Voiding an already-void invoice is now a 422.

### Authentication
- Opaque 256-bit bearer tokens (`Authorization: Bearer <64 hex>`); only `SHA-256(token)` is stored in `user_tokens`. TTL `TOKEN_TTL_HOURS` (default 720). Tokens stop working on revoke, expiry, user deactivation/soft delete, or business suspension/closure.
- Passwords: Argon2id (bcrypt fallback), re-hashed on login when parameters change.
- Lockout: 5 consecutive failures lock the account for 15 minutes. All login failures return the same generic 401.

### RBAC & tenant scoping (`Guard`)
- `authenticate()` -> 401; `roles([...])` -> 403; `tenant()` sets the request's `business_id`.
- `business_admin` / `staff`: `business_id` is always the user's own; client-supplied `business_id` or `X-Business-Id` is ignored.
- `super_admin`: has no tenant; tenant endpoints require `X-Business-Id`.
- Handlers read the scope via `Guard::businessId($request)` and must filter `WHERE business_id = :business_id AND is_deleted = 0`.
- `Support\Input` reads only declared fields (mass-assignment protection) and returns all field errors as 422.

### Security & observability
- CORS: exact `CORS_ALLOWED_ORIGINS` plus HTTPS subdomains of `CORS_ALLOWED_SUFFIXES` (`.vercel.app`, `.aircon.atech.com`).
- Headers on every response: `X-Request-ID` (client value kept if safe), `X-Content-Type-Options`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Content-Security-Policy`, `Cache-Control: no-store`, HSTS when `APP_ENV=production`.
- Unhandled exceptions return a generic 500 and are logged as JSON lines to `storage/logs/app-YYYY-MM-DD.log` with the request ID (no bodies or auth headers).
- Audit log actions: `auth.login.success|failed|blocked`, `auth.logout`, `auth.logout_all`, `user.super_admin.created`; `AuditLogger::verifyChain()` detects edits.
- `Security\Crypto` encrypts sensitive fields at rest (AES-256-GCM, `APP_KEY`).

## Registration (Phase 4)
- `Registration\SlugPolicy`: 3–40 chars, lowercase letters/digits/single hyphens, reserved names blocked (`www`, `api`, `admin`, `super-admin`, `sites`, ...). Soft-deleted businesses keep their slug.
- `Registration\RegistrationService`: inserts business (`status = pending`, `subscription_status = trialing`) + owner (name parts in `first_name`, `middle_name`, `last_name`, `name_suffix` from migration 007, joined into `full_name`), sets `created_by`, records `terms_version`, `terms_accepted_at`, `terms_accepted_ip` (migration 003), writes `business.registered` to the audit log. A slug race on the unique index returns 409.
- Address on sign-up: `address_line`, `barangay`, `city` (required), `province` (checked against `Support\PhProvinces`) and `postal_code` (4 digits). With a province, `Support\PhAddress` checks that the city is in it and the barangay is in that city, using `data/ph-address.json` (PSGC lists, rebuilt with `marketing-site/scripts/build-ph-address.py`), and stores the official spelling. `GET /v1/public/geo/reverse?lat=&lng=` backs the form's "Use my current location" button: it rounds the point to 4 decimals, reverse-geocodes it through OpenStreetMap Nominatim (`NOMINATIM_URL`, `GEOCODER_USER_AGENT`, `GEOCODER_PER_SECOND` default 1) and returns the PSGC province, city and barangay it matched (`PhAddress::locate`) plus the OSM postcode; nothing is stored. These are the same columns the storefront settings edit and the booking page shows.
- Only whitelisted fields are read; `status`, `role`, `business_id` in the body are ignored.
- Pending businesses can sign in (Phase 2 rules) but are hidden from the directory until approved (Phase 6).
- Bot protection: `Security\TurnstileVerifier` (`TURNSTILE_SECRET_KEY`). Skipped when the secret is empty outside production; required in production.

## Client IP behind the tenant app (BFF)
The tenant app calls the API from its server. `Request::resolveIp` trusts `X-Client-IP` only when `X-BFF-Secret` matches `BFF_SHARED_SECRET` (min 32 chars, constant-time compare, valid IP); otherwise `REMOTE_ADDR` is used. Rate limits and audit logs therefore see the real visitor IP.

## Dev data
`database/seeds/dev_directory.sql` inserts FICTIONAL tenants for local directory work (never run outside development).

`businesses.settings.coverage_areas` format: `[{ "city": "Pasig", "barangays": ["Kapitolyo"] }]`.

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
| `rate_limits` | Fixed-window counters (hashed keys), migration 002 | none |
| `audit_logs` | Append-only, hash-chained (`prev_hash`, `row_hash`) event log, ms timestamps | `business_id` nullable |

### Integrity rules
- **Tenant isolation in the schema:** each tenant table has `UNIQUE (business_id, id)`; child rows reference parents through composite FKs `(business_id, parent_id)`, so a row cannot point at another tenant's record even if application code has a bug.
- **Soft delete + audit columns** (`created_by/at`, `updated_by/at`, `is_deleted`, `deleted_at/by`) on every primary table. `user_tokens` (revoked, not deleted) and `audit_logs` (append-only) are exempt.
- **Composite indexes** lead with `business_id` (then `is_deleted`, status/date) to match `WHERE business_id = :business_id AND is_deleted = 0` queries.
- **Uniqueness:** business `slug` (global, lowercase `a-z0-9-`); user email unique among non-deleted users per tenant (generated `email_active_key`); `(business_id, invoice_number)`; `(business_id, idempotency_key)` on payments.
- **CHECK constraints:** non-negative money, positive payment/expense amounts, valid lat/lng, web inquiries need `consent_given = 1`.
- Rollback: `001_down.sql` drops all tables (dev/test only, or after a verified backup).
