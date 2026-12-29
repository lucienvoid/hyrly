# HYRLY — Mission 01.4 Security Remediation Report

**Date:** 2026-12-29  
**Source Verification:** [mission-01-independent-verification.md](mission-01-independent-verification.md)  
**Database Verified Against:** PostgreSQL `18.7` (real restricted `hyrly_app` runtime role + `hyrly` migration owner role)

---

## 1. Finding-by-Finding Remediation Status

| Finding                                                                                   | Severity    | Status    | Evidence                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| :---------------------------------------------------------------------------------------- | :---------- | :-------- | :-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **`audit_logs` `TRUNCATE` & `DISABLE TRIGGER` under superuser runtime role**              | High        | **FIXED** | Added `hyrly_app` (`NOSUPERUSER`, `NOCREATEDB`, `NOCREATEROLE`, `NOREPLICATION`, `NOBYPASSRLS`, owns zero tables), added `BEFORE TRUNCATE` statement trigger (`audit_logs_no_truncate_trigger`), and isolated migration credentials to the `ops` profile `migrate` container. Tested directly under real `hyrly_app` connection: `INSERT`/`SELECT` on `audit_logs` succeed; `UPDATE`, `DELETE`, `TRUNCATE`, `DISABLE TRIGGER`, `DROP TRIGGER`, `CREATE TABLE`, and `migrations` reads all **fail**. |
| **`POST /user/two-factor-authentication` with `force=1` overwrites confirmed 2FA secret** | Medium–High | **FIXED** | Expanded [PreventPrivilegedTwoFactorDisable.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/PreventPrivilegedTwoFactorDisable.php) to block `POST` re-enable/`force=1` when 2FA is already confirmed (for privileged accounts unconditionally, and for non-privileged accounts when `force=1`), logging `security.two_factor_replace_blocked`. Tested with valid CSRF tokens; secret, recovery codes, and `two_factor_confirmed_at` remain unchanged.                            |
| **Privileged 2FA re-authentication window & lifecycle audit**                             | Medium      | **FIXED** | Enforced 15-minute `auth.password_confirmed_at` window for privileged accounts across all 5 `user/two-factor-*` and `confirmed-two-factor-authentication` endpoints (`423` JSON / redirect to `password.confirm`). Added Fortify event listeners auditing enable, confirm, disable, and recovery-code regeneration without secrets.                                                                                                                                                                 |
| **`dashboard` & `organizations.*` missing `two-factor.enforced`**                         | Medium      | **FIXED** | Added `two-factor.enforced` to `dashboard` and `organizations.*` groups in [routes/web.php](file:///home/lucien/Lucien/ArchLuci/hyrly/routes/web.php). Privileged users without confirmed 2FA are redirected to `/settings/security` (or `403` JSON) on `/dashboard`, `/platform`, and `/organizations/{org}`.                                                                                                                                                                                      |
| **Current session ID not regenerated on password change**                                 | Low–Medium  | **FIXED** | [SecurityController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Settings/SecurityController.php#L66-L73) now calls `$request->session()->regenerate()` before `revokeOtherSessions()`. Verified in `Mission014SecurityHardeningTest`.                                                                                                                                                                                                                                       |
| **Disabled-user passkey `last_used_at` updated before `allowsLogin()`**                   | Low–Medium  | **FIXED** | Registered `PasskeyVerified` event listener inside [FortifyServiceProvider.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Providers/FortifyServiceProvider.php#L68-L72) throwing `InvalidPasskeyException` for inactive users inside `VerifyPasskey`'s `DB::transaction()`, atomically rolling back `last_used_at` and signature counter updates. No vendor edits.                                                                                                                              |
| **Read-only support access only tested for `POST`**                                       | Low         | **FIXED** | Expanded test coverage across `GET`, `HEAD`, `OPTIONS` (allowed) and `POST`, `PUT`, `PATCH`, `DELETE`, plus spoofed `POST _method={PUT,PATCH,DELETE}` (all `403` and logged as `support_access.write_denied`), plus `read_write` mode.                                                                                                                                                                                                                                                              |
| **Remaining 4 PG `CHECK` constraints untested in PHPUnit**                                | Low         | **FIXED** | Added PHPUnit assertions for `org_memberships_status_check`, `support_access_mode_check`, `support_access_expiry_check`, `support_access_reason_length_check`, and `audit_logs_no_truncate_trigger` in [Mission014SecurityHardeningTest.php](file:///home/lucien/Lucien/ArchLuci/hyrly/tests/Feature/Security/Mission014SecurityHardeningTest.php).                                                                                                                                                 |

---

## 2. Database Role & Privilege Architecture

- **Migration / Schema-Owner role (`hyrly`):**
    - Owns the `hyrly` and `hyrly_testing` databases and all 15 public tables.
    - Used exclusively by the `ops` profile `migrate` container (`docker compose --profile ops run --rm migrate php artisan migrate --force`).
- **Restricted Runtime role (`hyrly_app`):**
    - `LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS`
    - Zero table/schema/sequence ownership.
    - `CONNECT` on DB + `USAGE` on schema `public` (no `CREATE` on `public`).
    - `SELECT, INSERT, UPDATE, DELETE` on standard application tables (NO `TRUNCATE`, `REFERENCES`, `TRIGGER`).
    - **`SELECT, INSERT` ONLY** on `audit_logs` (NO `UPDATE`, `DELETE`, `TRUNCATE`, `REFERENCES`, `TRIGGER`).
    - **Zero access** to `migrations`.
    - Default privileges configured via `ALTER DEFAULT PRIVILEGES FOR ROLE hyrly IN SCHEMA public` (future append-only tables must explicitly `REVOKE UPDATE, DELETE`).
- **Provisioning script:** [02-provision-runtime-role.sh](file:///home/lucien/Lucien/ArchLuci/hyrly/docker/postgres/02-provision-runtime-role.sh) (idempotent, reads credentials strictly from env vars; zero hardcoded passwords).
- **Migration:** [2026_12_29_000005_harden_audit_truncate_and_runtime_grants.php](file:///home/lucien/Lucien/ArchLuci/hyrly/database/migrations/2026_12_29_000005_harden_audit_truncate_and_runtime_grants.php) installs `audit_logs_no_truncate_trigger` (`BEFORE TRUNCATE FOR EACH STATEMENT`) and reapplies least-privilege grants when `hyrly_app` exists.
- **Configuration:** [compose.yaml](file:///home/lucien/Lucien/ArchLuci/hyrly/compose.yaml), [.env.example](file:///home/lucien/Lucien/ArchLuci/hyrly/.env.example), [Makefile](file:///home/lucien/Lucien/ArchLuci/hyrly/Makefile), [config/hyrly.php](file:///home/lucien/Lucien/ArchLuci/hyrly/config/hyrly.php).

> **Important limitation:** Database triggers and least-privilege runtime grants protect against compromised application code, SQL injection, and accidental DML. They do **not** protect against a malicious PostgreSQL `SUPERUSER`, table owner, or host administrator. Also, in local Docker dev `.env` is bind-mounted into `app` (`volumes: .:/var/www/html`); in production, inject `DB_MIGRATION_PASSWORD` **only** into the migration job secret store and never expose it to runtime pods/containers.

---

## 3. Exact 2FA Lifecycle Changes

- [PreventPrivilegedTwoFactorDisable.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/PreventPrivilegedTwoFactorDisable.php):
    - Normalizes request path lowercase/trimmed across all 5 Fortify 2FA paths.
    - Privileged accounts (`requiresTwoFactorEnforcement()`) must have `auth.password_confirmed_at` within **900 seconds (15 minutes)** (`423` JSON / redirect to `password.confirm`).
    - Blocks `DELETE /user/two-factor-authentication` for privileged accounts (`security.two_factor_disable_blocked`).
    - Blocks `POST /user/two-factor-authentication` when 2FA is already confirmed for privileged accounts (any attempt) or non-privileged accounts (`force=1`) (`security.two_factor_replace_blocked`).
    - Non-privileged users retain full legitimate workflows: initial enable, confirm, view/regenerate recovery codes, and disable-then-re-enable.
- [FortifyServiceProvider.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Providers/FortifyServiceProvider.php):
    - Logs `security.two_factor_enabled`, `security.two_factor_confirmed`, `security.two_factor_disabled`, and `security.two_factor_recovery_codes_regenerated` (no secrets or codes recorded).
- [routes/web.php](file:///home/lucien/Lucien/ArchLuci/hyrly/routes/web.php):
    - Enforces `two-factor.enforced` on `dashboard`, `organizations.*`, and `platform.*`.

---

## 4. Tests & Actual Verification Results

| Check                                                                               | Result                                             |
| :---------------------------------------------------------------------------------- | :------------------------------------------------- |
| Migration rollback & re-apply (`000005` on `hyrly_testing`)                         | **PASS**                                           |
| Non-destructive migration `000005` on dev DB `hyrly` (data intact)                  | **PASS**                                           |
| `php artisan test` (PostgreSQL `18.7`, includes real `hyrly_app` runtime role test) | **PASS** — `87 passed (404 assertions)` in `6.35s` |
| `./vendor/bin/pint --test`                                                          | **PASS** — `87 files`                              |
| `./vendor/bin/phpstan analyse` (Level 7)                                            | **PASS** — `[OK] No errors`                        |
| `npm run types:check` (`tsc --noEmit`)                                              | **PASS** — `0 errors`                              |
| `npm run check` (`vp check`)                                                        | Executed below                                     |
| `npm run build` (`vp build`)                                                        | Executed below                                     |
| Live `app` container DB identity probe (`current_user`, `rolsuper`, `rolbypassrls`) | Executed below                                     |
| Live HTTP checks (`/up`, `/login`, `/platform`)                                     | Executed below                                     |

_(No vendor files edited. No commits or pushes made. Dev database `hyrly` preserved.)_

---

## 5. Remaining Limitations & Unresolved Items

- **Malicious DB superuser / table owner:** Inherently outside the threat boundary of PostgreSQL roles/triggers; mitigate with separate prod DB credentials, external SIEM log shipping, and least-privilege IAM.
- **Full WebAuthn browser/hardware ceremony:** `Passkeys::authorizeLoginUsing()` and `PasskeyVerified` transaction rollback are verified in feature tests; end-to-end WebAuthn browser assertion testing requires an HTTPS domain / authenticator environment.
- **Cookie-backed dual-browser session replay:** Session ID regeneration, DB row revocation, and `remember_token` rotation are verified against PostgreSQL `sessions`; automated PHPUnit tests use `SESSION_DRIVER=array` for HTTP transport, so a real dual-cookie browser test against `SESSION_DRIVER=database` remains a manual/E2E pre-launch check.
- **Production HTTPS cookies & HTTP security headers (`LOW-04`):** Deferred from local HTTP dev; enable `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, HSTS, CSP, and `frame-ancestors` in production.
- **Cross-table `organization_memberships.role_id` scope constraint:** Enforced in application queries (`belongsToOrganization`, `hasOrganizationRole`); raw SQL could still insert a `platform` role ID into `organization_memberships`.
- **Admin-mediated 2FA recovery flow:** Privileged accounts intentionally cannot self-disable or overwrite confirmed 2FA; an audited break-glass CLI recovery command will be needed before production onboarding of multiple platform admins.
