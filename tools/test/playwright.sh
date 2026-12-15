#!/usr/bin/env bash
# npm run test:desktop / test:mobile / test:all — Playwright from ./node_modules or BITSTREAM_E2E_NODE_MODULES.
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/env.sh"
cd "$BITSTREAM_ROOT"
if [ -x node_modules/.bin/playwright ]; then
    exec node_modules/.bin/playwright test --trace off "$@"
fi
if [ -n "${BITSTREAM_E2E_NODE_MODULES:-}" ] && [ -x "$BITSTREAM_E2E_NODE_MODULES/.bin/playwright" ]; then
    export NODE_PATH="$BITSTREAM_E2E_NODE_MODULES"
    exec "$BITSTREAM_E2E_NODE_MODULES/.bin/playwright" test --trace off "$@"
fi
echo "Playwright is not installed: run 'npm install' and 'npx playwright install chromium' (see CONTRIBUTING.md)." >&2
exit 1
