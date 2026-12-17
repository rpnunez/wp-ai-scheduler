<?php
/**
 * History Page
 *
 * Renders the History admin page: reads the filters from the request, loads
 * the matching rows and the stats, and hands them to templates/admin/history.php
 * together with the renderer that draws the rows and the pagination.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_History_Page
 */
class AIPS_History_Page {

	/** @var AIPS_History_Repository */
	private $repository;

	/** @var AIPS_History_Analytics_Repository */
	private $analytics;

	/** @var AIPS_History_Renderer */
	private $renderer;

	/**
	 * @param AIPS_History_Repository|null           $repository History rows.
	 * @param AIPS_History_Analytics_Repository|null $analytics  History stats.
	 * @param AIPS_History_Renderer|null             $renderer   Row, timeline and pagination renderer.
	 */
	public function __construct($repository = null, $analytics = null, $renderer = null) {
		$this->repository = $repository ?: AIPS_History_Repository::instance();
		$this->analytics  = $analytics ?: AIPS_History_Analytics_Repository::instance();
		$this->renderer   = $renderer ?: new AIPS_History_Renderer();
	}

	/**
	 * Render the History admin page.
	 *
	 * @return void
	 */
	public function render() {
		$filters = AIPS_History_Filters::from_request($_GET, 's');

		$history = $this->repository->get_history($filters->to_query_args(array(
			'fields'   => 'list',
			'per_page' => AIPS_History_Filters::per_page(),
			'collapse' => $this->renderer->should_collapse($filters->status),
		)));

		$this->renderer->prepare_items_for_display($history['items']);
		$stats = $this->analytics->get_stats();

		// Variables read by templates/admin/history.php.
		$history_renderer      = $this->renderer;
		$current_page          = $filters->page;
		$status_filter         = $filters->status;
		$search_query          = $filters->search;
		$domain_filter         = $filters->domain;
		$actor_filter          = $filters->actor;
		$post_type_filter      = $filters->post_type;
		$correlation_id        = $filters->correlation_id;
		$date_from             = $filters->date_from;
		$date_to               = $filters->date_to;
		$selectable_post_types = AIPS_Utilities::get_selectable_post_types();

		include AIPS_PLUGIN_DIR . 'templates/admin/history.php';
	}
}
