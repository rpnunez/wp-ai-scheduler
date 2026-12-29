<?php
/**
 * Template Type Selector
 *
 * Service class for selecting article structures based on rotation patterns.
 * Handles automated assignment of structures for batch schedules.
 *
 * @package AI_Post_Scheduler
 * @since 1.5.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Template_Type_Selector
 *
 * Selects article structures based on rotation patterns and schedule configuration.
 */
class AIPS_Template_Type_Selector {

	/**
	 * Rotation patterns that choose the article structure. The other patterns
	 * (see AIPS_Campaign_Schedule_Plan) choose a campaign template instead.
	 *
	 * @var string[]
	 */
	private const STRUCTURE_PATTERNS = array('sequential', 'random', 'weighted', 'alternating');

	/**
	 * @var AIPS_Article_Structure_Repository
	 */
	private $structure_repository;
	
	/**
	 * @var AIPS_Schedule_Repository
	 */
	private $schedule_repository;

	/**
	 * @var AIPS_History_Repository_Interface
	 */
	private $history_repository;

	/**
	 * Request-scoped cache.
	 *
	 * @var AIPS_Cache
	 */
	private $cache;
	
	/**
	 * Initialize the selector.
	 */
	public function __construct() {
		$this->structure_repository = new AIPS_Article_Structure_Repository();
		$this->schedule_repository = new AIPS_Schedule_Repository();
		$this->history_repository = new AIPS_History_Repository();
		$this->cache = AIPS_Config::get_instance()->get_runtime_cache('aips_template_type_selector', 'array');
	}
	
	/**
	 * Select article structure for a schedule execution.
	 *
	 * @param object $schedule Schedule object.
	 * @return int|null Structure ID or null if none selected.
	 */
	public function select_structure($schedule) {
		// If specific structure is set, use it
		$own_structure_id = $this->get_own_structure($schedule);
		if ($own_structure_id) {
			return $own_structure_id;
		}

		// If rotation pattern is set, use pattern-based selection
		if (!empty($schedule->rotation_pattern)) {
			$selected = $this->select_by_pattern($schedule);
			return null === $selected ? null : (int) $selected;
		}
		
		// Fall back to default structure
		$default = $this->structure_repository->get_default();
		if ($default) {
			return (int) $default->id;
		}

		// Final fallback: use the first active structure when no default is configured
		$active_structures = $this->structure_repository->get_all(true);
		if (!empty($active_structures)) {
			return (int) $active_structures[0]->id;
		}

		return null;
	}
	
	/**
	 * Whether a schedule picks a new article structure for every post.
	 *
	 * A structure chosen on the schedule wins over its rotation pattern.
	 *
	 * @param object $schedule Schedule object.
	 * @return bool
	 */
	public function rotates_structures($schedule): bool {
		return in_array((string) ($schedule->rotation_pattern ?? ''), self::STRUCTURE_PATTERNS, true) && !$this->get_own_structure($schedule);
	}

	/**
	 * Get the article structure chosen on the schedule itself.
	 *
	 * @param object $schedule Schedule object.
	 * @return int Structure ID, or 0 when none is chosen or it is inactive.
	 */
	public function get_own_structure($schedule): int {
		if (empty($schedule->article_structure_id)) {
			return 0;
		}

		$structure = $this->structure_repository->get_by_id($schedule->article_structure_id);

		return $this->is_structure_active($structure) ? (int) $structure->id : 0;
	}

	/**
	 * Select structure based on rotation pattern.
	 *
	 * @param object $schedule Schedule object.
	 * @return int|null Structure ID or null.
	 */
	private function select_by_pattern($schedule) {
		$active_structures = $this->get_active_structures();
		
		if (empty($active_structures)) {
			return null;
		}
		
		switch ($schedule->rotation_pattern) {
			case 'sequential':
				return $this->select_sequential($schedule, $active_structures);
			
			case 'random':
				return $this->select_random($active_structures);
			
			case 'weighted':
				return $this->select_weighted($active_structures);
			
			case 'alternating':
				return $this->select_alternating($schedule, $active_structures);

			case 'campaign_all':
			case 'campaign_rotate':
				// Campaign modes rotate templates, not article structures.
				return !empty($schedule->article_structure_id) ? absint($schedule->article_structure_id) : null;

			default:
				return $active_structures[0]->id;
		}
	}
	
	/**
	 * Select structure sequentially (cycle through all structures in order).
	 *
	 * @param object $schedule          Schedule object.
	 * @param array  $active_structures Array of active structures.
	 * @return int Structure ID.
	 */
	private function select_sequential($schedule, $active_structures) {
		$index = $this->get_rotation_position($schedule) % count($active_structures);
		
		return $active_structures[$index]->id;
	}
	
