<?php
/**
 * History Container
 *
 * Represents a container for logs related to a specific process.
 * Each History object has a unique UUID and can append various types of logs.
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
 * Class AIPS_History_Container
 *
 * A container for tracking and logging a specific process or activity.
 */
class AIPS_History_Container {
	
	/**
	 * @var string Unique identifier for this history container
	 */
	private $uuid;
	
	/**
	 * @var string|null Correlation ID linking this container to a run
	 */
	private $correlation_id;
	
	/**
	 * @var int|null Database ID once persisted
	 */
	private $history_id;
	
	/**
	 * @var string Type of history (e.g., 'post_generation', 'topic_generation')
	 */
	private $type;
	
	/**
	 * @var array Metadata for this history container
	 */
	private $metadata;
	
	/**
	 * @var AIPS_History_Repository_Interface Repository for database operations
	 */
	private $repository;
	
	/**
	 * @var AIPS_Generation_Session|null Optional session tracker
	 */
	private $session;
	
	/**
	 * @var bool Whether this history has been persisted to database
	 */
	private $is_persisted;
	
	/**
	 * Initialize a new History container
	 *
	 * @param AIPS_History_Repository_Interface $repository Repository instance
	 * @param string $type Type of history container
	 * @param array $metadata Optional metadata
	 * @param int|null $existing_history_id Optional. Load existing container by ID
	 */
	public function __construct(AIPS_History_Repository_Interface $repository, $type, $metadata = array(), $existing_history_id = null) {
		$this->repository = $repository;
		$this->session = null;
		
		if ($existing_history_id) {
			// Load existing history container
			$history = $repository->get_by_id($existing_history_id);
			if ($history) {
				$this->uuid = $history->uuid;
				$this->correlation_id = isset($history->correlation_id) ? $history->correlation_id : null;
				$this->history_id = $history->id;
				$this->type = $type;
				$this->metadata = $metadata;
				$this->is_persisted = true;
				return;
			}
		}
		
		// Resolve correlation ID: prefer explicit metadata value, fall back to the
		// currently active ID from the static manager, then leave null.
		$this->correlation_id = isset($metadata['correlation_id']) && $metadata['correlation_id']
			? $metadata['correlation_id']
			: AIPS_Correlation_ID::get();
		
		// Create new container
		$this->uuid = AIPS_Utilities::generate_uuid();
		$this->history_id = null;
		$this->type = $type;
		$this->metadata = $metadata;
		$this->is_persisted = false;
		
		// Persist to database immediately
		$this->persist();
	}
	
	/**
	 * Load an existing History Container by ID
	 *
	 * @param AIPS_History_Repository_Interface $repository Repository instance
	 * @param int $history_id History ID to load
	 * @return AIPS_History_Container|null Container instance or null if not found
	 */
	public static function load_existing(AIPS_History_Repository_Interface $repository, $history_id) {
		$history = $repository->get_by_id($history_id);
		if (!$history) {
			return null;
		}
		
		// Preserve original metadata from the history record
		$metadata = array();
		if (isset($history->post_id) && $history->post_id) {
			$metadata['post_id'] = $history->post_id;
		}
		if (isset($history->template_id) && $history->template_id) {
			$metadata['template_id'] = $history->template_id;
		}
		if (isset($history->campaign_id) && $history->campaign_id) {
			$metadata['campaign_id'] = $history->campaign_id;
		}
		if (isset($history->author_id) && $history->author_id) {
			$metadata['author_id'] = $history->author_id;
		}
		if (isset($history->topic_id) && $history->topic_id) {
			$metadata['topic_id'] = $history->topic_id;
		}
		if (isset($history->creation_method) && $history->creation_method) {
			$metadata['creation_method'] = $history->creation_method;
		}
		
		$history_type = isset($history->type) && $history->type
			? $history->type
			: (isset($history->creation_method) && $history->creation_method ? $history->creation_method : 'post_generation');

		// Create container with existing ID and preserved metadata
		return new self($repository, $history_type, $metadata, $history_id);
	}

