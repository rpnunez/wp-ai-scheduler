<?php
/** Reconcile independently persisted posts against intended logical work. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Verifier {
	public function verify(string $run_id): array {
		$state = (new AIPS_Bench_Run_Store())->read($run_id);
		$planned = AIPS_Bench_Scenario::from_array($state['scenario'])->total_posts();
		$posts = (new AIPS_Bench_Repository())->posts($run_id);
		$seen = array();
		$duplicates = 0;
		$incomplete = 0;
		$unexpected = 0;
		foreach ($posts as $post_id) {
			$identity = (string) get_post_meta($post_id, '_aips_bench_identity', true);
			if ('' === $identity || (!empty($state['expected_identities']) && !in_array($identity, $state['expected_identities'], true))) {
				$unexpected++;
			}
			if (isset($seen[$identity])) {
				$duplicates++;
			}
			$seen[$identity] = true;
			if ('true' === get_post_meta($post_id, 'aips_post_generation_incomplete', true)) {
				$incomplete++;
			}
		}
		$unaccounted = max(0, $planned - count($seen));
		return array(
			'verdict' => 0 === $unaccounted && 0 === $duplicates && 0 === $incomplete && 0 === $unexpected && count($posts) === $planned ? 'pass' : 'fail',
			'planned' => $planned, 'succeeded' => count($seen) - $incomplete, 'persisted' => count($posts),
			'duplicates' => $duplicates, 'incomplete' => $incomplete, 'unexpected' => $unexpected, 'unaccounted' => $unaccounted,
		);
	}
}
