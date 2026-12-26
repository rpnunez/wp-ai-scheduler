<?php
/**
 * Sources Controller
 *
 * Handles AJAX endpoints for the Trusted Sources admin UI.
 *
 * @package AI_Post_Scheduler
 * @since 1.8.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Sources_Controller
 *
 * Registers wp_ajax_* actions for listing, saving, deleting, and toggling
 * trusted sources. Also manages Source Group (taxonomy) CRUD endpoints.
 * All SQL lives in AIPS_Sources_Repository.
 */
class AIPS_Sources_Controller {

	/**
	 * @var AIPS_Sources_Repository
	 */
	private $repo;

	/**
	 * @var AIPS_Sources_Data_Repository
	 */
	private $data_repo;

	/**
	 * Initialize the controller and register AJAX hooks.
	 *
	 * @param AIPS_Sources_Repository|null $repo Optional repository (injectable for tests).
	 */
	public function __construct($repo = null) {
		$this->repo      = $repo ?: new AIPS_Sources_Repository();
		$this->data_repo = new AIPS_Sources_Data_Repository();

		add_action('wp_ajax_aips_get_sources', array($this, 'ajax_get_sources'));
		add_action('wp_ajax_aips_save_source', array($this, 'ajax_save_source'));
		add_action('wp_ajax_aips_delete_source', array($this, 'ajax_delete_source'));
		add_action('wp_ajax_aips_toggle_source_active', array($this, 'ajax_toggle_source_active'));
		add_action('wp_ajax_aips_fetch_source_now', array($this, 'ajax_fetch_source_now'));
		add_action('wp_ajax_aips_get_source_data', array($this, 'ajax_get_source_data'));
		add_action('wp_ajax_aips_save_source_data', array($this, 'ajax_save_source_data'));
		add_action('wp_ajax_aips_delete_source_data', array($this, 'ajax_delete_source_data'));
		// Source Group (taxonomy) endpoints.
		add_action('wp_ajax_aips_get_source_groups', array($this, 'ajax_get_source_groups'));
		add_action('wp_ajax_aips_save_source_group', array($this, 'ajax_save_source_group'));
		add_action('wp_ajax_aips_delete_source_group', array($this, 'ajax_delete_source_group'));
	}

	/**
	 * Return all sources (including inactive) for the admin UI.
	 *
	 * @return void Sends JSON response.
	 */
	public function ajax_get_sources() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$sources = $this->repo->get_all(false);

		// Collect source IDs for bulk term lookup.
		$source_ids = array();
		foreach ($sources as $source) {
			if (isset($source->id)) {
				$source_id = (int) $source->id;
				if ($source_id > 0) {
					$source_ids[] = $source_id;
				}
			}
		}

		$source_ids = array_values(array_unique($source_ids));

		// Fetch all term mappings in one repository call to avoid N+1 queries.
		$term_ids_map = array();
		if (!empty($source_ids)) {
			$term_ids_map = $this->repo->get_term_ids_for_sources($source_ids);
			if (!is_array($term_ids_map)) {
				$term_ids_map = array();
			}
		}