	/**
	 * Resolve an existing History Container for a post context.
	 *
	 * Uses the provided history ID when available, validates that it belongs to
	 * the given post, and otherwise falls back to the most recent history record
	 * for the post.
	 *
	 * @param AIPS_History_Repository_Interface $repository Repository instance.
	 * @param int                     $post_id Post ID.
	 * @param int                     $history_id Optional history ID from the active session.
	 * @return AIPS_History_Container|WP_Error
	 */
	public static function resolve_existing(AIPS_History_Repository_Interface $repository, $post_id = 0, $history_id = 0) {
		$post_id = absint($post_id);
		$history_id = absint($history_id);
		$history_record = null;

		if ($history_id > 0) {
			$history_record = $repository->get_by_id($history_id);

			if (!$history_record) {
				return new WP_Error('no_history', __('Could not find history record.', 'ai-post-scheduler'));
			}

			if ($post_id > 0 && isset($history_record->post_id) && absint($history_record->post_id) > 0 && absint($history_record->post_id) !== $post_id) {
				return new WP_Error('history_mismatch', __('History record does not belong to this post.', 'ai-post-scheduler'));
			}
		} elseif ($post_id > 0) {
			$history_record = $repository->get_by_post_id($post_id);

			if (!$history_record) {
				return new WP_Error('no_history', __('Could not find history record for post.', 'ai-post-scheduler'));
			}
		} else {
			return new WP_Error('missing_history', __('History context is required.', 'ai-post-scheduler'));
		}

		$history_container = self::load_existing($repository, $history_record->id);
		if (!$history_container) {
			return new WP_Error('container_load_failed', __('Could not load history container.', 'ai-post-scheduler'));
		}

		return $history_container;
	}

	/**
	 * Resolve an existing History Container, or create one for the post if none exists.
	 *
	 * @param AIPS_History_Repository_Interface $repository Repository instance.
	 * @param int                               $post_id    Post ID.
	 * @param int                               $history_id Optional history ID.
	 * @return AIPS_History_Container|WP_Error Container on success, WP_Error on failure.
	 */
	public static function resolve_or_create(AIPS_History_Repository_Interface $repository, $post_id = 0, $history_id = 0) {
		$container = self::resolve_existing($repository, $post_id, $history_id);
		if (!is_wp_error($container)) {
			return $container;
		}

		$post_id = absint($post_id);
		if ($post_id <= 0) {
			return $container;
		}

		$post = get_post($post_id);
		$metadata = array(
			'post_id'         => $post_id,
			'post_type'       => $post ? $post->post_type : 'post',
			'generated_title' => $post ? $post->post_title : '',
			'creation_method' => 'ai_edit',
			// A generation row is what get_by_post_id() returns. An unclassified
			// ai_edit container is stored as an event and the next save cannot
			// find it, so each AI Edit would open a new orphan container.
			'record_kind'     => AIPS_History_Record_Kind::GENERATION,
			'status'          => 'completed',
		);

		$new_container = new self($repository, 'post_generation', $metadata);
		if ($new_container->get_id()) {
			return $new_container;
		}

		return $container;
	}
	
	/**
	 * Persist this history container to the database
	 *
	 * @return bool True on success, false on failure
	 */
	private function persist() {
		if ($this->is_persisted) {
			return true;
		}
		
		$data = array_merge(
			array(
				'uuid' => $this->uuid,
				'correlation_id' => $this->correlation_id,
				'creation_method' => isset($this->metadata['creation_method']) && $this->metadata['creation_method']
					? $this->metadata['creation_method']
					: $this->type,
				'status' => 'processing',
			),
			$this->metadata
		);

		$data = apply_filters('aips_history_record_data', $data, null);

		$this->history_id = $this->repository->create($data);

		if ($this->history_id) {
			$this->is_persisted = true;
			do_action('aips_history_created', $this->history_id, $this->type, $this->metadata);
			return true;
		}

		return false;
	}
	
	/**
	 * Get the UUID for this history container
	 *
	 * @return string UUID
	 */
	public function get_uuid() {
		return $this->uuid;
	}

	/**
	 * Get the correlation ID associated with this history container.
	 *
	 * Returns the ID that links this container to all other history records
	 * created during the same run (schedule execution, generation chain, etc.).
	 *
	 * @return string|null Correlation ID or null if none was set.
	 */
	public function get_correlation_id() {
		return $this->correlation_id;
	}
	
	/**
	 * Get the database ID for this history container
	 *
	 * @return int|null Database ID or null if not persisted
	 */
	public function get_id() {
		return $this->history_id;
	}
	
