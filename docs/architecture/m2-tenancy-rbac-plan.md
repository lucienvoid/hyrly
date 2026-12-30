# HYRLY — M2 Architecture Plan: Multi-Tenancy, Organization Switching & Scoped RBAC

- **Status:** **M2.1 IMPLEMENTED (Uncommitted — Pending Review)** | M2.2–M2.6 Not Started
- **Baseline Commit:** `556a4d6` (`feat: complete HYRLY design system and application shell`)
- **Stack Preserved:** Laravel 13, PHP 8.4, PostgreSQL 18 (restricted `hyrly_app` runtime role + separate `migrate` role), Inertia 3, React 19, TypeScript, Tailwind CSS 4

---

## 1. Current Baseline (Verified From Codebase)

M0/M1 established these existing primitives:

- **Models:** `Organization` (UUID, `slug` route key, `OrganizationStatus` enum, `SoftDeletes`, JSONB `settings`), `OrganizationMembership` (`active | invited | suspended`, `organization_id`, `user_id`, `role_id`, `joined_at`), `Role` (`scope`: `platform | organization`, 15 seeded rows), `SupportAccessSession` (`mode`: `read_only | read_write`, `expires_at`, `ended_at`, `ON DELETE RESTRICT` on `organization_id`), `AuditLog` (append-only Eloquent + PostgreSQL `audit_logs_immutable_trigger`).
- **Authorization & Middleware:** `EnsureOrganizationAccess` (`org.access` — resolves route `{organization}`, checks `User::belongsToOrganization()` or `User::activeSupportAccessFor()`, blocks non-safe HTTP methods under `read_only` support access, sets `current_organization` and `support_access_session` request attributes), `OrganizationPolicy` (`view`, `manage`, `manageMembers`), `EnsurePlatformAccess`, `EnsureTwoFactorEnforced`, `EnsureUserIsActive`.
- **Database Integrity (Migrations `000004`–`000006`):** Domain `CHECK` constraints on `users.platform_role`, `organizations.status`, `roles.scope`, `organization_memberships.status`, `support_access_sessions.mode/expiry/reason`; restricted `hyrly_app` runtime role (`rolbypassrls = false`, `SELECT`-only on `public.roles`, `TRUNCATE`/`UPDATE`/`DELETE` blocked on `audit_logs`, no schema DDL).

### Identified Gaps M2 Must Close

1. No `app()->scoped` `TenantContext` service (`current_organization` lives only in `$request->attributes`).
2. No explicit model classification distinguishing global identity, control-plane, and tenant-owned business models.
3. No reusable `BelongsToOrganization` trait / fail-closed `OrganizationScope` or composite-FK convention for upcoming HRMS/ATS tables.
4. No explicit permission catalog (`permissions` + `role_permissions` tables); authorization currently checks raw `OrganizationRole` lists in `OrganizationPolicy`.
5. No DB-level guarantee preventing a `scope = 'platform'` row in `roles` from being referenced by `organization_memberships`.
6. No `User::activeOrganizations()` helper (`User::organizations()` currently lacks `status = 'active'` and `roles.scope = 'organization'` filters).
7. No organization switcher UI, additive `tenant.*` Inertia shared props, member invitation/acceptance, role assignment/revocation, or membership suspension flows.
8. No `OrganizationMembershipPolicy`, `OrganizationInvitationPolicy`, or sole-owner `lockForUpdate()` safeguard.

---

## 2. Frozen Architecture Decisions

### Decision 1 — `TenantContext` Lifecycle

