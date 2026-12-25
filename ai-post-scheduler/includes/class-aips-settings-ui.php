<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Class AIPS_Settings_UI
 *
 * Handles the rendering of settings fields and sections, as well as sanitization
 * of those settings.
 *
 * @package AI_Post_Scheduler
 */
class AIPS_Settings_UI {
	/**
	 * Magic fallback for retired field and section callbacks.
	 *
	 * Delegates to AIPS_Settings_Form_Renderer or AIPS_Settings_Manager
	 * ensuring backward compatibility for third-party or test callers.
	 *
	 * @param string $name Method name.
	 * @param array  $arguments Method arguments.
	 * @return void
	 */
	public function __call( $name, $arguments ) {
		if ( str_ends_with( $name, '_field_callback' ) ) {
			$raw_key  = substr( $name, 0, -strlen( '_field_callback' ) );
			$registry = AIPS_Settings_Registry::instance();
			$key      = $raw_key;
			if ( ! $registry->has_definition( $key ) && $registry->has_definition( 'aips_' . $key ) ) {
				$key = 'aips_' . $key;
			}
			$def = $registry->get_definition( $key );
			if ( $def ) {
				$renderer = new AIPS_Settings_Form_Renderer();
				$renderer->render_field( $def );
				return;
			}
		}

		if ( str_ends_with( $name, '_section_callback' ) ) {
			return;
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			trigger_error( "Call to undefined method AIPS_Settings_UI::{$name}()", E_USER_WARNING );
		}
	}


	/** Retention is disabled at zero; never convert a negative value into deletion. */

	public function sanitize_source_archive_retention_days( $value ) {
		return max( 0, min( 3650, (int) $value ) );
	}

    /**
     * Sanitize the bulk-publish background threshold: a whole number, clamped to
     * a sane range so the Pending Review publish path always behaves predictably.
     *
     * @param mixed $value Raw submitted value.
     * @return int
     */

    public function sanitize_bulk_publish_async_threshold($value) {
        $value = absint($value);
        if ($value < 2) {
            $value = 2;
        } elseif ($value > 500) {
            $value = 500;
        }
        return $value;
    }

	/**
	 * Render the summarized digest eligible notification types multi-checkbox callback.
	 *
	 * @return void
	 */

	public function notif_digest_types_field_callback() {
		$selected_types = (array) AIPS_Config::get_instance()->get_option('aips_notif_digest_types', array('post_generated', 'post_ready_for_review'));
		$eligible_types = AIPS_Notification_Registry::get_digest_eligible_types();
		?>
		<fieldset>
			<legend class="screen-reader-text"><span><?php esc_html_e('Eligible Notification Types', 'ai-post-scheduler'); ?></span></legend>
			<?php foreach ($eligible_types as $type_key => $meta) : ?>
				<label class="aips-checkbox-label-block">
					<input type="checkbox" name="aips_notif_digest_types[]" value="<?php echo esc_attr($type_key); ?>" <?php checked(in_array($type_key, $selected_types, true)); ?>>
					<strong><?php echo esc_html($meta['label']); ?></strong>
					<span class="description aips-checkbox-label-desc">&mdash; <?php echo esc_html($meta['description']); ?></span>
				</label>
			<?php endforeach; ?>
		</fieldset>
		<p class="description"><?php esc_html_e('Select which notification types are intercepted into the digest. Critical errors and system resilience alerts are never batched.', 'ai-post-scheduler'); ?></p>
		<?php
	}

	/**
	 * Render the summarized digest manual queue flush action callback.
	 *
	 * @return void
	 */

	public function notif_digest_actions_field_callback() {
		$queue_count = AIPS_Notifications::instance()->get_digest_queue_count();
		?>
		<div class="aips-settings-action-row">
			<button type="button" id="aips-flush-digest-btn" class="button button-secondary">
				<?php esc_html_e('Send Pending Digest Now', 'ai-post-scheduler'); ?>
			</button>
			<span class="description">
				<?php
				printf(
					/* translators: %s: span element containing pending count */
					esc_html__('Currently %s pending notifications in the digest queue.', 'ai-post-scheduler'),
					'<strong id="aips-digest-queue-count">' . esc_html($queue_count) . '</strong>'
				);
				?>
			</span>
		</div>
		<?php
	}

