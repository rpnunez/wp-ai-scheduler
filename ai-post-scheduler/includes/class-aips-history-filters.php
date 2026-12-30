<?php
/**
 * History Filters
 *
 * The History list filters (status, search, domain, actor, post type,
 * correlation ID, date range, campaign and page), read once from a request and turned
 * into AIPS_History_Repository::get_history() arguments. The History page,
 * the reload endpoint and the CSV export all read their filters through this
 * class, so the three cannot drift apart.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_History_Filters
 */
class AIPS_History_Filters {

	/**
	 * Largest page size a user can choose. With collapsing, each entry can expand
	 * to a full group of rows, so an unbounded page size would hydrate and render
	 * a very large page.
	 */
	const MAX_PER_PAGE = 100;

	/**
	 * Default page size when the user has not chosen one.
	 */
	const DEFAULT_PER_PAGE = 50;

	/** @var string */
	public $status = '';

	/** @var string */
	public $search = '';

	/** @var string */
	public $domain = '';

	/** @var string */
	public $actor = '';

	/** @var string */
	public $post_type = '';

	/** @var string */
	public $correlation_id = '';

	/** @var string */
	public $date_from = '';

	/** @var string */
	public $date_to = '';

	/** @var int Campaign to scope the list to; 0 means all campaigns. */
	public $campaign_id = 0;

	/** @var int */
	public $page = 1;

	/**
	 * Read the filters from request data.
	 *
	 * The History page reads its search box from `s` (the WordPress list-table
	 * convention), while the AJAX endpoints post it as `search`.
	 *
	 * @param array  $source     Request data, such as $_GET or $_POST (slashed).
	 * @param string $search_key Key that holds the search text.
	 * @return self
	 */
	public static function from_request(array $source, string $search_key = 'search'): self {
		$filters = new self();

		$filters->status         = self::text($source, 'status');
		$filters->search         = self::text($source, $search_key);
		$filters->domain         = self::key($source, 'domain');
		$filters->actor          = self::key($source, 'actor');
		$filters->post_type      = self::key($source, 'post_type');
		$filters->correlation_id = self::text($source, 'correlation_id');
		$filters->date_from      = self::text($source, 'date_from');
		$filters->date_to        = self::text($source, 'date_to');
		$filters->campaign_id    = isset($source['campaign_id']) && is_scalar($source['campaign_id']) ? absint(wp_unslash($source['campaign_id'])) : 0;
		$filters->page           = isset($source['paged']) && is_scalar($source['paged']) ? max(1, (int) $source['paged']) : 1;

		return $filters;
	}

	/**
	 * Build AIPS_History_Repository::get_history() arguments for these filters.
	 *
	 * @param array $extra Extra query arguments (per_page, fields, collapse...).
	 * @return array
	 */
	public function to_query_args(array $extra = array()): array {
		$args = array(
			'page'           => $this->page,
			'status'         => $this->status,
			'search'         => $this->search,
			'domain'         => $this->domain,
			'actor'          => $this->actor,
			'post_type'      => $this->post_type,
			'correlation_id' => $this->correlation_id,
			'date_from'      => $this->date_from,
			'date_to'        => $this->date_to,
		);

		if ($this->campaign_id > 0) {
			$args['campaign_id'] = $this->campaign_id;
		}

		return array_merge($args, $extra);
	}

	/**
	 * Filters for AIPS_History_Analytics_Repository::get_stats(), so the stats
	 * cards follow the same campaign scope as the list.
	 *
	 * @return array
	 */
	public function stats_filters(): array {
		return $this->campaign_id > 0 ? array('campaign_id' => $this->campaign_id) : array();
	}

	/**
	 * Items per page for the History list, from the user's Screen Options.
	 *
	 * Falls back to $default and is capped at MAX_PER_PAGE.
	 *
	 * @param int $default Default fallback.
	 * @return int
	 */
	public static function per_page($default = self::DEFAULT_PER_PAGE) {
		$user_id = get_current_user_id();
		if ($user_id) {
			$user_option = get_user_meta($user_id, 'aips_history_per_page', true);
			if (!empty($user_option) && (int) $user_option > 0) {
				return min((int) $user_option, self::MAX_PER_PAGE);
			}
		}
		return $default;
	}

	/**
	 * Read a sanitized text value.
	 *
	 * @param array  $source Request data.
	 * @param string $key    Key to read.
	 * @return string
	 */
	private static function text(array $source, string $key): string {
		return isset($source[$key]) ? sanitize_text_field(wp_unslash($source[$key])) : '';
	}

	/**
	 * Read a sanitized key value.
	 *
	 * @param array  $source Request data.
	 * @param string $key    Key to read.
	 * @return string
	 */
	private static function key(array $source, string $key): string {
		return isset($source[$key]) ? sanitize_key(wp_unslash($source[$key])) : '';
	}
}
