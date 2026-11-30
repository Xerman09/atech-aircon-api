# Changelog

All notable changes to this project are documented here. Format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versioning follows [SemVer](https://semver.org/).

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