	/**
	 * Select structure randomly.
	 *
	 * @param array $active_structures Array of active structures.
	 * @return int Structure ID.
	 */
	private function select_random($active_structures) {
		$index = array_rand($active_structures);
		return $active_structures[$index]->id;
	}
	
	/**
	 * Select structure with weighted probability.
	 *
	 * Default structures get higher weight.
	 *
	 * @param array $active_structures Array of active structures.
	 * @return int Structure ID.
	 */
	private function select_weighted($active_structures) {
		// Build weighted array (default structures have 2x weight)
		$weighted = array();
		$default_structure = $this->structure_repository->get_default();
		$default_structure_id = $default_structure ? (int) $default_structure->id : 0;
		
		foreach ($active_structures as $structure) {
			$weight = ((int) $structure->id === $default_structure_id) ? 2 : 1;
			for ($i = 0; $i < $weight; $i++) {
				$weighted[] = $structure->id;
			}
		}
		
		if (empty($weighted)) {
			return $active_structures[0]->id;
		}
		
		$index = array_rand($weighted);
		return $weighted[$index];
	}
	
	/**
	 * Select structure alternating between the first two active structures.
	 *
	 * @param object $schedule          Schedule object.
	 * @param array  $active_structures Array of active structures.
	 * @return int Structure ID.
	 */
	private function select_alternating($schedule, $active_structures) {
		// Get top 2 structures
		$structures = array_slice($active_structures, 0, 2);
		
		if (count($structures) < 2) {
			return $structures[0]->id;
		}
		
		// Alternate between first and second
		$index = $this->get_rotation_position($schedule) % 2;
		
		return $structures[$index]->id;
	}
	
	/**
	 * Get how many posts a schedule has created with its structure rotation.
	 *
	 * Read again for every post, because the schedule object of a run is loaded once.
	 *
	 * @param object $schedule Schedule object.
	 * @return int
	 */
	private function get_rotation_position($schedule): int {
		return $this->schedule_repository->get_structure_rotation_position((int) ($schedule->schedule_id ?? $schedule->id ?? 0));
	}

	/**
	 * Invalidate the execution count cache for a schedule.
	 *
	 * Should be called after a new post is generated.
	 *
	 * @param int $schedule_id Schedule ID.
	 * @return void
	 */
	public function invalidate_count_cache($schedule_id) {
		$this->history_repository->invalidate_schedule_completed_count_cache($schedule_id);
	}
	
	/**
	 * Get next structure for a rotation pattern preview.
	 *
	 * @param string $pattern          Rotation pattern.
	 * @param int    $execution_count  Current execution count.
	 * @return array|null Structure info or null.
	 */
	public function preview_next_structure($pattern, $execution_count = 0) {
		$active_structures = $this->get_active_structures();
		
		if (empty($active_structures)) {
			return null;
		}
		
		$structure_id = null;
		
		switch ($pattern) {
			case 'sequential':
			case 'alternating':
				$cycle = 'alternating' === $pattern ? min(2, count($active_structures)) : count($active_structures);
				$index = $execution_count % $cycle;
				$structure_id = $active_structures[$index]->id;
				break;
			
			case 'random':
				$structure_id = $active_structures[array_rand($active_structures)]->id;
				break;
			
			case 'weighted':
				$default_structure = $this->structure_repository->get_default();
				if ($default_structure && $this->is_structure_active($default_structure)) {
					$structure_id = $default_structure->id;
				}
				if (!$structure_id) {
					$structure_id = $active_structures[0]->id;
				}
				break;
			
			default:
				$structure_id = $active_structures[0]->id;
		}
		
		if (!$structure_id) {
			return null;
		}
		
		$structure = $this->structure_repository->get_by_id($structure_id);
		
		return array(
			'id' => $structure->id,
			'name' => $structure->name,
			'description' => $structure->description,
		);
	}
	
	/**
	 * Get available rotation patterns.
	 *
	 * @return array Array of pattern_key => pattern_name.
	 */
	public function get_rotation_patterns() {
		return array(
			'sequential' => __('Sequential (Cycle Through All)', 'ai-post-scheduler'),
			'random' => __('Random', 'ai-post-scheduler'),
			'weighted' => __('Weighted (Favor Default)', 'ai-post-scheduler'),
			'alternating' => __('Alternating (Between Two)', 'ai-post-scheduler'),
		);
	}

	/**
	 * Get the cached list of active structures for the current request.
	 *
	 * @return array
	 */
	private function get_active_structures() {
		$cache_key = 'active_structures';

		if (!$this->cache->has($cache_key)) {
			$this->cache->set($cache_key, $this->structure_repository->get_all(true));
		}

		return $this->cache->get($cache_key);
	}

	/**
	 * Check whether a structure row is active.
	 *
	 * @param object|null $structure Structure row.
	 * @return bool
	 */
	private function is_structure_active($structure) {
		return is_object($structure) && isset($structure->is_active) && (int) $structure->is_active === 1;
	}
}
