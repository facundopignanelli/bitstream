<?php
/**
 * The composer markup ([bitstream] feed), its Drafts and Scheduled lists, and the cached
 * draft/scheduled counts shown on their buttons.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Composer_Form
{
    public function __construct()
    {
        add_action('transition_post_status', [__CLASS__, 'flush_user_post_counts_on_transition'], 10, 3);
        add_action('before_delete_post', [__CLASS__, 'flush_user_post_counts_on_delete']);
    }

    /**
     * Render the Composer sidebar box
     */
    public static function render_composer_form()
    {
        if (!is_user_logged_in() || !current_user_can('edit_posts')) {
            return '';
        }

        wp_enqueue_media();

        $submit_nonce = wp_create_nonce('bitstream_composer_submit_nonce');
        $author_id = get_current_user_id();

        // Prefill values
        ['url' => $shared_url, 'title' => $shared_title, 'text' => $shared_text] = BitStream_Share_Target::read_share_request($_GET, 'shared_');
        $edit_post_id = isset($_GET['edit_post_id']) ? intval($_GET['edit_post_id']) : 0;
        $quote_post_id_prefill = isset($_GET['quote_post_id']) ? intval($_GET['quote_post_id']) : 0;
        if ($quote_post_id_prefill > 0) {
            if (!BitStream_Bit::is_published($quote_post_id_prefill)) {
                $quote_post_id_prefill = 0;
            }
        }

        if (!empty($_GET['shared_key'])) {
            $shared_key = preg_replace('/[^A-Za-z0-9_]/', '', (string) wp_unslash($_GET['shared_key']));
            // Only share hand-offs created by BitStream_PWA_Manager, never arbitrary transients.
            $shared_data = strpos($shared_key, 'bitstream_shared_') === 0 ? get_transient($shared_key) : false;
            if (is_array($shared_data)) {
                delete_transient($shared_key);
                $shared_url = !empty($shared_data['url']) ? esc_url_raw($shared_data['url']) : $shared_url;
                $shared_title = !empty($shared_data['title']) ? sanitize_text_field($shared_data['title']) : $shared_title;
                $shared_text = !empty($shared_data['text']) ? sanitize_textarea_field($shared_data['text']) : $shared_text;
            }
        }

        // A link inside the shared text or title becomes the bit's link (same rule as the share target).
        if ($shared_url === '' && ($shared_text !== '' || $shared_title !== '')) {
            ['url' => $shared_url, 'text' => $shared_text] = BitStream_Share_Target::share_fields('', $shared_title, $shared_text);
            $shared_url = esc_url_raw($shared_url);
        }

        $bit_attachment_id_prefill = 0;
        $bit_attachment_ids_prefill = '';
        if (!empty($_GET['media_ids'])) {
            $media_ids_raw = sanitize_text_field(wp_unslash($_GET['media_ids']));
            $media_ids = array_filter(array_map('intval', explode(',', $media_ids_raw)));
            if (!empty($media_ids)) {
                $bit_attachment_id_prefill = intval(reset($media_ids));
                $bit_attachment_ids_prefill = implode(',', $media_ids);
            }
        }

        $bit_content_prefill = '';
        $composer_type_prefill = 'bit';
        if (!empty($shared_url)) {
            $composer_type_prefill = 'rebit';
        }
        if (!empty($shared_text)) {
            $bit_content_prefill = $shared_text;
        }

        // Query drafts for the modal
        $drafts_query = new WP_Query([
            'post_type' => 'bit',
            'post_status' => 'draft',
            'posts_per_page' => 50,
            'orderby' => 'modified',
            'order' => 'DESC',
            'author' => $author_id,
            'no_found_rows' => true,
        ]);

        // Query scheduled for the modal
        $scheduled_query = new WP_Query([
            'post_type' => 'bit',
            'post_status' => 'future',
            'posts_per_page' => 50,
            'orderby' => 'date',
            'order' => 'ASC',
            'author' => $author_id,
            'no_found_rows' => true,
        ]);

        $highlight_scheduled_id = isset($_GET['highlight_scheduled']) ? intval($_GET['highlight_scheduled']) : 0;
        $highlight_draft_id = isset($_GET['highlight_draft']) ? intval($_GET['highlight_draft']) : 0;

        $draft_count = self::user_bit_count($author_id, 'draft');
        $future_count = self::user_bit_count($author_id, 'future');

        $should_open_composer = !empty($shared_url) || !empty($bit_attachment_id_prefill) || (isset($_GET['composer_tab']) && in_array($_GET['composer_tab'], ['bit', 'rebit'], true)) || isset($_GET['focus_composer']) || isset($_GET['show_rebit']);

        ob_start();
        ?>
        <section class="bitstream-composer" data-submit-nonce="<?php echo esc_attr($submit_nonce); ?>"<?php echo $should_open_composer ? '' : ' hidden'; ?>>
            <div class="bitstream-composer-modal-backdrop" data-composer-modal-close="composer"></div>
            <div class="bitstream-composer-modal-dialog" role="dialog" aria-modal="true" aria-label="Post a Bit">
                <header class="bitstream-composer-modal-header">
                    <h3>Post a Bit</h3>
                    <button type="button" class="bitstream-composer-modal-close" data-composer-modal-close="composer"
                        aria-label="Close">
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                    </button>
                </header>
                <div class="bitstream-composer-modal-body">
                    <div class="bitstream-composer-top-bar hide-on-mobile">
                        <h3 class="bitstream-feed-sidebar-title bitstream-composer-title">Post a Bit</h3>
                    </div>
                    <form class="bitstream-sidebar-composer-form bitstream-composer-form"
                        data-composer-type="<?php echo esc_attr($composer_type_prefill); ?>">
                        <!-- Drag & Drop Overlay -->
                        <div class="bitstream-composer-drop-overlay" aria-hidden="true">
                            <div class="bitstream-composer-drop-overlay-content">
                                <i class="fa-solid fa-cloud-arrow-up bitstream-composer-drop-icon" aria-hidden="true"></i>
                                <span class="bitstream-composer-drop-title">Drop media here to attach</span>
                                <span class="bitstream-composer-drop-subtitle">Images or videos</span>
                            </div>
                        </div>

                        <!-- Edit Mode Banner -->
                        <div class="bitstream-composer-edit-banner" id="bitstream-composer-edit-banner" hidden>
                            <div class="bitstream-composer-edit-banner-info">
                                <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>
                                <span id="bitstream-composer-edit-title">Editing Bit</span>
                            </div>
                            <button type="button" class="bitstream-composer-edit-cancel-btn" id="bitstream-composer-edit-cancel-btn" title="Cancel editing" aria-label="Cancel editing">
                                <i class="fa-solid fa-xmark" aria-hidden="true"></i> Cancel
                            </button>
                        </div>

                        <div class="bs-textarea-container">
                            <div id="bitstream-quick-bit-content" class="bitstream-composer-field bitstream-composer-textarea"
                                contenteditable="plaintext-only" role="textbox" aria-multiline="true"
                                data-placeholder="What's on your mind?"><?php echo esc_html($bit_content_prefill); ?></div>
                            <input type="hidden" id="bitstream-quick-bit-content-value" name="bit_content" value="<?php echo esc_attr($bit_content_prefill); ?>">
                            <button type="button" class="bs-insert-emoji-btn" data-target-input="#bitstream-quick-bit-content" title="Insert Emoji" aria-label="Insert Emoji">
                                <i class="fa-regular fa-face-smile" aria-hidden="true"></i>
                            </button>
                        </div>

                        <!-- Upload Progress Bar -->
                        <div class="bitstream-media-progress is-hidden" data-progress-bar="bitstream-composer-attachment-id">
                            <div class="bitstream-media-progress-track">
                                <div class="bitstream-media-progress-bar"></div>
                            </div>
                            <span class="bitstream-media-progress-text">Uploading...</span>
                        </div>



                        <!-- Hidden Native File Input for Direct Uploads -->
                        <input type="file" id="bitstream-composer-file-input" class="bitstream-composer-file-input" accept="image/*,video/*" multiple style="display:none;" aria-hidden="true">

                        <!-- Hidden inputs for rebit / schedule / edit -->
                        <input type="hidden" id="bitstream-composer-attachment-id" name="bit_attachment_id"
                            value="<?php echo $bit_attachment_id_prefill > 0 ? esc_attr($bit_attachment_id_prefill) : ''; ?>">
                        <input type="hidden" id="bitstream-composer-attachment-ids" name="bit_attachment_ids"
                            value="<?php echo esc_attr($bit_attachment_ids_prefill); ?>">
                        <input type="hidden" id="bitstream-composer-rebit-url" name="rebit_url"
                            value="<?php echo esc_url($shared_url); ?>">
                        <input type="hidden" id="bitstream-composer-rebit-og-title" name="rebit_og_title"
                            value="<?php echo esc_attr($shared_title); ?>">
                        <input type="hidden" id="bitstream-composer-rebit-og-desc" name="rebit_og_desc" value="">
                        <input type="hidden" id="bitstream-composer-rebit-og-image" name="rebit_og_image" value="">
                        <input type="hidden" id="bitstream-composer-rebit-og-image-removed" name="rebit_og_image_removed"
                            value="0">
                        <input type="hidden" id="bitstream-composer-rebit-attachment-id" name="rebit_attachment_id" value="">
                        <input type="hidden" id="bitstream-composer-schedule-enabled" name="bit_schedule_enabled" value="0">
                        <input type="hidden" id="bitstream-composer-schedule-datetime" name="bit_schedule_datetime" value="">
                        <input type="hidden" id="bitstream-composer-schedule-utc" name="bit_schedule_utc" value="">
                        <input type="hidden" id="bitstream-composer-edit-post-id" name="edit_post_id"
                            value="<?php echo esc_attr($edit_post_id); ?>">
                        <input type="hidden" id="bitstream-composer-quote-post-id" name="quote_post_id"
                            value="<?php echo esc_attr($quote_post_id_prefill); ?>">
                        <input type="hidden" id="bitstream-composer-mood-emoji" name="bit_mood_emoji" value="">
                        <input type="hidden" id="bitstream-composer-mood-emotion" name="bit_mood_emotion" value="">

                        <!-- Preview area -->
                        <div class="bitstream-composer-preview-area" hidden>
                            <!-- Swipeable carousel: rebit + media share this slot -->
                            <div class="bitstream-composer-preview-carousel">
                                <!-- Rebit preview card -->
                                <div class="bitstream-composer-preview-rebit" hidden>
                                    <div class="bitstream-composer-preview-header">
                                        <span class="bitstream-composer-preview-label"><i class="fa-solid fa-link"
                                                aria-hidden="true"></i> Rebit</span>
                                        <div class="bitstream-composer-preview-actions">
                                            <button type="button" class="bitstream-composer-preview-edit"
                                                data-composer-edit="rebit" title="Edit rebit metadata" aria-label="Edit rebit metadata"><i
                                                    class="fa-solid fa-pencil" aria-hidden="true"></i></button>
                                            <button type="button" class="bitstream-composer-preview-remove"
                                                data-composer-remove="rebit" title="Remove rebit" aria-label="Remove rebit"><i
                                                    class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                                        </div>
                                    </div>
                                    <div class="bitstream-composer-preview-rebit-card"></div>
                                    
                                    <!-- Inline Rebit Metadata Editor -->
                                    <div class="bitstream-composer-rebit-inline-meta" id="bitstream-composer-rebit-inline-meta" hidden>
                                        <div class="bitstream-rebit-inline-meta-header">
                                            <span class="bitstream-rebit-inline-meta-title">
                                                <i class="fa-solid fa-sliders" aria-hidden="true"></i> Edit Link Preview
                                            </span>
                                            <div class="bitstream-rebit-inline-meta-actions">
                                                <button type="button" class="bitstream-rebit-inline-meta-btn-action bitstream-rebit-inline-meta-save" id="bitstream-composer-rebit-meta-save" title="Save changes" aria-label="Save changes">
                                                    <i class="fa-solid fa-check" aria-hidden="true"></i>
                                                </button>
                                                <button type="button" class="bitstream-rebit-inline-meta-btn-action bitstream-rebit-inline-meta-close" id="bitstream-composer-rebit-meta-close" title="Cancel" aria-label="Cancel">
                                                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                                </button>
                                            </div>
                                        </div>
                                        <div class="bitstream-rebit-inline-meta-body">
                                            <div class="bitstream-rebit-inline-meta-field">
                                                <label for="bitstream-composer-rebit-inline-title">
                                                    <i class="fa-solid fa-heading" aria-hidden="true"></i> Title
                                                </label>
                                                <input type="text" id="bitstream-composer-rebit-inline-title" placeholder="Preview title">
                                            </div>
                                            <div class="bitstream-rebit-inline-meta-field">
                                                <label for="bitstream-composer-rebit-inline-desc">
                                                    <i class="fa-solid fa-align-left" aria-hidden="true"></i> Description
                                                </label>
                                                <textarea id="bitstream-composer-rebit-inline-desc" rows="2" placeholder="Preview description"></textarea>
                                            </div>
                                            <div class="bitstream-rebit-inline-meta-field bitstream-rebit-inline-meta-img-field">
                                                <label>
                                                    <i class="fa-solid fa-image" aria-hidden="true"></i> Preview Image
                                                </label>
                                                <div class="bitstream-rebit-inline-img-card">
                                                    <div class="bitstream-rebit-inline-img-thumb" id="bitstream-composer-rebit-img-preview">
                                                        <img src="" alt="" id="bitstream-composer-rebit-img-el" hidden>
                                                        <div class="bitstream-rebit-inline-img-empty" id="bitstream-composer-rebit-img-empty">
                                                            <i class="fa-regular fa-image" aria-hidden="true"></i>
                                                            <span>No image</span>
                                                        </div>
                                                    </div>
                                                    <div class="bitstream-rebit-inline-img-actions">
                                                        <button type="button" class="bitstream-rebit-inline-img-btn" id="bitstream-composer-rebit-img-change" title="Change Image">
                                                            <i class="fa-solid fa-arrow-up-from-bracket" aria-hidden="true"></i> Change
                                                        </button>
                                                        <button type="button" class="bitstream-rebit-inline-img-btn" id="bitstream-composer-rebit-img-crop" title="Crop Image">
                                                            <i class="fa-solid fa-crop-simple" aria-hidden="true"></i> Crop
                                                        </button>
                                                        <button type="button" class="bitstream-rebit-inline-img-btn is-danger" id="bitstream-composer-rebit-img-remove" title="Remove Image">
                                                            <i class="fa-solid fa-trash-can" aria-hidden="true"></i> Remove
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <!-- Media preview -->
                                <div class="bitstream-composer-preview-media" hidden>
                                    <div class="bitstream-composer-preview-header">
                                        <span class="bitstream-composer-preview-label"><i class="fa-solid fa-photo-film"
                                                aria-hidden="true"></i> Media</span>
                                        <div class="bitstream-composer-preview-actions">
                                            <button type="button" class="bitstream-composer-preview-edit"
                                                data-composer-edit="media" title="Crop image" aria-label="Crop image" hidden><i
                                                    class="fa-solid fa-crop-simple" aria-hidden="true"></i></button>
                                            <button type="button" class="bitstream-composer-preview-remove"
                                                data-composer-remove="media" title="Remove media" aria-label="Remove media"><i
                                                    class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                                        </div>
                                    </div>
                                    <div class="bitstream-composer-preview-media-thumb" id="bitstream-composer-preview-media-thumb"></div>
                                </div>
                                <!-- Mood preview card -->
                                <div class="bitstream-composer-preview-mood" hidden>
                                    <div class="bitstream-composer-preview-header">
                                        <span class="bitstream-composer-preview-label"><i class="fa-solid fa-face-smile"
                                                aria-hidden="true"></i> Mood</span>
                                        <div class="bitstream-composer-preview-actions">
                                            <button type="button" class="bitstream-composer-preview-edit" data-composer-edit="mood"
                                                title="Edit mood" aria-label="Edit mood"><i class="fa-solid fa-pencil"
                                                    aria-hidden="true"></i></button>
                                            <button type="button" class="bitstream-composer-preview-remove"
                                                data-composer-remove="mood" title="Remove mood" aria-label="Remove mood"><i
                                                    class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                                        </div>
                                    </div>
                                    <div class="bitstream-composer-preview-mood-body">
                                        <span class="bitstream-composer-preview-mood-emoji"></span>
                                        <span class="bitstream-composer-preview-mood-text"></span>
                                    </div>
                                </div>
                            </div>
                            <!-- Dot indicators (shown by JS only when multiple cards are visible on mobile/tablet) -->
                            <div class="bitstream-composer-preview-dots" hidden aria-hidden="true"></div>
                            <!-- Schedule badge — always below the carousel, never inside it -->
                            <div class="bitstream-composer-preview-schedule" hidden>
                                <div class="bitstream-composer-preview-header">
                                    <span class="bitstream-composer-preview-label"><i class="fa-solid fa-clock"
                                            aria-hidden="true"></i> Scheduled</span>
                                    <div class="bitstream-composer-preview-actions">
                                        <button type="button" class="bitstream-composer-preview-edit"
                                            data-composer-edit="schedule" title="Edit schedule" aria-label="Edit schedule"><i
                                                class="fa-solid fa-pencil" aria-hidden="true"></i></button>
                                        <button type="button" class="bitstream-composer-preview-remove"
                                            data-composer-remove="schedule" title="Remove schedule"
                                            aria-label="Remove schedule"><i class="fa-solid fa-xmark"
                                                aria-hidden="true"></i></button>
                                    </div>
                                </div>
                                <span class="bitstream-composer-preview-schedule-date"></span>
                            </div>
                            <!-- Quoted Bit preview -->
                            <div class="bitstream-composer-preview-quote" hidden>
                                <button type="button" class="bitstream-composer-preview-remove bitstream-composer-quote-remove"
                                    data-composer-remove="quote" title="Remove quote" aria-label="Remove quote"><i
                                        class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                                <div class="bitstream-composer-preview-quote-card"></div>
                            </div>
                        </div>

                        <!-- Bottom bar: actions + status + submit — sticky on mobile -->
                        <div class="bitstream-composer-bottom-bar">
                            <!-- Action buttons row with anchored popovers -->
                            <div class="bitstream-composer-actions-row">
                                <!-- Rebit Popover Anchor -->
                                <div class="bitstream-composer-popover-anchor">
                                    <button type="button" class="bitstream-composer-action-btn" data-composer-popover-trigger="rebit"
                                        title="Add Link / Rebit" aria-label="Add Link / Rebit">
                                        <i class="fa-solid fa-link" aria-hidden="true"></i>
                                    </button>
                                    <div class="bitstream-composer-popover bitstream-composer-popover-rebit" id="bitstream-composer-popover-rebit" hidden>
                                        <div class="bitstream-composer-popover-header">
                                            <h4>Add Link</h4>
                                            <button type="button" class="bitstream-composer-popover-close" data-popover-close="rebit" aria-label="Close">&times;</button>
                                        </div>
                                        <div class="bitstream-composer-popover-body">
                                            <div class="bitstream-rebit-popover-row">
                                                <label for="bitstream-composer-rebit-popover-input">Link URL:</label>
                                                <div class="bitstream-rebit-popover-input-wrap">
                                                    <i class="fa-solid fa-link bitstream-rebit-popover-icon" aria-hidden="true"></i>
                                                    <input type="url" id="bitstream-composer-rebit-popover-input" class="bitstream-rebit-popover-input" placeholder="https://..." aria-label="Link URL" value="<?php echo esc_url($shared_url); ?>">
                                                </div>
                                            </div>
                                            <div class="bitstream-rebit-popover-status" id="bitstream-composer-rebit-popover-status" hidden></div>
                                        </div>
                                        <div class="bitstream-composer-popover-footer">
                                            <button type="button" class="bitstream-composer-popover-btn-clear" id="bitstream-composer-rebit-popover-cancel" data-popover-close="rebit">Cancel</button>
                                            <button type="button" class="bitstream-composer-popover-btn-confirm" id="bitstream-composer-rebit-popover-fetch">Attach Link</button>
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- Media Popover Anchor -->
                                <div class="bitstream-composer-popover-anchor">
                                    <button type="button" class="bitstream-composer-action-btn" data-composer-popover-trigger="media"
                                        title="Add Media" aria-label="Add Media">
                                        <i class="fa-solid fa-photo-film" aria-hidden="true"></i>
                                    </button>
                                    <div class="bitstream-composer-popover bitstream-composer-popover-media" id="bitstream-composer-popover-media" hidden>
                                        <button type="button" class="bitstream-composer-popover-option" id="bitstream-popover-media-upload">
                                            <i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>
                                            <span>Upload from Device</span>
                                        </button>
                                        <button type="button" class="bitstream-composer-popover-option" id="bitstream-popover-media-library">
                                            <i class="fa-solid fa-images" aria-hidden="true"></i>
                                            <span>WordPress Media Library</span>
                                        </button>
                                    </div>
                                </div>

                                <button type="button" class="bitstream-composer-action-btn bitstream-composer-save-draft-action"
                                    title="Save to Drafts" aria-label="Save to Drafts">
                                    <i class="fa-solid fa-file-lines" aria-hidden="true"></i>
                                </button>

                                <!-- Schedule Popover Anchor -->
                                <div class="bitstream-composer-popover-anchor">
                                    <button type="button" class="bitstream-composer-action-btn" data-composer-popover-trigger="schedule"
                                        title="Schedule" aria-label="Schedule">
                                        <i class="fa-solid fa-clock" aria-hidden="true"></i>
                                    </button>
                                    <div class="bitstream-composer-popover bitstream-composer-popover-schedule" id="bitstream-composer-popover-schedule" hidden>
                                        <div class="bitstream-composer-popover-header">
                                            <h4>Schedule Bit</h4>
                                            <button type="button" class="bitstream-composer-popover-close" data-popover-close="schedule" aria-label="Close">&times;</button>
                                        </div>
                                        <div class="bitstream-composer-popover-body">
                                            <div class="bitstream-schedule-custom-row">
                                                <label for="bitstream-popover-schedule-datetime">Date &amp; Time:</label>
                                                <input type="datetime-local" id="bitstream-popover-schedule-datetime" class="bitstream-composer-schedule-datetime-input">
                                            </div>
                                        </div>
                                        <div class="bitstream-composer-popover-footer">
                                            <button type="button" class="bitstream-composer-popover-btn-clear" id="bitstream-popover-schedule-clear">Clear</button>
                                            <button type="button" class="bitstream-composer-popover-btn-confirm" id="bitstream-popover-schedule-set">Set Schedule</button>
                                        </div>
                                    </div>
                                </div>

                                <!-- Mood Popover Anchor -->
                                <div class="bitstream-composer-popover-anchor">
                                    <button type="button" class="bitstream-composer-action-btn" data-composer-popover-trigger="mood"
                                        title="Mood" aria-label="Mood">
                                        <i class="fa-solid fa-face-smile" aria-hidden="true"></i>
                                    </button>
                                    <div class="bitstream-composer-popover bitstream-composer-popover-mood" id="bitstream-composer-popover-mood" hidden>
                                        <!-- Reaction bar (normal + edit mode) -->
                                        <div class="bitstream-mood-reactions-bar" id="bitstream-mood-reactions-bar">
                                            <div class="bitstream-mood-reactions-list" id="bitstream-mood-reactions-list"></div>
                                            <div class="bitstream-mood-actions-row">
                                                <div class="bitstream-mood-actions-left">
                                                    <button type="button" class="bitstream-mood-add-btn" id="bitstream-mood-add-trigger"
                                                        title="Add mood" aria-label="Add mood">
                                                        <i class="fa-solid fa-plus" aria-hidden="true"></i>
                                                    </button>
                                                    <button type="button" class="bitstream-mood-edit-btn" id="bitstream-mood-edit-trigger"
                                                        title="Edit moods" aria-label="Edit moods">
                                                        <i class="fa-solid fa-pencil" aria-hidden="true"></i>
                                                    </button>
                                                </div>
                                                <span class="bitstream-mood-edit-hint" id="bitstream-mood-edit-hint"></span>
                                            </div>
                                        </div>
                                        <!-- Inline creator / editor form -->
                                        <div class="bitstream-mood-creator" id="bitstream-mood-creator" hidden>
                                            <button type="button" class="bitstream-mood-creator-emoji-btn" id="bitstream-mood-creator-emoji-trigger"
                                                title="Choose emoji" aria-label="Choose emoji">
                                                <span class="bs-creator-emoji-val">😊</span>
                                            </button>
                                            <input type="hidden" id="bitstream-mood-custom-emoji" value="😊">
                                            <input type="text" id="bitstream-mood-custom-emotion" class="bitstream-mood-creator-input"
                                                placeholder="Feeling..." maxlength="25" autocomplete="off">
                                            <button type="button" class="bitstream-mood-creator-confirm" id="bitstream-mood-creator-confirm"
                                                title="Save mood" aria-label="Save mood">
                                                <i class="fa-solid fa-check" aria-hidden="true"></i>
                                            </button>
                                            <button type="button" class="bitstream-mood-creator-back" id="bitstream-mood-creator-back"
                                                title="Cancel" aria-label="Cancel">
                                                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <!-- Right-aligned Drafts & Scheduled List triggers (icon + counter) -->
                                <div class="bitstream-composer-actions-right">
                                    <button type="button" class="bitstream-composer-action-btn bitstream-composer-count-btn" data-composer-modal-trigger="drafts" title="Drafts" aria-label="Drafts"<?php echo ($draft_count === 0 ? ' hidden' : ''); ?>>
                                        <i class="fa-regular fa-file-lines" aria-hidden="true"></i>
                                        <span class="bitstream-composer-pill-count"><?php echo (int) $draft_count; ?></span>
                                    </button>
                                    <button type="button" class="bitstream-composer-action-btn bitstream-composer-count-btn" data-composer-modal-trigger="scheduled-list" title="Scheduled Bits" aria-label="Scheduled Bits"<?php echo ($future_count === 0 ? ' hidden' : ''); ?>>
                                        <i class="fa-regular fa-clock" aria-hidden="true"></i>
                                        <span class="bitstream-composer-pill-count"><?php echo (int) $future_count; ?></span>
                                    </button>
                                </div>
                            </div>

                            <!-- Status row -->
                            <div class="bitstream-composer-status bitstream-sidebar-composer-status" aria-live="polite"></div>

                            <!-- Submit Row -->
                            <div class="bitstream-composer-submit-row">
                                <button type="submit" class="bitstream-composer-submit">Post Bit</button>
                            </div>
                        </div>
                    </form>

                </div>
            </div>

            <?php self::render_post_list_modal('drafts', $drafts_query, $highlight_draft_id); ?>

            <!-- ═══ CROPPER MODAL (own wrapper for its z-index and mobile screen layout; header, footer and buttons use the modal design system) ═══ -->
            <div class="bitstream-cropper-modal" hidden>
                <div class="bitstream-cropper-backdrop" data-cropper-close="true"></div>
                <div class="bitstream-cropper-dialog" role="dialog" aria-modal="true" aria-label="Crop Image">
                    <header class="bitstream-composer-modal-header bitstream-cropper-header">
                        <h3>Crop Image</h3>
                        <button type="button" class="bitstream-composer-modal-close bitstream-cropper-close" data-cropper-close="true"
                            aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                    </header>
                    <div class="bitstream-cropper-body">
                        <div class="bitstream-cropper-stage">
                            <img class="bitstream-cropper-image" src="" alt="">
                            <div class="bitstream-cropper-selection" aria-hidden="true">
                                <span class="bitstream-cropper-handle handle-nw" data-handle="nw"></span>
                                <span class="bitstream-cropper-handle handle-ne" data-handle="ne"></span>
                                <span class="bitstream-cropper-handle handle-n" data-handle="n"></span>
                                <span class="bitstream-cropper-handle handle-e" data-handle="e"></span>
                                <span class="bitstream-cropper-handle handle-s" data-handle="s"></span>
                                <span class="bitstream-cropper-handle handle-w" data-handle="w"></span>
                                <span class="bitstream-cropper-handle handle-sw" data-handle="sw"></span>
                                <span class="bitstream-cropper-handle handle-se" data-handle="se"></span>
                            </div>
                        </div>
                        <div class="bitstream-cropper-meta">
                            <p class="bitstream-cropper-help"><i class="fa-solid fa-circle-info"></i> Drag to select or resize the
                                crop area.</p>
                            <span class="bitstream-cropper-size">Size: --</span>
                        </div>
                    </div>
                    <footer class="bitstream-composer-modal-footer bitstream-cropper-footer">
                        <button type="button" class="bitstream-composer-modal-cancel bitstream-cropper-cancel" data-cropper-close="true">Cancel</button>
                        <button type="button" class="bitstream-composer-modal-confirm bitstream-cropper-apply">Crop &amp; Use Image</button>
                    </footer>
                </div>
            </div>

            <?php self::render_post_list_modal('scheduled', $scheduled_query, $highlight_scheduled_id); ?>

            <?php if (current_user_can('manage_options')): ?>
                <!-- ═══ SETTINGS MODAL ═══ -->
                <div class="bitstream-composer-modal bitstream-composer-modal-settings" hidden>
                    <div class="bitstream-composer-modal-backdrop" data-composer-modal-close="settings"></div>
                    <div class="bitstream-composer-modal-dialog bitstream-composer-modal-dialog-wide" role="dialog"
                        aria-modal="true" aria-label="Settings">
                        <header class="bitstream-composer-modal-header">
                            <h3>Settings</h3>
                            <button type="button" class="bitstream-composer-modal-close" data-composer-modal-close="settings"
                                aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                        </header>
                        <div class="bitstream-composer-modal-body">
                            <?php
                            $settings_page = bitstream_component('settings_page');
                            echo $settings_page ? $settings_page->render_settings([]) : do_shortcode('[bitstream_settings]'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                            ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        <?php
        return ob_get_clean();
    }

    /**
     * The Drafts or Scheduled list modal (screens on mobile), with its Bits/Rebits filter.
     *
     * @param string   $kind         'drafts' or 'scheduled'.
     * @param WP_Query $query        The user's drafts or scheduled bits.
     * @param int      $highlight_id Row to highlight (just saved).
     */
    private static function render_post_list_modal($kind, $query, $highlight_id)
    {
        $drafts = $kind === 'drafts';
        $modal = $drafts ? 'drafts' : 'scheduled-list';
        $title = $drafts ? 'Drafts' : 'Scheduled Posts';
        $prefix = $drafts ? 'bitstream-composer-draft' : 'bitstream-composer-scheduled';
        $filter_class = $drafts ? 'bitstream-composer-drafts-filter-btn' : 'bitstream-composer-scheduled-filter-btn';
        $list_class = $drafts ? 'bitstream-composer-drafts-list' : 'bitstream-composer-scheduled-list';
        $noun = $drafts ? 'draft' : 'scheduled bit';
        $empty = $drafts ? 'No drafts yet.' : 'No scheduled Bits or Rebits yet.';
        $filters = [
            'all'   => ['fa-solid fa-list', 'All'],
            'bit'   => ['fa-solid fa-comment', 'Bits'],
            'rebit' => ['fa-solid fa-link', 'Rebits'],
        ];
        ?>
            <div class="bitstream-composer-modal bitstream-composer-modal-<?php echo esc_attr($modal); ?>" hidden>
                <div class="bitstream-composer-modal-backdrop" data-composer-modal-close="<?php echo esc_attr($modal); ?>"></div>
                <div class="bitstream-composer-modal-dialog bitstream-composer-modal-dialog-wide" role="dialog"
                    aria-modal="true" aria-label="<?php echo esc_attr($title); ?>">
                    <header class="bitstream-composer-modal-header">
                        <h3><?php echo esc_html($title); ?></h3>
                        <button type="button" class="bitstream-composer-modal-close" data-composer-modal-close="<?php echo esc_attr($modal); ?>"
                            aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                    </header>
                    <div class="bitstream-settings-tabs bitstream-post-list-tabs">
                        <?php foreach ($filters as $filter => [$icon, $label]): ?>
                            <button type="button"
                                class="bitstream-settings-tab <?php echo esc_attr($filter_class); ?><?php echo $filter === 'all' ? ' is-active' : ''; ?>"
                                data-filter="<?php echo esc_attr($filter); ?>"><i class="<?php echo esc_attr($icon); ?>" aria-hidden="true"></i> <span><?php echo esc_html($label); ?></span></button>
                        <?php endforeach; ?>
                    </div>
                    <div class="bitstream-composer-modal-body">
                        <div class="bitstream-scheduled-list <?php echo esc_attr($list_class); ?>">
                            <?php if ($query->have_posts()): ?>
                                <?php while ($query->have_posts()):
                                    $query->the_post();
                                    $item_id = get_the_ID();
                                    $is_highlighted = ($highlight_id > 0 && $highlight_id === $item_id);
                                    ?>
                                    <article
                                        class="bitstream-scheduled-item <?php echo esc_attr($prefix); ?>-item <?php echo $is_highlighted ? 'is-highlighted' : ''; ?>"
                                        data-type="<?php echo BitStream_Bit::is_rebit($item_id) ? 'rebit' : 'bit'; ?>"
                                        data-post-id="<?php echo esc_attr($item_id); ?>">
                                        <div class="bitstream-composer-scheduled-info">
                                            <?php self::render_composer_item_preview($item_id, $drafts ? 'draft' : 'scheduled'); ?>
                                        </div>
                                        <div class="bitstream-composer-scheduled-actions">
                                            <button type="button"
                                                class="<?php echo esc_attr($prefix); ?>-load bitstream-composer-action-btn"
                                                data-post-id="<?php echo esc_attr($item_id); ?>" title="<?php echo esc_attr('Edit ' . $noun); ?>"
                                                aria-label="<?php echo esc_attr('Edit ' . $noun); ?>">
                                                <i class="fa-solid fa-pencil" aria-hidden="true"></i>
                                            </button>
                                            <button type="button"
                                                class="<?php echo esc_attr($prefix); ?>-delete bitstream-composer-action-btn is-danger"
                                                data-post-id="<?php echo esc_attr($item_id); ?>" title="<?php echo esc_attr('Delete ' . $noun); ?>"
                                                aria-label="<?php echo esc_attr('Delete ' . $noun); ?>">
                                                <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                            </button>
                                        </div>
                                    </article>
                                <?php endwhile; ?>
                                <?php wp_reset_postdata(); ?>
                            <?php else: ?>
                                <p class="bitstream-composer-scheduled-empty"><?php echo esc_html($empty); ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php
    }

    /**
     * Render preview content and meta badges for an item in Drafts or Scheduled list.
     */
    private static function render_composer_item_preview($post_id, $context = 'draft')
    {
        $post_id = intval($post_id);
        if ($post_id <= 0) {
            return;
        }

        $rebit_url = BitStream_Bit::rebit_url($post_id);
        $is_rebit = $rebit_url !== '';
        $summary = BitStream_Link_Data::get_summary($post_id);
        $rebit_display_title = $summary['title'] !== '' ? $summary['title'] : $rebit_url;

        // Text without media (a gallery's "+N" overlay is not text).
        $clean_content = BitStream_Bit::text(get_post_field('post_content', $post_id));

        $mood = BitStream_Bit::mood($post_id);
        $mood_emoji = wp_strip_all_tags($mood['emoji']);
        $mood_emotion = $mood['emotion'];

        $quote_id = BitStream_Bit::quote_id($post_id);

        $media_count = count(BitStream_Bit::media_ids($post_id));
        if ($media_count <= 0 && ((int) get_post_meta($post_id, '_bitstream_rebit_attachment_id', true) > 0 || has_post_thumbnail($post_id) || $summary['image'] !== '')) {
            $media_count = 1;
        }

        echo '<strong>' . ($is_rebit ? 'Rebit' : 'Bit') . '</strong>';

        if ($is_rebit && !empty($rebit_display_title)) {
            echo '<div class="bitstream-composer-item-rebit-preview">';
            echo '<i class="fa-solid fa-link" aria-hidden="true"></i>';
            echo '<span>' . esc_html(wp_trim_words($rebit_display_title, 12)) . '</span>';
            echo '</div>';
        }

        if ($clean_content !== '') {
            // Escaped before trimming too: wp_trim_words() strips anything tag-like, such as "x<y"
            // (esc_html() leaves the entities already there as they are).
            echo '<p>' . esc_html(wp_trim_words(htmlspecialchars($clean_content, ENT_QUOTES, 'UTF-8'), 16)) . '</p>';
        } elseif (!$is_rebit && empty($mood_emotion) && $media_count <= 0 && $quote_id <= 0) {
            echo '<p class="bitstream-composer-item-empty">(Empty draft)</p>';
        }

        if (!empty($mood_emotion) || $media_count > 0 || $quote_id > 0) {
            echo '<div class="bitstream-composer-item-badges">';

            if (!empty($mood_emotion)) {
                echo '<span class="bitstream-item-badge bitstream-item-badge-mood">';
                if (!empty($mood_emoji)) {
                    echo '<span class="bs-badge-emoji">' . esc_html($mood_emoji) . '</span> ';
                }
                echo 'Feeling ' . esc_html($mood_emotion);
                echo '</span>';
            }

            if ($media_count > 0) {
                echo '<span class="bitstream-item-badge bitstream-item-badge-media">';
                echo '<i class="fa-solid fa-image" aria-hidden="true"></i> ';
                echo ($media_count > 1 ? esc_html($media_count . ' Media') : 'Media');
                echo '</span>';
            }

            if ($quote_id > 0) {
                echo '<span class="bitstream-item-badge bitstream-item-badge-quote">';
                echo '<i class="fa-solid fa-quote-left" aria-hidden="true"></i> Quote';
                echo '</span>';
            }

            echo '</div>';
        }

        // The exact moment (UTC) is in datetime: the composer shows it in the writer's own
        // timezone, like the schedule picker (the text is the site's time until then).
        $scheduled = $context === 'scheduled';
        $gmt = $scheduled ? get_post_time('Y-m-d\TH:i:s\Z', true, $post_id) : get_post_modified_time('Y-m-d\TH:i:s\Z', true, $post_id);
        $local = $scheduled ? get_the_date('Y-m-d H:i', $post_id) : get_the_modified_date('Y-m-d H:i', $post_id);
        echo '<small>' . ($scheduled ? 'Scheduled for ' : 'Last modified ') . '<time class="bitstream-local-time" datetime="' . esc_attr($gmt) . '">' . esc_html($local) . '</time></small>';
    }

    /**
     * How many bits an author has with a status ('draft' or 'future'), cached in user meta
     * until one of their bits changes (see flush_user_post_counts()).
     *
     * @param int    $author_id
     * @param string $status
     * @return int
     */
    public static function user_bit_count($author_id, $status)
    {
        $keys = ['draft' => '_bitstream_draft_count', 'future' => '_bitstream_scheduled_count'];
        $author_id = (int) $author_id;
        if ($author_id <= 0 || !isset($keys[$status])) {
            return 0;
        }
        $cached = get_user_meta($author_id, $keys[$status], true);
        if ($cached !== '') {
            return (int) $cached;
        }
        /** @var \wpdb $wpdb */
        global $wpdb;
        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'bit' AND post_status = %s AND post_author = %d",
            $status,
            $author_id
        ));
        update_user_meta($author_id, $keys[$status], $count);
        return $count;
    }

    /**
     * Flush cached draft and scheduled post counts for a user.
     *
     * @param int $author_id Author user ID
     */
    public static function flush_user_post_counts($author_id)
    {
        $author_id = intval($author_id);
        if ($author_id > 0) {
            delete_user_meta($author_id, '_bitstream_draft_count');
            delete_user_meta($author_id, '_bitstream_scheduled_count');
        }
    }

    /**
     * Flush user post counts when post status transitions.
     */
    public static function flush_user_post_counts_on_transition($new_status, $old_status, $post)
    {
        if ($post && $post->post_type === 'bit') {
            self::flush_user_post_counts($post->post_author);
        }
    }

    /**
     * Flush user post counts when a post is about to be deleted.
     */
    public static function flush_user_post_counts_on_delete($post_id)
    {
        $post = get_post($post_id);
        if ($post && $post->post_type === 'bit') {
            self::flush_user_post_counts($post->post_author);
        }
    }
}
