# Issues & Bug Tracker

| Date | Status | Issue | Workaround / Notes |
| :--- | :--- | :--- | :--- |
| 2026-11-30 | Open | Local dev machine runs PHP 8.2.12 (XAMPP); target is PHP 8.4+. | Code avoids 8.3/8.4-only syntax until local PHP is upgraded; `composer.json` requires `>=8.2`. |
| 2026-11-30 | Open | `audit_logs` append-only is enforced by convention + hash chain only; no DB trigger blocking UPDATE/DELETE. | Shared hosting (Hostinger) may lack TRIGGER/SUPER privileges. Add triggers if available, and verify the chain in Phase 2 audit writer. |
| 2026-11-30 | Open | Local DB is MariaDB 10.4.32 (XAMPP); confirm Hostinger engine/version before first deploy. | Schema avoids MySQL-8-only features; CHECK constraints need MySQL 8.0.16+ or MariaDB 10.2+. |
| 2026-11-30 | Open | `users.mfa_secret_encrypted` needs an app-level encryption key. | Add `APP_KEY` + encryption helper in Phase 2. |
