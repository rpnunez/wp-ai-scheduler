<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Renders History admin table rows, timeline groups, and pagination partials.
 */
class AIPS_History_Renderer {

	private const TIMELINE_MAX_ITEMS = 30;

	/**
	 * Echo the pagination partial.
	 *
	 * @param object $history History query result.
	 * @param string $status_filter Active status filter.
	 * @param string $search_query Active search query.
	 * @return void
	 */
    public function render_pagination_html($history, $status_filter = '', $search_query = '') {
        include AIPS_PLUGIN_DIR . 'templates/partials/history-pagination.php';
    }

    /**
     * Render the timeline partial for the most recent items.
     *
     * @param array $items Prepared history item objects.
     * @return string Timeline HTML.
     */
    public function render_timeline_html(array $items) {
        $timeline_items = array_slice($items, 0, self::TIMELINE_MAX_ITEMS);
        $now_timestamp = current_time('timestamp', true);
        $history_renderer = $this;

        ob_start();
        include AIPS_PLUGIN_DIR . 'templates/partials/history-timeline.php';
        return (string) ob_get_clean();
    }

    /**
     * Get the grouped date label used in timeline cards.
     *
     * @param int $timestamp Unix timestamp.
     * @param int|null $now_timestamp Optional reference timestamp.
     * @return string
     */
    public function get_timeline_group_label($timestamp, $now_timestamp = null) {
        $timestamp = (int) $timestamp;
        if ($timestamp <= 0) {
            return __('Older', 'ai-post-scheduler');
        }

        if ($now_timestamp === null) {
            $now_timestamp = current_time('timestamp', true);
        }

        $site_timezone = wp_timezone();
        $today = wp_date('Y-m-d', $now_timestamp, $site_timezone);
        $yesterday = wp_date('Y-m-d', $now_timestamp - DAY_IN_SECONDS, $site_timezone);
        $item_date = wp_date('Y-m-d', $timestamp, $site_timezone);

        if ($item_date === $today) {
            return __('Today', 'ai-post-scheduler');
        }

        if ($item_date === $yesterday) {
            return __('Yesterday', 'ai-post-scheduler');
        }

        if ($timestamp >= ($now_timestamp - WEEK_IN_SECONDS)) {
            return __('In the last week', 'ai-post-scheduler');
        }

        if ($timestamp >= ($now_timestamp - (30 * DAY_IN_SECONDS))) {
            return __('In the last month', 'ai-post-scheduler');
        }

        return __('Older', 'ai-post-scheduler');
    }

    /**
     * Enrich a list of history items with display-ready fields.
     *
     * Calls get_option() once per request so per-row template code does not
     * repeat the call for every item in the list.
     *
     * @param array $items Array of history item objects (passed by reference).
     * @return void
     */
    public function prepare_items_for_display( array &$items ) {
        $date_format = get_option('date_format');
        $time_format = get_option('time_format');
        $format      = $date_format . ' ' . $time_format;

        foreach ($items as $item) {
            $created_at = isset( $item->created_at ) ? $item->created_at : 0;
            $date_time  = is_numeric( $created_at )
                ? AIPS_DateTime::fromTimestampOrNull( absint( $created_at ) )
                : AIPS_DateTime::fromMysqlOrNull( (string) $created_at );

            if ( $date_time instanceof AIPS_DateTime ) {
                $item->formatted_date = $date_time->toDisplay( $format );
                $item->relative_date  = AIPS_DateTime::formatRelativeOrAbsolute( $created_at );
            } else {
                $item->formatted_date = '';
                $item->relative_date  = AIPS_DateTime::formatRelativeOrAbsolute( 0 );
            }
            $item->duration_label = isset($item->duration_seconds) && $item->duration_seconds !== null
                ? $this->format_history_duration_label((int) $item->duration_seconds)
                : '';
            $item->warning_count = isset($item->warning_count) ? (int) $item->warning_count : 0;
            $item->error_count = isset($item->error_count) ? (int) $item->error_count : 0;
            $item->ai_call_count = isset($item->ai_call_count) ? (int) $item->ai_call_count : 0;
            if (!empty($item->latest_message)) {
                $latest_details = json_decode((string) $item->latest_message, true);
                if (is_array($latest_details) && !empty($latest_details['message'])) {
                    $item->latest_message = sanitize_text_field((string) $latest_details['message']);
                } elseif (strpos(ltrim((string) $item->latest_message), '{') === 0) {
                    $item->latest_message = '';
                }
            }
        }
    }

