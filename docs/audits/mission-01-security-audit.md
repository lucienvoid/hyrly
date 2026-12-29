# HYRLY — Mission 01.1 Security & Architecture Audit

**Audit Date:** 2026-12-29  
**Scope:** M0 foundation + Mission 01 (Authentication, Platform Owner, RBAC, Support Access, Database Integrity, Automated Tests)  
**Mode:** Read-only audit (no production code, migrations, config, or tests modified during audit)  
**Remediation Status:** Remediated in Mission 01.2 — see [mission-01-remediation-report.md](mission-01-remediation-report.md) for final status of every finding.  
**Auditor Role:** Senior Application Security Engineer & Laravel Architect

---

## 1. Executive Verdict

**Verdict: CONDITIONAL PASS — Hardening Required Before Production / Multi-Tenant Business Modules**

The core multi-tenant and platform-owner architecture is fundamentally sound: platform authority is cleanly separated from organization membership, mass-assignment protects `platform_role`, server-side authorization gates/policies protect platform and tenant routes, login rate limiting shares a unified user bucket across username/email, and TOTP 2FA is enforced for platform routes.

However, this read-only audit identified **three High-severity findings** (including a real authentication bypass for disabled accounts via passkeys), **six Medium-severity weaknesses**, **five Low-severity improvements**, and meaningful **negative test coverage gaps** that should be remediated before introducing HRMS/ATS tenant data or deploying beyond local development.

> An absence of discovered vulnerabilities beyond those listed below is **not** proof of complete security. As business modules (`HRMS`, `ATS`, `Payroll`, `Attendance`) are added, continuous auditing and PostgreSQL Row-Level Security (RLS) evaluation remain necessary.

---

## 2. Classification Summary

| Area                           | Status                              | Notes                                                                                                                                                                                 |
| :----------------------------- | :---------------------------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Audit 1 — Multi-Tenancy        | **PARTIALLY VERIFIED**              | Membership & cross-tenant isolation enforced on existing route; org `status`, `role.scope` on `belongsToOrganization()`, and reusable tenant query scope need hardening.              |
| Audit 2 — Platform Privileges  | **VERIFIED** (with hardening notes) | Public registration, mass assignment, and provisioning gates prevent unauthorized elevation; `isPlatformSuperAdmin()` helper & self-deletion/2FA-disable guardrails need tightening.  |
| Audit 3 — Support Access       | **PARTIALLY VERIFIED**              | Explicit initiation, reason, expiry, revocation, and logging work; hard-delete FK cascade, lack of DB immutability/CHECK constraints, and policy 2FA check need hardening.            |
| Audit 4 — Authentication & 2FA | **VULNERABLE**                      | Password login & rate limiting are strong, **but passkey login bypasses `is_active = false`** because `Passkeys::authorizeLoginUsing()` is not registered.                            |
| Audit 5 — Database Integrity   | **PARTIALLY VERIFIED**              | Core FKs and functional lowercase unique indexes exist on PG 18; missing CHECK constraints, `role.scope` guard, and `ON DELETE CASCADE` on `support_access_sessions.organization_id`. |
| Audit 6 — Test Quality         | **PARTIALLY VERIFIED**              | Happy-path & key negative tests exist (`61` total); missing passkey-disabled, inactive-session, suspended-org, `platform_admin` scoping, mass-assignment, and 2FA-bypass tests.       |

---

## 3. Verified Protections (with Exact Code References)

