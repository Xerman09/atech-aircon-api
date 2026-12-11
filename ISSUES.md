# Issues & Bug Tracker

| Date | Status | Issue | Workaround / Notes |
| :--- | :--- | :--- | :--- |
| 2026-11-30 | Open | Local dev machine runs PHP 8.2.12 (XAMPP); target is PHP 8.4+. | Code avoids 8.3/8.4-only syntax until local PHP is upgraded; `composer.json` requires `>=8.2`. |
| 2026-11-30 | Open | `audit_logs` append-only is enforced by convention + hash chain only; no DB trigger blocking UPDATE/DELETE. | Shared hosting (Hostinger) may lack TRIGGER/SUPER privileges. Add triggers if available, and verify the chain in Phase 2 audit writer. |
| 2026-11-30 | Open | Local DB is MariaDB 10.4.32 (XAMPP); confirm Hostinger engine/version before first deploy. | Schema avoids MySQL-8-only features; CHECK constraints need MySQL 8.0.16+ or MariaDB 10.2+. |
| 2026-11-30 | Partial | `users.mfa_secret_encrypted` needs an app-level encryption key. | `APP_KEY` + `Security\Crypto` added in 0.3.0. TOTP enrolment/verification (required for admin roles) still pending; schedule with Phase 6 super admin portal. |
| 2026-11-30 | Open | Super admin `X-Business-Id` tenant access is not yet written to `audit_logs` per request. | Add an audit hook when tenant CRUD endpoints land (Phase 6+). |
| 2026-11-30 | Open | Rate limiting keys on `REMOTE_ADDR`; behind Cloudflare or a proxy every client shares one IP. | Trust `CF-Connecting-IP` / `X-Forwarded-For` only from known proxy ranges once hosting is confirmed. |
| 2026-11-30 | Partial | Bot protection. | Turnstile now guards registration (0.5.0). Login is protected by rate limit + lockout; add Turnstile to login after repeated failures in Phase 6. |
| 2026-11-30 | Open | `rate_limits` rows are never pruned. | Add a cron that removes windows older than 1 day (ephemeral table, not a core table). |
| 2026-11-30 | Open | `/v1/public/providers/locations` scans up to 5000 active tenants per request. | Fine for launch; move coverage areas into an indexed `business_coverage_areas` table if tenant count grows. |
| 2026-11-30 | Open | Directory city/barangay matching is exact (case-insensitive); no PSGC normalisation. | Consider PSGC codes for cities/barangays in Phase 7 customizer. Partly addressed: since 0.27.0 sign-up checks province, city and barangay against PSGC. Storefront settings and coverage areas are still free text, and shops registered before 0.27.0 may store "Marikina" where new ones store "City of Marikina", so the directory's exact city filter can list both. |
| 2026-11-30 | Fixed | Slug suggestion turned "Piñas" into `pi-nas` on Windows (iconv TRANSLIT). | Use `Normalizer` NFD + strip combining marks. |
| 2026-11-30 | Note | Dev DB must be migrated after pulling (`php bin/migrate.php up`); E2E registration returned 500 until migration 003 was applied. | Consider a startup check in `/v1/health` that reports pending migrations. |
| 2026-11-30 | Note | `php -S` serves one connection at a time. | Local E2E runs with one worker; production (Hostinger Apache/LiteSpeed) is unaffected. |
| 2026-11-30 | Open | Turnstile keys not provisioned. | Create a Turnstile widget for the production domains; set `TURNSTILE_SECRET_KEY` (api) and `NEXT_PUBLIC_TURNSTILE_SITE_KEY` (marketing-site). |
| 2026-12-03 | Fixed | Invoice void raced payment posting (no lock), leaving a voided invoice with money on it. | 0.23.0: status changes lock the invoice row; regression test reproduces the race. |
| 2026-12-03 | Fixed | Subscription payment retry with the same Idempotency-Key returned 409/500 instead of the original result. | 0.23.0: idempotent replay. |
| 2026-12-03 | Fixed | Plan module entitlements were never enforced. | 0.23.0: `Guard::module()` on tenant routes. Dashboard stays open on all plans by design. |
| 2026-12-03 | Open | Remaining review nits: X-Forwarded-For based visitor IP in tenant-app BFF, cross-invoice payment key race returns 500, accrual gross sales includes tax while the item mix excludes it, registration logo orphaned on rollback, Router does not regex-escape literal route characters. | Low risk; see review notes. |
| 2026-12-03 | Note | `public_storefront` and `subdomain_routing` modules are not enforced yet (every seeded plan enables the storefront; subdomain routing is decided in tenant-app routing). | Enforce when plans start differing on them. |
| 2026-12-06 | Open | Production email is not configured: subscription reminders fail with "Email delivery is not configured" until SMTP is set. | Create a mailbox (for example billing@ on Hostinger), set `MAIL_DRIVER=smtp` and the `MAIL_*` values, then add a daily cron: `php bin/send-subscription-reminders.php`. Also set SPF/DKIM/DMARC for the sending domain so reminders are not marked as spam. |
| 2026-12-06 | Note | Reminder emails are sent inline during the HTTP request (no queue). | Fine at current volume (batch capped at 100 invoices, 15 s SMTP timeout each). Move to a queue table + cron worker if "Remind all" grows slow. |
