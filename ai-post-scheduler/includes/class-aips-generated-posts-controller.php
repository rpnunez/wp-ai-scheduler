<?php
/**
 * Generated Posts Controller
 *
 * Handles the "Generated Posts" admin page showing all posts created by this plugin.
 * Provides detailed session view with AI calls, logs, and activity data.
 *
 * @package AI_Post_Scheduler
 * @since 2.0.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Generated_Posts_Controller
 *
 * Manages the Generated Posts admin interface and AJAX endpoints for viewing post generation sessions.
 */
class AIPS_Generated_Posts_Controller {
	
	/**
	 * @var AIPS_History_Repository Repository for database operations
	 */
	private $history_repository;
	
	/**
	 * @var AIPS_Schedule_Repository Schedule repository for schedule data
	 */
	private $schedule_repository;
	
	/**
	 * @var array Cache for template names to avoid N+1 queries
	 */
	private $template_cache = array();
	
	/**
	 * @var array Cache for author names to avoid N+1 queries
	 */
	private $author_cache = array();
	
	/**
	 * @var array Cache for topic titles to avoid N+1 queries
	 */
	private $topic_cache = array();
	
	/**
	 * Initialize the controller
	 */
	public function __construct() {
		$this->history_repository = new AIPS_History_Repository();
		$this->schedule_repository = new AIPS_Schedule_Repository();
		
		// Register AJAX handlers
		add_action('wp_ajax_aips_get_post_session', array($this, 'ajax_get_post_session'));
		add_action('wp_ajax_aips_get_session_json', array($this, 'ajax_get_session_json'));
		// AJAX endpoint to download the session JSON as a file
		add_action('wp_ajax_aips_download_session_json', array($this, 'ajax_download_session_json'));
		add_action('wp_ajax_aips_repair_partial_post', array($this, 'ajax_repair_partial_post'));
		add_action('wp_ajax_aips_repair_partial_posts_bulk', array($this, 'ajax_repair_partial_posts_bulk'));
	}
	
	/**
	 * Active Content tab for the current request.
	 *
	 * Shared by the page, its Screen Options and its assets, so they always agree.
	 *
	 * @return string Canonical tab key; the default tab when the requested one is unknown.
	 */
	public static function get_active_tab_key() {
		$hubs = AIPS_Admin_Page_Context::get_canonical_hubs();
		$hub  = $hubs[AIPS_Admin_Page_Context::HUB_CONTENT];
		$tab  = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
		$tab  = AIPS_Admin_Page_Context::normalize_tab_key(AIPS_Admin_Page_Context::HUB_CONTENT, $tab);

		return isset($hub['sections'][$tab]) ? $tab : $hub['default_tab'];
	}

	/**
	 * Render the Content admin page.
	 *
	 * Only the active tab is queried and rendered: every section link loads the page again.
	 */
	public function render_page() {
		$controller = $this;
		$active_tab = self::get_active_tab_key();
		$tab_data   = $this->get_tab_view_data($active_tab);

		include AIPS_PLUGIN_DIR . 'templates/admin/content.php';
	}

	/**
	 * Data the page header needs as well as the tab. Other tabs load theirs in render_tab_content().
	 *
	 * @param string $active_tab Canonical tab key.
	 * @return array<string, mixed>
	 */
	private function get_tab_view_data($active_tab) {
		switch ($active_tab) {
			case 'aips-generated-posts':
				return $this->get_generated_posts_view_data();
			case 'aips-partial-generations':
				return $this->get_partial_generations_view_data();
			case 'aips-pending-review':
				return $this->get_pending_review_view_data();
		}

		return array();
	}