	/**
	 * Record a log entry to this history container.
	 *
	 * This is the primary method for appending logs to a history container.
	 *
	 * @param string $log_type Type of log (e.g., 'activity', 'ai_request', 'ai_response', 'error', 'debug')
	 * @param string $message Human-readable message
	 * @param mixed $input Optional input data (will be JSON encoded)
	 * @param mixed $output Optional output data (will be JSON encoded)
	 * @param array $context Optional additional context
	 * @return int|false Log entry ID on success, false on failure
	 */
	public function record($log_type, $message, $input = null, $output = null, $context = array()) {
		if (!$this->is_persisted) {
			return false;
		}
		
		// Determine history type ID based on log_type
		$history_type_id = $this->map_log_type_to_history_type($log_type);
		
		// Build details array — log_subtype carries the semantic string label
		// so callers can search/display it even though there is no log_type column.
		$details = array(
			'log_subtype' => $log_type,
			'message'     => $message,
			'timestamp'   => AIPS_DateTime::now()->timestamp(),
		);
		
		// Add input if provided
		if ($input !== null) {
			$details['input'] = is_array($input) || is_object($input) ? $input : array('value' => $input);
		}
		
		// Add output if provided
		if ($output !== null) {
			if (is_string($output) && strlen($output) > 500) {
				// Store the real AI response text. This used to be base64-encoded,
				// which inflated the row ~33% and rendered as an unreadable Base64 blob
				// in the History "AI Response" view. We only sanitize to valid UTF-8 so
				// wp_json_encode() of details can never fail on stray bytes. Legacy rows
				// that still carry base64 (with the output_encoded flag) are decoded on
				// read by the display layer.
				$details['output'] = function_exists('wp_check_invalid_utf8')
					? wp_check_invalid_utf8($output, true)
					: $output;
			} else {
				$details['output'] = is_array($output) || is_object($output) ? $output : array('value' => $output);
			}
		}
		
		// Merge additional context
		if (!empty($this->metadata['post_id']) && !isset($context['post_id'])) {
			$context['post_id'] = absint($this->metadata['post_id']);
		}

		if (!empty($context)) {
			$details['context'] = $context;
		}
		
		// Track AI calls in session if applicable
		if ($this->session && $log_type === 'ai_request') {
			$this->session->log_ai_call();
		}
		
		// Track errors in session if applicable
		if ($this->session && $log_type === 'error') {
			$this->session->add_error();
		}
		
		$log_id = $this->repository->add_log_entry(
			$this->history_id,
			$details,
			$history_type_id
		);

		if ($log_id) {
			do_action('aips_history_log_added', $this->history_id, $log_type, $details);
		}

		return $log_id;
	}
	
	/**
	 * Map a log type string to a history type ID constant
	 *
	 * @param string $log_type Log type string
	 * @return int History type ID
	 */
	private function map_log_type_to_history_type($log_type) {
		$map = array(
			'activity' => AIPS_History_Type::ACTIVITY,
			'ai_request' => AIPS_History_Type::AI_REQUEST,
			'ai_response' => AIPS_History_Type::AI_RESPONSE,
			'error' => AIPS_History_Type::ERROR,
			'warning' => AIPS_History_Type::WARNING,
			'info' => AIPS_History_Type::INFO,
			'debug' => AIPS_History_Type::DEBUG,
			'log' => AIPS_History_Type::LOG,
			'trigger_source' => AIPS_History_Type::ACTIVITY,
			'trigger_method' => AIPS_History_Type::ACTIVITY,
			'metric_generation_result' => AIPS_History_Type::METRIC,
			'session_metadata' => AIPS_History_Type::SESSION_METADATA,
			'conversation_transcript' => AIPS_History_Type::AI_CONVERSATION,
		);
		
		return isset($map[$log_type]) ? $map[$log_type] : AIPS_History_Type::LOG;
	}
	
	/**
	 * Log an error with comprehensive context
	 * 
	 * Standardized error logging that captures all relevant context for debugging.
	 * Automatically includes PHP error state, memory usage, and performance metrics.
	 *
	 * @param string $message Human-readable error message
	 * @param array $error_details Error-specific details (e.g., component, error_code, attempt)
	 * @param WP_Error|null $wp_error Optional WP_Error object for additional context
	 * @return int|false Log entry ID on success, false on failure
	 */
	public function record_error($message, $error_details = array(), $wp_error = null) {
		$context = array_merge(
			array(
				'timestamp' => microtime(true),
				'php_error' => error_get_last(),
				'memory_usage' => memory_get_usage(true),
				'memory_peak' => memory_get_peak_usage(true),
			),
			$error_details
		);
		
		// Add WP_Error details if provided
		if ($wp_error && is_wp_error($wp_error)) {
			$context['wp_error_code'] = $wp_error->get_error_code();
			$context['wp_error_message'] = $wp_error->get_error_message();
			$context['wp_error_data'] = $wp_error->get_error_data();
		}
		
		return $this->record('error', $message, $error_details, null, $context);
	}
	
	/**
	 * Log a user-initiated action
	 * 
	 * Tracks manual operations triggered by users (vs automated/scheduled operations).
	 * Includes user context automatically.
	 *
	 * @param string $action Action type (e.g., 'manual_generation', 'bulk_delete', 'manual_publish')
	 * @param string $message Human-readable description
	 * @param array $action_data Data specific to this action
	 * @return int|false Log entry ID on success, false on failure
	 */
	public function record_user_action($action, $message, $action_data = array()) {
		$context = array(
			'action_type' => $action,
			'user_id' => get_current_user_id(),
			'user_login' => wp_get_current_user()->user_login,
			'timestamp' => microtime(true),
			'source' => 'manual_ui',
		);
		
		return $this->record('activity', $message, $action_data, null, $context);
	}
	