- Register `TenantContext` via **Laravel scoped container binding (`app()->scoped(TenantContext::class)`)** — never `singleton`. Laravel automatically clears scoped instances at the end of every HTTP request, Octane cycle, and queue-worker job boundary.
- **Fail closed:** Any query against a tenant-owned model (using `BelongsToOrganization`) while `TenantContext` is unset throws `\LogicException`. It must **never** silently skip tenant filtering or return cross-tenant rows.
- **`runAs(Organization $organization, callable $callback)`:** Restores the previous context inside a `try { ... } finally { ... }` block so exceptions in nested scopes, queued jobs, or CLI commands never leak tenant context.
- **No generic bypass helper:** Do **not** expose a public `withoutTenantScope()` / global bypass method on tenant-owned models or `TenantContext`. Authorized cross-tenant operations (e.g., platform governance, support access, or maintenance commands) must go through explicit, narrow, audited privileged services.

### Decision 2 — Tenant Model Classification

Do **not** blindly apply `OrganizationScope` to every model carrying an `organization_id` column. Every model belongs to exactly one category:

| Category                               | Models                                                                                                              | `OrganizationScope`?  | Notes                                                                                                                                                                                          |
| :------------------------------------- | :------------------------------------------------------------------------------------------------------------------ | :-------------------: | :--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **1. Global identity models**          | `User`, `Passkey`                                                                                                   |        **No**         | Cross-organization identity; users authenticate and discover memberships prior to selecting a tenant.                                                                                          |
| **2. Platform / control-plane models** | `Organization`, `Role`, `Permission` (M2), `OrganizationMembership`, `SupportAccessSession`, `AuditLog`             |        **No**         | Must support pre-tenant organization discovery, platform console governance, support-session lookup, and immutable auditing. Protected explicitly by policies, middleware, and scoped queries. |
| **3. Tenant-owned business models**    | Future HRMS/ATS/payroll/attendance models (and `OrganizationInvitation` when operating inside an org route; see §4) | **Yes (fail-closed)** | Carry non-null `organization_id`, use `BelongsToOrganization`, and enforce composite FKs in PostgreSQL.                                                                                        |

- Preserve organization discovery across all active memberships by adding **`User::activeOrganizations()`**, filtering `organization_memberships.status = 'active'`, `roles.scope = 'organization'`, and `organizations.status = 'active'` (non-soft-deleted).
- Review every existing consumer of `User::organizations()` before changing its behavior so no caller accidentally depends on unfiltered rows; never use unfiltered `User::organizations()` for authorization or switcher UI.

### Decision 3 — Custom Organization Roles

- `public.roles` remains a **read-only global system role catalog** (`is_system = true`, `hyrly_app` holds `SELECT`-only, `roles_id_seq` revoked).
- Keep all 14 system-defined organization roles (`OrganizationRole` enum) plus `platform_super_admin` (`scope = 'platform'`).
- **Defer custom organization roles until M3 or later.**
- When required, introduce a separate tenant-owned `organization_roles` table (`organization_id`, `UNIQUE (organization_id, slug)`, composite FK `(organization_id, id)`). Never insert organization-specific rows into `public.roles`.

### Decision 4 — PostgreSQL Row-Level Security (RLS)

- **Defer `FORCE ROW LEVEL SECURITY` until M3**, introducing it alongside the first tenant-owned HRMS/ATS business tables.
- M3 RLS design must define transaction-local tenant context (`SET LOCAL app.current_organization_id`), test connection reuse and tenant-context cleanup across pooled/persistent connections and failed transactions, and verify `hyrly_app` retains `rolbypassrls = false`.
- Do **not** apply tenant RLS policies blindly to global identity or control-plane tables (`users`, `organizations`, `organization_memberships`, `roles`, `permissions`, `role_permissions`, `support_access_sessions`, `audit_logs`) that require pre-tenant discovery or platform governance.

### Decision 5 — Security Logging vs. Immutable Audit Logs

- **Structured security log channel** (e.g., `Log::channel('security')`) for `authorization.cross_tenant_denied` and repeated authorization denials.
- **Rate-limit and deduplicate** repeated denial events (by actor/IP/path window) so denial traffic can never become an unbounded database-write vector.
- **Immutable `audit_logs`** strictly for meaningful security-sensitive state changes and explicit support-access lifecycle events (`organization.*`, `membership.*`, `support_access.*`, privileged account changes). Never log plaintext tokens, passwords, TOTP secrets, or recovery codes.