	/**
	 * Render one Content tab.
	 *
	 * @param string               $active_tab Canonical tab key.
	 * @param array<string, mixed> $tab_data   Data from get_tab_view_data().
	 * @return void
	 */
	public function render_tab_content($active_tab, array $tab_data = array()) {
		switch ($active_tab) {
			case 'aips-generated-posts':
				$this->render_tab(__('Generated Posts', 'ai-post-scheduler'), 'tab-generated-posts.php', $tab_data, true);
				break;
			case 'aips-partial-generations':
				$this->render_tab(__('Partial Generations', 'ai-post-scheduler'), 'tab-partial-generations.php', $tab_data, true);
				break;
			case 'aips-pending-review':
				$this->render_tab(__('Pending Review', 'ai-post-scheduler'), 'tab-pending-review.php', $tab_data, true);
				break;
			case 'aips-content-indexer':
				$this->render_tab(__('Content Indexer', 'ai-post-scheduler'), 'content-intelligence.php', static function() {
					return (new AIPS_Content_Indexer_Controller())->get_intelligence_hub_view_data();
				});
				break;
			case 'aips-link-report':
				$this->render_tab(__('Link Report', 'ai-post-scheduler'), 'link-report.php', static function() {
					return (new AIPS_Link_Report_Controller())->get_view_data();
				});
				break;
			case 'aips-broken-links':
				$this->render_tab(__('Broken Links', 'ai-post-scheduler'), 'broken-links.php', static function() {
					return (new AIPS_Broken_Links_Controller())->get_view_data();
				});
				break;
			case 'aips-link-rules':
				$this->render_tab(__('Link Rules', 'ai-post-scheduler'), 'link-rules.php', static function() {
					return (new AIPS_Link_Rules_Controller())->get_view_data();
				});
				break;
			case 'aips-redirects':
				$this->render_tab(__('Redirects', 'ai-post-scheduler'), 'redirects.php', static function() {
					return (new AIPS_Redirects_Controller())->get_view_data();
				});
				break;
			case 'aips-silos':
				$this->render_tab(__('Silos', 'ai-post-scheduler'), 'silos.php', static function() {
					return (new AIPS_Silos_Controller())->get_view_data();
				});
				break;
			case 'aips-content-clusters':
				$this->render_tab(__('Topic Clusters', 'ai-post-scheduler'), 'content-intelligence-clusters.php', static function() {
					return (new AIPS_Content_Indexer_Controller())->get_clusters_view_data();
				});
				break;
			case 'aips-content-cannibalization':
				$this->render_tab(__('Cannibalization Shield', 'ai-post-scheduler'), 'content-intelligence-cannibalization.php', static function() {
					return array_merge(
						(new AIPS_Content_Indexer_Controller())->get_cannibalization_view_data(),
						(new AIPS_Consolidation_Controller())->get_view_data()
					);
				});
				break;
			case 'aips-monetized-posts':
				$this->render_tab(__('Monetized Posts', 'ai-post-scheduler'), 'tab-monetized-posts.php', array(), true);
				break;
		}
	}

	/**
	 * Include a tab template. An error in the tab leaves the rest of the page usable.
	 *
	 * @param string         $title     Tab title, for the error message.
	 * @param string         $template  File in templates/admin/.
	 * @param array|callable $view_data Template variables, or a callback returning them.
	 * @param bool           $panel     Whether to wrap the tab in a content panel.
	 * @return void
	 */
	private function render_tab($title, $template, $view_data, $panel = false) {
		$controller = $this;

		if ($panel) {
			echo '<div class="aips-content-panel">';
		}

		AIPS_Admin_Menu_Helper::safe_render(static function() use ($controller, $template, $view_data) {
			extract(is_callable($view_data) ? $view_data() : $view_data);
			include AIPS_PLUGIN_DIR . 'templates/admin/' . $template;
		}, $title, true);

		if ($panel) {
			echo '</div>';
		}
	}

	/**
	 * Filter values and dropdown options shared by the three article tabs.
	 *
	 * @return array<string, mixed>
	 */
	private function get_filter_view_data() {
		return array(
			'search_query'          => isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '',
			'author_id'             => isset($_GET['author_id']) ? absint($_GET['author_id']) : 0,
			'template_id'           => isset($_GET['template_id']) ? absint($_GET['template_id']) : 0,
			'campaign_id'           => isset($_GET['campaign_id']) ? absint($_GET['campaign_id']) : 0,
			'post_type_filter'      => isset($_GET['post_type']) ? sanitize_key(wp_unslash($_GET['post_type'])) : '',
			'templates'             => (new AIPS_Template_Repository())->get_all(),
			'selectable_post_types' => AIPS_Utilities::get_selectable_post_types(),
		);
	}

