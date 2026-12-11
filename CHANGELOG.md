# Changelog

All notable changes to this project are documented here. Format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versioning follows [SemVer](https://semver.org/).

## [0.30.0] - 2026-12-11
### Added
- `GET /v1/public/geo/reverse?lat=&lng=` for "Use my current location" on the sign-up form. Rounds the point to about 10 metres, looks up the address through OpenStreetMap Nominatim (`Support\NominatimGeocoder`, configurable with `NOMINATIM_URL` and `GEOCODER_USER_AGENT`) and matches it to the PSGC lists with `PhAddress::locate`, returning `{ province, city, barangay, postal_code }` with null for any part it could not match. Points outside the Philippines get 422; a failed lookup gets 503. Rate limited to 10 a minute per visitor and to `GEOCODER_PER_SECOND` (default 1, Nominatim's limit) across all visitors. The point is never stored or logged.
- `PhAddress::placeKey`: loose name matching (case, accents, brackets, "City of", "Sto."/"Sta.", Uno/Dos/Tres and roman numerals).

## [0.29.0] - 2026-12-11
### Changed
- Stronger password policy for sign-up and `bin/create-super-admin.php` (`PasswordHasher::policyError`): at least 12 characters (was 10) with an uppercase letter, a lowercase letter, a number and a symbol, and no word of 3+ letters from the person's own name or email. Matches the live checklist on the marketing site's `/register`. Existing passwords are not affected; the rules apply when a password is set.

## [0.28.0] - 2026-12-11
### Added
- Migration `007`: nullable `first_name`, `middle_name`, `last_name` and `name_suffix` columns on `users` (`007_down.sql` drops them; `full_name` is unchanged).
- `POST /v1/public/register` accepts the owner's name in parts: `owner_first_name` and `owner_last_name` (required, up to 60 characters, letters, spaces, periods, apostrophes and hyphens), `owner_middle_name` (optional) and `owner_suffix` (optional: Jr., Sr., II, III, IV or V). It stores the parts and builds `full_name` from them ("Juan Santos Dela Cruz Jr."). Clients that still send `owner_name` keep working.

## [0.27.1] - 2026-12-11
### Fixed
- `data/ph-address.json`: 18 town names and 439 barangay names had a garbled n-tilde from the source ("Las PiÃ±as" instead of "Las Piñas"). The build script now repairs them, so "City of Las Piñas" and "Peñarrubia" match. Test added.

## [0.27.0] - 2026-12-11
### Added
- `data/ph-address.json`: every province (plus Metro Manila), city or municipality and barangay from the PSGC (Philippine Statistics Authority) lists, about 0.5 MB. Built by `marketing-site/scripts/build-ph-address.py`. Independent and highly urbanised cities (Cebu City, Baguio, Davao City and others) are listed under the province they sit in; Manila's districts are folded into City of Manila.
- `App\Support\PhAddress::check()`: matches province, city and barangay ignoring case and extra spaces and returns the official spelling.
### Changed
- `POST /v1/public/register`: when a province is sent, the city must be in that province ("Choose a city or municipality in {province}.") and the barangay in that city ("Choose a barangay in {city}."). The official spelling is stored. Requests with no province keep the old free-text city and barangay.
- Tests: wrong city, wrong barangay, official spelling stored, data covers every province and big cities (154 passing).

## [0.26.0] - 2026-12-11
### Added
- `POST /v1/public/register` now saves the full business address: `address_line` (optional, up to 255 characters), `barangay`, `city`, `province` and `postal_code` (optional, exactly 4 digits). Before, only city and barangay were saved.
- `province` must be one of the 82 provinces or Metro Manila (`App\Support\PhProvinces`). Case and extra spaces are ignored, and the standard spelling is stored, so "  pangasinan " is saved as "Pangasinan".
- `barangay` and `province` stay optional in the API so older clients keep working; the sign-up form requires them.
- Tests: full address saved, unknown province and bad postal code rejected, province list (151 passing).

## [0.25.0] - 2026-12-08
### Added
- Reminder emails can link to the shop's own subdomain. New optional setting `TENANT_SITE_URL`, a pattern with `{slug}` such as `https://{slug}.aircon.atech.com`. When it is set, "Open your workspace" goes to `{shop}.aircon.atech.com/admin`; when it is empty, the link stays `{TENANT_APP_URL}/sites/{slug}/admin`.
- `ReminderEmail::workspaceUrl()` builds the link; tests cover the subdomain form, the path form and the no-link case (148 passing).

## [0.24.1] - 2026-12-06
### Changed
- Plan feature names and descriptions (`PlanCatalog`) now use plain language with no technical terms: "Customer Records & Map Locations" and "Own Web Address & Bigger Teams", and no more "idempotency", "COGS", "KPI" or `{slug}`. The `phase` field is still returned, but the portal no longer displays it.
- A failed reminder send (`502 mail_delivery_failed`) now returns a plain message instead of the raw mail server error. The full error is still stored in `subscription_reminders.error_message`.

## [0.24.0] - 2026-12-06
### Added
- Subscription payment reminders for the super admin: `GET /v1/super-admin/subscription-reminders/due-soon`, `POST /v1/super-admin/subscription-invoices/{id}/reminders` and `POST /v1/super-admin/subscription-reminders/send-due-soon`.
- `subscription_reminders` table (migration 006 up/down) logging every sent or failed reminder.
- Mail layer without Composer dependencies: `App\Mail\SmtpMailer` (implicit TLS, STARTTLS, AUTH LOGIN, verified certificates), `LogMailer` (writes `.eml` files for local previews), `DisabledMailer`, `MailerFactory` and `MailMessage` (multipart text + HTML, UTF-8 subjects, rejects header injection).
- `App\Billing\ReminderEmail` (due soon / due today / overdue wording, peso formatting, escaped HTML, RA 10173 service-message footer) and `SubscriptionReminderService`.
- `bin/send-subscription-reminders.php` daily cron job (offsets from `REMINDER_DAYS_BEFORE` / `REMINDER_DAYS_AFTER`, at most one reminder per invoice per day).
- Reminder emails only ask the business to reply with a payment reference when `BILLING_SUPPORT_EMAIL` is set (otherwise replies would hit the no-reply sender).
- New settings in `.env.example`: `MAIL_*`, `BILLING_SUPPORT_EMAIL`, `SUBSCRIPTION_PAYMENT_INSTRUCTIONS`, `TENANT_APP_URL`, `REMINDER_DAYS_*`.

### Tests
- `SubscriptionReminderTest` (11 tests): access control, due-soon window and recipients, send + `.eml` content + HTML escaping + audit without emails, 10-minute resend block, settled / no-contact / unknown invoices, SMTP failure logged as 502, remind-all once per day, scheduled offsets and safe re-runs, email wording, header injection, SMTP conversation against a fake server (including rejected credentials), production refusing the log driver. Schema and registration tests updated for migration 006. 147 passing.

## [0.23.0] - 2026-12-03
### Fixed (code review 2026-12-03)
- Invoice void could wipe a concurrently posted payment: `InvoiceController::updateStatus` read `amount_paid` without a lock and voided unconditionally. Status changes now run in a transaction with `SELECT ... FOR UPDATE` and conditional updates (`amount_paid = 0`, `status = 'draft'`); voiding an already-void invoice returns 422.
- Subscription payment retries returned 409 (and a concurrent duplicate returned 500) instead of the original result. `POST /v1/super-admin/subscription-invoices/{id}/payments` now replays the stored payment for a repeated `Idempotency-Key` (200, `meta.idempotent_replay`), re-checks under the invoice lock, maps unique-key races to a replay, and returns 409 `idempotency_key_conflict` when the key belongs to another invoice.
- Plan module entitlements were configurable but never enforced. Added `Guard::module()` / `PlanCatalog::modulesForBusiness()` and wired them on every tenant module route; brand colours and logo require `brand_customizer`; `GET /v1/business` returns `modules`.

### Tests
- `ReviewFixesTest` (10 tests): void vs in-flight payment race reproduced with a child process (`tests/fixtures/void_invoice.php`; fails on the old code), double void, Free-plan 403s per module, included modules stay open, brand colour gate, live plan toggling, super admin exemption, missing plan definition.
- `SubscriptionBillingTest` now asserts idempotent replay and cross-invoice key conflict.
- Tests that exercise paid modules seed their businesses on the `pro` plan (the schema default is `free`). 136 passing.

### Changed
- `composer.json` version re-synced with `VERSION` (it had been left at 0.6.0 since that release).

## [0.22.0] - 2026-12-02
### Added
- Migration `005_up.sql` / `005_down.sql`: persistent `subscription_invoices` and `subscription_payments` tables for tracking SaaS subscription fee billing, profit collection logs, and client unpaid balances.
- `SubscriptionBillingController` exposing `GET /v1/super-admin/subscription-billing`, `POST /v1/super-admin/subscription-invoices`, and `POST /v1/super-admin/subscription-invoices/{id}/payments` with idempotency protection, monthly profit aggregation, and unpaid/overdue business ranking.
- `SubscriptionBillingTest` covering RBAC guards, unpaid ranking, partial/idempotent/full payment posting, monthly profit logs, and subscription entitlement extension.

## [0.21.1] - 2026-12-01
### Added
- Optional boolean `remember_me` parameter on `POST /v1/auth/login` (`AuthController`, `AuthService`, `TokenService`): issues a 12-hour standard session (`web`) by default or a 30-day persistent token (`web-remembered`, 720h) when `remember_me: true`, and records `remember_me` in login audit logs (`tests/AuthTest.php`).

## [0.21.0] - 2026-12-01
### Added
- **Phase S6 (API side) — Platform Audit Logs & System Health (`SuperAdminController::auditLogs`, `SuperAdminController::systemHealth`):**
  - Added `GET /v1/super-admin/audit-logs` with search (`q`), `action` filter, pagination, and actor/business summaries.
  - Added `GET /v1/super-admin/system-health` reporting runtime checks (`database`, `storage_writable`, PHP/API version, server time) and live record counters.
  - Added RBAC and integration assertions in `tests/SuperAdminTest.php`.

## [0.20.0] - 2026-12-01
### Added
- **Phase S3 — Plan Definitions & Module Entitlements (`004_up.sql`/`004_down.sql`, `src/Support/PlanCatalog.php`, `src/Controllers/PlanController.php`):**
  - Created `plan_definitions` table seeded with `free`, `starter`, `pro`, and `enterprise` tiers mapped to the 11 canonical tenant SaaS modules (`public_storefront`, `inquiry_queue`, `customer_crm`, `ac_registry`, `service_history`, `invoicing`, `ar_payments`, `brand_customizer`, `expense_tracker`, `financial_reports`, `subdomain_routing`).
  - Added `GET /v1/public/plans`, `GET /v1/super-admin/plans` (with per-tier business counts), and `PATCH /v1/super-admin/plans/{plan}` (with strict module/seat validation and `super_admin.plan.updated` audit logging).
  - Added integration tests in `tests/PlanDefinitionsTest.php` and updated `tests/SchemaTest.php` & `tests/RegistrationTest.php` for migration `004`.

## [0.19.0] - 2026-12-01
### Added
- Optional business logo upload on `POST /v1/public/register`:
  - `Request::formOrJson()` adds `multipart/form-data` support alongside existing `application/json` requests (`$_POST` normalization + magic-byte `finfo` image validation `<= 5MB` for JPEG, PNG, and WebP).
  - `RegistrationService::register()` stores uploaded logos under `{UPLOAD_DIR}/{business_id}/logo-{hex}.{ext}`, saves `businesses.logo_path`, cleans up saved files on rollback, and returns `logo_path` in the `201` response.
- Added integration test in `tests/RegistrationTest.php` verifying valid PNG upload + serving (`200 OK`) and fake image rejection (`422`) (117 tests total).

## [0.18.1] - 2026-11-30
### Security & Fixes
- `BUG-001`: Served supplier expense receipts via authenticated, tenant-scoped `GET /v1/expenses/{id}/receipt` (`Cache-Control: private, no-store`) and restricted `GET /v1/public/uploads/{business_id}/{name}` to storefront logos (`logo-*`) only.
- `BUG-002`: Removed wildcard `.vercel.app` from default `CORS_ALLOWED_SUFFIXES` (defaulting to `.aircon.atech.com` with explicit Vercel project origins in `CORS_ALLOWED_ORIGINS`).
- `BUG-006`: Added `RATE_LIMIT_LOGIN_PER_15MIN` env configuration for `AuthController` (defaults to `10` in production).
- `BUG-008`: Added `payable=1` query filter on `GET /v1/invoices` (`status IN ('issued', 'partially_paid') AND balance_due > 0`).
- `BUG-009`: Excluded `status = 'cancelled'` service logs from automated PMS due filters (`ServiceLogController`) and AC unit service aggregates (`CustomerUnitController`).
- `BUG-010`: Moved inquiry lookup and conversion guard inside `beginTransaction()` with `SELECT ... FOR UPDATE` in `InquiryController::convert()` to prevent duplicate customer creation under concurrency.
- `BUG-012`: Added fail-closed production Turnstile guard (`503`) to `PublicInquiryController::store()` when `APP_ENV=production` and `TURNSTILE_SECRET_KEY` is unconfigured.
- `BUG-013`: Unlinked replaced logo and supplier receipt files from disk in `BusinessController::uploadLogo()` and `ExpenseController::uploadReceipt()`.
- `BUG-016`: Replaced loose `(bool)` cast on `is_inverter` with strict boolean parsing in `CustomerUnitController` and wrapped customer creation (`INSERT` + `customer_code` update + audit log) in a PDO transaction in `CustomerController::store()`.

## [0.18.0] - 2026-11-30
### Added
- Phase 17 (API side): Financial Reports — Sales, Expense & Net Income (`ReportController::financials`):
  - `GET /v1/reports/financials` (`date_from`, `date_to`, `basis=accrual|cash`) returning Sales breakdown (AC Unit Sales vs. Servicing vs. Parts vs. Other), Expense breakdown by category (`cogs_parts`, `fuel_field_ops`, `overhead`), and Profit & Loss (`Gross Sales - Total Expenses = Net Income` with profit margin percentage and Cash vs. Accrual comparison totals).
- 2 new integration tests in `tests/FinancialReportsTest.php` (115 total).

## [0.17.0] - 2026-11-30
### Added
- Phase 16 (API side): Financial Report — Accounts Receivable Aging (`ReportController::arAging`):
  - `GET /v1/reports/ar-aging` (`as_of`, `bracket=current|1_30|31_60|60_plus`, `q`) evaluating unpaid invoice balances as of the chosen date and categorizing them into `Current`, `1–30 days`, `31–60 days`, and `60+ days` overdue brackets.
- 2 new integration tests in `tests/ArAgingReportTest.php` (113 total).

## [0.16.0] - 2026-11-30
### Added
- Phase 15 (API side): Tenant Admin Dashboard Command Center (`DashboardController`):
  - `GET /v1/dashboard` returning tenant-scoped operational & financial KPIs (`today_jobs_count`, `pending_inquiries_count`, `due_pms_count`, `total_customers`, `total_units`, `month_sales_billed`, `month_collections`, `month_expenses`, `outstanding_ar_balance`), today's scheduled jobs, pending web inquiries, 30-day due/overdue PMS reminders, and geotagged customer pins for OpenStreetMap.
- 2 new integration tests in `tests/DashboardTest.php` (111 total).

## [0.15.0] - 2026-11-30
### Added
- Phase 14 (API side): Categorized Expense Tracker (`ExpenseController`):
  - `GET /v1/expenses`, `GET /v1/expenses/{id}`, `POST /v1/expenses`, `PATCH /v1/expenses/{id}`, and admin-only soft-delete `DELETE /v1/expenses/{id}` with category summary totals (`cogs_parts`, `fuel_field_ops`, `overhead`), date-range and search filters, and `expense.created|updated|deleted` audit logs.
  - `POST /v1/expenses/{id}/receipt` (magic-byte validated JPEG/PNG/WebP `<= 5MB` supplier receipt upload stored under `{uploadRoot}/{business_id}/` and served via `/v1/public/uploads/{business_id}/{name}.{ext}`, writing `expense.receipt.uploaded` audit log).
- 4 new integration tests in `tests/ExpenseTest.php` (109 total).

## [0.14.0] - 2026-11-30
### Added
- Phase 13 (API side): Accounts Receivable Ledger & Transactional Payment Posting (`PaymentController`):
  - `GET /v1/payments` (paginated AR payment ledger with invoice & customer joins, search across invoice/customer/OR/reference numbers, method filter, and `meta.summary` totals for `total_posted`, `cash_total`, `gcash_total`, `bank_transfer_total`).
  - `GET /v1/invoices/{invoice_id}/payments` (chronological payments for a specific invoice) and `payments` array on `GET /v1/invoices/{id}`.
  - `POST /v1/invoices/{invoice_id}/payments` (transactional payment posting with `SELECT ... FOR UPDATE` row lock, `Idempotency-Key` header / `idempotency_key` body enforcement with safe replay and 409 cross-invoice conflict protection, partial/full balance calculation transitioning invoice status to `partially_paid` or `paid`, and `payment.posted` audit log).
- 4 new integration tests in `tests/PaymentTest.php` (105 total).

## [0.13.0] - 2026-11-30
### Added
- Phase 12 (API side): Sales & Invoicing (`InvoiceController`):
  - `GET /v1/invoices` (paginated tenant job orders & invoices with customer join, search, `document_type`/`status`/`customer_id` filters, and `meta.summary` AR totals: `total_billed`, `total_paid`, `total_balance_due`, `open_invoices`).
  - `GET /v1/invoices/{id}` (single job order / invoice detail with ordered `invoice_items`).
  - `POST /v1/invoices` (transactional job order / invoice creator combining `unit_sale`, `service`, `parts`, and `other` items, auto-generating `INV-XXXX` / `JO-XXXX` document numbers, validating optional `customer_unit_id` / `service_log_id` links, computing `subtotal`, `discount_amount`, `tax_amount`, `total_amount`, and initial AR `balance_due`, and writing `invoice.created` audit log).
  - `PATCH /v1/invoices/{id}/status` (issue a `draft` bill or void an unpaid bill with `business_admin` enforcement, zeroing `balance_due` on void and writing `invoice.status.updated` audit log).
- 4 new integration tests in `tests/InvoiceTest.php` (101 total).

## [0.12.0] - 2026-11-30
### Added
- Phase 11 (API side): Service History & Automated PMS Due Filter (`ServiceLogController`):
  - `GET /v1/units/{unit_id}/service-logs` and `POST /v1/units/{unit_id}/service-logs` (historical service logging per AC unit with `service_date`, `service_type`, `status`, assigned technician, `parts_used`, `freon_type`, `freon_used_kg`, `remarks`, `next_pms_due_date`, and computed `pms_due_state`).
  - `GET /v1/service-logs` (tenant-wide service history with eager customer + unit joins, search, and automated PMS due filter `pms_due=due_30d|overdue|upcoming` sorted by `next_pms_due_date ASC`).
  - `PATCH /v1/service-logs/{id}` and `DELETE /v1/service-logs/{id}` (soft-delete only, `service_log.created|updated|deleted` audit logs).
- 4 new integration tests in `tests/ServiceLogTest.php` (97 total).

## [0.11.0] - 2026-11-30
### Added
- Phase 10 (API side): Customer AC Unit Registry (`CustomerUnitController`):
  - `GET /v1/customers/{customer_id}/units` and `POST /v1/customers/{customer_id}/units` (strict tenant + customer ownership checks, positive `horsepower` validation, `unit_type` / `status` enum checks, `install_date` / `warranty_until` validation, eager service log counts).
  - `GET /v1/units/{id}`, `PATCH /v1/units/{id}`, and `DELETE /v1/units/{id}` (soft-delete only, `customer_unit.created|updated|deleted` audit logs).
- 4 new integration tests in `tests/CustomerUnitTest.php` (93 total).

## [0.10.0] - 2026-11-30
### Added
- Phase 9 (API side): Tenant Inquiry Queue (`InquiryController`) and Customer CRM & Geotagging (`CustomerController`):
  - `GET /v1/inquiries`, `PATCH /v1/inquiries/{id}/status`, and `POST /v1/inquiries/{id}/convert` (transactional, idempotent 1-click lead-to-customer conversion with `CUST-XXXX` code and RA 10173 `consent_at` carry-over).
  - `GET /v1/customers`, `GET /v1/customers/{id}`, `POST /v1/customers`, `PATCH /v1/customers/{id}`, and `DELETE /v1/customers/{id}` (soft-delete only, coordinate range validation `-90..90` / `-180..180`, `geotagged=1|0` filter, eager `unit_count`).
  - `Router::delete()` helper.
- 4 new integration tests in `tests/CrmTest.php` (89 total).

## [0.9.0] - 2026-11-30
### Added
- Phase 8 (API side): `POST /v1/public/businesses/{slug}/inquiries` (`PublicInquiryController`) saving web leads tagged with `business_id`, recording RA 10173 explicit opt-in consent (`consent_given = 1`, `consent_version`, `consent_at`, `consent_ip`), enforcing per-IP rate limiting (`RATE_LIMIT_INQUIRY_PER_HOUR`, default 20/hr) and optional Turnstile verification, and writing `inquiry.submitted` to `audit_logs`.
- 4 new integration tests in `tests/InquiryTest.php` (85 total).

## [0.8.0] - 2026-11-30
### Added
- Phase 7 (API side): Tenant storefront customization and logo uploads:
  - `Support\StorefrontSettings` normalizer & validator for `tagline`, `about`, `business_hours`, `coverage_areas`, `service_rates`, and `ac_catalog`.
  - `PATCH /v1/business/storefront` (`business_admin` / `super_admin` only, tenant-scoped, hex color + IANA timezone + currency + catalog/rates validation, writes `business.storefront.updated` audit log).
  - `POST /v1/business/logo` (magic-byte verified JPEG/PNG/WebP `<= 5MB`, stored under `{uploadRoot}/{business_id}/`, writes `business.logo.updated` audit log).
  - `GET /v1/public/uploads/{business_id}/{name}.{ext}` binary asset endpoint (`Response::binary()`).
  - Expanded `GET /v1/business` and `GET /v1/public/businesses/{slug}` to expose storefront settings.
- 5 new integration tests in `tests/StorefrontTest.php` (81 total).

## [0.7.0] - 2026-11-30
### Added
- Phase 6 (API side): `SuperAdminController` with `super_admin`-only endpoints:
  - `GET /v1/super-admin/metrics` (platform KPIs across businesses, subscriptions, plans, tenant users, and 30-day registrations).
  - `GET /v1/super-admin/businesses` and `GET /v1/super-admin/businesses/{id}` (search, status/plan/subscription filters, pagination, eager owner & user count aggregation).
  - `PATCH /v1/super-admin/businesses/{id}/status` (approve, suspend, close, or return to pending; revokes active business tokens immediately on suspend/close; writes `business.status.updated` audit log).
  - `PATCH /v1/super-admin/businesses/{id}/subscription` (plan, status, and optional expiry update; writes `business.subscription.updated` audit log).
- `Router::patch()` helper.
- 7 super-admin integration tests in `tests/SuperAdminTest.php` (76 total).

## [0.6.0] - 2026-11-30
### Added
- Phase 5 (API side): `GET /v1/public/businesses/{slug}` public storefront profile.
- Trusted visitor IP from the tenant app server via `X-BFF-Secret` + `X-Client-IP` (`BFF_SHARED_SECRET`).
- 2 new tests (69 total).

## [0.5.0] - 2026-11-30
### Added
- Phase 4: `POST /v1/public/register` (business + first business admin in one transaction, pending status, audit logged) and `GET /v1/public/slugs/{slug}`.
- Migration 003: `users.terms_version`, `terms_accepted_at`, `terms_accepted_ip`.
- `SlugPolicy` (format, reserved names, accent-safe suggestions), `BotVerifier` + Cloudflare `TurnstileVerifier`.
- `Input` rules: `accepted`, `oneOf`, `phone`, `addError`.
- Config: `TURNSTILE_SECRET_KEY`, `RATE_LIMIT_REGISTER_PER_HOUR`.
- 15 registration tests (67 total).

## [0.4.0] - 2026-11-30
### Added
- Public provider directory: `GET /v1/public/providers` (name/city/barangay filters incl. coverage areas, LIKE and JSON_SEARCH wildcards escaped, paginated, public fields only, rate limited) and `GET /v1/public/providers/locations`.
- Fictional dev seed `database/seeds/dev_directory.sql`.
- 10 directory tests (52 total).

## [0.3.0] - 2026-11-30
### Added
- Phase 2: HTTP core (`Request`, `Response` envelope, `Router`, `HttpException`) and `App` composition root behind `public/index.php`.
- Bearer token auth: `POST /v1/auth/login`, `GET /v1/auth/me`, `POST /v1/auth/logout`, `POST /v1/auth/logout-all`; SHA-256 hashed tokens with TTL and revocation.
- Argon2id password hashing with rehash-on-login, password policy, 5-attempt / 15-minute account lockout, generic login errors.
- RBAC + tenant scoping middleware (`Guard::authenticate/roles/tenant`); super admins target tenants via `X-Business-Id`; `GET /v1/business`.
- CORS (exact origins + HTTPS suffix match), security headers, `X-Request-ID` correlation, structured error logging.
- `GET /v1/health` (PHP, DB, storage).
- Hash-chained `AuditLogger` with `verifyChain()`; login/logout events audited.
- Migration 002 `rate_limits` + `RateLimiter` (login: 10 / 15 min per IP).
- `Crypto` (AES-256-GCM, `APP_KEY`), `Input` whitelist validator, `Time` ISO 8601 helper.
- `bin/create-super-admin.php`.
- Tests: 42 passing (12 unit, 17 auth/RBAC end-to-end, 13 schema).

### Changed
- Test helpers: shared `freshTestDb()` / `dropTestDb()`; schema tests cover migrations 001-002.

## [0.2.0] - 2026-11-30
### Added
- Phase 1: multi-tenant core schema migration `001_up.sql` / `001_down.sql` (12 tables: businesses, users, user_tokens, inquiries, customers, customer_units, service_logs, invoices, invoice_items, payments, expenses, audit_logs).
- Composite `(business_id, id)` foreign keys for schema-level tenant isolation; `business_id`-led composite indexes.
- Soft-delete and audit columns on all primary tables; hash-chained `audit_logs`.
- CHECK constraints (money, coordinates, role/tenant scope, RA 10173 consent, slug format) and uniqueness for slugs, active user emails, invoice numbers, payment idempotency keys.
- `App\Config\Env` (.env loader), `App\Database\Connection` (PDO, +08:00 session), `App\Database\Migrator` + `bin/migrate.php` (up/down/status).
- PHP CLI test runner (`php tests/run.php`) with 13 schema integration tests.

## [0.1.0] - 2026-11-30
### Added
- Initial Vanilla PHP API scaffold (`public/index.php`, `.htaccess`, `composer.json`, folder layout).
- `AGENTS.md` / `CLAUDE.md` master agent checklist, `SYSTEM_DOCS.md`, `ISSUES.md`, `.env.example`.
