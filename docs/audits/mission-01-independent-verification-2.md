# HYRLY — Mission 01.5 Independent Security Verification

**Date:** 2026-12-29  
**Mission Type:** Read-only post-remediation independent audit  
**Primary Report Reviewed:** [mission-01-remediation-2-report.md](mission-01-remediation-2-report.md)  
**Prior Audit Referenced:** [mission-01-independent-verification.md](mission-01-independent-verification.md)  
**Boundary Confirmation:** Read-only. No code, tests, migrations, configuration, or existing documentation were modified. Write probes ran strictly inside rolled-back transactions on `hyrly_testing`. No credentials printed. No commits or pushes performed.

---

## Executive Summary

The Mission 01.4 remediations substantially improved HYRLY's security posture: **runtime PostgreSQL privilege separation genuinely holds under live probing** (`SET ROLE`, `UPDATE`, `DELETE`, `TRUNCATE`, `DISABLE TRIGGER`, `DROP TRIGGER`, `CHANGE OWNER`, `CREATE TABLE`, `ALTER TABLE`, and `SELECT migrations` are all blocked as `hyrly_app`), and the **privileged 2FA `force=1` overwrite and `dashboard` enforcement gaps are closed**.

However, this independent audit identified **one concrete `FAIL` in local-dev credential isolation** (`.env` containing `DB_MIGRATION_PASSWORD` is bind-mounted into the `app` container filesystem) plus several **`PARTIAL` / `NOT VERIFIED` items** worth closing before production deployment.

---

## 1. PostgreSQL Privilege Architecture

### Live Database Evidence (`hyrly` and `hyrly_testing`, PostgreSQL `18.7`)

```text
  rolname  | rolsuper | rolinherit | rolcreaterole | rolcreatedb | rolcanlogin | rolreplication | rolbypassrls | rolconnlimit
-----------+----------+------------+---------------+-------------+-------------+----------------+--------------+--------------
 hyrly     | t        | t          | t             | t           | t           | t              | t            |           -1
 hyrly_app | f        | t          | f             | f           | t           | f              | f            |           -1

pg_auth_members (involving hyrly or hyrly_app): 0 rows (no direct or indirect memberships)
datacl (hyrly & hyrly_testing): {hyrly=CTc/hyrly, hyrly_app=c/hyrly}
public schema owner: pg_database_owner
public schema ACL: {pg_database_owner=UC/pg_database_owner, =U/pg_database_owner, hyrly_app=U/pg_database_owner}
```

**Effective table privileges of `hyrly_app` (`information_schema.table_privileges`):**

- `audit_logs`: **`INSERT, SELECT`** only.
- `migrations`: **none** (0 rows — confirmed `SQLSTATE[42501]: permission denied for table migrations`).
- All 13 other application tables (`users`, `organizations`, `roles`, `organization_memberships`, `support_access_sessions`, `sessions`, `password_reset_tokens`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `passkeys`): `DELETE, INSERT, SELECT, UPDATE` (no `TRUNCATE`, `REFERENCES`, `TRIGGER`).
- `PUBLIC`: zero table privileges in `public`; retains only default `USAGE` (`=U`) on schema `public` (no `CREATE`).
- Sequences: `hyrly_app` has `USAGE` (not `UPDATE`) on all 10 public sequences, including `migrations_id_seq`.
- Functions: `hyrly_prevent_audit_log_mutation()` is `SECURITY INVOKER` (`security_definer = f`) and only executes `RAISE EXCEPTION`.
- Triggers on `audit_logs`:
    - `audit_logs_immutable_trigger`: `BEFORE DELETE OR UPDATE ... FOR EACH ROW`
    - `audit_logs_no_truncate_trigger`: `BEFORE TRUNCATE ... FOR EACH STATEMENT`

**Live probes executed as `hyrly_app` on `hyrly_testing` (inside `BEGIN ... ROLLBACK`):**

| Probe                                       | Observed Result                                    | Status   |
| :------------------------------------------ | :------------------------------------------------- | :------- |
| `INSERT INTO audit_logs` + `SELECT`         | Succeeded (`id=34`, `probe_visible=1`)             | **PASS** |
| `SET ROLE hyrly`                            | `BLOCKED (permission denied to set role "hyrly")`  | **PASS** |
| `UPDATE audit_logs`                         | `BLOCKED (permission denied for table audit_logs)` | **PASS** |
| `DELETE FROM audit_logs`                    | `BLOCKED (permission denied for table audit_logs)` | **PASS** |
| `TRUNCATE audit_logs`                       | `BLOCKED (permission denied for table audit_logs)` | **PASS** |
| `ALTER TABLE audit_logs DISABLE TRIGGER`    | `BLOCKED (must be owner of table audit_logs)`      | **PASS** |
| `DROP TRIGGER audit_logs_immutable_trigger` | `BLOCKED (must be owner of relation audit_logs)`   | **PASS** |
| `ALTER TABLE audit_logs OWNER TO hyrly_app` | `BLOCKED (must be owner of table audit_logs)`      | **PASS** |
| `CREATE TABLE public.probe_illegal`         | `BLOCKED (permission denied for schema public)`    | **PASS** |
| `ALTER TABLE users ADD COLUMN ...`          | `BLOCKED (must be owner of table users)`           | **PASS** |
| `SELECT count(*) FROM migrations`           | `BLOCKED (permission denied for table migrations)` | **PASS** |