	/**
	 * Complete this history container as terminated.
	 *
	 * Used when an operator setting stops the run before any work is attempted.
	 * The run neither succeeded nor failed, so it is closed with its own
	 * terminal status rather than being left open in 'processing'.
	 *
	 * @param string $message Human-readable reason the run was terminated.
	 * @param array  $result_data Optional additional columns to persist.
	 * @return bool True on success, false on failure
	 */
	public function complete_terminated($message, $result_data = array()) {
		if (!$this->is_persisted) {
			return false;
		}

		if ($this->session) {
			$this->session->complete(array(
				'success' => false,
				'error'   => $message,
			));
		}

		$update_data = apply_filters('aips_history_record_data', array_merge(
			array(
				'status'        => AIPS_History_Event_Status::TERMINATED,
				'error_message' => $message,
				'completed_at'  => AIPS_DateTime::now()->timestamp(),
			),
			$result_data
		), $this->history_id);

		$success = $this->repository->update($this->history_id, $update_data) !== false;

		if ($success) {
			do_action('aips_history_updated', $this->history_id, $update_data, 'processing');
		}

		return $success;
	}

	/**
	 * Complete this history container with success
	 *
	 * @param array $result_data Result data (e.g., post_id, title, content)
	 * @return bool True on success, false on failure
	 */
	public function complete_success($result_data = array()) {
		if (!$this->is_persisted) {
			return false;
		}
		
		// Complete session if exists
		if ($this->session) {
			$this->session->complete(array_merge(
				array('success' => true),
				$result_data
			));
		}
		
		return $this->close_with_status('completed', $result_data);
	}

	/**
	 * Complete this history container as partially successful.
	 *
	 * Some intended outcomes succeeded and others did not (for example a post was
	 * created but a component failed).
	 *
	 * @param string $message     Human-readable summary of what did not succeed.
	 * @param array  $result_data Optional additional columns to persist.
	 * @return bool True on success, false on failure
	 */
	public function complete_partial($message = '', $result_data = array()) {
		if (!$this->is_persisted) {
			return false;
		}

		if ($this->session) {
			$this->session->complete(array_merge(
				array('success' => true, 'partial' => true),
				$result_data
			));
		}

		if ($message !== '') {
			$result_data['error_message'] = $message;
		}

		return $this->close_with_status('partial', $result_data);
	}

	/**
	 * Persist a terminal status for this container.
	 *
	 * The status is applied after the caller's data, so a `status` key inside
	 * $result_data can never override the outcome the completing method names.
	 *
	 * @param string $status      Terminal status to write.
	 * @param array  $result_data Additional columns to persist.
	 * @return bool True on success, false on failure
	 */
	private function close_with_status($status, array $result_data) {
		unset($result_data['status']);

		$update_data = array_merge(
			array('completed_at' => AIPS_DateTime::now()->timestamp()),
			$result_data,
			array('status' => $status)
		);

		$update_data = apply_filters('aips_history_record_data', $update_data, $this->history_id);

		$success = $this->repository->update($this->history_id, $update_data) !== false;

		if ($success) {
			do_action('aips_history_updated', $this->history_id, $update_data, 'processing');
		}

		return $success;
	}
	
	/**
	 * Complete this history container with failure
	 *
	 * @param string $error_message Error message
	 * @param array $error_data Optional additional error data
	 * @return bool True on success, false on failure
	 */
	public function complete_failure($error_message, $error_data = array()) {
		if (!$this->is_persisted) {
			return false;
		}
		
		// Complete session if exists
		if ($this->session) {
			$this->session->complete(array(
				'success' => false,
				'error' => $error_message,
			));
		}
		
		// Log the error
		$this->record('error', $error_message, null, null, $error_data);

		// Update history status
		$update_data = apply_filters('aips_history_record_data', array(
			'status' => 'failed',
			'error_message' => $error_message,
			'completed_at' => AIPS_DateTime::now()->timestamp(),
		), $this->history_id);

		$success = $this->repository->update($this->history_id, $update_data) !== false;

		if ($success) {
			do_action('aips_history_updated', $this->history_id, $update_data, 'processing');
		}

		return $success;
	}
	
	/**
	 * Attach a generation session to this history container
	 *
	 * @param AIPS_Generation_Context|object $context Generation context
	 * @param object|null $voice Optional voice object
	 * @return self For method chaining
	 */
	public function with_session($context, $voice = null) {
		$this->session = new AIPS_Generation_Session();
		$this->session->start($context, $voice);
		return $this;
	}
	
	/**
	 * Get the session tracker if attached
	 *
	 * @return AIPS_Generation_Session|null
	 */
	public function get_session() {
		return $this->session;
	}
}
