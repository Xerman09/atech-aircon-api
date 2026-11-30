# Master AI Agent Checklist (AGENTS.md / CLAUDE.md)

Master instructions, system behavioral guidelines, project architecture, phased execution plan, and mandatory quality gates for automated agents and development workflows.

---

## 0. Project Architecture & Execution Plan

- **System:** ATech Aircon Multi-Tenant Sales & Servicing SaaS Platform.
- **Repositories:**
  - `api/` -> https://github.com/Xerman09/atech-aircon-api
  - `marketing-site/` -> https://github.com/Xerman09/atech-aircon-landing-page
  - `tenant-app/` -> https://github.com/Xerman09/atech-aircon-system
- **3-Folder Workspace Layout:**
  1. **`marketing-site/` (Vercel Project 1 — `https://aircon-atech.vercel.app`, later `https://aircon.atech.com`):** Standalone Next.js (App Router, TypeScript) SaaS landing page, pricing, searchable provider directory, legal policies, and self-service business registration (`/register`) redirecting new tenants to `${NEXT_PUBLIC_TENANT_APP_URL}/sites/${slug}/admin/login`.
  2. **`tenant-app/` (Vercel Project 2 — `https://aircon-atech-app.vercel.app`, later `https://*.aircon.atech.com`):** Standalone Next.js (App Router, TypeScript) multi-tenant application using Tailwind CSS, **Lucide Icons** (`lucide-react`), and **React-Leaflet + OpenStreetMap** (`dynamic(..., { ssr: false })`). Uses `middleware.ts` (Next 16: `proxy.ts`) to support both path-based routing (`/sites/[slug]`, `/sites/[slug]/admin`) on `.vercel.app` and wildcard subdomain routing (`{slug}.aircon.atech.com`) when custom DNS is enabled, plus `/super-admin`.
  3. **`api/` (Hostinger — `https://api.aircon.dm3system.com/v1`):** Vanilla PHP 8.4+ (`strict_types=1`) + MySQL/MariaDB REST API using PDO prepared statements exclusively, stateless SHA-256 Bearer token auth (`user_tokens`), CORS headers allowing `.vercel.app` and `aircon.atech.com`, and receipt/logo uploads stored in `/public_html/uploads/{business_id}/`.

### Mandatory Folder Initialization & Git Push Gate
- **Initial Repo Setup:** Immediately after creating and scaffolding each project folder (`api/`, `marketing-site/`, `tenant-app/`), initialize its Git repository, create the initial commit, and **push to GitHub (`git push -u origin main`) first** before starting any feature phase.
- **Per-Phase Commit Gate:** Execute strictly one phase at a time. At the end of **every phase**, run tests/checks, increment SemVer, update `SYSTEM_DOCS.md` and `CHANGELOG.md`, and **commit the changes first** (`git commit`) before moving to the next phase.

