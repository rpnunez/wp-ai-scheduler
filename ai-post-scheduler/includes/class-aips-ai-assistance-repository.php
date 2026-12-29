<?php
/**
 * AI Assistance Repository
 *
 * Database abstraction layer for AI field suggestion history.
 *
 * @package AI_Post_Scheduler
 * @since 2.5.1
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_AI_Assistance_Repository
 *
 * Repository pattern implementation for AI assistance data access.
 * Encapsulates all database operations related to AI field suggestions.
 */
class AIPS_AI_Assistance_Repository {

	/**
	 * @var wpdb WordPress database abstraction object.
	 */
	private $wpdb;

	/**
	 * @var string The ai_assistance table name (with prefix).
	 */
	private $table_name;

	/**
	 * Initialize the repository.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb       = $wpdb;
		$this->table_name = $wpdb->prefix . 'aips_ai_assistance';
	}

	/**
	 * Insert a new AI assistance record.
	 *
	 * @param array $data {
	 *     Record data.
	 *     @type string   $session_id      Browser session identifier.
	 *     @type int|null $user_id         WordPress user ID, or null.
	 *     @type string   $form_context    Form identifier (e.g. 'authors').
	 *     @type string   $field_key       Field HTML ID (e.g. 'author_name').
	 *     @type string   $request_object  JSON-encoded request payload.
	 *     @type string   $prompt          Full prompt sent to the AI.
	 *     @type string   $response        AI-generated response text.
	 * }
	 * @return int|false New record ID on success, 0 when history is disabled (retention 0), false on failure.
	 */
	public function create( array $data ) {
		if ( AIPS_Settings::get_ai_assistance_retention_days() === 0 ) {
			return 0;
		}

		$this->delete_expired();
		$result = $this->wpdb->insert(
			$this->table_name,
			array(
				'session_id'     => sanitize_text_field( $data['session_id'] ),
				'user_id'        => isset( $data['user_id'] ) ? absint( $data['user_id'] ) : null,
				'form_context'   => sanitize_text_field( $data['form_context'] ),
				'field_key'      => sanitize_text_field( $data['field_key'] ),
				'request_object' => isset( $data['request_object'] ) ? $data['request_object'] : '',
				'prompt'         => $data['prompt'],
				'response'       => $data['response'],
				'created_at'     => AIPS_DateTime::now()->timestamp(),
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d' )
		);
		return $result ? $this->wpdb->insert_id : false;
	}

	/**
	 * Get AI suggestions for a given session and field, newest first.
	 *
	 * @param string $session_id   Browser session identifier.
	 * @param string $form_context Form identifier.
	 * @param string $field_key    Field HTML ID.
	 * @param int    $limit        Maximum number of records to return. Default 15.
	 * @return array Array of record objects.
	 */
	public function get_by_session_and_field( string $session_id, string $form_context, string $field_key, int $limit = 15 ): array {
		$this->delete_expired();
		$cutoff = $this->get_retention_cutoff();
		if ( null === $cutoff ) {
			return array();
		}

		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, session_id, form_context, field_key, request_object, prompt, response, created_at FROM {$this->table_name}
				WHERE session_id = %s
				AND form_context = %s
				AND field_key = %s
				AND created_at >= %d
				ORDER BY created_at DESC
				LIMIT %d",
				$session_id,
				$form_context,
				$field_key,
				$cutoff,
				$limit
			)
		);
	}

	/**
	 * Get all-time AI suggestions for a field, newest first.
	 *
	 * @param string $form_context Form identifier.
	 * @param string $field_key    Field HTML ID.
	 * @param int    $limit        Maximum number of records to return. Default 20.
	 * @return array Array of record objects.
	 */
	public function get_by_field( string $form_context, string $field_key, int $limit = 20 ): array {
		$this->delete_expired();
		$cutoff = $this->get_retention_cutoff();
		if ( null === $cutoff ) {
			return array();
		}

		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, session_id, form_context, field_key, request_object, prompt, response, created_at FROM {$this->table_name}
				WHERE form_context = %s
				AND field_key = %s
				AND created_at >= %d
				ORDER BY created_at DESC
				LIMIT %d",
				$form_context,
				$field_key,
				$cutoff,
				$limit
			)
		);
	}

	/**
	 * Delete one history record owned by the current admin-visible library.
	 *
	 * @param int $id History record ID.
	 * @return bool Whether the delete query succeeded.
	 */
	public function delete( int $id ): bool {
		return false !== $this->wpdb->delete(
			$this->table_name,
			array( 'id' => absint( $id ) ),
			array( '%d' )
		);
	}

	/**
	 * Delete every AI Assistance history record.
	 *
	 * @return bool Whether the delete query succeeded.
	 */
	public function clear_all(): bool {
		return false !== $this->wpdb->query( "DELETE FROM {$this->table_name}" );
	}

	/**
	 * Oldest created_at timestamp the retention setting still keeps.
	 *
	 * Reads filter on this so expired rows never show while the throttled
	 * delete_expired() has not run yet, or right after the setting is lowered.
	 *
	 * @return int|null Cutoff timestamp, or null when history is disabled (retention 0).
	 */
	private function get_retention_cutoff() {
		$days = AIPS_Settings::get_ai_assistance_retention_days();
		if ( $days === 0 ) {
			return null;
		}

		return AIPS_DateTime::now()->timestamp() - ( $days * DAY_IN_SECONDS );
	}

	/**
	 * Remove records outside the selected retention period.
	 *
	 * Runs at most once an hour; reads apply the same cutoff themselves.
	 *
	 * @return void
	 */
	public function delete_expired(): void {
		$throttle_key = 'aips_ai_assist_pruned';
		if ( get_transient( $throttle_key ) ) {
			return;
		}
		set_transient( $throttle_key, 1, HOUR_IN_SECONDS );

		$cutoff = $this->get_retention_cutoff();
		if ( null === $cutoff ) {
			$this->clear_all();
			return;
		}

		$this->wpdb->query(
			$this->wpdb->prepare(
				"DELETE FROM {$this->table_name} WHERE created_at < %d",
				$cutoff
			)
		);
	}
}