    /**
     * Group contiguous history items sharing the same creation method.
     *
     * Clusters runs of 2 or more adjacent items of the same activity type into
     * a collapsed group structure for cleaner list presentation.
     *
     * @param array $items    List of prepared history item objects.
     * @param int   $max_rows Maximum rows per group (0 = repository default).
     * @return array Array of group descriptors and individual item wrappers.
     */
    public function group_contiguous_items( array $items, int $max_rows = 0 ): array {
        if ( empty( $items ) ) {
            return array();
        }

        // Runs longer than the cap are split into consecutive groups, matching the
        // entry plan the repository paginates with.
        $max_rows = $max_rows >= 2 ? $max_rows : AIPS_History_Repository::GROUP_MAX_ROWS;

        // Entry sizes come from the repository planner, so rendered groups always match
        // the entries that pagination counted.
        $keys = array();
        foreach ( $items as $item ) {
            $keys[] = AIPS_History_Repository::normalize_method_key( isset( $item->creation_method ) ? $item->creation_method : null );
        }
        $sizes = AIPS_History_Repository::plan_entry_sizes( $keys, $max_rows );

        $grouped     = array();
        $i           = 0;
        $group_index = 1;

        foreach ( $sizes as $run_length ) {
            $current_item   = $items[ $i ];
            $current_method = $keys[ $i ];
            $j              = $i + $run_length;

            if ( $run_length >= 2 ) {
                $slice      = array_slice( $items, $i, $run_length );
                $completed  = 0;
                $failed     = 0;
                $processing = 0;
                $stalled    = 0;
                $partial    = 0;
                $post_types = array();
                $ids        = array();

                foreach ( $slice as $item ) {
                    $ids[] = (int) $item->id;
                    if ( $item->status === 'completed' || $item->status === 'indexed' ) {
                        $completed++;
                    } elseif ( $item->status === 'failed' ) {
                        $failed++;
                    } elseif ( $item->status === 'partial' ) {
                        $partial++;
                    } elseif ( $item->status === 'processing' ) {
                        if ( isset( $item->effective_status ) && $item->effective_status === 'stalled' ) {
                            $stalled++;
                        } else {
                            $processing++;
                        }
                    }
                    if ( ! empty( $item->post_type ) && ! in_array( $item->post_type, $post_types, true ) ) {
                        $post_types[] = $item->post_type;
                    }
                }

                $first_item = $slice[0];
                $last_item  = $slice[ $run_length - 1 ];

                $first_date = ! empty( $first_item->relative_date ) ? (string) $first_item->relative_date : '';
                $last_date  = ! empty( $last_item->relative_date ) ? (string) $last_item->relative_date : '';

                $grouped[] = array(
                    'is_group'        => true,
                    'group_id'        => 'grp_' . $group_index . '_' . $first_item->id,
                    'method'          => $current_method,
                    'label'           => AIPS_History_Labels::get_creation_method_label( $current_method ),
                    'count'           => $run_length,
                    'items'           => $slice,
                    'completed_count' => $completed,
                    'failed_count'    => $failed,
                    'processing_count'=> $processing,
                    'stalled_count'   => $stalled,
                    'partial_count'   => $partial,
                    'post_types'      => $post_types,
                    'ids'             => $ids,
                    'first_date'      => $first_date,
                    'last_date'       => $last_date,
                );

                $group_index++;
                $i = $j;
            } else {
                $grouped[] = array(
                    'is_group' => false,
                    'item'     => $current_item,
                );
                $i++;
            }
        }

        return $grouped;
    }

