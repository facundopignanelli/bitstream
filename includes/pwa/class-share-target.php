<?php
/**
 * The Web Share Target and the app shortcuts (/bitstream/new-bit/, /new-rebit/): reading a
 * share, turning it into composer fields, storing shared files, and the sign-in hand-off.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Share_Target
{
    public function __construct()
    {
        add_action('template_redirect', [$this, 'handle_shortcut_requests']);
    }

    /**
     * The text, title and URL fields of a share (the share target's POST, the GET of the
     * "New ReBit" shortcut, or the composer link), sanitized and capped in length. Values are
     * used as PHP decoded them: decoding again would change a link's own %-escapes.
     *
     * @param array  $source $_POST or $_GET.
     * @param string $prefix Read "{$prefix}text" etc. first (the composer link uses "shared_").
     * @return array{text: string, title: string, url: string}
     */
    public static function read_share_request(array $source, $prefix = '') {
        $field = static function ($key) use ($source, $prefix) {
            foreach (array_unique([$prefix . $key, $key]) as $name) {
                if (isset($source[$name]) && is_string($source[$name]) && $source[$name] !== '') {
                    return wp_unslash($source[$name]);
                }
            }
            return '';
        };
        return [
            'text'  => mb_substr(sanitize_textarea_field($field('text')), 0, 5000),
            'title' => mb_substr(sanitize_text_field($field('title')), 0, 500),
            'url'   => mb_substr(esc_url_raw($field('url')), 0, 2000),
        ];
    }

    /**
     * A share as the composer takes it: its link (extract_share_url()), its title, and its text
     * without that link (clean_share_text()).
     *
     * @return array{url: string, title: string, text: string}
     */
    public static function share_fields($shared_url, $shared_title, $shared_text) {
        $url = (string) self::extract_share_url($shared_url, $shared_text, $shared_title);
        return [
            'url'   => $url,
            'title' => (string) $shared_title,
            'text'  => (string) self::clean_share_text($shared_text, $url),
        ];
    }

    /**
     * The link in a share: its URL field, or the first URL in its text or title. The composer
     * (BitStream_Composer_Form::render_composer_form) uses the same rule; for files shared through the
     * service worker the browser applies it (extractShareUrl() in assets/js/composer/composer-share.js).
     */
    public static function extract_share_url($shared_url, $shared_text, $shared_title) {
        $normalized_url = sanitize_url((string) $shared_url);
        $normalized_text = sanitize_text_field((string) $shared_text);
        $normalized_title = sanitize_text_field((string) $shared_title);

        if (!empty($normalized_url) && filter_var($normalized_url, FILTER_VALIDATE_URL)) {
            return $normalized_url;
        }

        if (!empty($normalized_text) && filter_var($normalized_text, FILTER_VALIDATE_URL)) {
            return $normalized_text;
        }

        $all_content = trim($normalized_url . ' ' . $normalized_text . ' ' . $normalized_title);
        if (preg_match('/https?:\/\/[^\s]+/', $all_content, $matches) && !empty($matches[0])) {
            $candidate = sanitize_url(self::trim_url_punctuation($matches[0]));
            if (!empty($candidate) && filter_var($candidate, FILTER_VALIDATE_URL)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * A link found in running text without the punctuation that ends the sentence around it
     * ("see https://example.com/a." → https://example.com/a). Closing brackets the link opened
     * itself are kept (https://en.wikipedia.org/wiki/Foo_(bar)). assets/js/composer/composer-share.js
     * (trimUrlPunctuation) applies the same rule.
     */
    public static function trim_url_punctuation($url) {
        $url = (string) $url;
        while ($url !== '') {
            $last = substr($url, -1);
            if (strpos('.,;:!?\'"*', $last) !== false) {
                $url = substr($url, 0, -1);
            } elseif ($last === ')' && substr_count($url, '(') < substr_count($url, ')')) {
                $url = substr($url, 0, -1);
            } elseif ($last === ']' && substr_count($url, '[') < substr_count($url, ']')) {
                $url = substr($url, 0, -1);
            } else {
                break;
            }
        }
        return $url;
    }

    /** A share's text without its link (line breaks kept). */
    public static function clean_share_text($shared_text, $final_url) {
        $normalized_text = sanitize_textarea_field((string) $shared_text);

        if (empty($normalized_text)) {
            return '';
        }

        if (!empty($final_url)) {
            // The link and the sentence punctuation right after it (see trim_url_punctuation()),
            // without leaving "(see )" or "()" behind.
            $normalized_text = preg_replace('/' . preg_quote($final_url, '/') . '[.,;:!?]*/u', "\x00", $normalized_text, 1);
            $normalized_text = preg_replace(['/[(\[] *\x00 *[)\]]/u', '/ *\x00(?=[)\]])/u', '/\x00/u'], ['', '', ' '], $normalized_text);
        }

        // Tidy the spaces left by the link; keep line breaks (at most one empty line).
        $normalized_text = preg_replace('/[^\S\n]+/u', ' ', str_replace("\r", '', $normalized_text));
        $normalized_text = preg_replace(['/ *\n */', '/\n{3,}/'], ["\n", "\n\n"], $normalized_text);
        return sanitize_textarea_field(trim($normalized_text));
    }

    /**
     * Whether a share-target POST was started by the browser/OS share sheet or by this site,
     * not by a form on another site (the share target cannot carry a nonce).
     *
     * Modern browsers send Sec-Fetch-Site: "none" for share-sheet launches and "same-origin"
     * for the service worker's forwarded request. Older browsers without Fetch Metadata are
     * checked by Origin/Referer host.
     *
     * @param bool $allow_unknown Accept a request with none of these headers (an old browser's
     *                            share sheet). False for requests a page script makes (likes):
     *                            browsers always send one of them, scripts outside a browser do not.
     */
    public static function is_trusted_share_request($allow_unknown = true) {
        $fetch_site = isset($_SERVER['HTTP_SEC_FETCH_SITE']) ? strtolower(sanitize_text_field(wp_unslash($_SERVER['HTTP_SEC_FETCH_SITE']))) : '';
        if ($fetch_site !== '') {
            return in_array($fetch_site, ['none', 'same-origin'], true);
        }

        $source = '';
        if (!empty($_SERVER['HTTP_ORIGIN'])) {
            $source = sanitize_text_field(wp_unslash($_SERVER['HTTP_ORIGIN']));
        } elseif (!empty($_SERVER['HTTP_REFERER'])) {
            $source = esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER']));
        }
        if ($source === '' || $source === 'null') {
            return $allow_unknown;
        }
        return BitStream_Embeds::is_this_site($source);
    }

    /**
     * Composer link for shared content: the link found in url/text/title opens the Rebit tab,
     * with the rest of the text, the title and any uploaded media. Used by the share target
     * and the "New ReBit" shortcut.
     */
    private function share_composer_url($shared_url, $shared_title, $shared_text, array $media_ids = [], $default_tab = 'bit') {
        ['url' => $final_url, 'text' => $clean_text] = self::share_fields($shared_url, $shared_title, $shared_text);
        $args = ['composer_tab' => $final_url !== '' ? 'rebit' : $default_tab];
        if ($media_ids) {
            $args['media_ids'] = implode(',', array_map('intval', $media_ids));
        }
        if ($clean_text !== '') {
            $args['shared_text'] = $clean_text;
        }
        if ($final_url !== '') {
            $args['shared_url'] = $final_url;
            if ((string) $shared_title !== '') {
                $args['shared_title'] = $shared_title;
            }
        }
        return BitStream_Shortcodes::get_feed_page_url($args);
    }

    /**
     * Handle PWA shortcut requests
     */
    public function handle_shortcut_requests() {
        $action = get_query_var('bitstream_action');
        
        // Check for POST share request (media files)
        if ($action === 'new-bit' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            BitStream_Error_Logger::debug('BitStream: detected POST share request to new-bit');
            $this->handle_media_share();
            return;
        }
        
        if ($action) {
            // Check if user is logged in
            if (!is_user_logged_in()) {
                // Back to this shortcut after logging in. REQUEST_URI already holds the site's
                // folder (example.com/blog/…), so it is not passed through home_url().
                wp_redirect(wp_login_url(set_url_scheme('http://' . wp_unslash($_SERVER['HTTP_HOST'] ?? '') . wp_unslash($_SERVER['REQUEST_URI'] ?? '/'))));
                exit;
            }
            
            // Check if user can edit posts
            if (!current_user_can('edit_posts')) {
                wp_redirect(BitStream_Shortcodes::get_feed_page_url(['error' => 'permission_denied']));
                exit;
            }
            
            // Redirect to appropriate admin page
            switch ($action) {
                case 'new-bit':
                    $query_args = ['composer_tab' => 'bit'];
                    if (isset($_GET['share_target'])) {
                        $query_args['share_target'] = sanitize_text_field(wp_unslash($_GET['share_target']));
                    }
                    if (isset($_GET['shared_id'])) {
                        $query_args['shared_id'] = sanitize_text_field(wp_unslash($_GET['shared_id']));
                    }
                    wp_redirect(BitStream_Shortcodes::get_feed_page_url($query_args));
                    break;
                case 'new-rebit':
                    // Shared from the share sheet (GET), or the "New ReBit" shortcut.
                    $shared = self::read_share_request($_GET);
                    wp_redirect($this->share_composer_url($shared['url'], $shared['title'], $shared['text'], [], 'rebit'));
                    break;
                default:
                    // Default to BitStream feed
                    wp_redirect(BitStream_Shortcodes::get_feed_page_url());
                    break;
            }
            exit;
        }
    }

    private function handle_media_share() {
        BitStream_Error_Logger::debug('BitStream: handle_media_share called');

        if (!self::is_trusted_share_request()) {
            wp_die(esc_html__('This share request did not come from your device\'s share menu.', 'bitstream'), '', ['response' => 403]);
        }

        // Check if user is logged in
        if (!is_user_logged_in()) {
            BitStream_Error_Logger::debug('BitStream: user not logged in, storing transient handoff for share payload');

            // Each logged-out share stores a transient: limit how many one client can create.
            if (!BitStream_Rate_Limit::hit('share', 20, HOUR_IN_SECONDS)) {
                wp_die(esc_html__('Too many shares. Please try again later.', 'bitstream'), '', ['response' => 429]);
            }

            $shared = self::read_share_request($_POST);
            $pending_share = self::share_fields($shared['url'], $shared['title'], $shared['text']) + ['timestamp' => time()];
            $final_url = $pending_share['url'];

            $transient_key = 'bitstream_shared_' . wp_generate_password(16, false);
            set_transient($transient_key, $pending_share, 15 * MINUTE_IN_SECONDS);

            $login_url = wp_login_url(BitStream_Shortcodes::get_feed_page_url([
                'composer_tab' => $final_url !== '' ? 'rebit' : 'bit',
                'shared_key' => $transient_key,
            ]));

            BitStream_Error_Logger::debug('BitStream: redirecting to login with transient token');
            wp_redirect($login_url);
            exit;
        }

        BitStream_Error_Logger::debug('BitStream: user is logged in, processing media share');
        
        // Check permissions
        if (!current_user_can('upload_files') || !current_user_can('edit_posts')) {
            BitStream_Error_Logger::debug('BitStream: user lacks permissions for media share');
            wp_die('You do not have permission to upload media or create posts.');
        }

        BitStream_Error_Logger::debug('BitStream: user permission check passed for media share');
        
        // Check if server dropped POST payload due to post_max_size limit
        $content_length = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
        if ($content_length > 0 && empty($_POST) && empty($_FILES)) {
            BitStream_Error_Logger::log('POST content length was ' . $content_length . ' bytes but $_POST and $_FILES are empty. Request exceeded post_max_size.', 'warning');
            wp_redirect(BitStream_Shortcodes::get_feed_page_url([
                'composer_tab' => 'bit',
                'share_error' => 'post_max_size',
            ]));
            exit;
        }

        // Handle file uploads
        $attachment_ids = [];
        $upload_has_size_error = false;
        ['text' => $shared_text, 'title' => $shared_title, 'url' => $shared_url] = self::read_share_request($_POST);

        BitStream_Error_Logger::debug('BitStream: share payload parsed');
        
        // Process uploaded files
        $incoming_files = !empty($_FILES['media']) ? $_FILES['media'] : (!empty($_FILES['files']) ? $_FILES['files'] : (!empty($_FILES['file']) ? $_FILES['file'] : (!empty($_FILES) ? reset($_FILES) : null)));
        if (!empty($incoming_files)) {
            BitStream_Error_Logger::debug('BitStream: processing uploaded media files');
            require_once(ABSPATH . 'wp-admin/includes/file.php');
            require_once(ABSPATH . 'wp-admin/includes/media.php');
            require_once(ABSPATH . 'wp-admin/includes/image.php');
            
            // Increase timeout for large files
            @set_time_limit(300);
            
            // Handle multiple files (media is an array)
            $files = $incoming_files;
            
            // Check if it's a single file or multiple files
            if (is_array($files['name'])) {
                // Multiple files
                $file_count = count($files['name']);
                BitStream_Error_Logger::debug('BitStream: multiple files detected for media share');
                for ($i = 0; $i < $file_count; $i++) {
                    if ($files['error'][$i] === UPLOAD_ERR_OK) {
                        // Create a single file array for this file
                        $file = [
                            'name' => $files['name'][$i],
                            'type' => $files['type'][$i],
                            'tmp_name' => $files['tmp_name'][$i],
                            'error' => $files['error'][$i],
                            'size' => $files['size'][$i]
                        ];
                        
                        $attachment_id = $this->handle_single_file_upload($file, $shared_title);
                        if ($attachment_id) {
                            $attachment_ids[] = $attachment_id;
                        }
                    } else {
                        if ($files['error'][$i] === UPLOAD_ERR_INI_SIZE || $files['error'][$i] === UPLOAD_ERR_FORM_SIZE) {
                            $upload_has_size_error = true;
                        }
                        BitStream_Error_Logger::log('one shared file had upload error: ' . $files['error'][$i], 'warning');
                    }
                }
            } else {
                // Single file
                BitStream_Error_Logger::debug('BitStream: single file detected for media share');
                if ($files['error'] === UPLOAD_ERR_OK) {
                    $attachment_id = $this->handle_single_file_upload($files, $shared_title);
                    if ($attachment_id) {
                        $attachment_ids[] = $attachment_id;
                    }
                } else {
                    if ($files['error'] === UPLOAD_ERR_INI_SIZE || $files['error'] === UPLOAD_ERR_FORM_SIZE) {
                        $upload_has_size_error = true;
                    }
                    BitStream_Error_Logger::log('shared file upload error encountered: ' . $files['error'], 'warning');
                }
            }
        } else {
            BitStream_Error_Logger::debug('BitStream: no media files included in share payload');
        }

        BitStream_Error_Logger::debug('BitStream: media upload processing complete');
        
        // Nothing usable arrived: open an empty composer (with the size warning if files were too big).
        if (empty($attachment_ids) && trim($shared_text . $shared_url . $shared_title) === '') {
            $params = ['composer_tab' => 'bit'];
            if ($upload_has_size_error) {
                $params['share_error'] = 'post_max_size';
            }
            wp_redirect(BitStream_Shortcodes::get_feed_page_url($params));
            exit;
        }

        wp_redirect($this->share_composer_url($shared_url, $shared_title, $shared_text, $attachment_ids));
        exit;
    }

    /**
     * Handle a single file upload and return attachment ID
     */
    private function handle_single_file_upload($file, $title = '') {
        BitStream_Error_Logger::debug('BitStream: processing shared file upload');
        
        // Ensure file has a valid extension matching its MIME type if missing
        $orig_filename = isset($file['name']) ? (string) $file['name'] : '';
        $mime = isset($file['type']) ? (string) $file['type'] : '';
        if ($mime !== '' && pathinfo($orig_filename, PATHINFO_EXTENSION) === '') {
            if ($orig_filename === '' || $orig_filename === 'blob') {
                $orig_filename = (strpos($mime, 'video/') === 0 ? 'shared-video-' : 'shared-image-') . time();
            }
            $file['name'] = BitStream_Media::filename_with_extension($orig_filename, $mime);
        }

        /** Marks the rest of this request as a BitStream upload (metadata stripping, video types). */
        if (!did_action('bitstream_before_share_upload')) {
            do_action('bitstream_before_share_upload');
        }

        // wp_handle_upload() checks the file's real type; only images and videos are accepted.
        $upload_overrides = [
            'test_form' => false,
            'mimes'     => BitStream_Media::allowed_media_mimes(),
        ];
        $uploaded_file = wp_handle_upload($file, $upload_overrides);

        if (isset($uploaded_file['error'])) {
            BitStream_Error_Logger::log('upload error during shared file processing: ' . $uploaded_file['error'], 'warning');
            return false;
        }

        // Same rules as composer uploads: images and videos only, HEIC becomes JPEG.
        try {
            return BitStream_Media::create_attachment($uploaded_file['file'], (string) $title);
        } catch (Exception $e) {
            BitStream_Error_Logger::log('Shared file not added: ' . $e->getMessage(), 'warning');
            return false;
        }
    }
}
