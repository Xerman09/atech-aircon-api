# ATech Aircon — API System Documentation

**Version:** 0.1.0

## Overview
Vanilla PHP 8.4+ (`strict_types=1`) + MySQL/MariaDB REST API for the ATech Aircon Multi-Tenant Sales & Servicing SaaS Platform. Production: Hostinger, `https://api.aircon.dm3system.com/v1`.

## Layout
- `public/` — web root (`index.php` front controller, `.htaccess` rewrite)
- `src/` — application code (PSR-4 `App\`)
- `database/migrations/` — `NNN_up.sql` / `NNN_down.sql` pairs
- `tests/` — PHP CLI test suite
- `storage/logs/` — runtime logs (git-ignored)

## Environment Setup
1. Copy `.env.example` to `.env` and set DB credentials.
2. Local dev server: `php -S localhost:8000 -t public`

## Features
- Scaffold only (no features yet).