### 17-Phase Build Sequence
- **Phase 1 (`api/`): Multi-Tenant Database Setup** — Create the compact MySQL schema (`businesses`, `users`, `user_tokens`, `inquiries`, `customers`, `customer_units`, `service_logs`, `invoices`, `invoice_items`, `payments`, `expenses`, `audit_logs`) with `business_id` tenant scoping, soft-delete/audit columns, composite indexes, and `Asia/Manila` timezone.
- **Phase 2 (`api/`): Multi-Tenant Authentication & RBAC** — Implement Vanilla PHP Bearer token authentication, Argon2id/bcrypt password hashing, RBAC (`super_admin`, `business_admin`, `staff`), CORS config, and global `business_id` middleware scoping.
- **Phase 3 (`marketing-site/`): ATech SaaS Landing Page** — Initialize `ui-ux-pro-max` persisted design system (`design-system/aircon/MASTER.md`), then build `aircon-atech.vercel.app` showcasing SaaS features, subscription tiers, legal pages, and a searchable provider directory by city/barangay.
- **Phase 4 (`marketing-site/` + `api/`): Business Registration & Onboarding** — Build `/register` where new aircon businesses claim their unique `{slug}`, initialize their workspace in MySQL, and redirect to `${NEXT_PUBLIC_TENANT_APP_URL}/sites/${slug}/admin/login`.
- **Phase 5 (`tenant-app/`): Dual Path & Wildcard Subdomain Routing** — Sync `design-system/aircon/MASTER.md` into `tenant-app/` and configure `middleware.ts` to route `/sites/[slug]` paths on `.vercel.app` as well as `{slug}.aircon.atech.com` subdomain rewrites, plus `/super-admin`.
- **Phase 6 (`tenant-app/` + `api/`): ATech Super Admin Portal** — Build `/super-admin` to manage registered businesses, approve/suspend accounts, manage subscription statuses, and view platform metrics.
- **Phase 7 (`tenant-app/` + `api/`): Tenant Landing Page & Customizer** — Build the dynamic tenant storefront (`/sites/[slug]`) and admin settings to customize logo, brand accent colors, contact details, coverage areas, AC catalog, and service rates.
- **Phase 8 (`tenant-app/` + `api/`): Tenant Public Inquiry Form** — Build the customer inquiry/booking form on each tenant's landing page (with RA 10173 explicit opt-in consent) saving leads tagged with `business_id`.
- **Phase 9 (`tenant-app/` + `api/`): Customer CRM & Geotagging** — Build the inquiry queue (1-click convert to customer), manual customer registration, and **React-Leaflet + OpenStreetMap** geotagging (`latitude`, `longitude`, "Get Current Location" GPS button, external navigation link).
- **Phase 10 (`tenant-app/` + `api/`): AC Unit Registry** — Build the customer sub-module to register and manage individual aircon units (brand, type, HP, inverter status, serial number, room location, install date).
- **Phase 11 (`tenant-app/` + `api/`): Service History** — Build the historical service logging module per AC unit (service date, service type, assigned technician, parts/freon used, remarks, next PMS due date + automated PMS due filter).
- **Phase 12 (`tenant-app/` + `api/`): Sales & Invoicing** — Build the transactional job order/invoice creator combining AC unit sales, servicing, and parts to generate customer bills and initial Accounts Receivable (AR) balances.
- **Phase 13 (`tenant-app/` + `api/`): AR Payment Posting** — Build the AR ledger and transactional payment posting modal/form (Cash, GCash, Bank Transfer, reference number, OR/AR number, idempotency key) to record partial or full payments and auto-update balances.
- **Phase 14 (`tenant-app/` + `api/`): Expense Tracker** — Build the categorized expense CRUD module (COGS/parts, fuel/field ops, overhead) with validated supplier receipt image uploads.
- **Phase 15 (`tenant-app/` + `api/`): Tenant Admin Dashboard** — Build each business's command center displaying today's scheduled jobs, pending web inquiries, due PMS reminders, KPI cards, and an OpenStreetMap view of geotagged customer pins.
- **Phase 16 (`tenant-app/` + `api/`): Financial Report (AR Aging)** — Build a date-filtered Accounts Receivable Aging report listing unpaid balances categorized by overdue brackets (`Current`, `1–30 days`, `31–60 days`, `60+ days`).
- **Phase 17 (`tenant-app/` + `api/`): Financial Reports (Sales, Expense & Net Income)** — Build date-filtered Sales (Unit Sales vs. Servicing), Expense (by category), and Profit & Loss (`Gross Sales - Total Expenses = Net Income` with a **Cash Basis vs. Accrual Basis** toggle) reports.

---

## 1. Agent Behavior & Workflow

- **Communication:** Answer concisely. Skip conversational filler.
- **Folder Creation & GitHub Push:** After creating each folder (`api/`, `marketing-site/`, `tenant-app/`), push it to GitHub first before beginning the build phases.
- **System Documentation & Versioning:** Maintain `SYSTEM_DOCS.md` (architecture, features, environment setup), `CHANGELOG.md` (dated log of all changes), and Semantic Versioning (SemVer: `MAJOR.MINOR.PATCH` in `package.json` / release tags) inside each folder. **Mandatory:** Always increment the version number appropriately and update both `SYSTEM_DOCS.md` and `CHANGELOG.md` with the new version and detailed changes after every feature addition, refactor, or bug fix before finishing a task.
- **Version Control:** Stage and `git commit` with a clear conventional commit message (`feat:`, `fix:`, `docs:`, `chore:`) after completing every phase or requested change. Always commit after any change.
- **Branch Isolation & Pre-Commit Checks:** Isolate new features on dedicated branches, run lint, typecheck (`tsc --noEmit`), and build checks before committing, and never `git push` feature branches without explicit user approval (except for the initial folder creation push rule above).
- **Issue & Bug Tracker Log:** Maintain a running `ISSUES.md` (or a dedicated section in `SYSTEM_DOCS.md`) where the AI logs encountered bugs, workarounds, and pending fixes so context is never lost across sessions.