1. **Username or Email Login & Consistent Normalization — `VERIFIED`**
    - [config/fortify.php](file:///home/lucien/Lucien/ArchLuci/hyrly/config/fortify.php#L48-L62): `username => 'identifier'`, `email => 'email'`, `lowercase_usernames => true`.
    - [NormalizeLoginIdentifier.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/NormalizeLoginIdentifier.php#L18-L32): Prepended to the `web` middleware stack in [bootstrap/app.php](file:///home/lucien/Lucien/ArchLuci/hyrly/bootstrap/app.php#L23-L25); trims and lowercases `identifier` on `POST /login` prior to throttling and authentication.
    - [User.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/User.php#L67-L85): Eloquent mutators force lowercase + trimmed `email` and `username`.
    - [CreateNewUser.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Actions/Fortify/CreateNewUser.php#L22-L41) and [ProfileUpdateRequest.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Requests/Settings/ProfileUpdateRequest.php#L17-L31): Normalize input before validation.
    - [ProfileValidationRules.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Concerns/ProfileValidationRules.php#L42-L54): Usernames forbid `@` and enforce `^[a-z0-9](?:[a-z0-9._-]{1,48}[a-z0-9])$`, `min:3`, `max:50`, unique.
    - PostgreSQL schema verified via `\d users`: both `users_email_lower_unique` (`LOWER(email)`) and `users_username_lower_unique` (`LOWER(username)`) are present.

2. **Cross-Identifier Rate Limiting — `VERIFIED`**
    - [IdentifierLoginRateLimiter.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Support/Auth/IdentifierLoginRateLimiter.php#L18-L62) and [FortifyServiceProvider.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Providers/FortifyServiceProvider.php#L29-L31), [L130-L138](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Providers/FortifyServiceProvider.php#L130-L138): Both `RateLimiter::for('login')` and `LoginRateLimiter` resolve the account by normalized `email` or `username` and throttle on `user:{id}|{ip}` (`5/min`). Verified by automated test alternating username and email across 6 requests (`429` on attempt 6).

3. **Platform Privilege Separation & Mass-Assignment Protection — `VERIFIED`**
    - [User.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/User.php#L42-L43): `platform_role` is **not** in `#[Fillable]`.
    - [CreateNewUser.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Actions/Fortify/CreateNewUser.php#L36-L41): Explicitly passes only `name`, `username`, `email`, `password`. Registering with `webspyretech@gmail.com` and `platform_role=super_admin` leaves `platform_role === null`.
    - [AppServiceProvider.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Providers/AppServiceProvider.php#L31-L45): All platform gates check `hasPlatformAccess()` or `isPlatformSuperAdmin() && is_active`, completely independent of `organization_memberships`.
    - [routes/web.php](file:///home/lucien/Lucien/ArchLuci/hyrly/routes/web.php#L21-L28): `/platform` routes enforce `['auth', 'verified', 'platform.access', 'two-factor.enforced']`.

4. **Protected, Idempotent Platform Owner Provisioning — `VERIFIED`**
    - [ProvisionPlatformOwnerCommand.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Console/Commands/ProvisionPlatformOwnerCommand.php#L21-L152):
        - Blocked unless `config('hyrly.platform.provisioning_enabled')` (`HYRLY_ENABLE_PLATFORM_PROVISIONING=true`) — defaults to `false` in [config/hyrly.php](file:///home/lucien/Lucien/ArchLuci/hyrly/config/hyrly.php#L19).
        - Password is never accepted as a CLI flag (interactive masked prompt or `HYRLY_PLATFORM_OWNER_PASSWORD` via `getenv()`).
        - Enforces `Password::min(12)->mixedCase()->numbers()->symbols()`.
        - Idempotent when existing `super_admin` matches both `email` and `username`; refuses duplicate `super_admin` with a different account; refuses auto-elevating existing non-superadmin accounts.
        - Records `platform_owner.provisioned` in `audit_logs` inside `DB::transaction`.

5. **2FA Enforcement & Secret Exposure Controls — `VERIFIED`**
    - [EnsureTwoFactorEnforced.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/EnsureTwoFactorEnforced.php#L19-L41): Blocks privileged accounts where `two_factor_confirmed_at` is `null` (via `hasEnabledTwoFactorAuthentication()`), redirecting web/Inertia requests to `security.edit` and returning `403` JSON for API requests.
    - [User.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/User.php#L43): `password`, `two_factor_secret`, `two_factor_recovery_codes`, and `remember_token` are in `#[Hidden]`.
    - [HandleInertiaRequests.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/HandleInertiaRequests.php#L36-L52): Shares only explicit non-secret user attributes via Inertia props.
    - Verified via `php artisan route:list --path=user/two-factor -v`: all 6 two-factor management routes require `web`, `auth:web`, and `password.confirm`.
    - [User.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/User.php#L171-L178): `twoFactorQrCodeUrl()` correctly uses `$this->email` instead of `$this->identifier`.

6. **Tenant Isolation on Existing Organization Route — `VERIFIED`**
    - [Organization.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/Organization.php#L56-L59): Route-model binding uses `slug` (not numeric ID).
    - [routes/web.php](file:///home/lucien/Lucien/ArchLuci/hyrly/routes/web.php#L13-L18), [EnsureOrganizationAccess.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/EnsureOrganizationAccess.php#L19-L62), [OrganizationController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/OrganizationController.php#L17-L20): Both middleware (`org.access`) and controller (`Gate::authorize('view', $organization)`) enforce active membership OR an active, unexpired, unrevoked support session scoped to that exact organization.
    - [User.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/User.php#L138-L166): `belongsToOrganization()` and `hasOrganizationRole()` filter `status = 'active'` and `organization_id`; `hasOrganizationRole()` also filters `roles.scope = 'organization'`.
    - [SupportAccessSession.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/SupportAccessSession.php#L69-L76) and [User.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/User.php#L183-L197): Support access is never stored as an `organization_memberships` row, checks `ended_at IS NULL` and `expires_at > now()`, and filters by both `actor_user_id` and `organization_id`.

7. **Password Reset Non-Auto-Login Behavior — `VERIFIED`**
    - Verified directly in [CompletePasswordReset.php](file:///home/lucien/Lucien/ArchLuci/hyrly/vendor/laravel/fortify/src/Actions/CompletePasswordReset.php#L18-L25) and [NewPasswordController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/vendor/laravel/fortify/src/Http/Controllers/NewPasswordController.php#L73-L86): Fortify 1.45 rotates `remember_token`, dispatches `PasswordReset`, and redirects back to `login`. It does **not** log the user in or bypass 2FA.

8. **Support Access Initiation, Bounds, Revocation & Audit — `VERIFIED` (for existing paths)**
    - [SupportAccessController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Platform/SupportAccessController.php#L20-L112): Requires `platform.initiate-support-access` (`super_admin` only), enforces `reason` (`min:10`, `max:500`), enforces `duration_minutes` within `config('hyrly.support_access.{min,max}_minutes')` (`15–240`), logs `support_access.initiated` and `support_access.revoked` in `DB::transaction`.
    - [EnsureOrganizationAccess.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/EnsureOrganizationAccess.php#L37-L56): Verifies confirmed 2FA for support access and records `support_access.used` on every request with path, method, IP, and user agent.

---

## 4. Vulnerabilities & Architectural Weaknesses

### HIGH-01 — Passkey Login Bypasses `is_active = false` Disabled-Account Check (`VULNERABLE`)

- **Severity:** **High**
- **Location:** [PasskeyLoginController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/vendor/laravel/passkeys/src/Http/Controllers/PasskeyLoginController.php#L58-L62), [Passkeys.php](file:///home/lucien/Lucien/ArchLuci/hyrly/vendor/laravel/passkeys/src/Passkeys.php#L182-L189), [FortifyServiceProvider.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Providers/FortifyServiceProvider.php)
- **Evidence:** `Passkeys::allowsLogin()` defaults to returning `true` when `Passkeys::authorizeLoginUsing()` is not registered. Searching `app/`, `config/`, `bootstrap/`, and `routes/` confirmed `authorizeLoginUsing` is **not registered**.
- **Impact:** A disabled account (`is_active = false`) with a previously registered passkey can bypass the password-login `is_active` check and authenticate via `POST /passkeys/login`. (Note: if they are a platform admin without confirmed TOTP, `EnsureTwoFactorEnforced` still blocks `/platform`, but `/dashboard`, `/settings/*`, and any non-platform route without `is_active` middleware become accessible.)
- **Fix:** Register `Passkeys::authorizeLoginUsing(fn ($request, $user) => $user->is_active)` in `FortifyServiceProvider::boot()` and add a regression test.

### HIGH-02 — Existing Authenticated Sessions Survive Account Deactivation & Password Change/Reset (`VULNERABLE` / `PARTIALLY VERIFIED`)

- **Severity:** **High**
- **Location:** [routes/web.php](file:///home/lucien/Lucien/ArchLuci/hyrly/routes/web.php#L10-L11), [routes/settings.php](file:///home/lucien/Lucien/ArchLuci/hyrly/routes/settings.php#L8-L27), [SecurityController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Settings/SecurityController.php#L54-L65), [ResetUserPassword.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Actions/Fortify/ResetUserPassword.php#L18-L27)
- **Evidence:**
    - `/dashboard` and all `/settings/*` routes do not enforce an `EnsureUserIsActive` middleware (only `EnsurePlatformAccess` and `EnsureOrganizationAccess` check `$user->is_active`).
    - Neither `SecurityController::update()` nor `ResetUserPassword::reset()` invalidates other active database rows in `sessions` (and `SecurityController::update()` does not cycle `remember_token`).
- **Impact:** Disabling a compromised user does not evict their existing session from `/dashboard` or `/settings/*`; resetting a compromised password does not terminate an attacker's active session.
- **Fix:** Add an `EnsureUserIsActive` middleware to authenticated web routes (invalidating session + redirecting to login when `! $user->is_active`), and revoke other DB sessions + rotate `remember_token` on password update/reset and account deactivation.

### HIGH-03 — Audit & Support Access Evidence Weakened by `ON DELETE CASCADE` and Lack of Immutability Enforcement (`PARTIALLY VERIFIED`)

- **Severity:** **High**
- **Location:** [2026_12_29_000003_create_support_access_and_audit_tables.php](file:///home/lucien/Lucien/ArchLuci/hyrly/database/migrations/2026_12_29_000003_create_support_access_and_audit_tables.php#L14-L41), [AuditLog.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/AuditLog.php)
- **Evidence:** Confirmed via PostgreSQL `\d` and `pg_constraint`:
    - `support_access_sessions_organization_id_foreign` uses `ON DELETE CASCADE`. If an organization is force-deleted, all historical `support_access_sessions` rows are permanently deleted and `audit_logs.support_access_session_id` is set to `NULL` (`ON DELETE SET NULL`), breaking forensic linkage.
    - `AuditLog` immutability is **convention-only**: neither Eloquent (`updating`/`deleting` hooks throwing an exception) nor PostgreSQL (`BEFORE UPDATE OR DELETE` trigger / role privileges) prevents modification or deletion.
- **Fix:** Change `support_access_sessions.organization_id` FK to `restrictOnDelete()` (keep soft deletes on `organizations`), add immutable `updating`/`deleting` guards on `AuditLog`, and plan a PostgreSQL trigger/restricted DB role preventing `UPDATE`/`DELETE` on `audit_logs`.

### MEDIUM-01 — Suspended/Archived Organizations Remain Accessible (`PARTIALLY VERIFIED`)

- **Severity:** **Medium**
- **Location:** [EnsureOrganizationAccess.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/EnsureOrganizationAccess.php#L24-L33), [OrganizationPolicy.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Policies/OrganizationPolicy.php#L15-L26), [SupportAccessController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Platform/SupportAccessController.php#L27-L35)
- **Evidence:** `Organization::status` (`active`, `suspended`, `archived`) is never checked during org access or support-access initiation. Also `exists:organizations,id` in `SupportAccessController::store()` does not exclude soft-deleted rows at the validation layer (`findOrFail` currently catches them with a `404` instead of validation `422`).
- **Fix:** Define explicit rules for `suspended`/`archived` organizations (e.g. block regular member access while allowing superadmin support inspection), and use `Rule::exists('organizations', 'id')->whereNull('deleted_at')`.

### MEDIUM-02 — `OrganizationPolicy::view()` Does Not Check Confirmed 2FA on Support Access Branch (`PARTIALLY VERIFIED`)

- **Severity:** **Medium**
- **Location:** [OrganizationPolicy.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Policies/OrganizationPolicy.php#L25)
- **Evidence:** `EnsureOrganizationAccess` enforces `$user->hasEnabledTwoFactorAuthentication()` on line 38, **so HTTP routes are protected today**. However, `OrganizationPolicy::view()` returns `true` for `$user->activeSupportAccessFor($organization) !== null` without verifying confirmed 2FA. Any future direct `Gate::allows('view', $org)` call outside `org.access` middleware would skip the 2FA invariant.
- **Fix:** Require `$user->hasEnabledTwoFactorAuthentication()` inside `User::activeSupportAccessFor()` (single source of truth).

### MEDIUM-03 — Platform Super Admin Can Self-Delete or Disable Own 2FA (`PARTIALLY VERIFIED`)

- **Severity:** **Medium**
- **Location:** [ProfileController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Settings/ProfileController.php#L47-L60), [routes/settings.php](file:///home/lucien/Lucien/ArchLuci/hyrly/routes/settings.php#L15-L16), [EnsureTwoFactorEnforced.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/EnsureTwoFactorEnforced.php)
- **Evidence:**
    - `ProfileController::destroy()` allows the sole Platform Super Admin to delete their account, potentially locking out platform administration (note: `support_access_sessions.actor_user_id` uses `RESTRICT`, which only blocks deletion if they have ever started a support session).
    - A Platform Super Admin can call `DELETE /user/two-factor-authentication` (after password confirmation). While `EnsureTwoFactorEnforced` immediately blocks `/platform/*`, they can still use `/dashboard` and `/settings/*` without 2FA until they attempt `/platform/*`.
- **Fix:** Block self-deletion of the last active `super_admin` in `ProfileController::destroy()` and disallow disabling 2FA while `requiresTwoFactorEnforcement()` is true (unless resetting via a documented recovery procedure).

### MEDIUM-04 — Weak Default Password Policy for Non-Owner Accounts (`PARTIALLY VERIFIED`)

- **Severity:** **Medium**
- **Location:** [PasswordValidationRules.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Concerns/PasswordValidationRules.php#L15-L18), [AppServiceProvider.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Providers/AppServiceProvider.php)
- **Evidence:** `Password::default()` is never configured in `AppServiceProvider`, defaulting to Laravel's 8-character minimum with no complexity/breach check (unlike `ProvisionPlatformOwnerCommand`, which enforces 12+ chars, mixed case, numbers, symbols).
- **Fix:** Configure `Password::defaults()` in `AppServiceProvider` (e.g., `min(12)->mixedCase()->numbers()->symbols()`, plus `uncompromised()` in production).

### MEDIUM-05 — `User::$fillable` Includes `is_active` & `User::isPlatformSuperAdmin()` Omits `is_active` (`PARTIALLY VERIFIED`)

- **Severity:** **Medium**
- **Location:** [User.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/User.php#L42), [User.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Models/User.php#L116-L119)
- **Evidence:**
    - `is_active` is mass-assignable in `#[Fillable(['name', 'username', 'email', 'password', 'is_active'])]`. No current controller passes untrusted `is_active`, so it is **not currently exploitable**, but it widens future mass-assignment risk.
    - `isPlatformSuperAdmin()` returns `$this->platform_role === PlatformRole::SuperAdmin` without checking `$this->is_active` (AppServiceProvider gates add `&& $user->is_active`, so gates are safe, but direct calls could forget).
- **Fix:** Remove `is_active` from `#[Fillable]` (use explicit `forceFill()` in admin actions) and check `$this->is_active` inside `isPlatformSuperAdmin()` / `isPlatformAdmin()`.

### MEDIUM-06 — Missing Database Constraints for Domain Invariants (`PARTIALLY VERIFIED`)

- **Severity:** **Medium**
- **Location:** [2026_12_29_000001](file:///home/lucien/Lucien/ArchLuci/hyrly/database/migrations/2026_12_29_000001_add_platform_and_username_to_users_table.php), [2026_12_29_000002](file:///home/lucien/Lucien/ArchLuci/hyrly/database/migrations/2026_12_29_000002_create_organizations_and_rbac_tables.php), [2026_12_29_000003](file:///home/lucien/Lucien/ArchLuci/hyrly/database/migrations/2026_12_29_000003_create_support_access_and_audit_tables.php)
- **Evidence:** Verified via PostgreSQL `pg_constraint`: no `CHECK` constraints enforce:
    - `users.platform_role IN ('super_admin', 'platform_admin') OR platform_role IS NULL`
    - `roles.scope IN ('platform', 'organization')`
    - `organization_memberships.status IN ('active', 'invited', 'suspended')`
    - `support_access_sessions`: `expires_at > started_at` and `length(btrim(reason)) >= 10`
    - Preventing a `roles.scope = 'platform'` role from being linked in `organization_memberships` (and `User::belongsToOrganization()` does not filter `roles.scope = 'organization'`).
- **Fix:** Add PostgreSQL `CHECK` constraints in a follow-up migration and filter `roles.scope = 'organization'` in `User::belongsToOrganization()`.

### LOW-01 — Redundant Unique Indexes on `users`

- **Location:** [2026_12_29_000001](file:///home/lucien/Lucien/ArchLuci/hyrly/database/migrations/2026_12_29_000001_add_platform_and_username_to_users_table.php#L15), `users` PG schema
- **Finding:** `users_email_unique` + `users_email_lower_unique` and `users_username_unique` + `users_username_lower_unique` duplicate enforcement. Slight extra write overhead on inserts/updates; no security impact.

### LOW-02 — No Production Extra Confirmation in `ProvisionPlatformOwnerCommand`

- **Location:** [ProvisionPlatformOwnerCommand.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Console/Commands/ProvisionPlatformOwnerCommand.php#L36-L45)
- **Finding:** Relies solely on `HYRLY_ENABLE_PLATFORM_PROVISIONING=true`. Adding an interactive confirmation prompt when `app()->isProduction()` and warning if `HYRLY_PLATFORM_OWNER_PASSWORD` remains set in env would reduce operational error risk.

### LOW-03 — Support Access Lacks Read-Only vs. Mutating Scope Distinction

- **Location:** [EnsureOrganizationAccess.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/EnsureOrganizationAccess.php#L37-L56)
- **Finding:** Current org route is `GET`-only, so this is low-risk today. Before adding mutating tenant routes (`POST`/`PATCH`/`DELETE`), support sessions should carry an explicit `mode` (`read_only` vs `read_write`) defaulting to `read_only`.

### LOW-04 — Production Session/Cookie & Security Header Hardening Pending

- **Location:** [.env.example](file:///home/lucien/Lucien/ArchLuci/hyrly/.env.example#L31), [config/session.php](file:///home/lucien/Lucien/ArchLuci/hyrly/config/session.php#L168-L199)
- **Finding:** `SESSION_SECURE_COOKIE=false` is expected for local `http://localhost:8000` development, and `http_only` (`true`) + `same_site` (`lax`) + `serialization` (`json`) are good defaults. Production deployment checklist must enforce `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, HSTS, CSP, and `X-Frame-Options` / `frame-ancestors`.

### LOW-05 — Support Access Revocation Ownership Semantics & `ResetUserPassword` Disabled Check

- **Location:** [SupportAccessController.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Controllers/Platform/SupportAccessController.php#L79-L105), [ResetUserPassword.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Actions/Fortify/ResetUserPassword.php#L18-L27)
- **Finding:**
    - Any `super_admin` can revoke another `super_admin`'s active support session — desirable for incident response, though worth documenting explicitly and notifying the original actor.
    - `ResetUserPassword::reset()` allows changing the password hash of a disabled (`is_active = false`) user (they still cannot log in via password, and non-auto-login is verified, though rejecting or not issuing reset emails for disabled accounts may be cleaner depending on UX policy).

---

## 5. Missing Automated Tests

Current suite (`61` tests) has strong baseline coverage, but is missing these negative/security tests:

1. **Disabled account via Passkey login** (`POST /passkeys/login` must fail when `is_active = false`).
2. **Disabled account holding an existing authenticated session** accessing `/dashboard`, `/settings/profile`, `/settings/security`, `/organizations/{org}`, and `/platform`.
3. **`platform_admin` (non-`super_admin`) blocked** from `platform.manage-admins`, `platform.manage-config`, `platform.initiate-support-access`, `platform.recovery`, and `DELETE /platform/support-access/{session}`.
4. **Support access initiated without confirmed 2FA** (even via direct `SupportAccessSession` row + `EnsureOrganizationAccess` and `OrganizationPolicy::view()`).
5. **Cross-tenant IDOR with inactive (`invited` / `suspended`) membership** — confirming `belongsToOrganization()` and `org.access` deny access.
6. **Suspended / archived / soft-deleted organization** access and support-access initiation behavior.
7. **Support access duration bounds** (`< 15` and `> 240` rejected) and whitespace-only reason rejected.
8. **Another admin/user attempting to use someone else's `SupportAccessSession`** for the same organization (session ownership isolation).
9. **Mass-assignment attempts** against `User` (`platform_role`, `is_active`) via registration and profile update endpoints.
10. **Platform Super Admin disabling own 2FA** (`DELETE /user/two-factor-authentication`) and subsequently attempting `/platform`.
11. **Session invalidation on password reset / password update** (verifying other active sessions are terminated once implemented).
12. **Password reset does not elevate privileges or authenticate the user directly** (explicit assertion on `$this->assertGuest()` and unchanged `platform_role`).
13. **Case/whitespace throttling on `POST /login`** for unknown identifiers (preventing enumeration/bypass).
14. **PostgreSQL `CHECK` constraint tests** (once added) and `users_username_lower_unique` raw DB collision test.

---

## 6. Recommended Fixes in Priority Order

1. **P0 (Fix immediately — before Mission 02):**
    - Register `Passkeys::authorizeLoginUsing(fn ($request, $user) => $user->is_active)` in `FortifyServiceProvider`. (**HIGH-01**)
    - Add `EnsureUserIsActive` middleware on all authenticated routes and revoke other DB sessions + rotate `remember_token` on password change/reset and deactivation. (**HIGH-02**)
    - Change `support_access_sessions.organization_id` FK to `restrictOnDelete()` and enforce `AuditLog` append-only immutability at model level (and plan DB trigger). (**HIGH-03**)
2. **P1 (Before introducing tenant business modules):**
    - Require `$user->hasEnabledTwoFactorAuthentication()` inside `User::activeSupportAccessFor()`. (**MEDIUM-02**)
    - Remove `is_active` from `User::$fillable` and include `$this->is_active` in `isPlatformSuperAdmin()` / `isPlatformAdmin()`. (**MEDIUM-05**)
    - Add `Rule::exists('organizations', 'id')->whereNull('deleted_at')` and enforce explicit `OrganizationStatus` policy rules. (**MEDIUM-01**)
    - Prevent self-deletion of last active `super_admin` and block disabling 2FA for enforced platform accounts. (**MEDIUM-03**)
    - Configure `Password::defaults()` globally in `AppServiceProvider`. (**MEDIUM-04**)
    - Add PostgreSQL `CHECK` constraints for role scopes, statuses, support-access expiry/reason length, and filter `roles.scope = 'organization'` in `belongsToOrganization()`. (**MEDIUM-06**)
3. **P2 (Before production launch):**
    - Add `mode` (`read_only` / `read_write`) to `SupportAccessSession`. (**LOW-03**)
    - Enforce production HTTPS session/cookie settings and security headers. (**LOW-04**)
    - Remove redundant non-lowercase unique indexes on `users` if desired (**LOW-01**), add prod confirmation in provisioning command (**LOW-02**), and clarify revocation notifications (**LOW-05**).
    - Add all 14 missing negative/security tests above.

---

## 7. Tests & Inspections Executed (Read-Only)

| Check                                                                                                                                                                            | Result                                                                                                                                      |
| :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------------------------------------------ |
| `php artisan test --filter=Platform` (PostgreSQL `18.7`, `hyrly_testing`)                                                                                                        | **PASS** — `15 passed (60 assertions)` in `1.32s`                                                                                           |
| `php artisan test --filter=Auth` (PostgreSQL `18.7`, `hyrly_testing`)                                                                                                            | **PASS** — `40 passed (137 assertions)` in `4.12s`                                                                                          |
| `php artisan route:list --except-vendor` & middleware inspection (`user/two-factor`, `passkeys`)                                                                                 | **Verified** — all 6 2FA routes have `auth:web` + `password.confirm`; passkey routes lack `authorizeLoginUsing` callback                    |
| PostgreSQL `\d` & `pg_constraint` inspection (`users`, `organizations`, `roles`, `organization_memberships`, `support_access_sessions`, `audit_logs`, `passkeys`)                | **Verified** — functional lowercase unique indexes exist; missing CHECK constraints and `CASCADE` FK on `support_access_sessions` confirmed |
| Static code grep for `authorizeLoginUsing` across `app/`, `config/`, `bootstrap/`, `routes/`                                                                                     | **Confirmed absent** (root cause of HIGH-01)                                                                                                |
| Direct vendor inspection (`PasskeyLoginController.php`, `Passkeys.php`, `CompletePasswordReset.php`, `NewPasswordController.php`, `TwoFactorAuthenticatedSessionController.php`) | **Verified**                                                                                                                                |

_(No production code, migrations, configs, or tests were modified. No commits or pushes were performed.)_
