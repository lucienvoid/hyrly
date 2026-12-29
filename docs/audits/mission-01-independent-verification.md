# HYRLY — Mission 01.3 Post-Remediation Independent Verification

**Date:** 2026-12-29  
**Mode:** Read-only independent security verification  
**Scope:** Independent verification of Mission 01.2 remediation across Passkeys, Session Revocation, Audit Immutability, Support Access, Platform Owner Safeguards, PostgreSQL Integrity, and Remediation Test Quality  
**Constraint check:** Zero application code, migrations, configuration, tests, or existing documentation were modified. Zero commits or pushes were performed.

---

## Executive Summary

Most Mission 01.2 fixes hold up under direct runtime and PostgreSQL `18.7` probing. However, independent adversarial verification surfaced **two real `VULNERABLE` findings** and several `PARTIALLY VERIFIED` / `NOT VERIFIED` gaps that must be addressed before production:

1. **`VULNERABLE` (High) — `audit_logs` can be wiped via `TRUNCATE` and bypassed via `DISABLE TRIGGER` under the current DB role:** The PostgreSQL `hyrly` role is a **Superuser** and **table owner** of all 15 tables, and `audit_logs_immutable_trigger` only covers `BEFORE DELETE OR UPDATE` (not `TRUNCATE`). Both `TRUNCATE TABLE audit_logs` and `ALTER TABLE audit_logs DISABLE TRIGGER ...; UPDATE ...` succeeded in rolled-back probes on `hyrly_testing`.
2. **`VULNERABLE` (Medium–High) — `POST /user/two-factor-authentication` with `force=1` overwrites a privileged user's confirmed 2FA secret:** `PreventPrivilegedTwoFactorDisable` only blocks `DELETE /user/two-factor-authentication`. A live kernel probe with valid CSRF + confirmed password proved `POST /user/two-factor-authentication` (`force=1`) silently overwrites `two_factor_secret` and `two_factor_recovery_codes` while leaving `two_factor_confirmed_at` non-null.

---

## 1. Passkey Authentication