---

## 2. Database, Backend & Localization Standards

- **Soft Deletes & Audit Trails:** Never run hard `DELETE` queries on core tables. Include `is_deleted`, `deleted_at`, `deleted_by`, plus `created_by`, `created_at`, `updated_by`, and `updated_at` on all primary tables. Write compact SQL `CREATE TABLE` statements without extraneous blank lines inside table definitions.
- **Multi-Tenant Isolation:** Every tenant table must include `business_id` and filter all queries by the authenticated user's `business_id` (`WHERE business_id = :business_id AND is_deleted = 0`).
- **Timezone Standardization & Selection:** Default server (`Asia/Manila`) and database (`+08:00`) timestamps to `Asia/Manila` (UTC+8) consistently across backend APIs and cron jobs, AND provide a user-selectable timezone setting that automatically converts and displays timestamps in the user's chosen timezone.
- **Currency Selection & Locale Formatting:** Whenever currency or monetary values are involved, provide a selectable currency setting (defaulting to `PHP` / `₱`, plus `USD`, etc.) and format all monetary amounts cleanly with proper thousand separators, decimals, and currency symbols (e.g., `₱1,250.00` instead of raw floats like `1250.5`).
- **Strict `.gitignore` & Environment Hygiene:** Automatically ensure `.env`, `.env.local`, `node_modules`, `.next`, `vendor`, and build/upload artifacts are excluded in `.gitignore`, and keep an up-to-date `.env.example` with dummy keys in each folder.

---

## 3. UI/UX & Frontend Standards

### `ui-ux-pro-max` Skill & Master Design System Protocol
All frontend UI/UX work in `marketing-site/` and `tenant-app/` MUST utilize the **`ui-ux-pro-max`** skill workflow in Claude Code:
1. **Persisted Master Design System (`design-system/aircon/MASTER.md`):**
   - Before generating UI code in Phase 3, run `/ui-ux-pro-max Generate and persist a master design system for the aircon platform using a dark blue primary theme, and save it to design-system/aircon/MASTER.md.`
   - Verify `design-system/aircon/MASTER.md` exists in the project root and read it at the start of every subsequent frontend phase so all pages, dashboards, and components enforce identical tokens, typography, and spacing rules.
2. **Automatic & Explicit Invocation:**
   - **Automatic Invocation:** Whenever building or updating frontend pages, layouts, styling, or components, run `python .../.claude/skills/ui-ux-pro-max/scripts/search.py` against the design database before writing Next.js/Tailwind code.
   - **Explicit Workflow (`/ui-ux-pro-max`):** Use `/ui-ux-pro-max` when generating major modules (landing pages, tenant dashboards, financial report charts) to output the structured Design System summary (palette hex codes, font pairings, spacing rules, anti-pattern checks) and apply it directly.
3. **Targeted Domain Queries:** Query `ui-ux-pro-max` before coding specialized views:
   - *Color & Typography:* High-contrast dark blue palette and clean sans-serif font pairing for an HVAC SaaS app.
   - *Charts & KPI Cards:* AR Aging, Expense, and Net Income report charts.
   - *UX & Accessibility Audit:* Review Next.js components against `ui-ux-pro-max` guidelines for WCAG AA contrast, `44x44px` touch targets, and responsive layouts.

### UI/UX Standards Matrix

