<?php
/**
 * Base class for BitStream embed providers.
 *
 * A provider recognises URLs of one network (matches) and turns them into a card (fetch).
 * Parsing lives in separate static methods that take decoded API data, so they can be tested offline.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

abstract class BitStream_Embed_Provider
{
    /**
     * Whether this provider handles the URL: by default, whether its own static parse_url()
     * (the post's parts, or null) recognises it.
     *
     * @param string $url
     * @return bool
     */
    public static function matches($url)
    {
        return method_exists(static::class, 'parse_url') && static::parse_url($url) !== null;
    }

    /**
     * Build a card for the URL, or null when the post can't be loaded.
     *
     * @param string $url
     * @return array|null
     */
    public static function fetch($url)
    {
        return null;
    }
}
