# HYRLY — Mission 01.6 Final Security Closure Report

**Date:** 2026-12-29  
**Reference Audits:** [mission-01-independent-verification-2.md](mission-01-independent-verification-2.md), [mission-01-remediation-2-report.md](mission-01-remediation-2-report.md)  
**Boundaries Observed:** Targeted remediation only. No M2 features. No vendor modifications. Existing `hyrly` dev data preserved. No commits or pushes.

---

## 1. Finding-by-Finding Closure Status

| Finding                                                                           | Priority | Final Status     | Evidence                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| :-------------------------------------------------------------------------------- | :------- | :--------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Migration credentials readable via mounted `.env` inside `app`**                | High     | **FIXED**        | Removed `DB_MIGRATION_*` from project `.env`, rotated the `hyrly` PostgreSQL role password to a fresh random secret stored **outside** the repo at `~/.config/hyrly/db_migration_password` (`0600` in `0700` dir), and mounted it as a Docker secret **only** into `postgres` and `migrate`. Verified from inside `hyrly-app-1`: `/run/secrets` does not exist, `~/.config/hyrly` does not exist, `mount` shows zero secret/config mounts, `.env` has zero `MIGRAT` keys, `printenv` has zero `MIGRAT` keys, and `migrate:status` fails with `SQLSTATE[42501]: permission denied for table migrations`.                                                                    |
| **`runtime_pass` passed in `psql -v` argv during provisioning**                   | Low      | **FIXED**        | Updated [02-provision-runtime-role.sh](file:///home/lucien/Lucien/ArchLuci/hyrly/docker/postgres/02-provision-runtime-role.sh) to supply SQL over stdin (`<<SQL`) with single-quote escaping, keeping the password out of `psql` argv.                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| **Over-broad runtime grants on `roles`, `roles_id_seq`, and `migrations_id_seq`** | Low      | **FIXED**        | Added reversible migration [2026_12_29_000006_tighten_runtime_role_catalog_grants.php](file:///home/lucien/Lucien/ArchLuci/hyrly/database/migrations/2026_12_29_000006_tighten_runtime_role_catalog_grants.php) and updated `02-provision-runtime-role.sh`. `hyrly_app` now holds `SELECT` only on `roles` and zero privileges on `roles_id_seq` and `migrations_id_seq`. Verified rollback + re-apply on `hyrly_testing`.                                                                                                                                                                                                                                                 |
| **Silent test skip when `DB_RUNTIME_PASSWORD` absent**                            | Medium   | **FIXED**        | Created fail-closed Artisan gate [VerifyRuntimeDbSecurityCommand.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Console/Commands/VerifyRuntimeDbSecurityCommand.php) (`php artisan hyrly:verify-db-security`) that exits `1` if credentials are missing or if the connected role has elevated flags/ownership, and probes all 15 forbidden operations. Updated [Mission014SecurityHardeningTest.php](file:///home/lucien/Lucien/ArchLuci/hyrly/tests/Feature/Security/Mission014SecurityHardeningTest.php#L40-L42) to `$this->fail(...)` instead of `markTestSkipped()`. Added `make security-gate` in [Makefile](file:///home/lucien/Lucien/ArchLuci/hyrly/Makefile). |
| **Recovery-code consumption untested**                                            | Low      | **FIXED**        | Added real `/two-factor-challenge` test in [Mission016SecurityClosureTest.php](file:///home/lucien/Lucien/ArchLuci/hyrly/tests/Feature/Security/Mission016SecurityClosureTest.php) verifying login succeeds once, the used code is rotated out, and replay fails.                                                                                                                                                                                                                                                                                                                                                                                                          |
| **Concurrent 2FA `enable(force=1)` vs `confirm` race**                            | Low      | **FIXED**        | Wrapped `POST /user/two-factor-authentication` check and `$next($request)` in `DB::transaction()` with `User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail()` inside [PreventPrivilegedTwoFactorDisable.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/PreventPrivilegedTwoFactorDisable.php#L98-L124).                                                                                                                                                                                                                                                                                                                                  |
| **Passkey deletion lacked 15m privileged confirmation & throttle**                | Low      | **FIXED**        | Extended [PreventPrivilegedTwoFactorDisable.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/PreventPrivilegedTwoFactorDisable.php#L42-L81) to enforce the 15-minute `auth.password_confirmed_at` window on `user/passkeys*` (`POST`/`DELETE`) and rate-limit `DELETE` at `5/min` per user+IP. Verified in `Mission016SecurityClosureTest`. _(Note: `404` on non-existent passkey IDs short-circuits at `SubstituteBindings` prior to appended `web` middleware.)_                                                                                                                                                                                       |
| **Full signed WebAuthn browser assertion ceremony**                               | Info     | **NOT VERIFIED** | Requires an HTTPS origin and WebAuthn authenticator/virtual authenticator fixture; deferred to pre-production browser E2E testing to avoid fragile infrastructure.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| **Dual-cookie `SESSION_DRIVER=database` replay E2E**                              | Info     | **NOT VERIFIED** | Automated PHPUnit uses `SESSION_DRIVER=array`; DB row revocation, session ID regeneration, and `remember_token` rotation are verified against PostgreSQL `sessions`, while full dual-cookie browser replay remains a pre-production E2E check.                                                                                                                                                                                                                                                                                                                                                                                                                             |

---

## 2. Files Changed & Created

**Created:**

- [2026_12_29_000006_tighten_runtime_role_catalog_grants.php](file:///home/lucien/Lucien/ArchLuci/hyrly/database/migrations/2026_12_29_000006_tighten_runtime_role_catalog_grants.php)
- [VerifyRuntimeDbSecurityCommand.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Console/Commands/VerifyRuntimeDbSecurityCommand.php)
- [Mission016SecurityClosureTest.php](file:///home/lucien/Lucien/ArchLuci/hyrly/tests/Feature/Security/Mission016SecurityClosureTest.php)

**Modified:**

- [compose.yaml](file:///home/lucien/Lucien/ArchLuci/hyrly/compose.yaml), [.env.example](file:///home/lucien/Lucien/ArchLuci/hyrly/.env.example), [Makefile](file:///home/lucien/Lucien/ArchLuci/hyrly/Makefile), [02-provision-runtime-role.sh](file:///home/lucien/Lucien/ArchLuci/hyrly/docker/postgres/02-provision-runtime-role.sh)
- [PreventPrivilegedTwoFactorDisable.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/PreventPrivilegedTwoFactorDisable.php)
- [Mission014SecurityHardeningTest.php](file:///home/lucien/Lucien/ArchLuci/hyrly/tests/Feature/Security/Mission014SecurityHardeningTest.php)
- [README.md](file:///home/lucien/Lucien/ArchLuci/hyrly/README.md) (updated below)

**Local secret (outside repository, never committed):**

- `~/.config/hyrly` (`0700 lucien:lucien`)
- `~/.config/hyrly/db_migration_password` (`0600 lucien:lucien`)

---

## 3. Verification Results (Actual Runs — Zero Skips)

| Check                                                                                                  | Result                                                                                     |
| :----------------------------------------------------------------------------------------------------- | :----------------------------------------------------------------------------------------- |
| Secret isolation inside `hyrly-app-1` (`/run/secrets`, `~/.config/hyrly`, `mount`, `.env`, `printenv`) | **PASS** — zero exposure                                                                   |
| `docker compose exec app php artisan migrate:status`                                                   | **PASS (blocked as expected)** — `SQLSTATE[42501]: permission denied for table migrations` |
| `migrate` service with rotated Docker secret on `hyrly` and `hyrly_testing`                            | **PASS**                                                                                   |
| `php artisan hyrly:verify-db-security --database=hyrly` (real `hyrly_app`)                             | **PASS** — 15/15 forbidden probes `[BLOCKED]`                                              |
| `php artisan hyrly:verify-db-security --database=hyrly_testing` (real `hyrly_app`)                     | **PASS** — 15/15 forbidden probes `[BLOCKED]`                                              |
| `migrate:rollback --step=1 && migrate` (`000006` on `hyrly_testing`)                                   | **PASS**                                                                                   |
| `php artisan test` (PostgreSQL `18.7`, real `hyrly_app` role, **0 skipped**)                           | **PASS** — `90 passed (426 assertions)` in `6.59s`                                         |
| `./vendor/bin/pint --test`                                                                             | **PASS** — `90 files`                                                                      |
| `./vendor/bin/phpstan analyse` (Level 7)                                                               | **PASS** — `[OK] No errors`                                                                |
| `npm run types:check` (`tsc --noEmit`)                                                                 | **PASS** — `0 errors`                                                                      |
| `npm run check` (`vp check`)                                                                           | **PASS** — `82 files` formatted, `0 warnings/lint errors`                                  |
| `npm run build` (`vp build`)                                                                           | **PASS** — built in `1.34s`                                                                |
| Live HTTP: `/up`, `/login`, `/platform`                                                                | `/up → 200`, `/login → 200`, `/platform → 302 /login`                                      |

---

## 4. Remaining Limitations

- **Local host-user boundary:** On a single-developer Linux host, the `lucien` user owns both `~/.config/hyrly/db_migration_password` and the repo. In production CI/CD, migration secrets must live in a dedicated secret manager/namespace unreachable from runtime workloads.
- **Database superuser threat:** Least-privilege runtime grants and triggers do not protect against a malicious PostgreSQL `SUPERUSER` or host administrator.
- **Passkey `404` probing:** Non-existent passkey IDs on `DELETE /user/passkeys/{id}` short-circuit at `SubstituteBindings` before appended `web` middleware applies rate limiting (low risk; no data exposed).
- **Production HTTPS / headers (`LOW-04`):** Enable `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, HSTS, CSP, and `frame-ancestors` in production.
- **Browser E2E checks:** Signed WebAuthn assertion flow and dual-cookie `SESSION_DRIVER=database` replay remain pre-production E2E checks.
- **Cross-table `organization_memberships.role_id` scope FK:** Enforced at the application query layer rather than a cross-table PG trigger.
