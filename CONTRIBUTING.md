# Contributing to BitStream

Thanks for helping! Bug reports, ideas, documentation and code are all welcome. This guide covers
how the code is organised, how to set up a test site, how to run the test suites, and what a pull
request needs.

For a larger change, open an issue first to agree on the approach before you write the code.

## Before you start

- **[ARCHITECTURE.md](ARCHITECTURE.md)** is the map of the codebase: every file, class, hook and
  test is listed there. Read it to find the code you need, and update it when you add or move
  something.
- **[AGENTS.md](AGENTS.md)** holds the project rules (they apply to people as much as to AI
  assistants). The ones that trip people up most:
  - Colours only through the `--bitstream-*` tokens in `assets/css/bitstream-colors.css`; no
    hard-coded colours and no separate dark-mode rules.
  - New modals use the `bitstream-composer-modal-*` design system.
  - Icons must work with both the Font Awesome webfont and its "SVG with JavaScript" mode.
  - No CDNs: libraries are bundled in `assets/vendor/` and managed only with
    `tools/vendor/vendor.json` + `npm run vendor:sync`.
  - New features go in new files rather than growing the large ones.
- **[CHANGELOG.md](CHANGELOG.md)**: add user-facing changes under the version in development. Don't
  log fixes to bugs that were never released.
- Don't change the plugin version; that happens at release time (`readme.txt` → `Stable tag` too).

## Setting up a test site

The tests create and delete users, bits and settings, so **use a throwaway WordPress site, never a
real one**. Any local setup works (Docker, [wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/), LocalWP…).
The suites are currently run against WordPress 7.2 and PHP 8.2. They were last run against the oldest
supported version (WordPress 5.8, PHP 7.4) in December 2026, with the Twenty Twenty-One theme.

1. Put this repository in the site's `wp-content/plugins/bitstream/` and activate **BitStream**.
2. Use pretty permalinks (*Settings → Permalinks → Post name*).
3. Create a page with the slug `bitstream` containing the shortcode `[bitstream infinite_scroll="true"]`.
4. Create an administrator account just for the tests.
5. PHP needs the Imagick extension (image tests) and OpenSSL (push-notification tests).
   Some browser tests fetch public posts from Mastodon, Bluesky and other sites, so the site needs
   internet access.

## Configuring the tests

```sh
cp tests/.env.example tests/.env
```

Fill in `tests/.env` (it is git-ignored):

| Variable | What it is |
|---|---|
| `BITSTREAM_E2E_URL` | Address of the test site, e.g. `http://localhost:8080` |
| `BITSTREAM_E2E_USER` / `BITSTREAM_E2E_PASS` | The test administrator |
| `BITSTREAM_WP_CONTAINER` | Docker container running the site's PHP; leave empty to use your local `php` |
| `BITSTREAM_WP_USER` | User the PHP tests run as inside that container (default `www-data`, the web server's, so files they make stay writable for the site) |
| `BITSTREAM_WP_PLUGIN_DIR` | Plugin path inside that container (default `/var/www/html/wp-content/plugins/bitstream`) |

The other variables in `tests/.env.example` are optional. Values already set in your shell take
precedence over the file.

**Never commit `tests/.env` or `tests/.auth/`.** The first browser test run logs in and saves the
session in `tests/.auth/admin.json`; anyone with that file is logged in as your test administrator.
Both are in `.gitignore`. Delete `tests/.auth/admin.json` to force a new login.

## Running the tests

Install the browser test runner once:

```sh
npm install
npx playwright install chromium
```

| Command | Runs |
|---|---|
| `npm run test:syntax` | `php -l` on every plugin PHP file |
| `npm run test:backend` | The PHP integration suite (`tests/backend/run-backend-tests.php`, inside WordPress) |
| `npm run test:quick` | Syntax + backend |
| `npm run test:desktop` | All browser tests at desktop size (`tests/e2e/`) |
| `npm run test:mobile` | The mobile-layout browser tests |
| `npm test` | Syntax + backend + desktop |
| `npm run audit:ux` | The UX audit (`tests/ux/`, 15–25 minutes): writes a report, see below |

Run `npm test` before you open a pull request, and `npm run test:mobile` too if you changed
anything visible on phones. All tests must pass.

Notes:
- The backend suite only runs from the command line; opened in a browser it returns 404.
- Browser tests run one at a time against the same site, so don't use the site while they run.
- Screenshots of failures go to `test-results/` (or `BITSTREAM_E2E_OUTPUT_DIR`).

## The UX audit

`npm run audit:ux` uses the site like people do — every page at four screen sizes, light and dark,
logged in and out, every menu, sheet and dialog, common actions timed, a slow phone — and writes
`report.md` (findings and measurements), `report.json` and a screenshot gallery `index.html` to
`test-results/ux-report/` (or `BITSTREAM_E2E_OUTPUT_DIR/ux-report/`, or `BITSTREAM_UX_REPORT_DIR`).
It fails on errors (JavaScript errors, broken layouts, a layer covered by something else, speed over
`tests/ux/budgets.json`); warnings (accessibility, the theme's text on BitStream pages, a slow phone)
are for you to judge. Look through the screenshots too: they show what no check measures. When the
audit finds a bug that a check can describe, add that check to `tests/e2e/` (the probes in
`tests/e2e/layout-probes.ts` cover layers, layout, tap targets and contrast). The report has
screenshots of the administrator's screens: don't put it anywhere public.

## Scripts, styles and the release zip

- BitStream's files are listed, in load order, in `bitstream.php`: `STYLE_PARTS` (with
  `WRITER_STYLE_PARTS`, which visitors don't get) and `READER_SCRIPTS`, `WRITER_SCRIPTS`,
  `ADMIN_SCRIPTS`. Add a new script or stylesheet to the right list, or the backend tests and the
  release build fail.
- Visitors get only the reading parts; keep anything they see (feed cards, the share popover,
  the More sheet…) out of the writer files.
- `npm run build:zip` makes the release zip. It adds minified bundles of those lists
  (`tools/build/assets.mjs`, needs `npm install`) to the zip only; your working copy always loads
  the source files, so there is nothing to rebuild while you work. To try the bundles on a test
  site, run `node tools/build/assets.mjs` and delete `assets/build/` afterwards (it is
  git-ignored); `SCRIPT_DEBUG` turns them off.

## Writing tests

- **PHP behaviour** (AJAX handlers, permissions, rendering, data): add assertions to
  `tests/backend/run-backend-tests.php` in a new section. Use `bs_sec_ajax()` to call AJAX handlers
  as a given user, make your own users and bits, and delete them at the end of the section (users
  created by the suite are also removed if it crashes).
- **Anything in the browser**: add a numbered spec in `tests/e2e/` and clean up what it creates.
- For a bug fix, write the test first and check that it fails without your fix.
- List new specs and backend sections in ARCHITECTURE.md.

## Pull requests

- Branch from `main` and keep each pull request to one change.
- Explain what it fixes or adds and how you tested it; for visible changes, add a screenshot.
- Include tests (see above), and make sure `npm test` passes.
- Update ARCHITECTURE.md and CHANGELOG.md in the same pull request.
- If the plugin starts contacting a new outside service, disclose it in README → "External Services"
  and in `readme.txt` → "External services".

## Reporting security issues

Please don't open a public issue for a security problem. Report it privately through the
repository's **Security** tab (*Report a vulnerability*), and allow time for a fix before disclosing
it.
