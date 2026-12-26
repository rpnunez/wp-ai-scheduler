<?php
/**
 * History Cacheable Repository
 *
 * Cache group and policies shared by every history repository. A repository
 * invalidates the 'history' tag only in the cache tiers its own policies name,
 * so all history repositories must declare the same policies: otherwise a write
 * through one would leave another's cached reads (such as get_stats()) stale.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.2
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

if (!trait_exists('AIPS_Cacheable_Repository')) {
	require_once __DIR__ . '/trait-aips-cacheable-repository.php';
}

/**
 * Trait AIPS_History_Cacheable_Repository
 */
trait AIPS_History_Cacheable_Repository {
	use AIPS_Cacheable_Repository;

	/**
	 * Repository cache group.
	 *
	 * @return string
	 */
	protected function repository_cache_group(): string {
		return 'aips_history';
	}

	/**
	 * Cache policies for every cached history read.
	 *
	 * @return array
	 */
	protected function repository_cache_policies(): array {
		return array(
			'history.get_stats'                    => array(
				'tier'        => 'medium',
				'tags'        => array( 'history' ),
				'description' => 'Cache history aggregate stats (total, completed, failed, etc.).',
			),
			'history.get_schedule_completed_count' => array(
				'tier'        => 'long',
				'tags'        => array( 'history', 'history_schedule:{schedule_id}' ),
				'cache_null'  => false,
				'description' => 'Cache per-schedule completed generation counts.',
			),
		);
	}
}