    /**
     * Sanitize comma-separated notification email addresses.
     *
     * @param mixed $value Raw option value.
     * @return string
     */

    public function sanitize_notification_emails($value) {
        $emails = preg_split('/\s*,\s*/', (string) $value);
        $emails = is_array($emails) ? $emails : array();
        $sanitized = array();

        foreach ($emails as $email) {
            $email = sanitize_email($email);
            if (!empty($email) && is_email($email)) {
                $sanitized[] = $email;
            }
        }

        $sanitized = array_values(array_unique($sanitized));

        return implode(', ', $sanitized);
    }

    /**
     * Sanitize notification preference channel modes.
     *
     * @param mixed $value Raw option value.
     * @return array
     */

    public function sanitize_notification_preferences($value) {
        $preferences = is_array($value) ? $value : array();
        $defaults = AIPS_Config::get_instance()->get_option('aips_notification_preferences');
        $allowed_modes = array_keys(AIPS_Notifications::get_channel_mode_options());
        $sanitized = array();

        foreach (AIPS_Notifications::get_notification_type_registry() as $type => $meta) {
            $fallback_mode = isset($defaults[$type]) ? $defaults[$type] : (isset($meta['default_mode']) ? $meta['default_mode'] : 'both');
            $mode = isset($preferences[$type]) ? sanitize_key($preferences[$type]) : $fallback_mode;

            if (!in_array($mode, $allowed_modes, true)) {
                $mode = $fallback_mode;
            }

            $sanitized[$type] = $mode;
        }

        return $sanitized;
    }

	/**
	 * Sanitize the summarized digest count threshold (2–50).
	 *
	 * @param mixed $value Raw input.
	 * @return int Clamped integer between 2 and 50.
	 */

	public function sanitize_digest_threshold($value) {
		if (!is_numeric($value)) {
			return 5;
		}
		$val = intval($value);
		if ($val < 2) {
			$val = 2;
		} elseif ($val > 50) {
			$val = 50;
		}
		return $val;
	}

	/**
	 * Sanitize the summarized digest maximum delay window.
	 *
	 * @param mixed $value Raw input in seconds.
	 * @return int Valid delay in seconds (default 3600).
	 */

	public function sanitize_digest_max_delay($value) {
		$val = absint($value);
		$allowed = array(900, 1800, 3600, 7200, 21600);
		return in_array($val, $allowed, true) ? $val : 3600;
	}

	/**
	 * Sanitize the summarized digest eligible notification types.
	 *
	 * @param mixed $value Raw input array of type keys.
	 * @return array Sanitized list of eligible notification type keys.
	 */

	public function sanitize_digest_types($value) {
		if (!is_array($value)) {
			return array();
		}
		$eligible = array_keys(AIPS_Notification_Registry::get_digest_eligible_types());
		$sanitized = array();
		foreach ($value as $type) {
			$type = sanitize_key($type);
			if (in_array($type, $eligible, true)) {
				$sanitized[] = $type;
			}
		}
		return array_values(array_unique($sanitized));
	}

    /**
     * Sanitize an auto-link confidence threshold (0.50 - 1.00).
     *
     * @param mixed $value Raw value.
     * @return float
     */

    public function sanitize_autolink_threshold($value) {
        if (!is_numeric($value)) {
            return 0.85;
        }
        return round(min(1.0, max(0.5, (float) $value)), 2);
    }

    /**
     * Sanitize an auto-link count limit (1 - 100).
     *
     * @param mixed $value Raw value.
     * @return int
     */

    public function sanitize_autolink_limit($value) {
        return min(100, max(1, absint($value)));
    }

    /**
     * Sanitize the rel attribute applied to auto-inserted links.
     *
     * @param mixed $value Raw value.
     * @return string One of '', 'nofollow', 'sponsored', 'ugc'.
     */

    public function sanitize_autolink_rel($value) {
        $value = sanitize_key((string) $value);
        return in_array($value, array('nofollow', 'sponsored', 'ugc'), true) ? $value : '';
    }

