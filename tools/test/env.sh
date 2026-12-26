#!/usr/bin/env bash
# Shared by the test scripts: loads tests/.env (git-ignored; see tests/.env.example).
BITSTREAM_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
# Variables already set in the shell win over the file. Quote values that contain spaces.
if [ -f "$BITSTREAM_ROOT/tests/.env" ]; then
    while IFS= read -r line || [ -n "$line" ]; do
        [[ "$line" =~ ^[[:space:]]*([A-Z0-9_]+)=(.*)$ ]] || continue
        key="${BASH_REMATCH[1]}"
        [ -n "${!key+x}" ] && continue
        eval "export $key=${BASH_REMATCH[2]}"
    done < "$BITSTREAM_ROOT/tests/.env"
fi

# Runs PHP for a plugin-relative path, in BITSTREAM_WP_CONTAINER when set, otherwise locally.
bitstream_php() {
    local rel="$1"; shift
    if [ -n "${BITSTREAM_WP_CONTAINER:-}" ]; then
        local dir="${BITSTREAM_WP_PLUGIN_DIR:-/var/www/html/wp-content/plugins/bitstream}"
        # As the web server's user: files and folders the tests make must stay writable for the site.
        docker exec -u "${BITSTREAM_WP_USER:-www-data}" -e WP_LOAD_PATH -e BITSTREAM_TEST_INTERNAL_URL -e BITSTREAM_TEST_PRIVATE_HOSTS \
            "$BITSTREAM_WP_CONTAINER" php "$@" "$dir/$rel"
    else
        php "$@" "$BITSTREAM_ROOT/$rel"
    fi
}