		// Attach term IDs to each source from the bulk mapping.
		foreach ($sources as $source) {
			$source_id = isset($source->id) ? (int) $source->id : 0;
			if ($source_id > 0 && isset($term_ids_map[$source_id]) && is_array($term_ids_map[$source_id])) {
				$source->term_ids = $term_ids_map[$source_id];
			} else {
				$source->term_ids = array();
			}
		}
		AIPS_Ajax_Response::success(array('sources' => $sources));
	}

	/**
	 * Create or update a source.
	 *
	 * Expected POST params: source_id (0 = create), url, label, description, is_active, term_ids[].
	 *
	 * @return void Sends JSON response.
	 */
	public function ajax_save_source() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$id             = isset($_POST['source_id']) ? absint($_POST['source_id']) : 0;
		$url            = isset($_POST['url']) ? esc_url_raw(wp_unslash($_POST['url'])) : '';
		$label          = isset($_POST['label']) ? sanitize_text_field(wp_unslash($_POST['label'])) : '';
		$description    = isset($_POST['description']) ? sanitize_textarea_field(wp_unslash($_POST['description'])) : '';
		$is_active      = isset($_POST['is_active']) && filter_var($_POST['is_active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
		$fetch_interval = isset($_POST['fetch_interval']) ? sanitize_text_field(wp_unslash($_POST['fetch_interval'])) : '';
		$term_ids       = isset($_POST['term_ids']) && is_array($_POST['term_ids'])
			? array_map('absint', $_POST['term_ids'])
			: array();

		if (empty($url)) {
			AIPS_Ajax_Response::error(__('A URL is required.', 'ai-post-scheduler'));
		}

		// Basic URL validation.
		if (!filter_var($url, FILTER_VALIDATE_URL)) {
			AIPS_Ajax_Response::error(array('message' => __('Please enter a valid URL (e.g. https://example.com).', 'ai-post-scheduler')));
		}

		$data = array(
			'url'         => $url,
			'label'       => $label,
			'description' => $description,
			'is_active'   => $is_active,
		);

		// Validate fetch_interval upfront, before any DB write, so an invalid
		// value never results in a partially-saved state.
		if (!empty($fetch_interval)) {
			$calculator = AIPS_Interval_Calculator::instance();
			if (!$calculator->is_valid_frequency($fetch_interval)) {
				AIPS_Ajax_Response::error(__('Invalid fetch interval. Please choose a valid option.', 'ai-post-scheduler'));
			}
		}

		if ($id) {
			if ($this->repo->url_exists($url, $id)) {
				AIPS_Ajax_Response::error(__('This URL already exists as another source.', 'ai-post-scheduler'));
			}

			$result = $this->repo->update($id, $data);
			if (!$result) {
				AIPS_Ajax_Response::error(__('Failed to update source.', 'ai-post-scheduler'));
			}

			if ($fetch_interval) {
				$schedule_result = $this->repo->set_fetch_schedule($id, $fetch_interval);
				if (false === $schedule_result) {
					AIPS_Sources_Cron::instance()->schedule();
					AIPS_Ajax_Response::error(__('Source was updated, but saving the auto-fetch schedule failed. Please try again.', 'ai-post-scheduler'));
				}
			} else {
				if (false === $this->repo->set_fetch_schedule($id, null)) {
					AIPS_Sources_Cron::instance()->schedule();
					AIPS_Ajax_Response::error(__('Source was updated, but disabling auto-fetch failed. Please try again.', 'ai-post-scheduler'));
				}
			}

			if (false === $this->repo->set_source_terms($id, $term_ids)) {
				AIPS_Sources_Cron::instance()->schedule();
				AIPS_Ajax_Response::error(__('Source was saved, but replacing its groups failed. Previous groups were kept; please try again.', 'ai-post-scheduler'));
			}
			AIPS_Sources_Cron::instance()->schedule();

			$source           = $this->repo->get_by_id($id);
			$source->term_ids = $this->repo->get_source_term_ids($id);
			AIPS_Ajax_Response::success(array(
				'message'   => __('Source updated.', 'ai-post-scheduler'),
				'source_id' => $id,
				'source'    => $source,
			));
		} else {
			if ($this->repo->url_exists($url)) {
				AIPS_Ajax_Response::error(__('This URL is already in the sources list.', 'ai-post-scheduler'));
			}

			$new_id = $this->repo->create($data);
			if (!$new_id) {
				AIPS_Ajax_Response::error(__('Failed to create source.', 'ai-post-scheduler'));
			}

			if ($fetch_interval) {
				$schedule_result = $this->repo->set_fetch_schedule($new_id, $fetch_interval);
				if (false === $schedule_result) {
					AIPS_Ajax_Response::error(__('Source was created, but scheduling auto-fetch failed. Please try again.', 'ai-post-scheduler'));
				}
			}

			if (false === $this->repo->set_source_terms($new_id, $term_ids)) {
				AIPS_Sources_Cron::instance()->schedule();
				AIPS_Ajax_Response::error(__('Source was saved, but replacing its groups failed. Previous groups were kept; please try again.', 'ai-post-scheduler'));
			}
			AIPS_Sources_Cron::instance()->schedule();

			$source           = $this->repo->get_by_id($new_id);
			$source->term_ids = $this->repo->get_source_term_ids($new_id);
			AIPS_Ajax_Response::success(array(
				'message'   => __('Source added.', 'ai-post-scheduler'),
				'source_id' => $new_id,
				'source'    => $source,
			));
		}
	}

	/**
	 * Delete a source by ID.
	 *
	 * Expected POST param: source_id.
	 *
	 * @return void Sends JSON response.
	 */
	public function ajax_delete_source() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$id = isset($_POST['source_id']) ? absint($_POST['source_id']) : 0;
		if (!$id) {
			AIPS_Ajax_Response::error(__('Invalid source ID.', 'ai-post-scheduler'));
		}

		// Clean up group term assignments and fetched content first.
		$this->repo->delete_source_terms($id);
		$this->data_repo->delete_by_source_id($id);

		$result = $this->repo->delete($id);
		if (!$result) {
			AIPS_Ajax_Response::error(__('Failed to delete source.', 'ai-post-scheduler'));
		}

		AIPS_Sources_Cron::instance()->schedule();
		AIPS_Ajax_Response::success(array(), __('Source deleted.', 'ai-post-scheduler'));
	}

	/**
	 * Toggle the active status of a source.
	 *
	 * Expected POST params: source_id, is_active (1 or 0).
	 *
	 * @return void Sends JSON response.
	 */
	public function ajax_toggle_source_active() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$id        = isset($_POST['source_id']) ? absint($_POST['source_id']) : 0;
		$is_active = isset($_POST['is_active']) && filter_var($_POST['is_active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;

		if (!$id) {
			AIPS_Ajax_Response::error(__('Invalid source ID.', 'ai-post-scheduler'));
		}

		$result = $this->repo->set_active($id, $is_active);
		if (!$result) {
			AIPS_Ajax_Response::error(__('Failed to update source status.', 'ai-post-scheduler'));
		}

		AIPS_Sources_Cron::instance()->schedule();
		AIPS_Ajax_Response::success(array(), __('Source status updated.', 'ai-post-scheduler'));
	}

	/**
	 * Return all source group taxonomy terms.
	 *
	 * @return void Sends JSON response.
	 */
	public function ajax_get_source_groups() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$terms = get_terms(array(
			'taxonomy'   => 'aips_source_group',
			'hide_empty' => false,
		));

		if (is_wp_error($terms)) {
			AIPS_Ajax_Response::error(array('message' => $terms->get_error_message()));
		}

		AIPS_Ajax_Response::success(array('groups' => $terms));
	}

	/**
	 * Create or update a source group term.
	 *
	 * Expected POST params: term_id (0 = create), name, description.
	 *
	 * @return void Sends JSON response.
	 */
	public function ajax_save_source_group() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$term_id     = isset($_POST['term_id']) ? absint($_POST['term_id']) : 0;
		$name        = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
		$description = isset($_POST['description']) ? sanitize_textarea_field(wp_unslash($_POST['description'])) : '';

		if (empty($name)) {
			AIPS_Ajax_Response::error(__('A group name is required.', 'ai-post-scheduler'));
		}

		if ($term_id) {
			$result = wp_update_term($term_id, 'aips_source_group', array(
				'name'        => $name,
				'description' => $description,
			));
		} else {
			$result = wp_insert_term($name, 'aips_source_group', array(
				'description' => $description,
			));
		}

		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error(array('message' => $result->get_error_message()));
		}

		$saved_id = $term_id ?: $result['term_id'];
		$term     = get_term($saved_id, 'aips_source_group');

		AIPS_Ajax_Response::success(array(
			'message' => $term_id ? __('Source group updated.', 'ai-post-scheduler') : __('Source group created.', 'ai-post-scheduler'),
			'group'   => $term,
		));
	}

	/**
	 * Delete a source group term.
	 *
	 * Expected POST param: term_id.
	 *
	 * @return void Sends JSON response.
	 */
	public function ajax_delete_source_group() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$term_id = isset($_POST['term_id']) ? absint($_POST['term_id']) : 0;
		if (!$term_id) {
			AIPS_Ajax_Response::error(__('Invalid group ID.', 'ai-post-scheduler'));
		}

		$result = wp_delete_term($term_id, 'aips_source_group');

		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error(array('message' => $result->get_error_message()));
		}

		if (!$result) {
			AIPS_Ajax_Response::error(__('Failed to delete source group.', 'ai-post-scheduler'));
		}

		AIPS_Ajax_Response::success(array(), __('Source group deleted.', 'ai-post-scheduler'));
	}

	/**
	 * Return one source data row for editing.
	 *
	 * @return void Sends JSON response.
	 */
	public function ajax_get_source_data() {
		if ( ! check_ajax_referer('aips_source_data_get', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
			return;
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
			return;
		}

		$id = isset($_POST['data_id']) ? absint($_POST['data_id']) : 0;
		if (!$id) {
			AIPS_Ajax_Response::error(__('Invalid source data ID.', 'ai-post-scheduler'));
			return;
		}

		$row = $this->data_repo->get_by_id($id);
		if (!$row) {
			AIPS_Ajax_Response::error(__('Archived snapshot unavailable. It may have been removed manually or by archive retention.', 'ai-post-scheduler'));
			return;
		}

		$datetime_format = get_option('date_format') . ' ' . get_option('time_format');
		foreach (array('fetched_at', 'created_at', 'updated_at') as $field) {
			$timestamp                   = isset($row->$field) ? (int) $row->$field : 0;
			$row->{$field . '_display'} = $timestamp > 0 ? wp_date($datetime_format, $timestamp) : __('Not recorded', 'ai-post-scheduler');
		}

		AIPS_Ajax_Response::success(array(
			'source_data' => $row,
			'usage'       => $this->data_repo->get_generation_usage($id, 10),
		));
	}

	/**
	 * Update one source data row.
	 *
	 * @return void Sends JSON response.
	 */
	public function ajax_save_source_data() {
		if ( ! check_ajax_referer('aips_source_data_save', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
			return;
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
			return;
		}

		$id = isset($_POST['data_id']) ? absint($_POST['data_id']) : 0;
		if (!$id) {
			AIPS_Ajax_Response::error(__('Invalid source data ID.', 'ai-post-scheduler'));
			return;
		}

		$existing = $this->data_repo->get_by_id($id);
		if (!$existing) {
			AIPS_Ajax_Response::error(__('Archived snapshot unavailable. It may have been removed manually or by archive retention.', 'ai-post-scheduler'));
			return;
		}

		$url = isset($_POST['url']) ? esc_url_raw(wp_unslash($_POST['url'])) : (isset($existing->url) ? (string) $existing->url : '');
		if ('' === $url || !filter_var($url, FILTER_VALIDATE_URL)) {
			AIPS_Ajax_Response::error(__('Please enter a valid URL (e.g. https://example.com).', 'ai-post-scheduler'));
			return;
		}

		$fetch_status = isset($_POST['fetch_status']) ? sanitize_key(wp_unslash($_POST['fetch_status'])) : (isset($existing->fetch_status) ? sanitize_key((string) $existing->fetch_status) : 'success');
		if (!in_array($fetch_status, array('pending', 'success', 'failed'), true)) {
			AIPS_Ajax_Response::error(__('Invalid fetch status.', 'ai-post-scheduler'));
			return;
		}

		$fetched_at = isset($_POST['fetched_at']) ? absint($_POST['fetched_at']) : (int) $existing->fetched_at;

		$raw_html = isset($_POST['raw_html']) && is_string($_POST['raw_html']) ? wp_unslash($_POST['raw_html']) : (isset($existing->raw_html) ? (string) $existing->raw_html : '');
		if (!current_user_can('unfiltered_html')) {
			$raw_html = wp_kses_post($raw_html);
		}

		$data = array(
			'url'              => $url,
			'page_title'       => isset($_POST['page_title']) ? sanitize_text_field(wp_unslash($_POST['page_title'])) : (isset($existing->page_title) ? (string) $existing->page_title : ''),
			'meta_description' => isset($_POST['meta_description']) ? sanitize_textarea_field(wp_unslash($_POST['meta_description'])) : (isset($existing->meta_description) ? (string) $existing->meta_description : ''),
			'extracted_text'   => isset($_POST['extracted_text']) ? sanitize_textarea_field(wp_unslash($_POST['extracted_text'])) : (isset($existing->extracted_text) ? (string) $existing->extracted_text : ''),
			'raw_html'         => $raw_html,
			'fetch_status'     => $fetch_status,
			'http_status'      => isset($_POST['http_status']) ? absint($_POST['http_status']) : (isset($existing->http_status) ? absint($existing->http_status) : 0),
			'error_message'    => isset($_POST['error_message']) ? sanitize_textarea_field(wp_unslash($_POST['error_message'])) : (isset($existing->error_message) ? (string) $existing->error_message : ''),
			'fetched_at'       => $fetched_at,
		);

		$result = $this->data_repo->update_with_result($id, $data);
		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error(array('message' => $result->get_error_message(), 'code' => $result->get_error_code()));
			return;
		}

		AIPS_Ajax_Response::success(array(
			'source_data' => $this->data_repo->get_by_id($id),
			'message'     => __('Source data updated.', 'ai-post-scheduler'),
		));
	}

	/**
	 * Delete one source data row.
	 *
	 * @return void Sends JSON response.
	 */
	public function ajax_delete_source_data() {
		if ( ! check_ajax_referer('aips_source_data_delete', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
			return;
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
			return;
		}

		$id = isset($_POST['data_id']) ? absint($_POST['data_id']) : 0;
		if (!$id) {
			AIPS_Ajax_Response::error(__('Invalid source data ID.', 'ai-post-scheduler'));
			return;
		}

		$result = $this->data_repo->delete($id);
		if (!$result) {
			AIPS_Ajax_Response::error(__('Failed to delete source data.', 'ai-post-scheduler'));
			return;
		}

		AIPS_Ajax_Response::success(array(), __('Source data deleted.', 'ai-post-scheduler'));
	}

	/**
	 * Manually trigger a fetch for a single source.
	 *
	 * Expected POST param: source_id.
	 *
	 * @return void Sends JSON response with fetch result and updated source metadata.
	 */
	public function ajax_fetch_source_now() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$id = isset($_POST['source_id']) ? absint($_POST['source_id']) : 0;
		if (!$id) {
			AIPS_Ajax_Response::error(__('Invalid source ID.', 'ai-post-scheduler'));
		}

		$source = $this->repo->get_by_id($id);
		if (!$source) {
			AIPS_Ajax_Response::error(__('Source not found.', 'ai-post-scheduler'));
		}

		$fetcher = new AIPS_Sources_Fetcher(
			$this->data_repo,
			$this->repo
		);

		$lease = new AIPS_Sources_Fetch_Lease();
		$owner = $lease->acquire();
		if (false === $owner) {
			AIPS_Ajax_Response::error(__('Another source fetch is running. Please retry in a minute.', 'ai-post-scheduler'));
			return;
		}
		try {
			$fetch_outcome = $fetcher->fetch($source);
		} catch (Throwable $error) {
			$this->repo->update_after_fetch($id, false, $error->getMessage());
			$fetch_outcome = new WP_Error('fetch_exception', $error->getMessage());
		} finally {
			try {
				AIPS_Sources_Cron::instance()->reconcile_owned(true);
			} finally {
				$lease->release($owner);
			}
		}

		// Translate the fetcher's WP_Error|int contract into the AJAX/history
		// response shape the UI and existing tests already expect.
		$result = is_wp_error($fetch_outcome)
			? array('success' => false, 'char_count' => 0, 'error' => $fetch_outcome->get_error_message())
			: array('success' => true, 'char_count' => $fetch_outcome, 'error' => '');

		AIPS_History_Event_Recorder::instance()->record_simple(
			AIPS_History_Event_Type::SOURCE_FETCHED,
			!empty($result['success']),
			!empty($result['success'])
				? sprintf(__('Fetched source #%1$d (%2$d characters)', 'ai-post-scheduler'), $id, (int) ($result['char_count'] ?? 0))
				: sprintf(__('Fetch failed for source #%1$d: %2$s', 'ai-post-scheduler'), $id, (string) ($result['error'] ?? '')),
			'source_fetch',
			array('event' => __('Source fetch', 'ai-post-scheduler'), 'detail' => sprintf(__('Source #%d', 'ai-post-scheduler'), $id)),
			'manual',
			array('source_id' => $id)
		);

		// Return updated source row + fetch result so the UI can refresh.
		$updated_source           = $this->repo->get_by_id($id);
		$updated_source->term_ids = $this->repo->get_source_term_ids($id);
		$fetch_data               = $this->data_repo->get_by_source_id($id);

		AIPS_Ajax_Response::success(array(
			'fetch_result' => $result,
			'source'       => $updated_source,
			'fetch_data'   => $fetch_data,
			'message'      => $result['success']
				? sprintf(
					/* translators: %d = number of characters extracted */
					__('Fetched successfully. %d characters extracted.', 'ai-post-scheduler'),
					$result['char_count']
				)
				: sprintf(
					/* translators: %s = error message */
					__('Fetch failed: %s', 'ai-post-scheduler'),
					$result['error']
				),
		));
	}
}
