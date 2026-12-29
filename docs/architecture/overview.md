# HYRLY Architecture Overview

**Owner:** WebspyreTech  
**Architecture style:** Modular monolith (Laravel 13 + Inertia 3 + React 19 + TypeScript + PostgreSQL 18)

## Design Principles

1. **Single deployable unit:** No microservices, no Kubernetes requirement, no second backend framework. Clear internal domain boundaries allow future extraction only if genuinely warranted.
2. **Multi-tenancy before business modules:** Every organization-owned record is explicitly scoped to an `organization_id` and protected by server-side authorization policies, membership checks, and tenant-scoped queries.
3. **Platform authority is separate from organization membership:** WebspyreTech's Platform Super Admin operates at the platform layer and is never automatically made an employee or member of customer organizations.
4. **Database-first infrastructure:** PostgreSQL 18 serves primary data, database-backed queues, sessions, and cache in M0/M1. Redis is omitted until throughput genuinely demands it.
5. **Security by default:** Backend enforcement is mandatory. Frontend visibility is purely UX and never acts as authorization.

## Target Module Layout

```text
app/
├── Concerns/                  # Shared model/validation concerns
├── Console/Commands/          # Protected operational commands (e.g. platform owner provisioning)
├── Http/
│   ├── Controllers/           # Thin Inertia/HTTP controllers
│   ├── Middleware/            # Security, 2FA, platform, tenant, and support-access middleware
│   └── Requests/              # FormRequest validation & normalization
├── Models/                    # Core identity, platform, tenancy, and audit models
├── Policies/                  # Server-side authorization policies (platform vs. tenant)
├── Providers/                 # AppServiceProvider & FortifyServiceProvider
└── Modules/                   # Future business modules (M2+)
    ├── HRMS/                  # Employees, departments, leave (not yet implemented)
    ├── ATS/                   # Jobs, candidates, interviews (not yet implemented)
    ├── Attendance/            # Shifts, check-ins (not yet implemented)
    ├── Payroll/               # Compensation, pay runs (not yet implemented)
    └── Billing/               # Subscriptions, invoices (not yet implemented)
```

## Authentication & Authorization Layers

1. **Identity Layer (`users`):** Global user identity supporting normalized unique `username` and `email`, bcrypt/argon2 password hashing, email verification, password reset, remember-me tokens, and TOTP two-factor authentication (Fortify).
2. **Platform Layer (`users.platform_role`):** Distinct nullable platform role (`super_admin`, `platform_admin`). Platform authority is completely independent of `organization_memberships`.
3. **Organization Layer (`organizations`, `roles`, `organization_memberships`):** Users may belong to multiple organizations with different organization-scoped roles. A single user can be `organization_owner` in Org A and `recruiter` in Org B.
4. **Support Access Layer (`support_access_sessions`, `audit_logs`):** Platform staff cannot silently impersonate or read arbitrary tenant data. Cross-tenant support access requires explicit session initiation, target organization selection, mandatory reason, time expiry, and immutable audit logging.

## Request Lifecycle

- **Public/Auth routes:** Fortify handles login (username or email identifier), rate limiting, registration, password reset, email verification, logout, and 2FA challenge.
- **Platform routes (`/platform/*`):** Require `auth`, `verified`, `platform.access`, and `platform.2fa` (mandatory confirmed 2FA for privileged platform accounts).
- **Organization routes (`/organizations/{organization}/*`):** Require `auth`, `verified`, and active tenant membership **or** an explicit active `support_access_session` scoped to that exact organization.
