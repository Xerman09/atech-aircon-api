# Issues & Bug Tracker

| Date | Status | Issue | Workaround / Notes |
| :--- | :--- | :--- | :--- |
| 2026-11-30 | Open | Local dev machine runs PHP 8.2.12 (XAMPP); target is PHP 8.4+. | Code avoids 8.3/8.4-only syntax until local PHP is upgraded; `composer.json` requires `>=8.2`. |
| 2026-11-30 | Open | `audit_logs` append-only is enforced by convention + hash chain only; no DB trigger blocking UPDATE/DELETE. | Shared hosting (Hostinger) may lack TRIGGER/SUPER privileges. Add triggers if available, and verify the chain in Phase 2 audit writer. |
| 2026-11-30 | Open | Local DB is MariaDB 10.4.32 (XAMPP); confirm Hostinger engine/version before first deploy. | Schema avoids MySQL-8-only features; CHECK constraints need MySQL 8.0.16+ or MariaDB 10.2+. |
| 2026-11-30 | Partial | `users.mfa_secret_encrypted` needs an app-level encryption key. | `APP_KEY` + `Security\Crypto` added in 0.3.0. TOTP enrolment/verification (required for admin roles) still pending; schedule with Phase 6 super admin portal. |
| 2026-11-30 | Open | Super admin `X-Business-Id` tenant access is not yet written to `audit_logs` per request. | Add an audit hook when tenant CRUD endpoints land (Phase 6+). |
| 2026-11-30 | Open | Rate limiting keys on `REMOTE_ADDR`; behind Cloudflare or a proxy every client shares one IP. | Trust `CF-Connecting-IP` / `X-Forwarded-For` only from known proxy ranges once hosting is confirmed. |
| 2026-11-30 | Open | Bot protection (Turnstile/reCAPTCHA) not yet on login. | Add with registration in Phase 4. |
| 2026-11-30 | Open | `rate_limits` rows are never pruned. | Add a cron that removes windows older than 1 day (ephemeral table, not a core table). |
| 2026-11-30 | Open | `/v1/public/providers/locations` scans up to 5000 active tenants per request. | Fine for launch; move coverage areas into an indexed `business_coverage_areas` table if tenant count grows. |
| 2026-11-30 | Open | Directory city/barangay matching is exact (case-insensitive); no PSGC normalisation. | Consider PSGC codes for cities/barangays in Phase 7 customizer. |