| Check                                                | Classification   | Evidence & Notes                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                             |
| :--------------------------------------------------- | :--------------- | :--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Installed Laravel Passkeys extension point inspected | **VERIFIED**     | [PasskeyLoginController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/vendor/laravel/passkeys/src/Http/Controllers/PasskeyLoginController.php#L58-L62) calls `Passkeys::allowsLogin($request, $passkey)` right before `$guard->login($passkey->user, $request->remember())`. [Passkeys.php](file:///home/lucien/Lucien/ArchLuci/hyrly/vendor/laravel/passkeys/src/Passkeys.php#L182-L189) invokes the registered `authorizeLoginUsing` closure.                                                                                                                             |
| Authorization callback registered at runtime         | **VERIFIED**     | Runtime reflection confirmed `Laravel\Passkeys\Passkeys::$authorizeLoginUsing` is a `Closure` defined at [FortifyServiceProvider.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Providers/FortifyServiceProvider.php#L62-L64) (`$user instanceof User && $user->is_active`).                                                                                                                                                                                                                                                                                             |
| Active & disabled users rejected via callback        | **VERIFIED**     | [Mission01RemediationTest.php](file:///home/lucien/Lucien/ArchLuci/hyrly/tests/Feature/Security/Mission01RemediationTest.php#L39-L53) passed confirming `allowsLogin()` returns `true` for active and `false` for disabled users.                                                                                                                                                                                                                                                                                                                                            |
| Full HTTP `POST /passkeys/login` WebAuthn ceremony   | **NOT VERIFIED** | The test invokes `Passkeys::allowsLogin()` directly rather than executing `POST /passkeys/login` with a verified WebAuthn assertion (requires HTTPS/real authenticator or signed WebAuthn test fixture). Note also `VerifyPasskey` ([VerifyPasskey.php](file:///home/lucien/Lucien/ArchLuci/hyrly/vendor/laravel/passkeys/src/Actions/VerifyPasskey.php#L44-L48)) updates `last_used_at` and dispatches `PasskeyVerified` _before_ `PasskeyLoginController` calls `allowsLogin()`, so a disabled user's `last_used_at` would still be updated on an attempted passkey login. |

---

## 2. Session Revocation

| Check                                                                   | Classification         | Evidence & Notes                                                                                                                                                                                                                                                                                                                                                                                                |
| :---------------------------------------------------------------------- | :--------------------- | :-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Middleware enforces `is_active` across authenticated routes             | **VERIFIED**           | Verified via route inspection: `dashboard`, `profile.edit`, `profile.destroy`, `security.edit`, `user-password.update`, `two-factor.disable`, `platform.*`, and `organizations.show` all run `web`, which appends [EnsureUserIsActive.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/EnsureUserIsActive.php).                                                                               |
| Account deactivation revokes all DB sessions & rotates `remember_token` | **VERIFIED**           | [SessionRevocationService.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Services/Security/SessionRevocationService.php#L17-L54) + `User::saved` hook ([User.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/User.php#L48-L54)). Confirmed in `Mission01RemediationTest` (2 pre-inserted `sessions` rows deleted, `remember_token` rotated, `user.deactivated` audited).                          |
| Password change revokes other DB sessions & rotates `remember_token`    | **VERIFIED**           | [SecurityController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Settings/SecurityController.php#L56-L78) calls `revokeOtherSessions()` and logs `auth.password_changed`.                                                                                                                                                                                                                |
| Password change regenerates current session ID                          | **PARTIALLY VERIFIED** | Current session is intentionally preserved, **but `$request->session()->regenerate()` is not called** in `SecurityController::update()`. Best practice is to regenerate the current session ID on password change while keeping the user authenticated.                                                                                                                                                         |
| Password reset revokes all DB sessions & does not auto-login            | **VERIFIED**           | [ResetUserPassword.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Actions/Fortify/ResetUserPassword.php#L21-L39) deletes all `sessions` rows and logs `auth.password_reset`; Fortify's [CompletePasswordReset.php](file:///home/lucien/Lucien/ArchLuci/hyrly/vendor/laravel/fortify/src/Actions/CompletePasswordReset.php#L18-L25) cycles `remember_token` and redirects to `login` without authenticating. |
| End-to-end replay of two real cookie-backed `database` sessions         | **NOT VERIFIED**       | [phpunit.xml](file:///home/lucien/Lucien/ArchLuci/hyrly/phpunit.xml#L31) sets `SESSION_DRIVER=array`. Tests prove DB rows in `sessions` are deleted and `remember_token` is rotated, **not** an end-to-end HTTP cookie replay against `SESSION_DRIVER=database` with a second browser cookie jar.                                                                                                               |

---

## 3. Audit Immutability

Direct PostgreSQL `18.7` inspection & rolled-back probes on `hyrly_testing`:

```text
Role: hyrly | Attributes: Superuser, Create role, Create DB, Replication, Bypass RLS
Owner of all 15 public tables (including audit_logs): hyrly
Trigger: CREATE TRIGGER audit_logs_immutable_trigger
         BEFORE DELETE OR UPDATE ON public.audit_logs
         FOR EACH ROW EXECUTE FUNCTION hyrly_prevent_audit_log_mutation()

Probe results (BEGIN ... ROLLBACK on hyrly_testing):
- UPDATE audit_logs          => BLOCKED: HYRLY audit_logs are immutable and cannot be modified or deleted.
- DELETE FROM audit_logs     => BLOCKED: HYRLY audit_logs are immutable and cannot be modified or deleted.
- TRUNCATE TABLE audit_logs  => SUCCEEDED (VULNERABLE)
- ALTER TABLE ... DISABLE TRIGGER + UPDATE => SUCCEEDED (VULNERABLE)
```

| Check                                                       | Classification | Evidence & Notes                                                                                                                                                                                                                                                                                                 |
| :---------------------------------------------------------- | :------------- | :--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Ordinary `UPDATE` and `DELETE` blocked (Eloquent + PG)      | **VERIFIED**   | Blocked by [AuditLog.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/AuditLog.php#L41-L50) (`\LogicException`) and `audit_logs_immutable_trigger` (`P0001`).                                                                                                                                           |
| `TRUNCATE` blocked                                          | **VULNERABLE** | Trigger fires `BEFORE DELETE OR UPDATE` only — `BEFORE TRUNCATE` statement trigger is missing. Probe confirmed `TRUNCATE TABLE audit_logs` succeeded.                                                                                                                                                            |
| DB role cannot disable/bypass trigger                       | **VULNERABLE** | Application DB role `hyrly` is a PostgreSQL `Superuser` and owns `audit_logs`. Probe confirmed `DISABLE TRIGGER` + `UPDATE` succeeded. Production **must** separate schema-owner/migration role from least-privilege runtime role (`SELECT`/`INSERT` only on `audit_logs`, no `UPDATE`/`DELETE`/`TRUNCATE`/DDL). |
| Organization hard delete preserves audit & support evidence | **VERIFIED**   | `support_access_sessions_organization_id_foreign` is `ON DELETE RESTRICT`; `audit_logs` has no `ON DELETE SET NULL` rewrite FKs, preserving immutable historical integer IDs.                                                                                                                                    |
| User deletion preserves immutable audit rows                | **VERIFIED**   | Verified via `ProfileUpdateTest::test_user_can_delete_their_account` (deletes user row cleanly after `Auth::logout()` while `user.deleted` row stays intact in `audit_logs`).                                                                                                                                    |

---

## 4. Support Access

| Check                                                                   | Classification         | Evidence & Notes                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| :---------------------------------------------------------------------- | :--------------------- | :--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `read_only` blocks all mutating methods (`POST`/`PUT`/`PATCH`/`DELETE`) | **PARTIALLY VERIFIED** | Code in [EnsureOrganizationAccess.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/EnsureOrganizationAccess.php#L42-L59) correctly allows only `['GET', 'HEAD', 'OPTIONS']`, aborting `403` and logging `support_access.write_denied` for all other methods. However, only `POST` has an automated test; `PUT`/`PATCH`/`DELETE` and safe `HEAD`/`OPTIONS` are not explicitly tested, and no real mutating org routes exist yet.    |
| Organization scope, expiration, revocation & confirmed 2FA              | **VERIFIED**           | [User.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/User.php#L183-L199) checks `hasPlatformAccess()`, `hasEnabledTwoFactorAuthentication()`, `SupportAccessSession::scopeActive()` (`ended_at IS NULL AND expires_at > now()`), `actor_user_id`, and `organization_id`. Enforced by both `EnsureOrganizationAccess` and [OrganizationPolicy.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Policies/OrganizationPolicy.php#L16-L28). |
| Cannot grant permanent org membership or `manage` rights                | **VERIFIED**           | Support access never writes to `organization_memberships`. `OrganizationPolicy::manage()` and `manageMembers()` check `hasOrganizationRole()` exclusively (support sessions do not satisfy them).                                                                                                                                                                                                                                                    |
| Support session revocation authorization                                | **VERIFIED**           | `platform.support-access.destroy` requires `platform.initiate-support-access` (`super_admin` + `is_active`). `platform_admin` and org owners are blocked (`403`). Note: any active `super_admin` can revoke another `super_admin`'s session (audited via `initiated_by_user_id` and `is_self_revocation`).                                                                                                                                           |

---

## 5. Platform Owner Safeguards

| Check                                                                    | Classification         | Evidence & Notes                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| :----------------------------------------------------------------------- | :--------------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Sole active Super Admin cannot delete own account                        | **VERIFIED**           | [ProfileController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Settings/ProfileController.php#L59-L73) locks active `super_admin` rows with `lockForUpdate()->get(['id'])` inside `DB::transaction` and rejects deletion when count `<= 1`. Verified by `Mission01RemediationTest`.                                                                                                                                                                      |
| Privileged user cannot disable 2FA (`DELETE` or `_method=DELETE`)        | **VERIFIED**           | Live kernel probe with valid CSRF token confirmed `POST /user/two-factor-authentication` with `_method=DELETE` returned `302 -> /settings/security` with `2fa_still_enabled=YES`.                                                                                                                                                                                                                                                                                                |
| Privileged user cannot overwrite confirmed 2FA secret via `POST force=1` | **VULNERABLE**         | [PreventPrivilegedTwoFactorDisable.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/PreventPrivilegedTwoFactorDisable.php#L19-L21) only checks `isMethod('delete')`. Live HTTP kernel probe with valid CSRF + confirmed password proved `POST /user/two-factor-authentication` with `force=1` **overwrote `two_factor_secret` and recovery codes** (`secret_overwritten=YES`) while leaving `two_factor_confirmed_at` non-null (`confirmed_at_still_set=YES`). |
| `dashboard` lacks `two-factor.enforced` middleware                       | **PARTIALLY VERIFIED** | Route inspection confirmed `platform.*` routes enforce `two-factor.enforced`, while `dashboard` only has `web, auth, verified`. Unenrolled privileged users cannot access `/platform` or support access, but can still view `/dashboard` and `/settings/profile`.                                                                                                                                                                                                                |
| Inactive platform users blocked from privileged routes                   | **VERIFIED**           | `EnsureUserIsActive`, `EnsurePlatformAccess`, `AppServiceProvider` gates, and `User::isPlatformSuperAdmin()` / `isPlatformAdmin()` all require `is_active === true`.                                                                                                                                                                                                                                                                                                             |

---

## 6. Database Integrity & Dev Database Safety

| Check                                                           | Classification               | Evidence & Notes                                                                                                                                                                                                                                                                                                                                                                                |
| :-------------------------------------------------------------- | :--------------------------- | :---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| All 7 PostgreSQL `CHECK` constraints present & enforced         | **VERIFIED**                 | All 7 confirmed in `information_schema.check_constraints` and tested against PostgreSQL `18.7`: `users_platform_role_check`, `organizations_status_check`, `roles_scope_check` (via PHPUnit), and `org_memberships_status_check`, `support_access_mode_check`, `support_access_expiry_check`, `support_access_reason_length_check` (via rolled-back PG probe — all 4 raised `check_violation`). |
| Foreign-key behavior verified                                   | **VERIFIED**                 | Inspected via `pg_constraint`: `support_access_sessions.organization_id` (`RESTRICT`), `support_access_sessions.actor_user_id` (`RESTRICT`), `support_access_sessions.ended_by_user_id` (`SET NULL`), `organization_memberships.role_id` (`RESTRICT`), `organization_memberships.{organization_id,user_id}` (`CASCADE`), `passkeys.user_id` (`CASCADE`). `audit_logs` has zero rewriting FKs.   |
| Rollback safety                                                 | **PARTIALLY VERIFIED**       | Rollback and re-migration succeeded on `hyrly_testing`. Note: `down()` restores `ON DELETE SET NULL` FKs on `audit_logs` and `users_email_unique` / `users_username_unique`, which would fail if production already contained deleted referenced IDs or mixed-case duplicates.                                                                                                                  |
| Development database (`hyrly`) not destructively reset          | **VERIFIED**                 | `migrations` table in `hyrly` shows `batch = 1` for the 8 original migrations and `batch = 2` for `2026_12_29_000004_harden_security_integrity_constraints`. `roles` retains all `15` seeded rows.                                                                                                                                                                                              |
| Cross-table `organization_memberships.role_id` scope constraint | **NOT VERIFIED** (known gap) | PostgreSQL does not block inserting a `roles.scope = 'platform'` row into `organization_memberships` via raw SQL. Application queries (`belongsToOrganization`, `hasOrganizationRole`) filter `scope = 'organization'`.                                                                                                                                                                         |

---

## 7. Remediation Test Quality Assessment

Reviewed all 17 tests in [Mission01RemediationTest.php](file:///home/lucien/Lucien/ArchLuci/hyrly/tests/Feature/Security/Mission01RemediationTest.php):

**Strong outcome-verifying tests (good):**

- `test_deactivation_revokes_all_database_sessions_and_rotates_remember_token` (verifies DB row count `0`, token changed, audit log written)
- `test_password_reset_revokes_all_sessions_and_does_not_auto_login` (verifies `assertGuest`, DB row count `0`, token rotated, `platform_role` null, audit log written)
- `test_mass_assignment_cannot_set_platform_role_or_is_active` (verifies persisted DB state)
- `test_sole_active_platform_super_admin_cannot_delete_own_account` (verifies row still exists)
- `test_privileged_user_cannot_disable_mandatory_two_factor_authentication` (verifies `hasEnabledTwoFactorAuthentication()` remains `true`)
- `test_platform_admin_cannot_initiate_or_revoke_support_access` (verifies `isActive()` remains `true`)
- `test_unconfirmed_2fa_blocks_support_access_even_via_policy_directly` (verifies helper, `Gate`, and HTTP route)
- `test_audit_logs_are_immutable_in_eloquent_and_postgresql` (verifies value unchanged after 4 blocked mutations)
- `test_hard_deleting_organization_with_support_sessions_is_restricted` (verifies row still exists)

**Tests that could be stronger / remaining untested attack paths:**

1. `test_passkey_authorization_allows_active_users_and_blocks_disabled_users` tests `Passkeys::allowsLogin()` directly, not the full `POST /passkeys/login` HTTP flow (and does not check `last_used_at`).
2. `test_password_change_revokes_other_database_sessions_and_keeps_current_session` runs under `SESSION_DRIVER=array`, so it does not prove two live cookie-backed `database` sessions behave identically or verify session ID regeneration.
3. `test_deactivated_user_holding_existing_session_is_evicted_from_protected_routes` uses `actingAs()` rather than replaying a pre-existing session cookie.
4. `test_read_only_support_access_blocks_mutating_requests_and_logs_denial` tests `POST` only (not `PUT`, `PATCH`, `DELETE`, `HEAD`, `OPTIONS`, or cross-admin session reuse).
5. `test_postgresql_check_constraints_reject_invalid_domain_values` covers 3 of 7 CHECK constraints (the other 4 were independently verified in this mission via PG rollback probe).
6. Missing tests: `POST /user/two-factor-authentication` with `force=1`, `TRUNCATE TABLE audit_logs`, `DISABLE TRIGGER` under runtime role, `read_write` support session behavior, `HEAD`/`PUT`/`PATCH`/`DELETE` under `read_only`, and concurrent sole-superadmin deletion.
7. `PreventPrivilegedTwoFactorDisable` path matching is case-sensitive (`USER/TWO-FACTOR-AUTHENTICATION` returns `false` for `Request::is()`, though Laravel's Linux router matches case-sensitively as well — low practical risk, worth noting).

---

## 8. Recommended Follow-Up Actions (Not Implemented — Awaiting Approval)

1. **Block `POST /user/two-factor-authentication` with `force=true`** for privileged platform accounts when confirmed 2FA is already enabled (or reset `two_factor_confirmed_at` and require explicit recovery flow).
2. **Add `BEFORE TRUNCATE` statement trigger** on `audit_logs` and **provision a dedicated least-privilege PostgreSQL runtime role** (no `SUPERUSER`, not table owner, `SELECT`/`INSERT` only on `audit_logs`).
3. **Call `$request->session()->regenerate()`** in `SecurityController::update()` after password change (while keeping the user logged in).
4. **Optionally enforce `two-factor.enforced` on `/dashboard`** if policy requires privileged accounts to enroll in 2FA before leaving `/settings/security`.
5. **Expand test suite** for `POST force=1`, `TRUNCATE`, `PUT`/`PATCH`/`DELETE` read-only support access, end-to-end `database` session cookie replay, and remaining CHECK constraints.