**Meaning of `role_count: 15`:**  
`role_count: 15` comes from `SELECT count(*) FROM roles` — the `15` canonical **HYRLY application RBAC roles** (`platform = 1`, `organization = 14`), **not** PostgreSQL database roles. There are only `2` custom PostgreSQL roles (`hyrly` and `hyrly_app`).

**Minor hardening notes (Low severity):**

- `hyrly_app` has `INSERT, UPDATE, DELETE` on `roles` (seeded catalog table) and `USAGE` on `migrations_id_seq` (harmless without `migrations` table access, cleaner to revoke).
- **Overall PostgreSQL Privilege Architecture:** **PASS** (with minor Low cleanup notes above).

---

## 2. Migration Credential Isolation

| Check                                                              | Status      | Evidence & Impact                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| :----------------------------------------------------------------- | :---------- | :-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `printenv` & `docker inspect hyrly-app-1` exclude `DB_MIGRATION_*` | **PASS**    | Only `DB_HOST`, `DB_PASSWORD`, `DB_PORT`, `DB_USERNAME` exist in the `app` container environment.                                                                                                                                                                                                                                                                                                                                                                                 |
| `app` container cannot execute migrations                          | **PASS**    | `docker compose exec app php artisan migrate:status` failed with `SQLSTATE[42501]: permission denied for table migrations`.                                                                                                                                                                                                                                                                                                                                                       |
| `DB_MIGRATION_PASSWORD` unavailable on filesystem inside `app`     | **FAIL**    | **Local Dev Severity: Medium (High if copied to production).** [compose.yaml](file:///home/lucien/Lucien/ArchLuci/hyrly/compose.yaml#L12-L13) bind-mounts `.:/var/www/html`, so `/var/www/html/.env` exists inside `hyrly-app-1` and contains both `DB_MIGRATION_USERNAME` and `DB_MIGRATION_PASSWORD`. Any local file-read/RCE inside `app` could read the privileged password from disk. (In production, secrets must be injected separately without mounting a shared `.env`.) |
| Provisioning script argv exposure                                  | **PARTIAL** | **Severity: Low.** [02-provision-runtime-role.sh](file:///home/lucien/Lucien/ArchLuci/hyrly/docker/postgres/02-provision-runtime-role.sh#L33-L35) passes `runtime_pass` via `psql -v runtime_pass="$RUNTIME_PASS"`, which briefly exposes the value in process arguments (`/proc/<pid>/cmdline`) during provisioning. Piping SQL with stdin avoids argv exposure.                                                                                                                 |

---

## 3. Complete Privileged 2FA Lifecycle

Inspected [PreventPrivilegedTwoFactorDisable.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/PreventPrivilegedTwoFactorDisable.php), [FortifyServiceProvider.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Providers/FortifyServiceProvider.php), and all 7 Fortify 2FA routes:

| Check                                                      | Status           | Evidence                                                                                                                                                                                                                                                                                                                                                                    |
| :--------------------------------------------------------- | :--------------- | :-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Initial enablement & confirmation                          | **PASS**         | `POST /user/two-factor-authentication` allowed when `hasEnabledTwoFactorAuthentication()` is `false`; `POST /user/confirmed-two-factor-authentication` requires fresh `password_confirmed_at` (`<= 900s`) for privileged users.                                                                                                                                             |
| Repeated enablement / `force=1` overwrite on confirmed 2FA | **PASS**         | Blocked for privileged accounts (any `POST` while confirmed) and non-privileged accounts (`force=1` while confirmed). Logs `security.two_factor_replace_blocked`.                                                                                                                                                                                                           |
| Disablement via `DELETE` and `_method=DELETE`              | **PASS**         | Blocked for privileged accounts (`security.two_factor_disable_blocked`); non-privileged accounts can still disable normally.                                                                                                                                                                                                                                                |
| Recovery-code regeneration                                 | **PASS**         | Protected by `password.confirm` + 15-minute privileged window in `PreventPrivilegedTwoFactorDisable`; logs `security.two_factor_recovery_codes_regenerated`.                                                                                                                                                                                                                |
| Recovery-code consumption                                  | **PARTIAL**      | Code inspection confirmed [TwoFactorAuthenticatedSessionController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/vendor/laravel/fortify/src/Http/Controllers/TwoFactorAuthenticatedSessionController.php#L61) calls `$user->replaceRecoveryCode($code)` (`TwoFactorAuthenticatable.php:61`), which rotates the consumed code. **Not** covered by a dedicated feature test. |
| Password confirmation expiry (privileged 15m window)       | **PASS**         | Verified in `Mission014SecurityHardeningTest`: `time() - 1200` redirects to `password.confirm` (web) and returns `423` (JSON).                                                                                                                                                                                                                                              |
| Concurrent `enable(force=1)` vs `confirm` race             | **NOT VERIFIED** | `PreventPrivilegedTwoFactorDisable` checks `hasEnabledTwoFactorAuthentication()` without row-level `lockForUpdate()`. Risk is confined to the brief pre-confirmation enrollment window; once confirmed, all overwrites are blocked.                                                                                                                                         |
| Unconfirmed 2FA secret replacement (before confirmation)   | **PARTIAL**      | When `two_factor_confirmed_at` is `NULL`, `POST force=1` is allowed for re-enrolling during setup — acceptable since 2FA is not yet active/confirmed and routes remain gated by `two-factor.enforced`.                                                                                                                                                                      |

---

## 4. Platform & Security-Critical Route Coverage

Full route dump verified via `php artisan route:list` / router inspection:

| Route                                                   | Middleware Stack                                            | `two-factor.enforced`?                                      | Status                                                                                                                                           |
| :------------------------------------------------------ | :---------------------------------------------------------- | :---------------------------------------------------------- | :----------------------------------------------------------------------------------------------------------------------------------------------- |
| `GET dashboard`                                         | `web, auth, verified, two-factor.enforced`                  | Yes                                                         | **PASS**                                                                                                                                         |
| `GET organizations/{organization}`                      | `web, auth, verified, two-factor.enforced, org.access`      | Yes                                                         | **PASS**                                                                                                                                         |
| `GET platform`                                          | `web, auth, verified, platform.access, two-factor.enforced` | Yes                                                         | **PASS**                                                                                                                                         |
| `POST platform/support-access`                          | `web, auth, verified, platform.access, two-factor.enforced` | Yes                                                         | **PASS**                                                                                                                                         |
| `DELETE platform/support-access/{supportAccessSession}` | `web, auth, verified, platform.access, two-factor.enforced` | Yes                                                         | **PASS**                                                                                                                                         |
| `GET settings/security`                                 | `web, auth, verified, RequirePassword`                      | Intentionally excluded (enrollment page)                    | **PASS**                                                                                                                                         |
| `GET/PATCH settings/profile`                            | `web, auth`                                                 | Intentionally excluded                                      | **PARTIAL** (note: `PATCH settings/profile` allows unverified email update, resetting `email_verified_at` to `null` and forcing re-verification) |
| `DELETE settings/profile`                               | `web, auth, verified`                                       | Excluded (`lockForUpdate()` guards sole superadmin)         | **PARTIAL** (a secondary `super_admin` without 2FA could still reach `DELETE settings/profile` — low impact)                                     |
| `PUT settings/password`                                 | `web, auth, verified, throttle:6,1`                         | Excluded (requires `current_password`)                      | **PASS**                                                                                                                                         |
| `GET settings/appearance`                               | `web, auth, verified`                                       | Excluded (theme prefs only)                                 | **PASS**                                                                                                                                         |
| `DELETE user/passkeys/{passkey}`                        | `web, auth:web, password.confirm`                           | Default 3h `password.confirm` (not 15m window, no throttle) | **PARTIAL** (Low — consider extending privileged 15m window & throttle to `user/passkeys*`)                                                      |

No platform, dashboard, organization, or support-access route bypasses `two-factor.enforced` or `EnsureUserIsActive`.

---

## 5. Session & Passkey Behaviour

| Check                                                     | Status           | Evidence & Remaining Risk                                                                                                                                                                                                                                                                                                                                                                                      |
| :-------------------------------------------------------- | :--------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Session ID regeneration on password change                | **PASS**         | [SecurityController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Settings/SecurityController.php#L66-L73) calls `$request->session()->regenerate()` prior to `revokeOtherSessions()`. Verified by `assertNotSame($oldSessionId, session()->getId())`.                                                                                                                                   |
| Revocation of other sessions & `remember_token` rotation  | **PASS**         | Verified in `Mission01RemediationTest` and `Mission014SecurityHardeningTest` (rows deleted from `sessions`, `remember_token` rotated).                                                                                                                                                                                                                                                                         |
| Password reset behaviour                                  | **PASS**         | Revokes all `sessions` rows, rotates `remember_token`, does not auto-login, logs `auth.password_reset`.                                                                                                                                                                                                                                                                                                        |
| Disabled-user passkey rejection & `last_used_at` rollback | **PARTIAL**      | Both `Passkeys::authorizeLoginUsing()` and `PasskeyVerified` listener (throwing inside `VerifyPasskey`'s `DB::transaction()`) are verified in [FortifyServiceProvider.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Providers/FortifyServiceProvider.php#L62-L72). Test dispatches `PasskeyVerified` directly inside a simulated transaction rather than executing a full signed WebAuthn HTTP assertion. |
| Dual-cookie `SESSION_DRIVER=database` replay risk         | **NOT VERIFIED** | [phpunit.xml](file:///home/lucien/Lucien/ArchLuci/hyrly/phpunit.xml#L31) sets `SESSION_DRIVER=array`. End-to-end replay using two real browser cookies against `SESSION_DRIVER=database` has not been executed yet.                                                                                                                                                                                            |

---

## 6. Support Access

| Check                                                      | Status      | Evidence                                                                                                                                                                      |
| :--------------------------------------------------------- | :---------- | :---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `GET`, `HEAD`, `OPTIONS` allowed under `read_only`         | **PASS**    | Verified in `Mission014SecurityHardeningTest`.                                                                                                                                |
| `POST`, `PUT`, `PATCH`, `DELETE` blocked under `read_only` | **PASS**    | All return `403` and log `support_access.write_denied`.                                                                                                                       |
| Method spoofing (`POST _method=PUT/PATCH/DELETE`) blocked  | **PASS**    | All return `403` and log `support_access.write_denied` (total `7` denied audit events asserted).                                                                              |
| Org scoping, expiration, revocation & confirmed 2FA        | **PASS**    | Enforced inside `User::activeSupportAccessFor()`, `EnsureOrganizationAccess`, and `OrganizationPolicy::view()`.                                                               |
| `read_write` mode still audited                            | **PARTIAL** | Allowed on mutating route; note that `read_write` currently has no additional confirmation step or shorter max duration beyond standard `super_admin` + `reason` + `15–240m`. |

---

## 7. Verification Suite Quality (87 Tests)

- **Genuinely uses PostgreSQL `18.7`:** **PASS** — [phpunit.xml](file:///home/lucien/Lucien/ArchLuci/hyrly/phpunit.xml#L26) uses `DB_CONNECTION=pgsql`, `DB_DATABASE=hyrly_testing`.
- **Genuinely uses restricted `hyrly_app` role where claimed:** **PASS** (when env vars supplied) — `Mission014SecurityHardeningTest::test_restricted_runtime_role_cannot_mutate_truncate_or_bypass_audit_logs` opens a separate `pgsql_runtime_probe` connection as `hyrly_app` and asserts `rolsuper=false`, `rolbypassrls=false`, table ownership mismatch, legitimate CRUD, and 7 blocked privileged statements. **Caveat:** If `DB_RUNTIME_PASSWORD` is omitted from the test invocation, this test silently calls `markTestSkipped()` instead of failing in CI.
- **Tests proving real security outcomes vs. narrower checks:**
    - Strong outcome checks: runtime role probes, 2FA `force=1` unchanged secret/recovery/timestamp assertions, stale `password_confirmed_at` assertions, `audit_logs` mutation/truncate blocks, `RESTRICT` FK block, all 7 PG `CHECK` constraints, `read_only` 7-denial count assertion.
    - Gaps remaining: (1) `PasskeyVerified` test simulates the transaction instead of full `VerifyPasskey` WebAuthn flow; (2) no recovery-code consumption feature test; (3) no dual-cookie `SESSION_DRIVER=database` replay E2E test; (4) `test_restricted_runtime_role_...` skips when `DB_RUNTIME_PASSWORD` is unset.

---

## Remaining Limitations & Recommended Next Cleanup (Not Implemented)

1. **Medium (local dev) / High (prod):** Split migration credentials out of the `.env` file bind-mounted into `app` (use separate `.env.migrate` or container-only secret injection).
2. **Low:** Pass `runtime_pass` via stdin (not `psql -v` argv) in `02-provision-runtime-role.sh`.
3. **Low:** Restrict `roles` to `SELECT` only for `hyrly_app` and revoke `USAGE` on `migrations_id_seq`.
4. **Low:** Extend privileged 15-minute `password.confirm` window & throttling to `DELETE user/passkeys/{passkey}` and consider `two-factor.enforced` on `DELETE settings/profile`.
5. **Low:** Fail CI (rather than skip) if `DB_RUNTIME_PASSWORD` is absent when running security tests, and add a recovery-code consumption test plus an E2E `SESSION_DRIVER=database` dual-cookie test.
