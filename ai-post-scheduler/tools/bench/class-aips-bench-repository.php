<?php
/** Atomic Bench option persistence. All custom SQL remains at this repository boundary. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Repository {
	public function posts(string $run_id): array {
		global $wpdb;
		$ids = $wpdb->get_col($wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s ORDER BY p.ID ASC LIMIT 10001",
			'_aips_bench_run',
			$run_id
		));
		return array_map('intval', $ids ?: array());
	}

	public function insert(string $key, array $value): bool {
		return add_option($key, $value, '', false);
	}

	/** Bypass object-cache snapshots for cross-process ownership decisions. */
	public function read(string $key): ?array {
		global $wpdb;
		$value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key));
		$decoded = null === $value ? null : maybe_unserialize($value);
		return is_array($decoded) ? $decoded : null;
	}

	public function compare_swap(string $key, array $expected, ?array $replacement): bool {
		global $wpdb;
		if (null === $replacement) {
			$result = $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, maybe_serialize($expected)));
		} else {
			$result = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", maybe_serialize($replacement), $key, maybe_serialize($expected)));
		}
		wp_cache_delete($key, 'options');
		return 1 === $result;
	}
}