	/**
	 * Data for the Generated Posts tab.
	 *
	 * @return array<string, mixed>
	 */
	private function get_generated_posts_view_data() {
		$filters      = $this->get_filter_view_data();
		$current_page = isset($_GET['generated_paged']) ? absint($_GET['generated_paged']) : 1;

		$history = $this->history_repository->get_history(array(
			'page' => $current_page,
			'per_page' => 20,
			'status' => 'generated', // completed and partial runs both produced a post
			'search' => $filters['search_query'],
			'author_id' => $filters['author_id'],
			'template_id' => $filters['template_id'],
			'campaign_id' => $filters['campaign_id'],
			'post_type' => $filters['post_type_filter'],
			'fields' => 'list', // Explicitly use lightweight list fields for UI listing
		));

		// Hoist date/time format lookups outside of loops to prevent N+1 query overhead
		$date_format = get_option('date_format');
		$time_format = get_option('time_format');
		$datetime_format = $date_format . ' ' . $time_format;

		// Pre-fetch posts for history items to avoid N+1 query overhead
		$history_post_ids = array();
		foreach ($history['items'] as $item) {
			if (!empty($item->post_id)) {
				$history_post_ids[] = $item->post_id;
			}
		}

		if (!empty($history_post_ids) && function_exists('_prime_post_caches')) {
			_prime_post_caches(array_unique($history_post_ids), false, true);
		}

		// Build one row per generated post
		$posts_data = array();
		foreach ($history['items'] as $item) {
			if (!$item->post_id) {
				continue;
			}
			
			$post = get_post($item->post_id);
			if (!$post) {
				continue;
			}
			
			// Format source information
			$source = $this->format_source($item);

			// Use a GMT timestamp to avoid timezone skew when formatting relative time.
			// The Published column only means something once the post is public;
			// for a future-dated post that same timestamp is its scheduled
			// publish time, which is what the Scheduled column reports. Showing
			// post_date under "Published" regardless of status is what produced
			// rows published months before they were generated.
			$post_timestamp = (int) get_post_time('U', true, $post);
			$published_timestamp = ('publish' === $post->post_status) ? $post_timestamp : null;
			$scheduled_timestamp = ('future' === $post->post_status) ? $post_timestamp : null;
			
			$posts_data[] = array(
				'id' => $item->post_id,
				'history_id' => $item->id,
				'post_id' => $item->post_id,
				'post_type' => $post->post_type,
				'title' => $post->post_title,
				'date_generated' => AIPS_DateTime::formatRelativeOrAbsolute($item->created_at, $datetime_format),
				'date_published' => AIPS_DateTime::formatRelativeOrAbsolute($published_timestamp, $datetime_format),
				'date_scheduled' => AIPS_DateTime::formatRelativeOrAbsolute($scheduled_timestamp, $datetime_format),
				'edit_link' => esc_url_raw(get_edit_post_link($item->post_id)),
				'source' => $source,
			);
		}

		return array_merge($filters, array(
			'history'      => $history,
			'posts_data'   => $posts_data,
			'current_page' => $current_page,
			'authors'      => (new AIPS_Authors_Repository())->get_all(),
			'campaigns'    => AIPS_Campaigns_Repository::instance()->get_campaign_filter_options(),
		));
	}

	/**
	 * Data for the Pending Review tab.
	 *
	 * The WP_List_Table reads its own filters and pagination, and gives the tab native
	 * Screen Options (drafts per page, column show/hide).
	 *
	 * @return array<string, mixed>
	 */
	private function get_pending_review_view_data() {
		$review_table = new AIPS_Pending_Review_List_Table(array('controller' => $this));
		$review_table->prepare_items();

		return array_merge($this->get_filter_view_data(), array('review_table' => $review_table));
	}

