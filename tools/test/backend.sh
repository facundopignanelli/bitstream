#!/usr/bin/env bash
# npm run test:backend — the PHP integration suite (runs inside WordPress, from the command line only).
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/env.sh"
bitstream_php tests/backend/run-backend-tests.php