### Decision 6 — Organization Switching

- **The organization URL (`/organizations/{organization:slug}/...`) is the authoritative tenant context.**
- **Do not store `active_organization_uuid` as authorization state in the session.** Never trust a cookie, session key, header, or client-supplied `organization_id` for access decisions.
- Validate active org-scoped membership (and `organization.status === 'active'`) before navigating to or serving any organization route.
- Support-access sessions must **never** appear as switchable persistent memberships.
- **Session ID regeneration** happens at authentication and privilege-elevation boundaries (login, password change, support-access elevation) — **not** on every organization navigation (which would break CSRF tokens across simultaneous tabs).
- **Explicitly test simultaneous browser tabs** operating on two different organization URLs to guarantee zero cross-tab contamination.

### Decision 7 — Route Binding & Middleware Ordering

- Use **scoped nested route bindings (`->scopeBindings()`)** on all nested tenant-owned resources so `/organizations/{org-a}/memberships/{org-b-membership}` fails closed with `404`.
- Resolve the `{organization}` parent **before** nested tenant-owned resources.
- **Do not rely on route middleware (`org.access`) running before `SubstituteBindings`** (in Laravel, `SubstituteBindings` runs in the `web` group before route-level middleware).
- Review every tenant-sensitive route for exact binding and authorization order, and always invoke `Gate::authorize(...)` inside controllers on the resolved resource.

---

## 3. Tenant & Organization Boundaries

- **Single PostgreSQL database, strict row-level tenant ownership:** Every tenant-owned business table carries a non-null `organization_id` FK with tenant-leading composite indexes (`(organization_id, created_at)` or domain lookup keys).
- **Composite foreign keys:** Parent-child tenant tables declare `UNIQUE (organization_id, id)` on the parent and reference `(organization_id, parent_id)` from the child so PostgreSQL rejects cross-tenant references independently of Eloquent.
- **Platform vs. tenant separation:** No `Gate::before` bypass for `super_admin`. Verified in `AppServiceProvider`: platform authority stays strictly separate from organization memberships. Cross-tenant inspection occurs solely through explicit, reason-bound, time-limited, 2FA-verified `support_access_sessions`.
- **Non-active / soft-deleted organizations:** Memberships against `suspended`, `archived`, or soft-deleted organizations are denied (`403`/`404`). `organizations.slug` uses a global `UNIQUE (slug)` so soft-deleted slugs stay reserved and cannot be hijacked.
- **Background jobs:** Introduce a `TenantAwareJob` contract requiring explicit `int $organizationId` serialization. Jobs never inherit ambient `TenantContext` from the dispatching HTTP request; `handle()` reloads the `Organization`, validates `status === Active` and not soft-deleted, executes inside `TenantContext::runAs()`, and restores/clears context in `finally`.

### Defense-in-Depth Responsibility Split

- **PostgreSQL-enforced:** `NOT NULL organization_id` FKs, composite FKs, role-scope trigger on `organization_memberships`, domain `CHECK` constraints, `audit_logs` immutability/`TRUNCATE` triggers, `ON DELETE RESTRICT` on `support_access_sessions.organization_id`, restricted `hyrly_app` role (`rolbypassrls = false`), and M3 `FORCE ROW LEVEL SECURITY`.
- **Application-enforced:** `EnsureOrganizationAccess`, `->scopeBindings()`, `app()->scoped` `TenantContext`, fail-closed `OrganizationScope` / `BelongsToOrganization`, `Gate::authorize(...)` policies, and `TenantAwareJob`.
- **Why global scopes cannot be the sole boundary:** `DB::table()`, raw SQL, joins, `withoutGlobalScopes()`, lazy-loaded relationships, and polymorphic morphs bypass Eloquent global scopes. Global scopes are strictly a guardrail against accidental developer omissions, never the sole security boundary.

---