	/**
	 * Data for the Partial Generations tab.
	 *
	 * @return array<string, mixed>
	 */
	private function get_partial_generations_view_data() {
		$filters         = $this->get_filter_view_data();
		$partial_page    = isset($_GET['partial_paged']) ? absint($_GET['partial_paged']) : 1;
		$datetime_format = get_option('date_format') . ' ' . get_option('time_format');

		$partial_generations = $this->history_repository->get_partial_generations(array(
			'page' => $partial_page,
			'per_page' => 20,
			'search' => $filters['search_query'],
			'author_id' => $filters['author_id'],
			'template_id' => $filters['template_id'],
			'post_type' => $filters['post_type_filter'],
		));

		// Pre-fetch posts for partial generations to avoid N+1 query overhead
		$partial_post_ids = array();
		foreach ($partial_generations['items'] as $item) {
			if (!empty($item->post_id)) {
				$partial_post_ids[] = $item->post_id;
			}
		}

		if (!empty($partial_post_ids) && function_exists('_prime_post_caches')) {
			_prime_post_caches(array_unique($partial_post_ids), false, true);
		}

		$partial_posts_data = array();
		foreach ($partial_generations['items'] as $item) {
			if (!$item->post_id) {
				continue;
			}

			$post = get_post($item->post_id);
			if (!$post) {
				continue;
			}

			$placeholder_raw = get_post_meta($item->post_id, AIPS_Post_Manager::META_PLACEHOLDER_COMPONENTS, true);
			$placeholders    = is_string($placeholder_raw) && '' !== $placeholder_raw ? json_decode($placeholder_raw, true) : (is_array($placeholder_raw) ? $placeholder_raw : array());
			$retry_raw       = get_post_meta($item->post_id, '_aips_generation_retry', true);
			$retry_meta      = is_array($retry_raw) ? $retry_raw : (is_string($retry_raw) && '' !== $retry_raw ? json_decode($retry_raw, true) : array());
			$gen_state       = (string) get_post_meta($item->post_id, '_aips_generation_state', true);

			$partial_posts_data[] = array(
				'id' => $item->post_id,
				'history_id' => $item->id,
				'post_id' => $item->post_id,
				'post_type' => $post->post_type,
				'title' => $post->post_title,
				'date_generated' => AIPS_DateTime::formatRelativeOrAbsolute($item->created_at, $datetime_format),
				'date_updated' => AIPS_DateTime::formatRelativeOrAbsolute($item->post_modified, $datetime_format),
				'edit_link' => esc_url_raw(get_edit_post_link($item->post_id)),
				'post_status' => $item->post_status,
				'is_currently_incomplete' => ('true' === (string) $item->is_currently_incomplete),
				'source' => $this->format_source($item),
				'missing_components' => $this->get_missing_components($item->component_statuses),
				'placeholder_components' => is_array($placeholders) ? $placeholders : array(),
				'generation_state' => $gen_state ?: (('true' === (string) $item->is_currently_incomplete) ? 'partial_retryable' : 'complete'),
				'retry_count' => isset($retry_meta['count']) ? (int) $retry_meta['count'] : 0,
				'next_retry_at' => isset($retry_meta['next_retry_at']) ? (int) $retry_meta['next_retry_at'] : 0,
				'last_error' => isset($retry_meta['last_error']) ? (string) $retry_meta['last_error'] : '',
			);
		}

		return array_merge($filters, array(
			'partial_generations'  => $partial_generations,
			'partial_posts_data'   => $partial_posts_data,
			'partial_current_page' => $partial_page,
			'authors'              => (new AIPS_Authors_Repository())->get_all(),
		));
	}

	/**
	 * Convert stored component status JSON into a list of failed component labels.
	 *
	 * @param string|null $component_statuses_json Stored component status JSON.
	 * @return array List of missing component labels.
	 */
	public function get_missing_components($component_statuses_json) {
		$labels = array(
			'post_title' => __('Title', 'ai-post-scheduler'),
			'post_excerpt' => __('Excerpt', 'ai-post-scheduler'),
			'post_content' => __('Content', 'ai-post-scheduler'),
			'featured_image' => __('Featured Image', 'ai-post-scheduler'),
			'post_images' => __('Post Images', 'ai-post-scheduler'),
		);

		$decoded = json_decode((string) $component_statuses_json, true);
		if (!is_array($decoded)) {
			return array();
		}

		$missing = array();
		foreach ($labels as $key => $label) {
			if (array_key_exists($key, $decoded) && !$decoded[$key]) {
				$missing[] = $label;
			}
		}

		return $missing;
	}

	/**
	 * Get a display label for a WordPress post status.
	 *
	 * @param string $post_status Post status slug.
	 * @return string
	 */
	public function format_post_status($post_status) {
		$status_object = get_post_status_object($post_status);
		if ($status_object && !empty($status_object->label)) {
			return $status_object->label;
		}

		return ucfirst(str_replace('_', ' ', (string) $post_status));
	}
	
	/**
	 * AJAX handler to get detailed session data for a post
	 */
	public function ajax_get_post_session() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$history_id = isset($_POST['history_id']) ? absint($_POST['history_id']) : 0;
		
		if (!$history_id) {
			AIPS_Ajax_Response::error(__('Invalid history ID.', 'ai-post-scheduler'));
		}
		
		// Get history item with all logs
		$history_item = $this->history_repository->get_by_id($history_id);
		
		if (!$history_item) {
			AIPS_Ajax_Response::error(__('History item not found.', 'ai-post-scheduler'));
		}
		
