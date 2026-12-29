# Multi-Tenancy & Authorization Model

## Isolation Strategy

HYRLY uses a **shared PostgreSQL database with mandatory row-level tenant ownership (`organization_id`)**:

- Every future organization-owned table must include a non-null `organization_id` foreign key indexed for tenant-leading queries (e.g. `(organization_id, created_at)`).
- Tenant-owned records should use composite foreign keys where appropriate so a record in Org A can never reference a parent record in Org B.
- All Eloquent queries against organization-owned models must be explicitly scoped via tenant context middleware and a reusable `BelongsToOrganization` scope/trait (added as business modules are introduced).
- PostgreSQL Row-Level Security (RLS) is supported by PostgreSQL 18 and will be evaluated as defense-in-depth alongside application policies once HRMS/ATS tables are introduced.

## Platform Role vs. Organization Roles

### Platform Roles (`users.platform_role`)

| Slug             | Purpose                                                                                                                                                                                  |
| :--------------- | :--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `super_admin`    | Platform owner authority (WebspyreTech). Manages all organizations, platform admins, subscriptions/billing, platform config, system health, support access, and administrative recovery. |
| `platform_admin` | Delegated platform operator (restricted from granting/revoking `super_admin` without owner privileges).                                                                                  |

- Platform roles are stored separately from organization memberships.
- **Never** granted automatically by email match during registration or login.
- Initial `super_admin` is provisioned solely through the protected, idempotent Artisan command `hyrly:provision-platform-owner`.
- **Mandatory 2FA:** Privileged platform accounts are redirected to security setup until TOTP two-factor authentication is enabled **and** confirmed.

### Organization-Scoped Roles (`roles` table, `scope = 'organization'`)

Users may belong to multiple organizations with distinct roles via `organization_memberships`:

- `organization_owner` — Organization Owner
- `organization_admin` — Organization Admin
- `hr_admin` — HR Admin
- `hr_manager` — HR Manager
- `hr_executive` — HR Executive
- `recruiter` — Recruiter
- `interviewer` — Interviewer
- `payroll_officer` — Payroll Officer
- `attendance_manager` — Attendance Manager
- `department_manager` — Department Manager
- `team_lead` — Team Lead
- `employee` — Employee
- `finance_officer` — Finance Officer
- `client_hiring_manager` — Client Hiring Manager

The platform role `platform_super_admin` is also represented in the canonical role catalog (`scope = 'platform'`) for clear governance, while runtime platform privilege checks strictly use `users.platform_role`.

## Customer Support Access (Anti-Silent-Impersonation)

Cross-tenant access by platform staff must satisfy all invariants:

1. **Explicit initiation:** Platform Super Admin must create a `support_access_sessions` record naming an active, non-deleted target `organization_id` (`Rule::exists()->whereNull('deleted_at')`).
2. **Mandatory reason:** Non-empty justification (minimum 10 characters, enforced by both validation and PostgreSQL `CHECK` constraint).
3. **Time-limited:** `expires_at` is mandatory (`15–240` minutes, default `60`, plus PostgreSQL `CHECK (expires_at > started_at)`).
4. **Explicit access mode:** Defaults to `read_only` (`mode IN ('read_only', 'read_write')`). Read-only sessions block non-safe HTTP methods (`POST`/`PUT`/`PATCH`/`DELETE`) with `403` and log `support_access.write_denied`.
5. **Confirmed 2FA required:** Enforced centrally inside `User::activeSupportAccessFor()` (covering both `EnsureOrganizationAccess` and `OrganizationPolicy::view()`).
6. **Revocable & auditable:** Any active Platform Super Admin may immediately revoke a session for incident response (`ended_at`, `ended_by_user_id`), logging both initiating and revoking actors. Creation, use, denied writes, and revocation append to immutable `audit_logs`.
7. **Evidence preservation:** `support_access_sessions.organization_id` uses `ON DELETE RESTRICT` so hard-deleting an organization cannot erase support evidence. `audit_logs` is append-only at both the Eloquent layer (`updating`/`deleting` throw `\LogicException`) and PostgreSQL layer (`audit_logs_immutable_trigger`). Historical IDs on `audit_logs` are preserved without `ON DELETE SET NULL` rewrites.
8. **No silent access:** Requests to tenant routes without either active org-scoped membership (for an `active` organization) or an active, unexpired, unrevoked, 2FA-verified support session for that exact organization return `403 Forbidden`.

## Authentication, Session & Account Lifecycle Safeguards

- **Passkeys & Active Status:** `Passkeys::authorizeLoginUsing()` rejects disabled accounts (`is_active = false`). `EnsureUserIsActive` runs across authenticated web routes to immediately evict deactivated users holding stale sessions (`403` JSON for API, redirect to login for browsers).
- **Session Revocation:** `SessionRevocationService` revokes all DB sessions and rotates `remember_token` on account deactivation (including direct `User` saves toggling `is_active` to `false`) and on password reset. Password changes revoke all other active DB sessions while preserving the current session.
- **Privileged Account Safeguards:** `PreventPrivilegedTwoFactorDisable` blocks self-service `DELETE /user/two-factor-authentication` for accounts requiring 2FA enforcement. `ProfileController::destroy()` uses row-level locking (`lockForUpdate()`) to prevent deleting the sole active Platform Super Admin. `is_active` and `platform_role` are excluded from `User::$fillable`.
- **Password Policy:** Centralized via `Password::defaults()` in `AppServiceProvider` (min 12 chars, mixed case, numbers, symbols; `uncompromised()` in production).

## Queue & Background Job Context

Future queued jobs operating on tenant data must serialize `organization_id` explicitly on the job payload and validate/restore tenant context inside `handle()`. Workers never assume a global HTTP session.
