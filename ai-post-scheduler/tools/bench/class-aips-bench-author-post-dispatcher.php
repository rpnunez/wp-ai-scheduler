<?php
/** Dispatches owned author topics through the production author-post service. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Author_Post_Dispatcher {
	private AIPS_Bench_Run_Store $store;
	private $generator;

	public function __construct(?AIPS_Bench_Run_Store $store = null, ?callable $generator = null) {
		$this->store = $store ?: new AIPS_Bench_Run_Store();
		$this->generator = $generator ?: static function (int $topic_id, string $run_id) {
			return AIPS_Author_Post_Generator::instance()->generate_now($topic_id, 'aips_bench', array('bench_run_id' => $run_id));
		};
	}

	/**
	 * Dispatch only topics journaled by this run and return one outcome per ID.
	 */
	public function dispatch(string $run_id, array $topic_ids): array {
		$state = $this->store->read($run_id);
		$owned = array();
		foreach ($state['intents'] as $intent) {
			if ('topic' === ($intent['kind'] ?? '') && !empty($intent['id'])) {
				$owned[(int) $intent['id']] = true;
			}
		}
		$outcomes = array();
		foreach ($topic_ids as $topic_id) {
			$topic_id = (int) $topic_id;
			if (!$topic_id || !isset($owned[$topic_id])) {
				$outcomes[] = array('topic_id' => $topic_id, 'status' => 'rejected', 'error' => 'unowned_topic');
				continue;
			}
			try {
				$result = call_user_func($this->generator, $topic_id, $run_id);
				if (is_wp_error($result)) {
					$outcomes[] = array('topic_id' => $topic_id, 'status' => 'failed', 'error' => $result->get_error_code(), 'message' => $result->get_error_message(), 'cause_code' => (string) $result->get_error_data('cause_code'));
				} else {
					$outcomes[] = array('topic_id' => $topic_id, 'status' => 'succeeded', 'result' => is_scalar($result) || null === $result ? $result : true);
				}
			} catch (Throwable $error) {
				$outcomes[] = array('topic_id' => $topic_id, 'status' => 'failed', 'error' => $error->getMessage());
			}
		}
		return $outcomes;
	}
}
