#!/usr/bin/env bash
# npm run test:syntax — `php -l` on every PHP file of the plugin.
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/env.sh"
cd "$BITSTREAM_ROOT"
status=0
while IFS= read -r file; do
    bitstream_php "$file" -l >/dev/null || { echo "Syntax error: $file"; status=1; }
done < <(find includes -name '*.php'; ls ./*.php | sed 's|^\./||')
[ "$status" -eq 0 ] && echo 'PHP Syntax OK'
exit "$status"