    /**
     * Whether the History list collapses adjacent same-type runs for a status filter.
     *
     * Processing/stalled/failed views stay flat so each event is individually visible.
     *
     * @param string $status_filter Active status filter.
     * @return bool
     */
    public function should_collapse( string $status_filter ): bool {
        return !in_array($status_filter, array('processing', 'stalled', 'failed'), true);
    }

	/**
	 * Resolve each edit URL once, including posts in collapsed groups.
	 *
	 * @param object[] $items History rows on this page.
	 * @return array<int,string> Edit URLs keyed by post ID.
	 */
	private function get_page_edit_links( array $items ): array {
		$ids = array();
		foreach ( $items as $item ) {
			$id = (int) ( $item->post_id ?? 0 );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		$links = array();
		foreach ( array_chunk( $ids, 500 ) as $batch ) {
			_prime_post_caches( $batch, false, false );
			foreach ( $batch as $id ) {
				// Deleted posts stay uncached. Avoid an individual lookup on each miss.
				if ( wp_cache_get( $id, 'posts' ) ) {
					$links[ $id ] = (string) get_edit_post_link( $id );
				}
			}
		}
		return $links;
	}

	/** Render one expanded group using the same row actions as the initial list. */
	public function render_group_children(array $items, string $group_id): string {
		$edit_links = $this->get_page_edit_links($items);
		$is_child_row = true;
		ob_start();
		foreach ($items as $item) {
			include AIPS_PLUGIN_DIR . 'templates/partials/history-row.php';
		}
		return (string) ob_get_clean();
	}

    /**
     * Render the table rows HTML (with contiguous grouping) for a list of items.
     * When filtered by a specific status (e.g. processing or failed), grouping is bypassed
     * to provide a clear, flat, un-nested list of individual generation events.
     *
     * @param array  $items Prepared history item objects.
     * @param string $status_filter Optional active status filter.
     * @param int    $max_rows Maximum rows per group (0 = repository default).
     * @param bool $lazy Defer child markup and edit links until expansion.
     * @return string HTML of rows.
     */
    public function render_table_rows_html( array $items, string $status_filter = '', int $max_rows = 0, bool $lazy = false ): string {
        $should_group = $this->should_collapse( $status_filter );
        $grouped_entries = $should_group ? $this->group_contiguous_items( $items, $max_rows ) : array_map( function( $item ) {
            return array( 'is_group' => false, 'item' => $item );
        }, $items );

        ob_start();
		$edit_links = $this->get_page_edit_links($lazy ? array_column($grouped_entries, 'item') : $items);
        foreach ( $grouped_entries as $entry ) {
            if ( $entry['is_group'] ) {
                $group = $entry;
                include AIPS_PLUGIN_DIR . 'templates/partials/history-group-row.php';
				if ($lazy) {
					continue;
				}
                foreach ( $entry['items'] as $item ) {
                    $is_child_row = true;
                    $group_id     = $entry['group_id'];
                    include AIPS_PLUGIN_DIR . 'templates/partials/history-row.php';
                }
            } else {
                $is_child_row = false;
                $group_id     = '';
                $item         = $entry['item'];
                include AIPS_PLUGIN_DIR . 'templates/partials/history-row.php';
            }
        }
        return (string) ob_get_clean();
    }

	/**
	 * Format a duration in seconds, matching the History modal's label.
	 *
	 * @param int|null $duration_seconds Duration in seconds.
	 * @return string
	 */
	private function format_history_duration_label($duration_seconds) {
		if ($duration_seconds === null) {
			return '';
		}

		if ($duration_seconds < 60) {
			return sprintf(__('%d seconds', 'ai-post-scheduler'), $duration_seconds);
		}

		return sprintf(
			__('%d min %d sec', 'ai-post-scheduler'),
			intdiv((int) $duration_seconds, 60),
			((int) $duration_seconds) % 60
		);
	}
}
