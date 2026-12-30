# HYRLY — M1 Final Browser Verification Report

- **Date:** 2026-12-30
- **Target URL:** `http://127.0.0.1:8000`
- **Browser:** Brave via direct CDP (`Chrome/158.0.8127.108`, `http://127.0.0.1:9222`)
- **Mode:** Targeted final verification (`scratch/cdp-qa.mjs --targeted`, single tab, one page at a time)
- **Screenshots Captured:** 10 targeted PNGs (`.../7b5923ed-505b-4828-a376-96dee38e14fd/scratch/qa/final-*.png`)
- **Console Errors / Failed Requests (`HTTP >= 400`):** 0 / 0
- **Overall Verdict:** **PASS — Recommended for M1 Closure**

---

## 1. Execution Method & Cleanup

Authenticated through the real UI flow (`/login` → `/two-factor-challenge` with disposable recovery code → `/dashboard`) using temporary local-only QA fixtures with email verification, confirmed 2FA, and `organization_owner` membership on `northwind-health`. No Chrome profile was modified, no `DevToolsActivePort` file was spoofed, no browser subagent was launched, and no parallel builds were run.

### Database Cleanup Verified

After capture, the temporary fixture, membership, organization, session rows, and ephemeral password file were removed:

- `users=0`
- `orgs=0`
- `memberships=0`
- `roles=15`
- `audit_logs=0`
- `support_sessions=0`
- `sessions=0`

---

## 2. Targeted Verification Matrix

| Target                                                                   |  Status  | Actual Evidence                                                                                                                                                                                                                                                                                                                     |
| :----------------------------------------------------------------------- | :------: | :---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1. Glass system — computed `backdrop-filter` (all 6 tiers, dark & light) | **PASS** | Every tier reports real `blur(...) saturate(...)` in `final-metrics.json` (see §3). Standard `backdrop-filter` and `-webkit-backdrop-filter` are both emitted in `public/build/assets/app-h29Ir14d.css`.                                                                                                                            |
| 1b. Glass system — light-mode blur & background diffusion                | **PASS** | Real blur is active and layered separation works cleanly on `/login`, `/dashboard`, and opened dropdowns (`final-login-light.png`, `final-dashboard-light.png`, `final-dropdown-light.png`). Tier 0 canvas diffusion is intentionally restrained/frosted slate (no neon noise).                                                     |
| 2. Platform Console — 390px clipping & selector width                    | **PASS** | `viewportWidth: 390`, `scrollWidth: 390`, `anyClipped: false`. `<select id="organization_id">`, `<input id="reason">`, `<input id="duration_minutes">` all span `left: 33` to `right: 357` (`width: 324`); cards span `16..374` (`final-platform-390.png`). Long option text truncates cleanly.                                     |
| 2b. Platform Console — 768px telemetry layout                            | **PASS** | `gridTemplateColumns: "219.5px 219.5px"` (clean 2×2 grid with cross-hairlines), `activeSupportLabelHeight: 17` (single line), `scrollWidth: 753`, `viewportWidth: 768` (`final-platform-768.png`).                                                                                                                                  |
| 3. Authentication — single `/login` divider                              | **PASS** | `dividers: ["or"]`, `hasOpaquePasskeyPill: false` in both dark and light modes (`final-login-dark.png`, `final-login-light.png`).                                                                                                                                                                                                   |
| 3b. Authentication — `#password` keyboard focus & invalid states         | **PASS** | Dark focus (`final-login-focus-dark.png`): `matchesFocusVisible: true`, `borderColor: oklch(0.62 0.08 254)`, blue ring layered over inset shadow. Light focus: `borderColor: oklch(0.46 0.09 258)`. Invalid focused (`final-login-invalid-focus-light.png`): dark `oklch(0.6 0.19 25)` / light `oklch(0.54 0.21 25)` with red ring. |
| 4. Organization view — breadcrumb & sidebar states                       | **PASS** | Expanded sidebar: `"Northwind Health Systems"` (`final-org-dark.png`). Collapsed sidebar (`sidebarState: "collapsed"`): `"Northwind Health Systems"`.                                                                                                                                                                               |
| 4b. Organization view — dynamic `setLayoutProps` reset                   | **PASS** | SPA navigation via sidebar link from `/organizations/northwind-health` to `/dashboard` reset breadcrumb cleanly to `"Dashboard"`.                                                                                                                                                                                                   |
| 5. Dropdown — real pointer events, `ArrowDown`, `Escape`                 | **PASS** | Both dark & light (`final-dropdown-dark.png`, `final-dropdown-light.png`): `dataState: "open"`, `itemCount: 2`, `backdropFilter: "blur(24px) saturate(1.7)"`, `ArrowDown` focused `A[role="menuitem"]` `"Settings"` (`insideMenu: true`), `Escape` closed menu (`closedAfterEscape: true`).                                         |