## 4. Organization Membership & Invitations

- Introduce `App\Enums\OrganizationMembershipStatus` (`Active = 'active'`, `Invited = 'invited'`, `Suspended = 'suspended'`) matching the existing PostgreSQL `CHECK` constraint.
- Multi-organization membership and multi-role assignment per org are already supported by `UNIQUE (organization_id, user_id, role_id)`. Role transitions update `status` in place.
- Ownership is intentionally modeled through `organization_memberships` (`organization_owner`) rather than a redundant `organizations.owner_user_id` column, enabling co-owners and clean transfers without dual-source drift.
- **Sole-owner safeguard:** Mirror the sole Platform Super Admin lock using `lockForUpdate()` inside a DB transaction so the last active `organization_owner` of an active organization cannot be suspended, downgraded, or removed.
- **Invitations (`organization_invitations`):**
    - Columns: `organization_id`, normalized `email`, `role_id` (`scope = 'organization'`, guarded by DB trigger), `token_hash` (unique SHA-256 — never plaintext), `invited_by_user_id`, `expires_at`, `accepted_at`, `revoked_at`, timestamps.
    - Partial unique index on pending invitations (`WHERE accepted_at IS NULL AND revoked_at IS NULL`) and `CHECK (expires_at > created_at)`.
    - Acceptance validates token hash, expiry, unrevoked status, active organization, and authenticated verified user email match inside a DB transaction, creating/activating the membership and appending to `audit_logs`.
- **Shared Inertia Props (`HandleInertiaRequests`):** Additive `tenant.*` namespace containing only non-sensitive display summaries:
    - `tenant.organizations`: active memberships via `User::activeOrganizations()` (`uuid`, `name`, `slug`, `status`).
    - `tenant.current`: currently bound route org (`uuid`, `name`, `slug`, `status`, `isSupportAccess`, `supportMode`) or `null` outside org routes.
    - `tenant.permissions`: resolved permission slugs for UI visibility only (never authorization).

---

## 5. Organization-Scoped RBAC & Evaluation

- Normalized tables:
    - `permissions` (`id`, `slug` unique, `scope` CHECK `('platform', 'organization')`, `description`, timestamps).
    - `role_permissions` (`role_id`, `permission_id`, composite PK).
    - Both tables are system-managed via idempotent `PermissionSeeder` (`migrate` profile); `hyrly_app` holds **`SELECT`-only**.

Initial M2 permission catalog (foundation-scoped; zero HRMS/ATS/payroll permissions yet):

| Permission Slug                | Default System Roles                                                 |
| :----------------------------- | :------------------------------------------------------------------- |
| `organization.view`            | All 14 organization roles                                            |
| `organization.settings.update` | `organization_owner`, `organization_admin`                           |
| `memberships.view`             | `organization_owner`, `organization_admin`, `hr_admin`, `hr_manager` |
| `memberships.invite`           | `organization_owner`, `organization_admin`, `hr_admin`               |
| `memberships.role.assign`      | `organization_owner`, `organization_admin`                           |
| `memberships.suspend`          | `organization_owner`, `organization_admin`, `hr_admin`               |
| `audit.view`                   | `organization_owner`, `organization_admin`                           |

### Escalation Rules & Query Efficiency

- Actors may assign only `scope = 'organization'` roles.
- Non-owners (`organization_admin`, `hr_admin`) cannot grant, modify, or revoke `organization_owner`.
- Users cannot self-elevate their own role assignments.
- Under `read_only` support access, mutating permissions are suppressed regardless of target role.
- **Zero RBAC N+1:** Cache a per-request `(user_id, organization_id)` role-slug and permission-slug map inside the `app()->scoped` `TenantContext` instance. The first check executes one query; subsequent `hasOrganizationRole()`, `hasOrganizationPermission()`, policy checks, and Inertia `tenant.permissions` read from memory. Invalidate immediately on any membership/role mutation in the same request.

### Policies

