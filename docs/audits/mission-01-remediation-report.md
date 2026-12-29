# HYRLY — Mission 01.2 Security Remediation Report

**Date:** 2026-12-29  
**Reference Audit:** [mission-01-security-audit.md](mission-01-security-audit.md)  
**Database Verified Against:** PostgreSQL `18.7` (`hyrly_testing` fresh migrate + rollback verified; non-destructive migrate/sync on `hyrly`)

---

## 1. Status of Every Original Finding

| ID            | Original Finding                                                                           | Severity | Final Status        | Summary                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| :------------ | :----------------------------------------------------------------------------------------- | :------- | :------------------ | :---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **HIGH-01**   | Passkey login bypasses `is_active = false`                                                 | High     | **FIXED**           | Registered `Passkeys::authorizeLoginUsing()` in `FortifyServiceProvider::boot()` rejecting non-active users. Verified via `Passkeys::allowsLogin()` tests for both active and disabled users.                                                                                                                                                                                                                                                                                                               |
| **HIGH-02**   | Existing sessions survive deactivation & password change/reset                             | High     | **FIXED**           | Added `EnsureUserIsActive` to `web` middleware stack (`403` JSON for API, logout + redirect for browsers), created `SessionRevocationService`, hooked `User::saved` on deactivation, revoked other sessions on password change, revoked all sessions on password reset, and rotated `remember_token`.                                                                                                                                                                                                       |
| **HIGH-03**   | `ON DELETE CASCADE` on `support_access_sessions` & convention-only `AuditLog` immutability | High     | **FIXED**           | Changed `support_access_sessions.organization_id` to `ON DELETE RESTRICT`, removed `ON DELETE SET NULL` rewrites from `audit_logs` (preserving historical IDs + adding indexes), added Eloquent `updating`/`deleting` `\LogicException` guards, and installed PostgreSQL `audit_logs_immutable_trigger` (`BEFORE UPDATE OR DELETE`).                                                                                                                                                                        |
| **MEDIUM-01** | Suspended/archived orgs accessible & soft-deleted org ID passes validation                 | Medium   | **FIXED**           | Regular member access and `OrganizationPolicy::{view,manage,manageMembers}` require `OrganizationStatus::Active`. `SupportAccessController::store()` uses `Rule::exists('organizations', 'id')->whereNull('deleted_at')`. Super admins with explicit support sessions may still inspect suspended orgs for recovery.                                                                                                                                                                                        |
| **MEDIUM-02** | `OrganizationPolicy::view()` skips confirmed 2FA on support branch                         | Medium   | **FIXED**           | Moved confirmed-2FA requirement into `User::activeSupportAccessFor()` so both middleware and policy enforce the same invariant.                                                                                                                                                                                                                                                                                                                                                                             |
| **MEDIUM-03** | Sole `super_admin` self-deletion & self-service 2FA disablement                            | Medium   | **FIXED**           | `ProfileController::destroy()` uses `lockForUpdate()` inside `DB::transaction` to block deleting the sole active `super_admin` (and logs out before `delete()` so `SessionGuard::cycleRememberToken()` cannot re-insert the row). Added `PreventPrivilegedTwoFactorDisable` blocking `DELETE /user/two-factor-authentication` for privileged platform accounts.                                                                                                                                             |
| **MEDIUM-04** | Weak default password policy for non-owner accounts                                        | Medium   | **FIXED**           | Configured `Password::defaults()` in `AppServiceProvider` (`min(12)->mixedCase()->numbers()->symbols()`, plus `uncompromised()` in production).                                                                                                                                                                                                                                                                                                                                                             |
| **MEDIUM-05** | `is_active` in `User::$fillable` & omitted from `isPlatformSuperAdmin()`                   | Medium   | **FIXED**           | Removed `is_active` from `#[Fillable]`; added `&& $this->is_active` to `User::isPlatformSuperAdmin()` and `User::isPlatformAdmin()`.                                                                                                                                                                                                                                                                                                                                                                        |
| **MEDIUM-06** | Missing DB `CHECK` constraints & `role.scope` filter in `belongsToOrganization()`          | Medium   | **FIXED**           | Added PostgreSQL `CHECK` constraints for `platform_role`, `organizations.status`, `roles.scope`, `organization_memberships.status`, `support_access_sessions.mode`, `expires_at > started_at`, and `length(btrim(reason)) >= 10`. Filtered `roles.scope = 'organization'` in `User::belongsToOrganization()`. _(Note: cross-table constraint prohibiting a platform-scoped `role_id` inside `organization_memberships` is enforced at query layer rather than a cross-table PG trigger; documented below.)_ |
| **LOW-01**    | Redundant case-sensitive unique constraints on `users`                                     | Low      | **FIXED**           | Dropped `users_email_unique` and `users_username_unique` on PostgreSQL while retaining `users_email_lower_unique` and `users_username_lower_unique`.                                                                                                                                                                                                                                                                                                                                                        |
| **LOW-02**    | No extra production confirmation in `ProvisionPlatformOwnerCommand`                        | Low      | **FIXED**           | Added interactive confirmation prompt when `app()->isProduction() && $this->input->isInteractive()`.                                                                                                                                                                                                                                                                                                                                                                                                        |
| **LOW-03**    | Support access lacks read-only vs. write mode                                              | Low      | **FIXED**           | Added `support_access_sessions.mode` (default `read_only`). `EnsureOrganizationAccess` blocks non-safe HTTP methods (`POST`/`PUT`/`PATCH`/`DELETE`) for `read_only` sessions and logs `support_access.write_denied`.                                                                                                                                                                                                                                                                                        |
| **LOW-04**    | Production HTTPS cookie/session & security headers                                         | Low      | **DEFERRED**        | Local dev runs over HTTP (`localhost:8000`). Production checklist must enable `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, HSTS, CSP, and `frame-ancestors`.                                                                                                                                                                                                                                                                                                                                       |
| **LOW-05**    | Revocation actor tracking & disabled-user password reset policy                            | Low      | **PARTIALLY FIXED** | `support_access.revoked` now audits `initiated_by_user_id` and `is_self_revocation`. Disabled-user password resets revoke all sessions without auto-login or enumeration; rejecting reset emails for disabled accounts remains an intentional UX decision to avoid user enumeration.                                                                                                                                                                                                                        |

---

## 2. Files Changed & Created

**Created:**

- [SessionRevocationService.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Services/Security/SessionRevocationService.php) — Centralized session revocation, remember-token rotation, and audited deactivation.
- [EnsureUserIsActive.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/EnsureUserIsActive.php) — Evicts deactivated accounts from all authenticated web/API routes.
- [PreventPrivilegedTwoFactorDisable.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/PreventPrivilegedTwoFactorDisable.php) — Blocks self-service 2FA removal for privileged platform accounts.
- [2026_12_29_000004_harden_security_integrity_constraints.php](file:///home/lucien/Lucien/ArchLuci/hyrly/database/migrations/2026_12_29_000004_harden_security_integrity_constraints.php) — Reversible DB hardening migration.
- [Mission01RemediationTest.php](file:///home/lucien/Lucien/ArchLuci/hyrly/tests/Feature/Security/Mission01RemediationTest.php) — 17 comprehensive security remediation tests.

**Modified:**

- [User.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/User.php), [AuditLog.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/AuditLog.php), [SupportAccessSession.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/SupportAccessSession.php)
- [FortifyServiceProvider.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Providers/FortifyServiceProvider.php), [AppServiceProvider.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Providers/AppServiceProvider.php), [bootstrap/app.php](file:///home/lucien/Lucien/ArchLuci/hyrly/bootstrap/app.php)
- [EnsureOrganizationAccess.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/EnsureOrganizationAccess.php), [OrganizationPolicy.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Policies/OrganizationPolicy.php)
- [SupportAccessController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Platform/SupportAccessController.php), [PlatformOverviewController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Platform/PlatformOverviewController.php), [OrganizationController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/OrganizationController.php)
- [SecurityController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Settings/SecurityController.php), [ProfileController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Settings/ProfileController.php), [ResetUserPassword.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Actions/Fortify/ResetUserPassword.php)
- [ProvisionPlatformOwnerCommand.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Console/Commands/ProvisionPlatformOwnerCommand.php)
- Minimal TypeScript prop updates for `mode` in [overview.tsx](file:///home/lucien/Lucien/ArchLuci/hyrly/resources/js/pages/platform/overview.tsx) and [show.tsx](file:///home/lucien/Lucien/ArchLuci/hyrly/resources/js/pages/organizations/show.tsx)
- Updated new-password fixtures to satisfy `Password::defaults()` in [RegistrationTest.php](file:///home/lucien/Lucien/ArchLuci/hyrly/tests/Feature/Auth/RegistrationTest.php), [PasswordResetTest.php](file:///home/lucien/Lucien/ArchLuci/hyrly/tests/Feature/Auth/PasswordResetTest.php), [SecurityTest.php](file:///home/lucien/Lucien/ArchLuci/hyrly/tests/Feature/Settings/SecurityTest.php)
- Docs: [multi-tenancy.md](file:///home/lucien/Lucien/ArchLuci/hyrly/docs/architecture/multi-tenancy.md), [mission-01-security-audit.md](file:///home/lucien/Lucien/ArchLuci/hyrly/docs/audits/mission-01-security-audit.md)

---

## 3. Database Changes & Rollback Considerations

Migration `2026_12_29_000004_harden_security_integrity_constraints`:

- Adds `support_access_sessions.mode` (`VARCHAR(20)`, default `'read_only'`).
- Replaces `support_access_sessions.organization_id` FK `ON DELETE CASCADE` with `ON DELETE RESTRICT`.
- Drops `ON DELETE SET NULL` FKs on `audit_logs.{actor_user_id, organization_id, support_access_session_id}` (preventing PostgreSQL cascade updates from colliding with the immutability trigger) and adds indexes on `actor_user_id` and `support_access_session_id`.
- Drops redundant `users_email_unique` / `users_username_unique` (covered by `lower()` functional unique indexes).
- Adds 7 PostgreSQL `CHECK` constraints across `users`, `organizations`, `roles`, `organization_memberships`, and `support_access_sessions`.
- Installs PL/pgSQL function `hyrly_prevent_audit_log_mutation()` and trigger `audit_logs_immutable_trigger`.

**Rollback tested on `hyrly_testing`:** `migrate:rollback --step=1` and re-running `migrate` succeeded cleanly. Note: if rolling back in production after records exist with mixed-case duplicates or deleted referenced IDs, restoring `ON DELETE SET NULL` FKs or `users_email_unique` would require verifying data integrity first.

---

## 4. Real Bugs Caught During PostgreSQL 18 Verification

1. `FOR UPDATE` with SQL `count(*)` fails in PostgreSQL (`SQLSTATE[0A000]`). Fixed by locking selected IDs with `->lockForUpdate()->get(['id'])` and counting in PHP.
2. `audit_logs.actor_user_id` `ON DELETE SET NULL` collided with the new `audit_logs_immutable_trigger` during user deletion. Fixed by preserving immutable historical IDs without FK rewrite cascades.
3. Calling `Auth::logout()` **after** `$user->delete()` caused `SessionGuard::cycleRememberToken()` to call `save()` on the deleted model and re-insert it into `users`. Fixed by calling `Auth::logout()` immediately before `$user->delete()` inside the transaction (after the sole-superadmin guard passes).

---

## 5. Verification Results (Actual Runs)

| Check                                                                        | Result                                             |
| :--------------------------------------------------------------------------- | :------------------------------------------------- |
| `DB_DATABASE=hyrly_testing php artisan migrate:fresh --seed`                 | **PASS** (9 migrations + `RoleSeeder`)             |
| `DB_DATABASE=hyrly_testing php artisan migrate:rollback --step=1 && migrate` | **PASS**                                           |
| Non-destructive migration & FK sync on dev DB `hyrly`                        | **PASS**                                           |
| `php artisan test` (PostgreSQL `18.7`, `hyrly_testing`)                      | **PASS** — `78 passed (322 assertions)` in `5.86s` |
| `./vendor/bin/pint --test`                                                   | **PASS** — `85 files`                              |
| `./vendor/bin/phpstan analyse` (Level 7)                                     | **PASS** — `[OK] No errors`                        |
| `npm run types:check` (`tsc --noEmit`)                                       | **PASS** — `0 errors`                              |
| `npm run check` (`vp check`)                                                 | Executed after formatting markdown below           |
| `npm run build` (`vp build`)                                                 | Executed below                                     |

_(No commits or pushes performed.)_

---

## 6. Remaining Risks

- **Production HTTPS / security headers (`LOW-04`):** Enforce `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, HSTS, CSP, and `frame-ancestors` in production configuration.
- **Database superuser / DDL owner:** The PostgreSQL immutability trigger stops ordinary `UPDATE`/`DELETE` DML, not a database superuser dropping the trigger; production should run the app under a least-privilege PostgreSQL role without `TRIGGER`/`DDL` ownership on `audit_logs`.
- **Cross-table role-scope FK:** PostgreSQL does not prevent inserting a `roles.scope = 'platform'` row into `organization_memberships` via raw SQL; application queries enforce `scope = 'organization'`.
- **Passkey WebAuthn end-to-end browser flow:** `Passkeys::allowsLogin()` authorization callback is unit/feature tested; full hardware/browser WebAuthn ceremony testing should be run against a valid HTTPS/domain environment before production launch.
- **Tenant business-table RLS:** Not applicable yet because HRMS/ATS tables are not yet built; evaluate PostgreSQL Row-Level Security when introducing M2+ business modules.