    /**
     * Sanitize and validate the selected cache driver value.
     *
     * @param mixed $value Raw input value.
     * @return string Sanitized driver name, or 'array' as safe fallback.
     */

    public function sanitize_cache_driver( $value ) {
        $allowed = array('auto', 'array', 'db', 'wp_object_cache');
        $legacy  = array('session', 'redis');
        $value   = sanitize_text_field( (string) $value );

        if (in_array($value, $legacy, true)) {
            return 'wp_object_cache';
        }

        return in_array($value, $allowed, true) ? $value : 'array';
    }

	/**
	 * Render verbose activity logging toggle (Card 4).
	 *
	 * @return void
	 */

	public function indexer_verbose_history_field_callback() {
		$value = (bool) AIPS_Config::get_instance()->get_option('aips_indexer_verbose_history', false);
		?>
		<label for="aips_indexer_verbose_history">
			<input type="checkbox" name="aips_indexer_verbose_history" id="aips_indexer_verbose_history" value="1" <?php checked($value); ?>>
			<?php esc_html_e('Enable verbose indexer run logging in History tab', 'ai-post-scheduler'); ?>
		</label>
		<p class="description"><?php esc_html_e('Leave disabled for large reindex runs to limit History log volume.', 'ai-post-scheduler'); ?></p>
		<?php
	}

	/**
	 * Render the bulk auto-linking toggle (Internal Linking tab).
	 *
	 * @return void
	 */

	public function autolink_enabled_field_callback() {
		$enabled = (bool) AIPS_Config::get_instance()->get_option('aips_autolink_enabled', false);
		?>
		<label for="aips_autolink_enabled">
			<input type="checkbox" name="aips_autolink_enabled" id="aips_autolink_enabled" value="1" <?php checked($enabled); ?>>
			<strong><?php esc_html_e('Allow bulk auto-link runs to insert internal links automatically', 'ai-post-scheduler'); ?></strong>
		</label>
		<p class="description">
			<?php esc_html_e('Links at or above the auto-apply threshold are inserted; links between the review and auto-apply thresholds wait in a review queue. Every insertion can be undone individually or per run.', 'ai-post-scheduler'); ?>
		</p>
		<?php
	}

	/**
	 * Render the auto-apply and review confidence thresholds (Card 7).
	 *
	 * @return void
	 */

