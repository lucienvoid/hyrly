# ADR 0001: M0 Foundation Stack

**Status:** Accepted  
**Date:** 2026-12-29

## Context

HYRLY is a multi-tenant HRMS + ATS SaaS platform owned by WebspyreTech. We need a maintainable, secure, strongly typed foundation that supports rapid modular development without premature operational complexity.

## Decisions

1. **Modular monolith on Laravel 13 (PHP 8.4):** Mature authentication (Fortify), authorization policies, migrations, queues, and testing without microservice overhead.
2. **React 19 + TypeScript + Inertia 3 + Tailwind CSS 4 + shadcn/ui:** Single-repo SPA ergonomics with server-side routing, CSRF protection, and typed route generation (`laravel/wayfinder`).
3. **PostgreSQL 18 (Alpine):** Strong relational integrity, JSONB support, composite foreign keys, partial indexes, and future Row-Level Security (RLS) support. Automated tests also run against a real PostgreSQL database (`hyrly_testing`) rather than SQLite.
4. **Database-backed queues, sessions, and cache:** Eliminates Redis/Valkey operational burden during M0/M1.
5. **Docker Compose local environment:** Runs PHP 8.4, Composer 2, Node 24, and PostgreSQL 18 reproducibly without requiring host PHP/Postgres installations. Container UID/GID mirrors the host user to avoid permission drift.

## Consequences

- Host machines only need Docker (with Compose v2+) and Git.
- Because `@laravel/vite-plugin-wayfinder` invokes `php artisan`, Vite runs inside the shared `app` image rather than on a PHP-less host.
- All database constraints and migrations are exercised against real PostgreSQL during testing.