- Extend `OrganizationPolicy` with `updateSettings`, `viewMembers`, `inviteMember`, `assignRole`, `suspendMember`, and `viewAuditLogs` backed by `hasOrganizationPermission()`.
- Add `OrganizationMembershipPolicy` and `OrganizationInvitationPolicy` enforcing `$resource->organization_id === $organization->id` and escalation guards.

---

## 6. Adversarial Security Testing (PostgreSQL 18 Only)

All security tests must execute against **PostgreSQL 18** (never SQLite) with the restricted `hyrly_app` security gate passing:

1. **Cross-tenant record access by ID / scoped bindings:** Member of Org A requesting Org B membership/invitation ID under `/organizations/org-a/...` returns `404`; direct `/organizations/org-b/...` returns `403`.
2. **Cross-tenant relationship manipulation:** Attempt to persist a tenant-owned child referencing a parent from Org B fails at both the application layer (`\LogicException`) and PostgreSQL composite FK layer.
3. **Unscoped Eloquent queries:** Querying a `BelongsToOrganization` model with no `TenantContext` throws `\LogicException` rather than leaking rows across tenants.
4. **Queue job & worker context leakage:** Sequential jobs for Org A then Org B (including when Org A's job throws an exception) verify `TenantContext` restores/clears in `finally` and Org B never observes Org A context.
5. **Simultaneous browser tabs:** Requests interleaved between `/organizations/org-a/...` and `/organizations/org-b/...` under the same authenticated session stay strictly isolated with valid CSRF tokens and zero session-based tenant bleed.
6. **Unauthorized organization switching & support sessions:** Navigating to an org without membership returns `403`; support sessions never persist into switchable org lists; `read_only` support sessions reject mutations and log `support_access.write_denied`.
7. **Suspended/invited memberships & non-active orgs:** Immediate `403` for `invited`/`suspended` memberships and `suspended`/`archived`/soft-deleted organizations; `User::activeOrganizations()` excludes them.
8. **Role escalation & platform-role separation:** `organization_admin` cannot grant `organization_owner`; self-elevation blocked; direct SQL `INSERT`/`UPDATE` assigning `platform_super_admin` in `organization_memberships` fails PostgreSQL trigger; `super_admin` with no membership or active support session is denied on every tenant route/policy (no `Gate::before`).
9. **Sole-owner lockout safeguard:** Downgrading, suspending, or removing the last active `organization_owner` fails safely under `lockForUpdate()`.
10. **Security denial logging bounds:** Repeated cross-tenant denials emit rate-limited, deduplicated events to the structured `security` log channel and do **not** flood `audit_logs`.
11. **Runtime-role least-privilege gate:** `hyrly:verify-db-security` blocks `INSERT`/`UPDATE`/`DELETE`/`TRUNCATE` on `permissions` and `role_permissions`, blocks DDL on `organization_invitations`, and verifies the `organization_memberships` role-scope trigger.

---

## 7. Audit Events

Append immutable `audit_logs` records only for meaningful governance/security state changes:

- `organization.created`, `organization.updated`, `organization.status_changed`
- `membership.invited`, `membership.invitation_revoked`, `membership.invitation_accepted`
- `membership.role_assigned`, `membership.role_revoked`
- `membership.suspended`, `membership.reactivated`
- Existing `support_access.*` events remain intact.

Store actor/target snapshots in `metadata` JSONB so historical evidence survives future renames or deletions.

---

## 8. Migration Strategy & Backward Compatibility

1. **Additive-only migrations** (executed exclusively via `migrate` profile; zero destructive resets of `hyrly` dev DB):
    - Migration A: Create `permissions` and `role_permissions` tables (`scope` CHECK).
    - Migration B: Create `organization_invitations` table (`token_hash` unique, partial unique index on pending invites, expiry CHECK).
    - Migration C: Add PostgreSQL `BEFORE INSERT OR UPDATE` trigger on `organization_memberships` (and `organization_invitations`) rejecting `roles.scope <> 'organization'`.
    - Migration D: Explicitly grant minimal `hyrly_app` privileges (`SELECT`-only on `permissions` and `role_permissions`; `SELECT, INSERT, UPDATE, DELETE` only on `organization_invitations`; revoke `TRUNCATE`/`REFERENCES`/`TRIGGER` and unneeded sequence grants). Remember migration `000005` did not configure `ALTER DEFAULT PRIVILEGES`.
2. **Idempotent seeders:** `PermissionSeeder` uses `updateOrCreate()` / `syncWithoutDetaching()` without altering existing `RoleSeeder` rows.
3. **Reversibility:** Every migration implements a clean `down()` tested on `hyrly_testing`.
4. **Compatibility:** Existing routes (`/dashboard`, `/platform`, `/organizations/{organization}`) retain their URLs and existing Inertia prop contracts (`tenant.*` is additive). All new M2 UI reuses the M1 6-tier glassmorphism system.

---

## 9. Final M2 Implementation Sequence

1. **M2.1 — Scoped `TenantContext`, Fail-Closed `OrganizationScope` & `User::activeOrganizations()`** (**IMPLEMENTED — uncommitted, awaiting review**)
    - **Actual implementation decisions:**
        - `app/Services/TenantContext.php` registered via `$this->app->scoped(TenantContext::class)` in `AppServiceProvider::register()`. Validates org persistence, non-soft-deleted, `Active` status (or matching active `SupportAccessSession` for non-deleted inspection), and restores prior context in `try/finally` via `runAs()`. No generic public bypass helper.
        - `app/Enums/OrganizationMembershipStatus.php` (`active | invited | suspended`); cast on `OrganizationMembership::$status` while keeping legacy `STATUS_*` constants for backward compatibility.
        - `app/Models/Scopes/OrganizationScope.php` & `app/Models/Concerns/BelongsToOrganization.php` strictly for Category 3 tenant-owned models (throws `\LogicException` on unset context, mismatched `organization_id` on create/update, and cross-tenant reassignment).
        - `app/Contracts/TenantAwareJob.php` & `app/Jobs/Concerns/RunsInTenantContext.php` serialize scalar IDs, reload/validate active org and continued membership (or explicit system actor), and execute inside `TenantContext::runAs()`.
        - `User::activeOrganizations()` added using a subquery on `roles.scope = 'organization'` + `distinct()` (zero duplicate rows on multi-role memberships; zero direct `User::organizations()` consumers found).
        - `bootstrap/app.php` priority list explicitly orders `EnsureUserIsActive` → `EnsureEmailIsVerified` → `EnsureTwoFactorEnforced` → `EnsureOrganizationAccess` → `SubstituteBindings`. `EnsureOrganizationAccess` resolves slug strings before `SubstituteBindings` and wraps `$next($request)` in `TenantContext::runAs()`. `routes/web.php` adds `->scopeBindings()` on `/organizations/{organization}`.
        - **Support-access Option A hardening:** Additive migration `2026_12_30_000001_add_verification_evidence_to_support_access_sessions.php` adds non-fillable `two_factor_verified_at` and `verification_method` with PostgreSQL `CHECK` constraints. `SupportAccessIssuer::issueWithTotp()` requires an active `Platform Super Admin`, rate-limited fresh Fortify TOTP verification (`verifyKeyNewer` anti-replay; never logged/persisted), and atomically writes `support_access_sessions` + matching immutable `support_access.initiated` audit evidence. `TenantContext::resolveVerifiedSupportAccessSession()` and `User::activeSupportAccessFor()` require persisted verification evidence, freshness window (`verification_max_age_seconds`), active `super_admin` actor, confirmed 2FA enrollment, and matching `audit_logs` metadata.
        - `phpstan.neon` retains a single narrowly scoped `trait.unused` ignore for `BelongsToOrganization.php` (`RunsInTenantContext.php` ignore removed now that `TenantJob` and `SystemTenantJob` consume it).
        - Verified via `TenantContextIsolationTest.php` and `SupportAccessVerificationTest.php` against PostgreSQL 18.

2. **M2.2 — Permission Catalog, Role-Scope Triggers & Runtime Grants**
    - Additive migrations for `permissions`, `role_permissions`, PostgreSQL role-scope trigger on `organization_memberships`, minimal `hyrly_app` grants/revokes, `PermissionSeeder`, and extended `hyrly:verify-db-security` probes.

3. **M2.3 — Memoized RBAC Resolver, Policies, Safeguards & Security Log Channel**
    - Request-scoped permission map on `TenantContext`, `User::hasOrganizationPermission()`, expanded `OrganizationPolicy` (no `Gate::before`), `OrganizationMembershipPolicy`, sole-owner `lockForUpdate()` guard, structured rate-limited `security` denial log channel, and immutable governance `audit_logs` events.

4. **M2.4 — URL-Authoritative Organization Switching & Shared Inertia Props**
    - Validate membership before navigation (no session `active_organization_uuid` authorization state), additive `tenant.*` Inertia props, sidebar org switcher UI reusing M1 glass tokens, and multi-tab simultaneous-org isolation tests.

5. **M2.5 — Membership & Invitation Flows**
    - `organization_invitations` migration/model/policy/grants, role-scope trigger on invitations, member list, invite/revoke/accept, role assign/revoke, and suspend/reactivate UI.

6. **M2.6 — Adversarial Cross-Tenant PostgreSQL Suite & Audit**
    - Complete §6 adversarial matrix against PostgreSQL 18, `make security-gate`, Pint, PHPStan Level 7, `tsc --noEmit`, `vp check`, `vp build`, and targeted visual QA.

---

## 10. Architecture Red-Team Findings (Resolved Summary)

| Finding                                                            | Resolution Frozen                                                                                                 |
| :----------------------------------------------------------------- | :---------------------------------------------------------------------------------------------------------------- |
| `singleton` wording risked Octane/worker tenant leakage            | Decision 1: `app()->scoped` + `try/finally` `runAs()` + no generic bypass helper                                  |
| Global scope mistaken for sole boundary / silent null-context leak | Decision 1 & 2: strict `\LogicException` fail-closed + Category 1/2/3 classification + PG constraints (RLS in M3) |
| Middleware priority hazard with `SubstituteBindings`               | Decision 7: scoped nested bindings (`->scopeBindings()`) resolving `{organization}` first                         |
| `User::organizations()` leaks non-active memberships               | Decision 2: `User::activeOrganizations()` + review of existing callers                                            |
| `organization_memberships` allows `platform`-scoped roles in DB    | §8 Migration C: PostgreSQL `BEFORE INSERT OR UPDATE` trigger + gate probe                                         |
| Custom org roles conflict with `public.roles` (`000006` grants)    | Decision 3: `public.roles` remains read-only catalog; custom roles deferred to `organization_roles` (M3+)         |
| Missing `ALTER DEFAULT PRIVILEGES` for future tables               | §8 Migration D: explicit per-migration `hyrly_app` grants/revokes + `hyrly:verify-db-security`                    |
| RLS complexity on control-plane tables                             | Decision 4: defer `FORCE ROW LEVEL SECURITY` until M3 business tables                                             |
| Repeated RBAC queries (N+1)                                        | §5: per-request memoized permission map inside `app()->scoped` `TenantContext`                                    |
| Session `active_organization_uuid` & CSRF multi-tab conflicts      | Decision 6: URL is sole truth; no session auth state; regenerate on auth/elevation only                           |
| Denial-log flooding vector on immutable `audit_logs`               | Decision 5: rate-limited/deduplicated structured `security` log channel; `audit_logs` for state changes only      |
| Simultaneous-tab & worker leakage test coverage                    | §6: explicit multi-tab, queued-job exception, and PostgreSQL-only adversarial tests                               |

No M2 implementation has started.
