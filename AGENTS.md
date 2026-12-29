# AGENTS.md

Repository-wide instructions for BitStream work in this workspace.

## General
- Keep changes minimal and focused on the requested task.
- Do not modify unrelated files or revert user changes.
- Prefer existing project patterns and keep the current UI/behavior stable unless the user explicitly asks for a change.
- **Proactive implementation**: When the user reports an issue, asks why a bug/defect is occurring, or points out a visual or functional problem, do not just explain the cause and stop to ask for permission to apply the fix. Analyze the root cause, implement the fix directly, test/validate it, and then report back what was done.
- **Modularity over monoliths**: When adding a new feature or substantial block of logic, prefer creating a new file (JS module, PHP include, CSS partial, etc.) rather than appending hundreds of lines to an already-large file. Split by concern — one file per feature area is better than one mega-file. Wire the new file in via `wp_enqueue_script`, `require_once`, `@import`, or whatever mechanism the project already uses. Update ARCHITECTURE.md to register the new file.

## Third-party libraries
- Never load scripts, styles, fonts or data from a CDN; bundle them. Emoji are drawn with the bundled Twemoji font: wrap them with `BitStream.parseEmojis(container)` or `BitStream.emojiSpan(char)`, never with images.
- Bundled libraries live in `assets/vendor/<library>/` and are managed only through `tools/vendor/vendor.json` + `node tools/vendor/sync.mjs` — never edit `assets/vendor/` or `includes/vendor-manifest.php` by hand.
- Prefer the latest available release when adding or updating a library. After any change, update README → "Credits & Third-Party Services" and `CHANGELOG.md`.
- Any new external service the plugin contacts must be disclosed in README → "External Services".
- Icons must work with webfont **and** SVG Font Awesome (the site's official Font Awesome plugin may use "SVG with JavaScript", which turns `<i class="fa-…">` into `<svg class="svg-inline--fa">`): CSS rules targeting `i` need a `svg.svg-inline--fa` twin, JS must find icons with `i, svg.svg-inline--fa` and change an icon by replacing the element with a fresh `<i>` (never by setting `className`), and no CSS may rely on Font Awesome pseudo-elements or font-family names. Only use icons available in Font Awesome Free 6.5.2 (`BitStream_Font_Awesome::MIN_VERSION`), or raise that minimum.

## Versioning and release notes
- Do not bump the plugin version unless the user explicitly asks for a version bump.
- Keep `CHANGELOG.md` updated when making user-facing changes.
- If a changelog entry already exists for the current version, add new notes there instead of creating a new version without explicit instruction.
- Never add fixes or changes that affect the current version being developed (that is, if we fix a bug of a new feature introduced on the current unreleased version, do not add it to the changelog because nobody has encountered it yet since it is unreleased).

## Editing, automated testing & self-healing workflow (MANDATORY)
- Validate touched PHP files with `php -l` after changes (via `npm run test:syntax`).
- Test setup and commands are in CONTRIBUTING.md; the suites read `tests/.env` (git-ignored). Never commit `tests/.env` or `tests/.auth/`, and never hard-code credentials, session data or private host names in tests.
- **Continuous Automated Verification**: Always run the automated test suite before completing any turn (`npm test` for broad changes, `npm run test:quick` for backend/syntax, `npm run test:desktop` or `npm run test:mobile` for frontend/responsive work).
- **Proactive Self-Fixing Loop**: If any test fails, do NOT stop to ask the user for permission. Proactively inspect the failure log or captured screenshot, identify the root cause, implement the fix, re-run tests until 100% green, and report back the results.
- **Maintain Test Integrity**: When modifying UI behavior or backend routes, update or add the corresponding tests in `tests/e2e/` or `tests/backend/run-backend-tests.php`.


## Memory and preferences
- If a rule is important for this repository, keep it here as well so it is visible in the workspace.
- **Pre-flight Check**: Before executing any changes, proposing new code, or searching for a function, you must first read ARCHITECTURE.md to locate the relevant files. Use this index to target your file reads precisely, rather than scanning or guessing across the entire workspace.
- **Continuous Documentation**: Whenever you add a new feature, create a new hook, or modify the structural routing of the plugin, you must update ARCHITECTURE.md as part of your final wrap-up. Never leave the index out of sync with the codebase.
- **Avoid Reinventing the Wheel**: Always rely on ARCHITECTURE.md to utilize existing project patterns before building new UI components or backend features.

## Colours & dark mode
- Accent-coloured text and icons use `var(--bitstream-accent-text)` / `var(--bitstream-accent-2-text)`, never `color: var(--bitstream-accent)`: some accents (a theme's yellow) cannot be read as text. `--bitstream-accent` is for fills, borders and tints.
- Never hard-code a colour in BitStream CSS. Use the tokens in `assets/css/bitstream-colors.css`: accent (`var(--bitstream-accent)`, `--bitstream-accent-contrast` for text on accent fills, `-hover`, `-strong`, `-soft`, `-faint`, `-border`, `--bitstream-accent-2`), page (`--bitstream-page`), surfaces (`--bitstream-surface`, `-surface-alt`, `-surface-muted`, `-surface-strong`), borders (`--bitstream-border`, `-border-subtle`, `-border-strong`), text (`--bitstream-heading`, `-text`, `-text-secondary`, `-text-muted`, `-text-subtle`) and status/badge tokens. Translucent accents: `color-mix(in srgb, var(--bitstream-accent) N%, transparent)`. Inline styles in PHP/JS: `var(--bitstream-token, <light literal>)`.
- Dark mode is tokens only: `includes/class-colors.php` prints the dark token set according to Settings → Personalisation → Appearance. Do not add `body.dark-mode`, `.dark-theme` or `@media (prefers-color-scheme: dark)` rules; if a component needs a new colour, add a token (light value in `bitstream-colors.css`, dark value in `BitStream_Colors::dark_tokens()`). Dark mode is a black page with dark grey (`#1c1c1e`) cards and must never redefine the accent tokens. Only always-dark UI (lightbox, media overlays, tooltips, toasts) may use literal colours.
- Where a literal colour is required (PWA manifest, `<meta name="theme-color">`, html-to-image), use `BitStream_Colors::get_accent_hex()` or read the computed token.

## Sizes
- Never write a plain `rem` in BitStream CSS: use `calc(N * var(--bitstream-rem))` (`var(--bitstream-rem)` for 1). Some themes set `html { font-size: 62.5% }`, which would shrink BitStream's text to 10px. Sizes given in `rem` below mean this unit.

## Modal design system
All modals in BitStream use a single unified design. **Always use `bitstream-composer-modal-*` classes** for new modals — do not invent new modal class names.

### Canonical HTML structure
```html
<div class="bitstream-composer-modal bitstream-composer-modal-{name}" hidden>
  <div class="bitstream-composer-modal-backdrop" data-composer-modal-close="{name}"></div>
  <div class="bitstream-composer-modal-dialog" role="dialog" aria-modal="true" aria-label="…">
    <header class="bitstream-composer-modal-header">
      <h3>Title</h3>
      <button type="button" class="bitstream-composer-modal-close" data-composer-modal-close="{name}" aria-label="Close">
        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
      </button>
    </header>
    <div class="bitstream-composer-modal-body">
      <!-- scrollable content -->
    </div>
    <footer class="bitstream-composer-modal-footer">
      <button type="button" class="bitstream-composer-modal-cancel" data-composer-modal-close="{name}">Cancel</button>
      <button type="button" class="bitstream-composer-modal-confirm">Confirm</button>
    </footer>
  </div>
</div>
```

Use `bitstream-composer-modal-dialog-wide` on the dialog div for wider modals (e.g. Drafts).

### Design tokens (do not deviate)
| Token | Value |
|---|---|
| Dialog radius | `20px` |
| Dialog background | `var(--bitstream-surface)` |
| Backdrop | `rgba(0,0,0,0.45)` + `backdrop-filter: blur(4px)` |
| Shadow | `0 24px 60px rgba(0,0,0,0.18)` |
| Header padding | `1rem 1.4rem` |
| Body padding | `1rem 1.4rem 1.2rem` |
| Footer padding | `0.75rem 1.4rem` |
| Header/footer divider | `1px solid var(--bitstream-border-subtle)` |
| Header title color | `var(--bitstream-accent-text)` |
| Input border | `1.5px solid var(--bitstream-border)`, `border-radius: 12px` |
| Input background | `var(--bitstream-surface-alt)` (resting), `var(--bitstream-surface)` (focus) |
| Focus ring | `0 0 0 3px color-mix(in srgb, var(--bitstream-accent) 13%, transparent)` |
| Confirm button | `var(--bitstream-accent)` bg + `var(--bitstream-accent-contrast)` text, `border-radius: 10px`, `box-shadow: 0 4px 14px color-mix(in srgb, var(--bitstream-accent) 22%, transparent)`, hover `var(--bitstream-accent-hover)` + lift `translateY(-1px)` |
| Cancel button | `border: 1.5px solid var(--bitstream-border)`, `border-radius: 10px` |
| Animation | `0.25s cubic-bezier(0.16, 1, 0.3, 1)` spring, from `scale(0.96) translateY(12px)` |

## Mobile: Screen vs Modal

On mobile (`< 1024px`) BitStream has two distinct UI metaphors. **Always pick the right one** when adding new UI.

### Decision rule

| Is this a… | Mobile rendering |
|---|---|
| **Primary task** — composing, editing a bit, cropping an image, browsing drafts / scheduled list | **Screen** |
| **Sub-task / configuration picker** — schedule time, upload media, add rebit URL, edit OG metadata | **Modal popup** |
| **Media viewer** — lightbox | Full-viewport (always, unchanged) |

### Screen (full-viewport slide-up)
Used when the UI is a destination the user navigates *to*, not a quick picker layered over an existing task.

- Takes over the entire viewport — no visible page behind it.
- No rounded corners, no backdrop, no shadow.
- Entry animation: `bitstreamMobileModalIn` (slide up from bottom, `0.28s cubic-bezier(0.32, 0.94, 0.6, 1)`).
- Current screens: **Composer** (also used to edit a bit), **Cropper**, **Drafts list**, **Scheduled list**.

### Modal popup (centred, blurred backdrop)
Used when the UI is a configuration step within an already-active task (e.g. picking a schedule time while composing).

- Floats centred with a blurred backdrop over the current screen.
- `border-radius: 20px`, `box-shadow: 0 24px 60px rgba(0,0,0,0.18)`.
- Entry animation: `bitstreamModalIn` (spring scale, `0.25s cubic-bezier(0.16, 1, 0.3, 1)`).
- Current popups: **Rebit**, **Rebit metadata**, **Media upload**, **Schedule**, any future picker inside the composer.

### Animation keyframes (do not add new ones without reason)
| Keyframe | Use |
|---|---|
| `bitstreamMobileModalIn` | Screen slide-up (screens, top-level full-viewport) |
| `bitstreamModalIn` | Modal popup spring (centred popups, sub-modals) |
| `bitstreamFadeIn` | Simple opacity fade (backdrops, misc) |

### Z-index ladder
Keep the comment block in `assets/css/bitstream/base.css` (`/* Z-INDEX LADDER */`) up to date. Current layers:

| z-index | Element |
|---|---|
| 999 999 | `.bitstream-lightbox` |
| 100 020 | `.bitstream-toast` (messages and Undo) |
| 100 016 | `.bitstream-icon-picker-dialog` (100 015: its `.bitstream-composer-modal-icon-picker` host) |
| 100 010 | `.bitstream-cropper-modal`, `.bitstream-composer-popover`, `.bs-emoji-picker` |
| 100 005 | `.bitstream-bottom-nav` (mobile bottom nav bar) |
| 100 004 | `.bitstream-compose-fab` (mobile compose floating action button) |
| 100 001 | Composer sub-modal popup (mobile), `.bs-editor-autocomplete-popup` |
| 100 000 | `.bitstream-composer` (mobile host), `.bitstream-composer-modal` (desktop) |
| 99 997 | `.bitstream-bottom-sheet` (More sheet drawer) |
| 99 996 | `.bitstream-mobile-screen` (Search screen — full-height above nav) |
|         | `.bitstream-bottom-sheet-backdrop` (More sheet backdrop) |
| 9 999 | `.bitstream-share-popover`, tooltips / dropdowns |

### Drafts & Scheduled list — special note
These live inside `.bitstream-composer` (which acts as a transparent host on mobile) but render as screens, not popups. The CSS overrides in `@media (max-width: 1023px)` under the "Drafts & Scheduled List → SCREEN pattern" comment remove the popup styling and apply the screen pattern. Closing either screen also closes the composer host (intentional — see `closeModal()` in `assets/js/composer/composer-edit.js`).