		// Organize logs by type
		$logs = array();
		$ai_calls = array();
		
		foreach ($history_item->log as $log_entry) {
			$details = json_decode($log_entry->details, true);

			// Decode any legacy base64-encoded output up front so every branch below
			// (AI response, generic logs, debug) shows the real text. New rows are
			// stored unencoded, so this only touches historical rows.
			if (is_array($details) && isset($details['output']) && !empty($details['output_encoded']) && is_string($details['output'])) {
				$decoded = base64_decode($details['output'], true);
				if ($decoded !== false) {
					$details['output'] = $decoded;
					unset($details['output_encoded']);
				}
			}

			// Categorize based on history_type_id
			$type_id = isset($log_entry->history_type_id) ? (int) $log_entry->history_type_id : AIPS_History_Type::LOG;
			
			switch ($type_id) {
				case AIPS_History_Type::AI_REQUEST:
				case AIPS_History_Type::AI_RESPONSE:
					// Group AI requests and responses together by component
					$component_type = isset($details['context']['component']) ? $details['context']['component'] : 'unknown';
					
					if (!isset($ai_calls[$component_type])) {
						$ai_calls[$component_type] = array(
							'type' => $component_type,
							'label' => ucfirst(str_replace('_', ' ', $component_type)),
							'request' => null,
							'response' => null,
						);
					}
					
					if ($type_id === AIPS_History_Type::AI_REQUEST) {
						$ai_calls[$component_type]['request'] = $details;
					} else {
						// Output already decoded at the top of the loop (legacy base64).
						$ai_calls[$component_type]['response'] = $details;
					}
					break;
					
				case AIPS_History_Type::ERROR:
				case AIPS_History_Type::WARNING:
				case AIPS_History_Type::LOG:
				case AIPS_History_Type::INFO:
				case AIPS_History_Type::DEBUG:
					$logs[] = array(
						'type' => AIPS_History_Type::get_label($type_id),
						'type_id' => $type_id,
						'timestamp' => $log_entry->timestamp,
						'log_type' => isset($details['log_subtype']) ? (string) $details['log_subtype'] : '',
						'details' => $details,
					);
					break;
			}
		}
		
		// Convert ai_calls to indexed array for easier JS iteration
		$ai_calls = array_values($ai_calls);
		
		// Collect regenerations / revisions per component
		$component_revisions = array();
		if ($history_item->post_id) {
			$components = array('title', 'slug', 'excerpt', 'content', 'featured_image', 'post_images');
			$post_id = absint($history_item->post_id);
			foreach ((new AIPS_Post_Images_Generated_Repository())->get_for_post_history($post_id, (int) $history_item->id) as $image_row) {
				$components[] = 'post_image_' . (int) $image_row->id;
			}
			foreach ($components as $component) {
				$component_revisions[$component] = $this->history_repository->get_component_revisions(
					$post_id,
					$component,
					20
				);
			}
		}
		