| Category | Standard & Directive | Implementation Detail |
| :--- | :--- | :--- |
| **Theme Support** | Universal Light & Dark Mode | Support both Light Mode and Dark Mode across all screens and components using the Dark Blue semantic color tokens (`#0F294A` / `#1E40AF` primary, `#0284C7` / `#38BDF8` ice cyan accent, `#F8FAFC` / `#090F1A` canvas, `#FFFFFF` / `#111C2E` surface). Tenants may override primary/accent tokens on their public landing page. |
| **Iconography** | Icons Over Emojis | Never use Unicode emojis anywhere in the UI, code, or documentation. Use **Lucide Icons** (`lucide-react`) consistently. |
| **Formatting** | Human-Readable Dates | Never display raw database timestamps (e.g., `2026-11-30T14:22:00Z`). Format all dates and times for human readability aligned with user-selected timezone (e.g., `Nov 30, 2026` or `Nov 30, 2026 • 2:22 PM`). |
| **Input Controls** | Searchable Dropdowns | Every dropdown, select menu, or picker must include a built-in search/filter input bar. |
| **UI States** | Complete UI States | Every data-fetching screen or component must handle **Loading** (skeleton loaders), **Empty** (clear call-to-action), and **Error** (retry button) states—never leave blank screens or raw error dumps. |
| **Responsiveness** | Responsive & Touch-Friendly Design | Enforce mobile-first responsiveness on web apps and minimum `44x44px` tap targets on mobile screens. |

---

## 4. Legal & Compliance Checklist (Pre-Launch Audit)

Before shipping any public-facing app, verify and implement:

- **Policies:** Accessible Privacy Policy, Terms of Service, Refund Policy, and Cookie Policy.
- **Consent & Preferences:** Cookie consent banner, explicit opt-in checkboxes on forms (no pre-checked boxes), age-gate/parental consent if accessible to minors, and working one-click email unsubscribe links.
- **Data Minimization:** Collect only strictly necessary user data; provide a self-serve account/data deletion option.
- **Third-Party Audit:** Audit all third-party SDKs/trackers (including OpenStreetMap tile usage and attribution) for data sharing compliance.
- **Ethical UX & Pricing:** Remove dark patterns, ensure zero hidden fees, display accurate business contact details, and prohibit fake reviews or unsubstantiated claims.
- **Accessibility & Media:** Add descriptive `alt` text to all images, enforce WCAG AA color contrast ratios, support full keyboard navigation, and verify commercial licenses for all stock media.
- **Philippine Data Privacy Act (RA 10173):** Include NPC-compliant Data Privacy notices, explicit consent wording for personal/sensitive data collection, and breach-logging hooks where applicable.

---

## 5. Security Hardening Checklist (Pre-Launch Audit)

Before deploying to production, verify and enforce:

