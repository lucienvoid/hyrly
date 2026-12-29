# HYRLY — Mission 01.7 Independent Security Closure Verification

**Date:** 2026-12-29  
**Repository:** `/home/lucien/Lucien/ArchLuci/hyrly`  
**Mode:** Strictly read-only (no code, migrations, config, tests, Docker files, existing docs, or database state modified; no secrets printed; no commits or pushes).

---

## Final Verdict: **SECURITY GATE CLOSED**

All High and Medium security findings from Missions 01.1, 01.3, and 01.5 are independently verified as closed on the live Docker + PostgreSQL `18.7` environment. Remaining notes are strictly Low-severity / pre-production E2E items documented below and do not block beginning M2 module work.

---

## 1. Migration Secret Isolation

| Target                                                  | Severity      | Status      | Evidence                                                                                                                                                                                                                                                        |
| :------------------------------------------------------ | :------------ | :---------- | :-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Secret stored outside repository with restrictive perms | High          | **PASS**    | `stat` confirmed `700 lucien:lucien /home/lucien/.config/hyrly` and `600 lucien:lucien /home/lucien/.config/hyrly/db_migration_password`. `find` inside repo returned zero matching files.                                                                      |
| Docker Compose & effective mounts isolate secret        | High          | **PASS**    | `docker inspect hyrly-app-1` shows only `bind : /home/lucien/Lucien/ArchLuci/hyrly -> /var/www/html`. `docker inspect hyrly-postgres-1` shows the secret mounted solely to `postgres` (and `migrate` via `compose.yaml` `secrets:`).                            |
| Secret inaccessible inside running `hyrly-app-1`        | High          | **PASS**    | Inside `hyrly-app-1`: `/run/secrets` (`No such file or directory`), `/home/lucien/.config/hyrly` & `/home/app/.config/hyrly` (`No such file or directory`), `/root/.config/hyrly` (`Permission denied`), `/proc/mounts` matches `NONE`, `.env` grep for `MIGRAT | SECRET_FILE | POSTGRES_`returned`NONE`, `docker inspect`env keys and`/proc/1/environ`keys list only`DB_HOST`, `DB_PASSWORD`, `DB_PORT`, `DB_USERNAME`. |
| Runtime cannot execute privileged migrations            | High          | **PASS**    | `docker compose exec app php artisan migrate:status` failed with `SQLSTATE[42501]: Insufficient privilege: 7 ERROR: permission denied for table migrations`.                                                                                                    |
| Single-developer host boundary                          | Informational | **PARTIAL** | On a local Linux workstation, the host user `lucien` owns both `~/.config/hyrly/db_migration_password` and the repo. In production CI/CD, migration credentials must live in an isolated secret store unreachable from runtime pods/nodes.                      |

---

## 2. PostgreSQL Least Privilege

