# HYRLY

Multi-tenant HRMS + ATS SaaS platform owned by **WebspyreTech**.

## Architecture Stack

- **Backend:** Laravel 13 (modular monolith), PHP 8.4, Laravel Fortify (auth + 2FA + passkeys)
- **Frontend:** React 19, TypeScript, Inertia 3, Tailwind CSS 4, shadcn/ui, Vite+
- **Database & Queues:** PostgreSQL 18 (Alpine), database-backed queues, sessions, and cache
- **Local Environment:** Docker Compose (no host PHP/Composer/PostgreSQL required)

See [docs/architecture/overview.md](docs/architecture/overview.md), [docs/architecture/multi-tenancy.md](docs/architecture/multi-tenancy.md), and [docs/architecture/adr/0001-m0-foundation-stack.md](docs/architecture/adr/0001-m0-foundation-stack.md).

## Reproducible Local Setup

```bash
# 1. Create external migration secret OUTSIDE the repository directory
mkdir -p ~/.config/hyrly && chmod 700 ~/.config/hyrly
openssl rand -hex 24 > ~/.config/hyrly/db_migration_password
chmod 600 ~/.config/hyrly/db_migration_password

# 2. Configure runtime environment (no migration credentials inside .env)
cp .env.example .env
# Set a strong DB_PASSWORD for the restricted runtime role hyrly_app

# 3. Build image, start PostgreSQL, provision runtime role, migrate, seed, generate key, build frontend, start app
docker compose build
docker compose up -d postgres
make provision-db-role
make migrate
docker compose --profile ops run --rm migrate php artisan db:seed --class=RoleSeeder
docker compose run --rm app php artisan key:generate
docker compose run --rm app npm run build
docker compose up -d app
```

- Runtime containers (`app`, `vite`, `queue`) connect as the restricted non-superuser role `hyrly_app` and have **no** access to the migration secret.
- Schema migrations run only through the dedicated `ops` profile `migrate` container reading the external Docker secret (`DB_MIGRATION_SECRET_FILE`, default `~/.config/hyrly/db_migration_password`).
- Application: `http://127.0.0.1:8000`
- Health check: `http://127.0.0.1:8000/up`
- Optional dev profile (Vite HMR on `5173` + queue worker): `docker compose --profile dev up -d`

## Provisioning the Platform Super Admin

Initial provisioning is gated behind `HYRLY_ENABLE_PLATFORM_PROVISIONING=true` and never accepts passwords as CLI arguments:

```bash
docker compose run --rm \
  -e HYRLY_ENABLE_PLATFORM_PROVISIONING=true \
  app php artisan hyrly:provision-platform-owner
```

Defaults:

- Email: `webspyretech@gmail.com`
- Username: `webspyretech`
- Role: `super_admin` (`platform_role`, independent of organization membership)

Two-factor authentication (TOTP) is **enforced** on first login before `/platform` routes can be accessed.

## Verification & Quality Gates

```bash
make security-gate # Runs fail-closed hyrly:verify-db-security (real hyrly_app) + full PHPUnit suite
make ci            # Pint + PHPStan + vp check + tsc --noEmit + security-gate
make front-build   # Production frontend build (includes Wayfinder generation)
```