---

## 3. Computed Glassmorphism Values (`final-metrics.json`)

| Tier / Selector                                 | Dark `backgroundColor`   | Dark `backdropFilter`       | Light `backgroundColor`     | Light `backdropFilter`      |
| :---------------------------------------------- | :----------------------- | :-------------------------- | :-------------------------- | :-------------------------- |
| Tier 0 `.hyrly-canvas` / `.hyrly-auth-backdrop` | `rgb(11, 15, 23)`        | `none`                      | `rgb(230, 235, 242)`        | `none`                      |
| Tier 1 `.hyrly-glass-recessed`                  | `rgba(6, 9, 15, 0.56)`   | `blur(10px) saturate(1.25)` | `rgba(226, 232, 240, 0.48)` | `blur(10px) saturate(1.2)`  |
| Tier 2 `.hyrly-glass-content`                   | `rgba(18, 24, 36, 0.52)` | `blur(22px) saturate(1.45)` | `rgba(255, 255, 255, 0.62)` | `blur(22px) saturate(1.4)`  |
| Tier 3 `.hyrly-glass-nav`                       | `rgba(13, 18, 28, 0.68)` | `blur(30px) saturate(1.55)` | `rgba(246, 248, 252, 0.74)` | `blur(30px) saturate(1.55)` |
| Tier 3 `.hyrly-glass-header`                    | `rgba(14, 19, 29, 0.58)` | `blur(26px) saturate(1.5)`  | `rgba(248, 250, 253, 0.66)` | `blur(26px) saturate(1.5)`  |
| Tier 4 `.hyrly-glass-elevated`                  | `rgba(16, 22, 34, 0.66)` | `blur(36px) saturate(1.65)` | `rgba(255, 255, 255, 0.74)` | `blur(36px) saturate(1.65)` |
| Tier 5 `.hyrly-glass-floating` / dropdown       | `rgba(20, 27, 41, 0.84)` | `blur(24px) saturate(1.7)`  | `rgba(255, 255, 255, 0.86)` | `blur(24px) saturate(1.7)`  |

> Note: Chromium/Brave (`Chrome/158`) exposes standard `getComputedStyle(el).backdropFilter` directly and omits the legacy `webkitBackdropFilter` JS property (`undefined`), while the production stylesheet emits both `-webkit-backdrop-filter` and `backdrop-filter` for Safari compatibility.

---

## 4. Minor Observations (Non-Blocking)

- In the light-mode `/login` capture (`final-login-light.png`), `#password` remained focused from the preceding dark-theme Tab check because the script captured the screenshot before calling `blur()`, and `light.resting.boxShadow` read mid-transition before the ring faded out. Dark `resting` vs `focused` vs `invalidFocused` and light `focused` vs `invalidFocused` all confirmed crisp ring and border transitions.
- Light-mode `.hyrly-canvas` background gradients are intentionally very subtle; content sheets read as refined frosted glass over light slate. Increasing gradient contrast slightly in a future design pass is optional, not an M1 blocker.

---

## 5. Sequential Final Checks

Run one at a time after browser testing (see session command output):

| Check                                      | Result                                                                     |
| :----------------------------------------- | :------------------------------------------------------------------------- |
| `npm run types:check` (`tsc --noEmit`)     | **PASS** (0 errors)                                                        |
| `npm run check` (`vp check`)               | **PASS** (`87` files formatted, `66` files with 0 warnings/errors)         |
| `docker compose exec -T app npm run build` | **PASS** (`1.29s`, `2340` modules, `public/build/assets/app-BpjAdxyP.css`) |

---

## 6. Recommendation

All 5 targeted verification areas **PASS** with zero console errors, zero failed network requests, and a verified clean database. **Recommend M1 closure** pending user approval.

No commits, no pushes, and no M2 work started.