		AIPS_Ajax_Response::success(array(
			'history' => array(
				'id' => $history_item->id,
				'status' => $history_item->status,
				'created_at' => $history_item->created_at,
				'completed_at' => $history_item->completed_at,
				'generated_title' => $history_item->generated_title,
				'post_id' => $history_item->post_id,
			),
			'logs' => $logs,
			'ai_calls' => $ai_calls,
			'component_revisions' => $component_revisions,
		));
	}
	
	/**
	 * AJAX handler that returns a downloadable JSON file for a session
	 *
	 * This keeps the existing AJAX endpoint that returns the JSON string for JS consumption,
	 * while providing a dedicated endpoint that sends proper download headers so the browser
	 * will prompt the user to save the JSON to disk.
	 */
	public function ajax_download_session_json() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$history_id = isset($_POST['history_id']) ? absint($_POST['history_id']) : 0;
		
		if (!$history_id) {
			AIPS_Ajax_Response::error(__('Invalid history ID.', 'ai-post-scheduler'));
		}
		
		// Get history item to inspect size/complexity
		$history_item = $this->history_repository->get_by_id($history_id);
		if (!$history_item) {
			AIPS_Ajax_Response::error(__('History item not found.', 'ai-post-scheduler'));
		}
		
		// Heuristic: if there are many log entries, write to tempfile instead of echoing directly
		$log_count = isset($history_item->log) && is_array($history_item->log) ? count($history_item->log) : 0;
		// Read thresholds from configuration
		$config = AIPS_Config::get_instance();
		$TEMPFILE_LOG_THRESHOLD = (int) $config->get_option('generated_posts_log_threshold_tmpfile', 200);
		
		$converter = new AIPS_Session_To_JSON();
		
		if ($log_count >= $TEMPFILE_LOG_THRESHOLD) {
			$temp = $converter->generate_json_to_tempfile($history_id, true);
			if (is_wp_error($temp)) {
				AIPS_Ajax_Response::error(array('message' => $temp->get_error_message()));
			}
			
			// Read the file and send it directly instead of redirecting
			// This prevents double downloads when form is submitted with target="_blank"
			$filepath = $temp['path'];
			$filename = basename($filepath);
			
			if (!file_exists($filepath)) {
				AIPS_Ajax_Response::error(__('Export file not found.', 'ai-post-scheduler'));
			}
			
			$json_string = file_get_contents($filepath);
			if ($json_string === false) {
				AIPS_Ajax_Response::error(__('Failed to read export file.', 'ai-post-scheduler'));
			}
			
			// Send download headers and the JSON payload
			if (!headers_sent()) {
				header('Content-Description: File Transfer');
				header('Content-Type: application/json; charset=utf-8');
				header('Content-Disposition: attachment; filename="' . $filename . '"');
				header('Content-Transfer-Encoding: binary');
				header('Expires: 0');
				header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
				header('Pragma: public');
				header('Content-Length: ' . strlen($json_string));
			}
			
			echo $json_string;
			AIPS_Request_Terminator::terminate('ajax_download_session_json');
		}
		
		// Small session: generate string and send directly
		$json_string = $converter->generate_json_string($history_id, true);
		
		if (is_wp_error($json_string)) {
			AIPS_Ajax_Response::error(array('message' => $json_string->get_error_message()));
		}
		
		// Build a safe filename including history id and timestamp
		$timestamp = AIPS_DateTime::now()->toDisplay('Ymd-His');
		$filename = sprintf('aips-session-%d-%s.json', $history_id, $timestamp);
		
		// Send download headers and the JSON payload
		if (!headers_sent()) {
			header('Content-Description: File Transfer');
			header('Content-Type: application/json; charset=utf-8');
			header('Content-Disposition: attachment; filename="' . $filename . '"');
			header('Content-Transfer-Encoding: binary');
			header('Expires: 0');
			header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
			header('Pragma: public');
			header('Content-Length: ' . strlen($json_string));
		}
		
		echo $json_string;
		// Terminate immediately to avoid extra output
		AIPS_Request_Terminator::terminate('ajax_download_session_json');
	}

	/**
	 * AJAX handler to get complete session JSON for debugging/BI purposes
	 */
	public function ajax_get_session_json() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$history_id = isset($_POST['history_id']) ? absint($_POST['history_id']) : 0;
		
		if (!$history_id) {
			AIPS_Ajax_Response::error(__('Invalid history ID.', 'ai-post-scheduler'));
		}
		
		// Use the Session To JSON converter
		$converter = new AIPS_Session_To_JSON();
		$json_string = $converter->generate_json_string($history_id, true);
		
		if (is_wp_error($json_string)) {
			AIPS_Ajax_Response::error(array('message' => $json_string->get_error_message()));
		}
		
		AIPS_Ajax_Response::success(array(
			'json' => $json_string,
		));
	}
	
	/**
	 * Format source information for display
	 *
	 * @param object $history_item History item from database
	 * @return string Formatted source string (unescaped - caller must escape)
	 */
	public function format_source($history_item) {
		$source = '';

		$template_id = !empty($history_item->template_id) ? (int) $history_item->template_id : 0;
		$author_id   = !empty($history_item->author_id) ? (int) $history_item->author_id : 0;
		$topic_id    = !empty($history_item->topic_id) ? (int) $history_item->topic_id : 0;

		// A topic knows its own author, so a row carrying only topic_id can still
		// be attributed. Without this, author-post-generation rows (which have no
		// topic) and topic-only rows both fell through to "Unknown".
		if (!$author_id && $topic_id) {
			$topic = $this->get_cached_topic($topic_id);
			if ($topic && !empty($topic->author_id)) {
				$author_id = (int) $topic->author_id;
			}
		}

		if ($template_id) {
			// `list` field sets already join the template name; only fall back to a
			// per-row lookup when that join is absent.
			$template_name = !empty($history_item->template_name) ? $history_item->template_name : '';
			if ($template_name === '') {
				if (!isset($this->template_cache[$template_id])) {
					$template_repository = new AIPS_Template_Repository();
					$this->template_cache[$template_id] = $template_repository->get_by_id($template_id);
				}
				$template = $this->template_cache[$template_id];
				if ($template && isset($template->name)) {
					$template_name = $template->name;
				}
			}

			$source = __('Template', 'ai-post-scheduler');
			if ($template_name !== '') {
				$source .= ': ' . $template_name;
			}
		} elseif ($author_id) {
			if (!isset($this->author_cache[$author_id])) {
				$authors_repository = new AIPS_Authors_Repository();
				$this->author_cache[$author_id] = $authors_repository->get_by_id($author_id);
			}

			$author = $this->author_cache[$author_id];
			$topic  = $topic_id ? $this->get_cached_topic($topic_id) : null;

			$source = __('Author', 'ai-post-scheduler');
			if ($author && isset($author->name)) {
				$source .= ': ' . $author->name;
			}
			if ($topic && isset($topic->topic_title)) {
				$source .= ' - ' . $topic->topic_title;
			}
		} else {
			$source = __('Unknown', 'ai-post-scheduler');
		}

		// Add creation method if available
		if (!empty($history_item->creation_method)) {
			$source .= ' (' . $this->format_creation_method($history_item->creation_method) . ')';
		}

		return $source;
	}

	/**
	 * Resolve an author topic, caching per request.
	 *
	 * @param int $topic_id Topic ID.
	 * @return object|null
	 */
	private function get_cached_topic($topic_id) {
		$topic_id = (int) $topic_id;

		if (!isset($this->topic_cache[$topic_id])) {
			$topics_repository = new AIPS_Author_Topics_Repository();
			$this->topic_cache[$topic_id] = $topics_repository->get_by_id($topic_id);
		}

		return $this->topic_cache[$topic_id];
	}

	/**
	 * Human-readable label for a history creation_method.
	 *
	 * Everything that was not `manual` used to be labelled "Scheduled", which
	 * mislabelled bulk and batch runs.
	 *
	 * @param string $creation_method Raw creation_method column value.
	 * @return string
	 */
	private function format_creation_method($creation_method) {
		$creation_method = (string) $creation_method;

		if (strpos($creation_method, 'manual') !== false || strpos($creation_method, 'admin') !== false) {
			return __('Manual', 'ai-post-scheduler');
		}

		if (strpos($creation_method, 'bulk') !== false || strpos($creation_method, 'batch') !== false) {
			return __('Bulk', 'ai-post-scheduler');
		}

		return __('Scheduled', 'ai-post-scheduler');
	}

	/**
	 * AJAX: Repair a single partial post in place.
	 */
	public function ajax_repair_partial_post() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
		if (!$post_id) {
			AIPS_Ajax_Response::error(__('Invalid post ID.', 'ai-post-scheduler'));
		}

		$service = new AIPS_Partial_Generation_Repair_Service();
		$result  = $service->repair($post_id, true);
		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error(array('message' => $result->get_error_message()));
		}

		AIPS_Ajax_Response::success($result);
	}

	/**
	 * AJAX: Repair multiple partial posts in bulk.
	 */
	public function ajax_repair_partial_posts_bulk() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$post_ids = isset($_POST['post_ids']) && is_array($_POST['post_ids'])
			? array_filter(array_map('absint', $_POST['post_ids']))
			: array();

		if (empty($post_ids)) {
			AIPS_Ajax_Response::error(__('No post IDs provided.', 'ai-post-scheduler'));
		}

		$service      = new AIPS_Partial_Generation_Repair_Service();
		$repaired     = 0;
		$failed       = 0;
		$repaired_ids = array();
		$failed_ids   = array();

		foreach ($post_ids as $post_id) {
			$res = $service->repair($post_id, true);
			if (is_wp_error($res) || (isset($res['status']) && 'complete' !== $res['status'])) {
				$failed++;
				$failed_ids[] = $post_id;
			} else {
				$repaired++;
				$repaired_ids[] = $post_id;
			}
		}

		AIPS_Ajax_Response::success(array(
			'repaired'     => $repaired,
			'failed'       => $failed,
			'repaired_ids' => $repaired_ids,
			'failed_ids'   => $failed_ids,
		));
	}
}
