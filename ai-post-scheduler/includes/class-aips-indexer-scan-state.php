<?php
/**
 * Server-side state of the Content Intelligence scan.
 *
 * The scan itself is driven by the browser tab that started it (one AJAX batch
 * at a time). This state lets every tab see a running scan, lets any tab pause
 * it, and keeps the scan's position so Pause, a cooldown, or a page reload
 * resumes where it stopped instead of starting over.
 *
 * @package AI_Post_Scheduler
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Indexer_Scan_State {

	/** Option holding the scan state (not autoloaded). */
	const OPTION = 'aips_indexer_scan_state';

	const STATUS_IDLE     = 'idle';
	const STATUS_RUNNING  = 'running';
	const STATUS_PAUSED   = 'paused';
	const STATUS_COOLDOWN = 'cooldown';

	/** Seconds without a batch after which a running scan counts as stopped (tab closed). */
	const STALE_AFTER = 90;

	/**
	 * Current state, with a computed 'running' flag.
	 *
	 * @return array{status:string,owner:string,entity_scope:string,last_post_id:int,updated_at:int,running:bool}
	 */
	public function get(): array {
		$state = get_option(self::OPTION, array());
		$state = is_array($state) ? $state : array();

		$state = array(
			'status'       => isset($state['status']) ? (string) $state['status'] : self::STATUS_IDLE,
			'owner'        => isset($state['owner']) ? (string) $state['owner'] : '',
			'entity_scope' => isset($state['entity_scope']) ? (string) $state['entity_scope'] : 'all',
			'last_post_id' => isset($state['last_post_id']) ? (int) $state['last_post_id'] : 0,
			'updated_at'   => isset($state['updated_at']) ? (int) $state['updated_at'] : 0,
		);

		$state['running'] = self::STATUS_RUNNING === $state['status'] && (time() - $state['updated_at']) < self::STALE_AFTER;

		// A running scan whose tab went away keeps its place, like a pause.
		if (self::STATUS_RUNNING === $state['status'] && !$state['running']) {
			$state['status'] = self::STATUS_PAUSED;
		}

		return $state;
	}

	/**
	 * Decide whether a tab may run the next batch, and from which position.
	 *
	 * @param string $owner        Tab token.
	 * @param string $entity_scope Scan scope (all, posts, topics).
	 * @param int    $last_post_id Position the tab knows about.
	 * @param bool   $is_start     True for the first batch after a Start/Resume click.
	 * @return array{allowed:bool,reason:string,last_post_id:int}
	 */
	public function claim(string $owner, string $entity_scope, int $last_post_id, bool $is_start): array {
		$state = $this->get();

		if ($state['running'] && $state['owner'] !== $owner) {
			// Another tab is driving the scan: never run two loops at once.
			return array('allowed' => false, 'reason' => 'running_elsewhere', 'last_post_id' => $state['last_post_id']);
		}

		if (!$is_start && self::STATUS_RUNNING !== $state['status']) {
			// Paused (from any tab) or stopped since this tab's last batch.
			return array('allowed' => false, 'reason' => $state['status'], 'last_post_id' => $state['last_post_id']);
		}

		if ($is_start) {
			// Only a paused or cooled-down scan of the same scope resumes; anything
			// else starts from the beginning, whatever position the tab remembers
			// (for example after the index was cleared in another tab).
			$resumable    = in_array($state['status'], array(self::STATUS_PAUSED, self::STATUS_COOLDOWN), true) && $state['entity_scope'] === $entity_scope;
			$last_post_id = $resumable ? $state['last_post_id'] : 0;
		}

		$this->save(self::STATUS_RUNNING, $owner, $entity_scope, $last_post_id);

		return array('allowed' => true, 'reason' => '', 'last_post_id' => $last_post_id);
	}

	/**
	 * Record the outcome of a batch.
	 *
	 * @param string $owner  Tab token.
	 * @param array  $result Result of AIPS_Content_Indexer_Service::process_indexing_batch().
	 * @return void
	 */
	public function record_batch(string $owner, array $result): void {
		$state        = $this->get();
		$last_post_id = (int) ($result['last_post_id'] ?? $state['last_post_id']);
		$interrupted  = !empty($result['rate_limit_exceeded']) || !empty($result['cooldown']['active']);

		if (!empty($result['done']) && !$interrupted) {
			// Finished, even if another tab paused it while this last batch ran.
			$this->save(self::STATUS_IDLE, '', $state['entity_scope'], 0);
			return;
		}

		if ($state['owner'] !== $owner || self::STATUS_RUNNING !== $state['status']) {
			// Paused or taken over while this batch ran: keep that state, update the position only.
			$this->save($state['status'], $state['owner'], $state['entity_scope'], max($state['last_post_id'], $last_post_id));
			return;
		}

		if ($interrupted) {
			$this->save(self::STATUS_COOLDOWN, $owner, $state['entity_scope'], $last_post_id);
		} else {
			$this->save(self::STATUS_RUNNING, $owner, $state['entity_scope'], $last_post_id);
		}
	}

	/**
	 * Pause the scan, from any tab, keeping its position.
	 *
	 * @return array Updated state.
	 */
	public function pause(): array {
		$state = $this->get();
		if (self::STATUS_IDLE !== $state['status']) {
			$this->save(self::STATUS_PAUSED, '', $state['entity_scope'], $state['last_post_id']);
		}
		return $this->get();
	}

	/**
	 * Forget the scan (for example after the index is cleared).
	 *
	 * @return void
	 */
	public function reset(): void {
		delete_option(self::OPTION);
	}

	/**
	 * Persist the state.
	 *
	 * @param string $status       Status.
	 * @param string $owner        Tab token.
	 * @param string $entity_scope Scan scope.
	 * @param int    $last_post_id Position.
	 * @return void
	 */
	private function save(string $status, string $owner, string $entity_scope, int $last_post_id): void {
		update_option(self::OPTION, array(
			'status'       => $status,
			'owner'        => $owner,
			'entity_scope' => $entity_scope,
			'last_post_id' => max(0, $last_post_id),
			'updated_at'   => time(),
		), false);
	}
}