| Target                                                    | Severity | Status   | Evidence                                                                                                                                                                                                                                                                                                                                                                                                         |
| :-------------------------------------------------------- | :------- | :------- | :--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `hyrly_app` role attributes & memberships                 | High     | **PASS** | `pg_roles`: `rolsuper=f`, `rolcreatedb=f`, `rolcreaterole=f`, `rolreplication=f`, `rolbypassrls=f`, `rolcanlogin=t`. `pg_auth_members`: `0` rows involving `hyrly` or `hyrly_app`.                                                                                                                                                                                                                               |
| Ownership & table/sequence grants                         | Medium   | **PASS** | All `15` public tables are owned by `hyrly`. `hyrly_app` holds `INSERT, SELECT` on `audit_logs`, `SELECT` only on `roles`, zero privileges on `migrations`, `migrations_id_seq`, and `roles_id_seq`, and `SELECT, INSERT, UPDATE, DELETE` (no `TRUNCATE`/`REFERENCES`/`TRIGGER`) on the remaining 12 app tables. `PUBLIC` holds zero table privileges.                                                           |
| All 15 forbidden probes as real `hyrly_app` (rolled back) | High     | **PASS** | Direct `psql -U hyrly_app -d hyrly_testing` inside `BEGIN ... ROLLBACK` confirmed **all 15 blocked**: `SET ROLE hyrly`, `UPDATE audit_logs`, `DELETE audit_logs`, `TRUNCATE audit_logs`, `DISABLE TRIGGER`, `DROP TRIGGER`, `CHANGE OWNER`, `CREATE TABLE`, `ALTER TABLE users`, `SELECT migrations`, `INSERT roles`, `UPDATE roles`, `DELETE roles`, `nextval(migrations_id_seq)`, and `nextval(roles_id_seq)`. |
| Permitted runtime operations                              | High     | **PASS** | `INSERT` + `SELECT` on `audit_logs` succeeded in rollback probe; dev DB `hyrly` retains all `15` seeded roles (`batch 1–4`, `000006` applied).                                                                                                                                                                                                                                                                   |
| Migration `000006` correctness & reversibility            | Low      | **PASS** | Inspected [2026_12_29_000006_tighten_runtime_role_catalog_grants.php](file:///home/lucien/Lucien/ArchLuci/hyrly/database/migrations/2026_12_29_000006_tighten_runtime_role_catalog_grants.php): validates role identifier regex, checks role existence, uses `quoteIdent()`, and cleanly reverses all 3 grants in `down()`.                                                                                      |

---

## 3. Audit Immutability

| Target                                 | Severity      | Status      | Evidence                                                                                                                                                                                                                                                 |
| :------------------------------------- | :------------ | :---------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `UPDATE`, `DELETE`, `TRUNCATE` blocked | High          | **PASS**    | Both triggers exist on `public.audit_logs` (`audit_logs_immutable_trigger` `BEFORE DELETE OR UPDATE FOR EACH ROW` and `audit_logs_no_truncate_trigger` `BEFORE TRUNCATE FOR EACH STATEMENT`). Both runtime grants and triggers block DML and `TRUNCATE`. |
| Trigger/function ownership             | Medium        | **PASS**    | `hyrly_prevent_audit_log_mutation()` is owned by `hyrly`, `prosecdef = f` (`SECURITY INVOKER`). `hyrly_app` cannot disable, drop, or replace triggers or change table ownership.                                                                         |
| Malicious DB superuser / table owner   | Informational | **PARTIAL** | Inherent PostgreSQL trust boundary: a superuser/owner can bypass triggers. Mitigate in production with separate IAM, external log shipping, and least-privilege DB access.                                                                               |

---

## 4. Authentication, 2FA, Passkeys & Sessions

| Target                                                                                 | Severity      | Status             | Evidence                                                                                                                                                                                                                                                                                                                                                                                  |
| :------------------------------------------------------------------------------------- | :------------ | :----------------- | :---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Privileged 2FA enforcement across protected routes                                     | High          | **PASS**           | `dashboard`, `organizations.*`, `platform`, `platform/support-access`, and `DELETE platform/support-access/{session}` all enforce `two-factor.enforced` and `EnsureUserIsActive`.                                                                                                                                                                                                         |
| Concurrent 2FA setup & `force=1` overwrite protection                                  | Medium        | **PASS**           | Inspected [PreventPrivilegedTwoFactorDisable.php](file:///home/lucien/Lucien/ArchLuci/hyrly/app/Http/Middleware/PreventPrivilegedTwoFactorDisable.php#L98-L124): wraps `POST /user/two-factor-authentication` in `DB::transaction()` with `lockForUpdate()`, blocking replacement of confirmed credentials for privileged accounts (any attempt) and non-privileged accounts (`force=1`). |
| Recovery-code consumption & replay rejection                                           | Medium        | **PASS**           | Verified in `Mission016SecurityClosureTest::test_recovery_code_is_consumed_and_cannot_be_replayed` (authenticates once, rotates code out, replay fails).                                                                                                                                                                                                                                  |
| Privileged passkey registration/deletion confirmation & throttling                     | Low           | **PASS / PARTIAL** | 15-minute `auth.password_confirmed_at` window enforced on `user/passkeys*` (`POST`/`DELETE`) and `5/min` rate limit on `DELETE`. **Low note:** non-existent passkey IDs return `404` during `SubstituteBindings` before appended `web` middleware increments the rate limiter (no data exposed).                                                                                          |
| Session revocation & inactive-account enforcement                                      | High          | **PASS**           | `EnsureUserIsActive` protects all `web` routes; `SessionRevocationService` revokes DB sessions and rotates `remember_token` on deactivation and password reset; `SecurityController::update()` calls `$request->session()->regenerate()` before `revokeOtherSessions()`.                                                                                                                  |
| Full signed WebAuthn assertion ceremony & dual-cookie `SESSION_DRIVER=database` replay | Informational | **NOT VERIFIED**   | Requires HTTPS/virtual authenticator and dual-cookie browser E2E harness; keep as pre-production E2E checklist items.                                                                                                                                                                                                                                                                     |

---

## 5. Support Access

| Target                                                                                          | Severity | Status   | Evidence                                                                                                                                                                                                                                                                                                                                                                                  |
| :---------------------------------------------------------------------------------------------- | :------- | :------- | :---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Org scoping, expiration, revocation, confirmed 2FA, `read_only`, method spoofing, audit logging | High     | **PASS** | Verified across `EnsureOrganizationAccess`, `OrganizationPolicy`, `User::activeSupportAccessFor()`, and `SupportAccessController`: `GET`/`HEAD`/`OPTIONS` allowed under `read_only`; `POST`/`PUT`/`PATCH`/`DELETE` and spoofed `POST _method={PUT,PATCH,DELETE}` return `403` and log `support_access.write_denied`; `support_access_sessions.organization_id` uses `ON DELETE RESTRICT`. |

---

## 6. Test Integrity

| Target                                           | Severity      | Status      | Evidence                                                                                                                                                                                                                                                      |
| :----------------------------------------------- | :------------ | :---------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Runtime-role test cannot silently skip           | High          | **PASS**    | `grep` across `tests/Feature/Security/*.php` and `tests/Feature/Platform/*.php` found **zero** `markTestSkipped`, `skipUnless`, `mock`, or `shouldReceive`. `Mission014SecurityHardeningTest` calls `$this->fail(...)` if `DB_RUNTIME_PASSWORD` is absent.    |
| Security gate fails on missing password          | High          | **PASS**    | `docker compose exec -T app php artisan hyrly:verify-db-security` exited `1`: `FAIL: DB_RUNTIME_PASSWORD is missing. This security gate refuses to skip or run as a privileged role.`                                                                         |
| Security gate rejects superuser role             | High          | **PASS**    | Running as `hyrly` exited `1`: `FAIL: Runtime role 'hyrly' unexpectedly has rolsuper=true.`                                                                                                                                                                   |
| Security gate passes as `hyrly_app` on `hyrly`   | High          | **PASS**    | All `15/15` forbidden probes `[BLOCKED]` -> `PASS: Runtime role 'hyrly_app' on database 'hyrly' passed all least-privilege security probes.`                                                                                                                  |
| Simulated / deferred assertions noted accurately | Informational | **PARTIAL** | `PasskeyVerified` rollback test dispatches the event inside a simulated `DB::transaction`, and PHPUnit runs with `SESSION_DRIVER=array` (`DB_CONNECTION=pgsql`, `hyrly_testing`). Both remain clearly documented for pre-production browser E2E verification. |

---

## Unresolved Low / Pre-Production Items (Non-Blocking for M2)

1. **`LOW-04` (Pre-production):** Enable `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, HSTS, CSP, and `frame-ancestors` in production configuration.
2. **Production secret management:** Inject migration credentials via dedicated CI/CD / secret-manager namespace unreachable from runtime pods.
3. **Browser E2E tests (Pre-production):** Run real signed WebAuthn passkey ceremony and dual-cookie `SESSION_DRIVER=database` replay tests.
4. **Low defense-in-depth:** Optional cross-table trigger preventing `roles.scope = 'platform'` inside `organization_memberships`; rate-limiting `404` probes on `DELETE /user/passkeys/{id}`.
5. **Break-glass 2FA recovery CLI:** Add an audited administrative 2FA recovery command before onboarding multiple platform admins in production.
