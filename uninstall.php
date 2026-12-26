<?php
/**
 * Runs when BitStream is deleted from Plugins (not when it is deactivated).
 *
 * Removes BitStream's settings, caches, temporary files, per-user data and scheduled events.
 * Bits and their media are kept; to remove them as well, use Settings → Advanced → Reset first.
 * See BitStream_Uninstaller.
 *
 * @package BitStream
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/includes/class-files.php';
require_once __DIR__ . '/includes/class-share-images.php';
require_once __DIR__ . '/includes/embeds/class-embeds.php';
require_once __DIR__ . '/includes/class-uninstaller.php';

BitStream_Uninstaller::uninstall();