- **Secrets Management:** Hide all private API keys and DB credentials in server-side `.env` files, purge any leaked secrets from Git history, and only expose public `NEXT_PUBLIC_*` config on the client.
- **Database & Encryption:** Enforce tenant-level row isolation (`business_id` scoping) on all tables, encrypt sensitive fields at rest, and use parameterized PDO queries exclusively to prevent SQL injection.
- **Authentication & Sessions:** Enforce server-side auth checks on every route, lock record ownership access to `business_id`, block unauthorized client field tampering (mass assignment), hash passwords with Argon2id or bcrypt, and hash stored Bearer tokens with SHA-256.
- **Abuse & Input Protection:** Rate-limit login, registration, and inquiry endpoints, add bot protection (e.g., Cloudflare Turnstile/reCAPTCHA), strictly validate/sanitize all incoming payloads, escape user-generated content, and restrict file upload MIME types (`image/jpeg`, `image/png`, `image/webp`) and sizes (`<= 5MB`).
- **Network & Dependencies:** Trim sensitive fields from API responses, configure strict security headers (`CSP`, `HSTS`, `X-Frame-Options`, `X-Content-Type-Options`), enforce HTTPS everywhere, and run dependency vulnerability scans (`npm audit`).
- **Access Governance & RBAC (Annex A.5 & A.8):** Enforce Role-Based Access Control (`super_admin`, `business_admin`, `staff`) and Principle of Least Privilege across users, admins, and service accounts; mandate Multi-Factor Authentication (MFA) for administrative dashboards, production servers, database consoles, and privileged roles; enforce documented access provisioning and immediate credential/token revocation upon offboarding.
- **Centralized Audit Logging & SIEM (Annex A.8):** Log all authentication attempts, privilege escalations, administrative actions, and sensitive data reads in tamper-evident centralized logs (`audit_logs`) with NTP-synchronized timestamps.
- **Automated Backups & Disaster Recovery (Annex A.8):** Maintain automated, encrypted, off-site backups with defined RPO/RTO targets and periodic restoration testing.
- **Vulnerability & Patch Management (Annex A.8):** Enforce SLAs for patching OS, server, container, and runtime vulnerabilities alongside dependency audits.
- **Environment Separation & Change Management (Annex A.8):** Strictly isolate Development, Staging/UAT, and Production environments (never use raw production data in dev/staging) and require peer review/approval before production deployments.
- **Data Classification, DLP & Secure Disposal (Annex A.5 & A.8):** Classify data by sensitivity (Public, Internal, Confidential, Restricted), mask/redact PII in application logs and non-production environments, and enforce secure cryptographic erasure upon disposal.
- **Supplier & Third-Party Risk Management (Annex A.5):** Verify SOC 2 / ISO 27001 posture and execute Data Processing Agreements (DPAs) with cloud hosts, payment gateways, and external API providers.
- **Incident Response & Breach Plan (Annex A.5):** Maintain a documented incident response playbook (detection, containment, eradication, post-mortem) with regulatory and user breach notification timelines.
- **People & Endpoint Security (Annex A.6 & A.7):** Enforce Acceptable Use Policies, developer security awareness training, confidentiality/NDA agreements, full-disk encryption and screen locks on workstations, and physical access controls for on-premises servers.

---

## 6. Automated Testing & Shift-Left Quality Assurance

- **Mandatory Unit & Integration Tests:** Write and run unit/integration tests (Vitest/Jest for `marketing-site/` and `tenant-app/`; PHPUnit or PHP CLI test suite for `api/`) for every new API endpoint, business logic module, and bug fix—never mark a task done with failing or missing tests.
- **End-to-End (E2E) Critical Path Coverage:** Maintain automated E2E tests (Playwright) covering authentication, business registration, tenant routing, public inquiry submission, invoicing, and AR payment posting before merging to `main`.
- **Visual & Layout Regression Guardrails:** Verify zero overlapping elements, clipped text, or broken grids across desktop (`1440px`), tablet (`768px`), and mobile (`375px`) viewports in both Light and Dark modes.

---

## 7. API Design, Performance & Scalability

- **Standardized API Contracts & Pagination:** Enforce consistent JSON response envelopes (`{ success, data, meta, error }`), strict HTTP status codes, and cursor/offset pagination on all list endpoints (never return unbounded table dumps).
- **Database Indexing & N+1 Query Prevention:** Require proper foreign key and composite indexes on filtered/sorted columns, use eager loading (`JOIN`s / batched queries) to eliminate N+1 queries, and verify query execution plans on high-volume tables.
- **Idempotency & Rate Limiting on Mutations:** Enforce `Idempotency-Key` headers and PDO transactions on financial and payment-posting endpoints so network retries never create duplicate records.
- **Frontend Performance Budgets:** Lazy-load heavy routes/modals/maps, optimize images (`WebP`/`AVIF` with explicit dimensions), and debounce search inputs (`300ms`) to prevent API flooding.

---

## 8. DevOps, CI/CD & Observability

- **Zero-Downtime Migrations & Rollbacks:** Require backward-compatible database migrations (`001_up.sql` / `001_down.sql`) with tested rollback scripts before running schema changes on staging or production.
- **Health Checks & Uptime Monitoring Hooks:** Expose `/v1/health` endpoints (checking PHP runtime, MySQL connectivity, and writable storage) ready for Uptime Kuma or container orchestrators.
- **Structured Error Tracking & Alerting:** Capture unhandled exceptions with correlation/request IDs (`X-Request-ID`) and user context (with PII stripped) rather than silent `console.log` swallowing.