	public function autolink_thresholds_field_callback() {
		$config = AIPS_Config::get_instance();
		$auto   = (float) $config->get_option('aips_autolink_auto_apply_threshold', 0.85);
		$review = (float) $config->get_option('aips_autolink_review_threshold', 0.70);
		?>
		<fieldset class="aips-autolink-thresholds">
			<div class="aips-rate-limits-grid">
				<div class="aips-rate-limit-field">
					<label for="aips_autolink_auto_apply_threshold"><?php esc_html_e('Auto-apply at:', 'ai-post-scheduler'); ?></label>
					<input type="number" min="0.5" max="1" step="0.01" name="aips_autolink_auto_apply_threshold" id="aips_autolink_auto_apply_threshold" value="<?php echo esc_attr((string) $auto); ?>" class="small-text">
				</div>
				<div class="aips-rate-limit-field">
					<label for="aips_autolink_review_threshold"><?php esc_html_e('Send to review at:', 'ai-post-scheduler'); ?></label>
					<input type="number" min="0.5" max="1" step="0.01" name="aips_autolink_review_threshold" id="aips_autolink_review_threshold" value="<?php echo esc_attr((string) $review); ?>" class="small-text">
				</div>
			</div>
			<p class="description"><?php esc_html_e('Confidence combines semantic similarity with anchor-text quality (0.50 - 1.00). Suggestions below the review threshold are skipped.', 'ai-post-scheduler'); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * Render the per-post and per-target link caps (Card 7).
	 *
	 * @return void
	 */

	public function autolink_limits_field_callback() {
		$config = AIPS_Config::get_instance();
		$fields = array(
			'aips_autolink_max_links_per_post'          => array((int) $config->get_option('aips_autolink_max_links_per_post', 3), __('New links per post, per run:', 'ai-post-scheduler')),
			'aips_autolink_max_total_internal_per_post' => array((int) $config->get_option('aips_autolink_max_total_internal_per_post', 15), __('Max internal links in a post:', 'ai-post-scheduler')),
			'aips_autolink_max_inbound_per_target'      => array((int) $config->get_option('aips_autolink_max_inbound_per_target', 5), __('New inbound links per target, per run:', 'ai-post-scheduler')),
		);
		?>
		<fieldset class="aips-autolink-limits">
			<div class="aips-rate-limits-grid">
				<?php foreach ($fields as $name => $field) : ?>
					<div class="aips-rate-limit-field">
						<label for="<?php echo esc_attr($name); ?>"><?php echo esc_html($field[1]); ?></label>
						<input type="number" min="1" max="100" step="1" name="<?php echo esc_attr($name); ?>" id="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr((string) $field[0]); ?>" class="small-text">
					</div>
				<?php endforeach; ?>
			</div>
			<p class="description"><?php esc_html_e('Posts already at the internal link cap never receive automatic links.', 'ai-post-scheduler'); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * Render placement and link attribute options (Card 7).
	 *
	 * @return void
	 */

	public function autolink_placement_field_callback() {
		$config     = AIPS_Config::get_instance();
		$skip_first = (bool) $config->get_option('aips_autolink_skip_first_paragraph', true);
		$rel        = (string) $config->get_option('aips_autolink_rel', '');
		$new_tab    = (bool) $config->get_option('aips_autolink_target_blank', false);
		$rel_labels = array(
			''          => __('None (recommended for internal links)', 'ai-post-scheduler'),
			'nofollow'  => 'nofollow',
			'sponsored' => 'sponsored',
			'ugc'       => 'ugc',
		);
		?>
		<fieldset class="aips-autolink-placement">
			<label for="aips_autolink_skip_first_paragraph">
				<input type="checkbox" name="aips_autolink_skip_first_paragraph" id="aips_autolink_skip_first_paragraph" value="1" <?php checked($skip_first); ?>>
				<?php esc_html_e('Never link inside the first paragraph', 'ai-post-scheduler'); ?>
			</label>
			<br>
			<label for="aips_autolink_target_blank">
				<input type="checkbox" name="aips_autolink_target_blank" id="aips_autolink_target_blank" value="1" <?php checked($new_tab); ?>>
				<?php esc_html_e('Open auto-inserted links in a new tab', 'ai-post-scheduler'); ?>
			</label>
			<p>
				<label for="aips_autolink_rel"><?php esc_html_e('rel attribute:', 'ai-post-scheduler'); ?></label>
				<select name="aips_autolink_rel" id="aips_autolink_rel">
					<?php foreach ($rel_labels as $value => $label) : ?>
						<option value="<?php echo esc_attr($value); ?>" <?php selected($rel, $value); ?>><?php echo esc_html($label); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<p class="description"><?php esc_html_e('Links are never placed inside headings, existing links, code, buttons, shortcodes or HTML blocks.', 'ai-post-scheduler'); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * Sanitize author topic auto approval mode.
	 *
	 * @param mixed $value Submitted value.
	 * @return string ('manual', 'all', 'score', 'similarity').
	 */

	public function sanitize_author_topic_auto_approval_mode($value) {
		return AIPS_Author_Topic_Approval_Policy::normalize_mode($value);
	}

	/**
	 * Sanitize author topic auto approval fallback.
	 *
	 * @param mixed $value Submitted value.
	 * @return string ('pending', 'rejected', 'smart_split').
	 */

	public function sanitize_author_topic_auto_approval_fallback($value) {
		return AIPS_Author_Topic_Approval_Policy::normalize_fallback($value);
	}

	/**
	 * Sanitize an auto-approval threshold expressed as an integer 1-100.
	 *
	 * @param mixed $value Submitted value.
	 * @return int
	 */

	public function sanitize_author_topic_auto_approval_percent($value) {
		return max(1, min(100, absint($value)));
	}

	/**
	 * Sanitize the maximum duplicate similarity (0.50-0.99).
	 *
	 * @param mixed $value Submitted value.
	 * @return float
	 */

	public function sanitize_author_topic_auto_approval_max_similarity($value) {
		return max(0.50, min(0.99, (float) $value));
	}

}
