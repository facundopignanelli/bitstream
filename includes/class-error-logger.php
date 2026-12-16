<?php
/**
 * BitStream Error Logger
 * 
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH'))
    exit;

/**
 * Logs BitStream errors to the PHP error log and keeps the last 50 entries for
 * Settings → Advanced → Debug Logs (cleared from there). Only active with WP_DEBUG_LOG.
 */
class BitStream_Error_Logger
{
    const MAX_ENTRIES = 50;

    /**
     * Trace for developers: written to the PHP error log only with WP_DEBUG, never stored.
     */
    public static function debug($message)
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log((string) $message);
        }
    }

    /**
     * Log a BitStream message.
     *
     * @param string $message Message.
     * @param string $level   error, warning or info.
     */
    public static function log($message, $level = 'error')
    {
        if (!defined('WP_DEBUG_LOG') || !WP_DEBUG_LOG) {
            return;
        }

        $level = in_array($level, ['error', 'warning', 'info'], true) ? $level : 'error';
        $message = mb_substr((string) $message, 0, 1000);

        error_log(sprintf('[%s] BitStream %s: %s', current_time('mysql'), strtoupper($level), $message));

        $logs = get_option('bitstream_debug_logs', []);
        if (!is_array($logs)) {
            $logs = [];
        }
        array_unshift($logs, [
            'time' => current_time('mysql'),
            'level' => $level,
            'message' => $message,
        ]);
        update_option('bitstream_debug_logs', array_slice($logs, 0, self::MAX_ENTRIES), false);
    }
}
