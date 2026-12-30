# HYRLY Design Identity — Heavy Glassmorphism, Anti-Template Execution

Heavy glassmorphism is a core, non-negotiable visual characteristic of HYRLY. Surfaces must feel physically layered, optically diffused, and deliberately engineered — never flat SaaS boilerplate, and never generic AI-generated neon dashboards.

## Elevation Architecture (6 Distinct Optical Tiers)

| Tier  | Utility Class                                  | Surface Role                                        | Blur / Saturation           | Visual Treatment                                                                                                                                              |
| :---- | :--------------------------------------------- | :-------------------------------------------------- | :-------------------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| **0** | `.hyrly-canvas` / `.hyrly-auth-backdrop`       | Diffused workspace & auth atmosphere                | —                           | Restrained mineral-slate / obsidian-graphite (dark) and cool alabaster-silver (light) broad tonal diffusion. No floating blobs or loud purple/blue gradients. |
| **1** | `.hyrly-glass-recessed`                        | Form inputs, metadata strips, inline wells          | `blur(10px)`                | Lower luminance with subtle inset shadow so controls sit physically _inside_ the glass plane.                                                                 |
| **2** | `.hyrly-glass-content`                         | Primary workspace sheets, structured forms, ledgers | `blur(22px) saturate(140%)` | Controlled translucency, crisp hairline border, delicate top-edge specular highlight, measured ambient drop shadow.                                           |
| **3** | `.hyrly-glass-nav` / `.hyrly-glass-header`     | Persistent sidebar rail & top utility chrome        | `blur(30px) saturate(155%)` | Denser, cooler frosted rail clearly separated from content sheets via optical rim and side/bottom shadow.                                                     |
| **4** | `.hyrly-glass-elevated` / `.hyrly-glass-panel` | Auth plates, modals, confirmation dialogs           | `blur(36px) saturate(165%)` | Thickest architectural glass with strong top specular catchlight, double-edge rim, and deep ambient elevation shadow.                                         |
| **5** | `.hyrly-glass-floating`                        | Dropdown menus, popovers, command palettes          | `blur(24px) saturate(170%)` | Higher-opacity frosted lens so menus stay razor-sharp over dense tables and text.                                                                             |

## Composition & Anti-Template Rules

1. **Differentiate every plane:** Navigation, header chrome, workspace sheets, inputs, dialogs, and popovers must never share the same opacity, blur, or border weight.
2. **Structure with hairlines, not card grids:** Prefer asymmetric split sheets, horizontal metric strips with vertical hairline dividers, and compact ledger tables over repetitive 4-box KPI card grids.
3. **Typography restraint:** Keep page titles compact (`20px–22px`, tight tracking), labels crisp (`12px–13px`), and tabular numerals (`tabular-nums`) for metrics and timestamps. Never inflate dashboard headings.
4. **Restrained color:** Neutrals carry 92%+ of the interface. Accents are muted slate-indigo/cool-steel reserved strictly for focus rings, active indicators, and primary CTAs. No neon outlines, no saturated rainbow/purple-blue gradients.
5. **Contrast & accessibility:** Every glass surface guarantees crisp text contrast in both dark and light modes, visible focus rings, and `@media (prefers-reduced-motion: reduce)` handling.
6. **Zero decorative clutter:** No floating geometric orbs, animated blobs, or gratuitous blur stacks that hurt scroll performance.
