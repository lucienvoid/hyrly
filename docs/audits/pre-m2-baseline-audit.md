# HYRLY — Pre-M2 Repository Baseline Audit (Updated — Mission 01.9)

**Date:** 2026-12-29  
**Branch:** `main` (no commits yet)  
**Remote:** `origin` → `https://github.com/lucienvoid/hyrly.git`  
**Git Identity:** `Luci <hardtime1710@gmail.com>`  
**Mode:** Prepared, **not** staged, committed, amended, reset, rebased, or pushed.

---

## 1. Changes Made in Mission 01.9

Comparison against the Mission 01.8 baseline (`238` files — zero files added or deleted, zero application behavior or security control changes):

1. **Formatting only (`./vendor/bin/pint` & `npm run check:fix`):**
    - `app/Console/Commands/VerifyRuntimeDbSecurityCommand.php` (`single_blank_line_at_eof`)
    - `database/migrations/2026_12_29_000006_tighten_runtime_role_catalog_grants.php` (`class_definition`, `braces_position`, `single_blank_line_at_eof`)
    - `docs/audits/mission-01-independent-verification-3.md` (markdown formatting)
    - Verified zero behavioral or logic changes.
2. **README reproducible setup ([README.md](file:///home/lucien/Lucien/ArchLuci/hyrly/README.md)):**
    - Added `docker compose --profile ops run --rm migrate php artisan db:seed --class=RoleSeeder` (runs via privileged `migrate` container because `hyrly_app` is `SELECT`-only on `roles`).
    - Added `docker compose run --rm app php artisan key:generate` before `npm run build` and `docker compose up -d app`.
3. **HYRLY-specific CI workflow ([.github/workflows/tests.yml](file:///home/lucien/Lucien/ArchLuci/hyrly/.github/workflows/tests.yml)):**
    - Replaced the upstream starter-kit SQLite/PHP 8.3/Node 22 workflow.
    - Runs **PHP `8.4`** (with `bcmath`, `gd`, `intl`, `mbstring`, `pcntl`, `pdo_pgsql`, `pgsql`, `xml`, `zip`), **Node `24`** (`cache: 'npm'`), and ephemeral **`postgres:18-alpine`** container.
    - Uses reproducible lockfile installs: `composer install --prefer-dist --no-interaction --no-progress` and `npm ci --no-audit --no-fund`.
    - Generates ephemeral per-job random passwords with `openssl rand -hex 24` masked via `::add-mask::` (zero hardcoded passwords, zero dependency on local `~/.config/hyrly`).
    - Mounts the repository's actual `docker/postgres/init-databases.sql` and `docker/postgres/02-provision-runtime-role.sh` scripts.
    - Separates migration owner role (`hyrly`) from restricted runtime role (`hyrly_app`).
    - Runs `./vendor/bin/pint --test`, `./vendor/bin/phpstan analyse --no-progress`, `npm run types:check`, `npm run check`, `npm run build`, fail-closed `php artisan hyrly:verify-db-security --database=hyrly`, and `php artisan test --fail-on-skipped`.
    - YAML syntax verified valid; `bash` presence in `postgres:18-alpine` verified; `--fail-on-skipped` verified supported in PHPUnit `12.5`.

---

## 2. Repository & Secret Hygiene Audit

- **Total candidate files:** `238` untracked files (exact match with Mission 01.8).
- **Secret scan:** Zero real secrets, private keys, tokens, or migration credentials in any non-ignored file (only `.env.example` placeholder strings).
- **Excluded / gitignored:** `.env`, external `~/.config/hyrly/db_migration_password`, `vendor/`, `node_modules/`, `public/build/`, `public/fonts-manifest.dev.json`, `public/hot`, `public/storage`, `resources/js/{actions,routes,wayfinder}/`, `storage/logs/laravel.log`, `storage/framework/views/*.php`, `storage/inertia-devtools/`, `.phpunit.cache/`.
- **Lockfiles included:** `composer.lock` (`390K`), `package-lock.json` (`232K`). Upstream `pnpm-workspace.yaml` (`65B`) remains harmlessly present.

---

## 3. Baseline Quality Verification Results (Actual Runs — All Green)

| Check                                             | Result   | Details                                                                                     |
| :------------------------------------------------ | :------- | :------------------------------------------------------------------------------------------ |
| `make security-gate` → `hyrly:verify-db-security` | **PASS** | `15/15` forbidden probes `[BLOCKED]` as restricted `hyrly_app` on `hyrly`.                  |
| `make security-gate` → `php artisan test`         | **PASS** | `90 passed (426 assertions)` in `6.63s` on PostgreSQL `18.7` (`hyrly_testing`), zero skips. |
| `php artisan test --fail-on-skipped`              | **PASS** | `90 passed (426 assertions)` in `6.56s`, zero skips.                                        |
| `./vendor/bin/pint --test`                        | **PASS** | `90 files`.                                                                                 |
| `./vendor/bin/phpstan analyse --no-progress`      | **PASS** | Level 7 — `[OK] No errors`.                                                                 |
| `npm run types:check` (`tsc --noEmit`)            | **PASS** | `0 errors`.                                                                                 |
| `npm run check` (`vp check`)                      | **PASS** | `All 85 files are correctly formatted`, `0 warnings/lint errors`.                           |
| `npm run build` (`vp build`)                      | **PASS** | Built in `1.14s`.                                                                           |

---

## 4. Remaining Limitations

- **GitHub Actions live run not yet executed:** Workflow syntax, `bash` availability, and `--fail-on-skipped` were verified locally; the first real remote CI run will occur only after the baseline commit is approved and pushed.
- **Production deployment hardening (`LOW-04`):** Enable `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, HSTS, CSP, `frame-ancestors`, and secret-manager credential isolation in production.
- **Pre-production browser E2E checks:** Signed WebAuthn passkey ceremony and dual-cookie `SESSION_DRIVER=database` replay tests.
- **Database superuser trust boundary:** Least-privilege runtime grants and triggers stop compromised app code and accidental DML, not a malicious PostgreSQL `SUPERUSER`.
- **Minor defense-in-depth items:** Passkey `404` short-circuit before appended `web` middleware rate limiting; optional cross-table `role.scope` trigger; audited break-glass 2FA recovery CLI for multiple platform admins.

---

## 5. Proposed Initial Baseline Commit Message

```text
chore: establish M0 foundation and Mission 01 security-hardened auth baseline

- Scaffold Laravel 13 (PHP 8.4) + Inertia 3 + React 19 + TypeScript + Tailwind CSS 4 + Fortify modular monolith
- Configure Docker Compose with PostgreSQL 18, database-backed queues/sessions/cache, and isolated ops migrate service
- Separate PostgreSQL roles: hyrly (schema owner, secret mounted externally) vs. restricted hyrly_app runtime role
- Implement normalized username/email auth, shared login rate limiting, email verification, password reset, and passkey active-account enforcement
- Implement gated, idempotent Platform Super Admin provisioning (hyrly:provision-platform-owner) and mandatory confirmed 2FA lifecycle protection
- Add organization-scoped RBAC (15 canonical roles), explicit time-limited read-only support access, and append-only audit logging with PG triggers
- Add fail-closed runtime DB security gate (hyrly:verify-db-security), GitHub Actions PostgreSQL 18 CI, and 90 PostgreSQL feature/unit tests
- Include M0 architecture docs and Mission 01 security audit/remediation/verification reports
```

---

**No files were staged or committed. Stopping for final review and approval.**
