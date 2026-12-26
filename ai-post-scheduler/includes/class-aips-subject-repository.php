<?php
/**
 * Subject repository.
 *
 * Stores the values resolved for each generation run, reserves subjects, and
 * upgrades stored title prompts to the {{subject}} variable.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.0
 */
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

// Load the trait directly when the autoloader has not provided it.
if (!trait_exists('AIPS_Cacheable_Repository')) {
	require_once __DIR__ . '/trait-aips-cacheable-repository.php';
}

/**
 * Per-generation snapshots and template-scoped subject reservations.
 *
 * One row in aips_subject_runs belongs to one history record. A row with a post ID
 * is a used subject. A row without one is a reservation, which stops counting as a
 * recent subject after an hour.
 */
final class AIPS_Subject_Repository {
	use AIPS_Cacheable_Repository;

	/**
	 * Option listing rows whose title prompt could not be upgraded.
	 *
	 * Stored as table key => row IDs.
	 *
	 * @var string
	 */
	const FAILED_PROMPTS_OPTION = 'aips_312_failed_prompts';

	/**
	 * Replace old aliases in stored title prompts.
	 *
	 * A row that cannot be changed is recorded and skipped, so only that prompt
	 * needs attention. Safe to run again after an interruption.
	 *
	 * @return bool False only when the upgrade itself must retry.
	 */
	public static function migrate_prompts(): bool {
		global $wpdb;

		$tables = AIPS_DB_Manager::get_full_table_names();

		// Stop unless the 3.12.0 schema is in place; the caller retries later.
		$required = array(
			'aips_templates' => array('subject_prompt', 'subject_policy'),
			'aips_schedule' => array('schedule_subject_policy'),
			'aips_subject_runs' => array('history_id', 'template_id', 'post_id', 'subject', 'batch_key', 'snapshot', 'created_at'),
		);

		foreach ($required as $key => $fields) {
			$columns = $wpdb->get_col("SHOW COLUMNS FROM {$tables[$key]}");

			if ($wpdb->last_error || array_diff($fields, $columns)) {
				return false;
			}
		}

		// The batch index must cover both columns in this order.
		$index = $wpdb->get_results("SHOW INDEX FROM {$tables['aips_subject_runs']} WHERE Key_name = 'subject_batch'");

		if ($wpdb->last_error || array('batch_key', 'template_id') !== array_column($index, 'Column_name')) {
			return false;
		}

		// The report remembers which rows were already upgraded.
		$report = (array) get_option('aips_312_subject_migration', array());
		$failed = array();

		foreach (array('aips_templates', 'aips_voices') as $key) {
			$table = $tables[$key];

			// Templates and voices keep their body instructions in different columns.
			$body = 'aips_templates' === $key ? 'prompt_template' : 'content_instructions';

			// Read in pages of 100 by ID, so large tables stay within memory.
			$cursor = 0;

			do {
				$rows = $wpdb->get_results($wpdb->prepare(
					"SELECT id, title_prompt, $body AS body FROM $table
					 WHERE id > %d AND (title_prompt LIKE %s OR $body LIKE %s)
					 ORDER BY id LIMIT 100",
					$cursor, '%{{%', '%{{%'
				));

				if ($wpdb->last_error) {
					return false;
				}

				foreach ($rows as $row) {
					$cursor = (int) $row->id;

					// Record prompts that already used a variable named "subject".
					if (preg_match('/\{\{\s*subject\s*\}\}/', $row->title_prompt . $row->body)) {
						$report[$key][$row->id]['subject'] = true;
					}

					$title = AIPS_Subject_Run::migrate_title((string) $row->title_prompt);

					if ($title === (string) $row->title_prompt) {
						// Rebuild the report after interruption between the row update and option write.
						if (empty($report[$key][$row->id]['migrated']) && str_contains($title, '{{subject}}')) {
							$original = get_option('aips_312_original_' . $key . '_' . $row->id);

							if (is_string($original) && AIPS_Subject_Run::migrate_title($original) === $title) {
								$report[$key][$row->id]['migrated'] = true;
							}
						}

						continue;
					}

					if (!empty($report[$key][$row->id]['migrated'])) {
						continue; // Preserve edits after an earlier successful upgrade.
					}

					// Keep the original first. A row is only changed once its backup is stored.
					$backup = 'aips_312_original_' . $key . '_' . $row->id;
					$saved = add_option($backup, $row->title_prompt, '', false)
						|| get_option($backup) === $row->title_prompt;

					if (!$saved || !self::replace_prompt($table, (int) $row->id, $row->title_prompt, $title)) {
						$failed[$key][] = (int) $row->id;
						(new AIPS_Logger())->log(
							'Title prompt could not be upgraded.',
							'error',
							array('table' => $key, 'id' => (int) $row->id)
						);

						continue;
					}

					$report[$key][$row->id]['migrated'] = true;
				}
			} while (count($rows) === 100);
		}

		// A previous request may have stopped between a row write and invalidation.
		// Due schedule queries cache joined template prompts separately.
		self::invalidate_prompt_caches();
		update_option('aips_312_subject_migration', $report, false);

		// Read the report back, because update_option() also returns false when
		// nothing changed.
		if (get_option('aips_312_subject_migration', array()) !== $report) {
			return false;
		}

		// Drives the notice on the Templates page.
		if ($failed) {
			update_option(self::FAILED_PROMPTS_OPTION, $failed, false);
		} else {
			delete_option(self::FAILED_PROMPTS_OPTION);
		}

		delete_option('aips_subject_upgrade_failed');

		return true;
	}

	/**
	 * Upgrade prompts again after an import replaced whole tables.
	 *
	 * The report and the originals describe the rows that the import removed, so
	 * they must not stop or block the upgrade of the imported rows.
	 *
	 * @param string[] $keys Imported plugin table keys.
	 * @return bool False when the upgrade must retry.
	 */
	public static function migrate_imported_prompts(array $keys): bool {
		global $wpdb;

		$report = (array) get_option('aips_312_subject_migration', array());

		// Only templates and voices hold title prompts.
		foreach (array_intersect(array('aips_templates', 'aips_voices'), $keys) as $key) {
			unset($report[$key]);
			$names = $wpdb->get_col($wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like('aips_312_original_' . $key . '_') . '%'
			));

			foreach ($names as $name) {
				delete_option($name);
			}
		}

		update_option('aips_312_subject_migration', $report, false);

		return self::migrate_prompts();
	}

	/**
	 * Replace one title prompt, but only if it still has the expected value.
	 *
	 * @param string $table  Full table name.
	 * @param int    $id     Row ID.
	 * @param string $before Value the row must still hold.
	 * @param string $after  New value.
	 * @return bool Whether the row now holds the new value.
	 */
	private static function replace_prompt(string $table, int $id, string $before, string $after): bool {
		global $wpdb;

		// Both title_prompt columns are TEXT. Avoid silent truncation when
		// replacing many short aliases on non-strict MySQL installations.
		if (strlen($after) > 65535) {
			return false;
		}

		// BINARY makes the comparison exact, so an edit that only changes letter
		// case is not overwritten.
		$changed = 1 === $wpdb->query($wpdb->prepare(
			"UPDATE $table SET title_prompt = %s WHERE id = %d AND BINARY title_prompt = %s",
			$after, $id, $before
		));

		if ($changed) {
			$domain = AIPS_DB_Manager::get_full_table_names()['aips_templates'] === $table ? 'template' : 'voice';
			self::invalidate_prompt_caches($domain, $id);
		}

		// Read the row back to confirm the full value was stored.
		return $changed && $after === $wpdb->get_var($wpdb->prepare("SELECT title_prompt FROM $table WHERE id = %d", $id));
	}

	/**
	 * Clear every cached query that can contain a title prompt.
	 *
	 * Bumps tag versions on the actual repository cache groups and tiers used by
	 * templates, voices, schedules, and dashboard unified-schedule queries.
	 *
	 * @param string $domain Limit to 'template' or 'voice'. Empty clears both.
	 * @param int    $id     Row ID whose own cache tag is cleared too.
	 * @return void
	 */
	private static function invalidate_prompt_caches(string $domain = '', int $id = 0): void {
		$targets = array(
			'aips_templates' => array('tiers' => array(AIPS_Repository_Cache_Config::TIER_LONG), 'tags' => array('templates')),
			'aips_voices'    => array('tiers' => array(AIPS_Repository_Cache_Config::TIER_LONG), 'tags' => array('voices')),
			'aips_schedules' => array(
				'tiers' => array(AIPS_Repository_Cache_Config::TIER_REQUEST, AIPS_Repository_Cache_Config::TIER_MEDIUM, AIPS_Repository_Cache_Config::TIER_LONG),
				'tags'  => array('schedules'),
			),
			'aips_dashboard' => array('tiers' => array(AIPS_Repository_Cache_Config::TIER_SHORT), 'tags' => array('unified_schedule')),
		);

		// Schedule and dashboard queries join templates but not voices, so a
		// voice change only affects its own group.
		if ('template' === $domain) {
			unset($targets['aips_voices']);

			if ($id > 0) {
				$targets['aips_templates']['tags'][] = 'template:' . $id;
			}
		} elseif ('voice' === $domain) {
			$targets = array('aips_voices' => $targets['aips_voices']);

			if ($id > 0) {
				$targets['aips_voices']['tags'][] = 'voice:' . $id;
			}
		}

		foreach ($targets as $group => $spec) {
			foreach ($spec['tiers'] as $tier) {
				$cache = AIPS_Repository_Cache_Config::resolve_cache_instance($group, array(
					'tier'           => $tier,
					'bypass_on_cron' => false,
				));

				if ($cache) {
					$cache->bump_tag_versions($spec['tags'], $group);
				}
			}
		}
	}

	/**
	 * Put back the title prompt saved before the upgrade.
	 *
	 * Operator recovery only. Never overwrites later edits.
	 *
	 * @param string $key Table key: 'aips_templates' or 'aips_voices'.
	 * @param int    $id  Row ID.
	 * @return bool Whether the original was restored.
	 */
	public static function restore_prompt(string $key, int $id): bool {
		if (!in_array($key, array('aips_templates', 'aips_voices'), true) || $id < 1) {
			return false;
		}

		// Restore only while the row still holds the upgraded value.
		$original = get_option('aips_312_original_' . $key . '_' . $id);

		if (!is_string($original) || !self::replace_prompt(
			AIPS_DB_Manager::get_full_table_names()[$key],
			$id,
			AIPS_Subject_Run::migrate_title($original),
			$original
		)) {
			return false;
		}

		$report = (array) get_option('aips_312_subject_migration', array());

		// Forget the upgrade, so the next migration may convert this row again.
		unset($report[$key][$id]['migrated']);
		update_option('aips_312_subject_migration', $report, false);

		return true;
	}

	/**
	 * Delete old snapshots that nothing refers to any more.
	 *
	 * Retains retryable history and any snapshot still attached to a post. Rows
	 * younger than a day are kept, and each call deletes at most 500.
	 *
	 * @return void
	 */
	public static function purge_orphans(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_subject_runs';
		$history = $wpdb->prefix . 'aips_history';
		$wpdb->query($wpdb->prepare(
			"DELETE FROM $table WHERE created_at < %d
			 AND NOT EXISTS (SELECT 1 FROM $history h WHERE h.id = $table.history_id)
			 AND NOT EXISTS (SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = $table.post_id)
			 LIMIT 500",
			AIPS_DateTime::now()->timestamp() - DAY_IN_SECONDS
		));
	}

	/**
	 * Load the values saved for a generation run.
	 *
	 * @param int $history_id History record of the run.
	 * @param int $post_id    Optional post whose newest snapshot is used when the
	 *                        history record has none.
	 * @return array Decoded snapshot, or an empty array when there is none.
	 */
	public static function load(int $history_id, int $post_id = 0): array {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_subject_runs';
		$row = $wpdb->get_var($wpdb->prepare("SELECT snapshot FROM $table WHERE history_id = %d", $history_id));

		if (!$row && $post_id) {
			$row = $wpdb->get_var($wpdb->prepare(
				"SELECT snapshot FROM $table WHERE post_id = %d ORDER BY history_id DESC LIMIT 1",
				$post_id
			));
		}

		return json_decode((string) $row, true) ?: array();
	}

	/**
	 * Check whether the database has the 3.12.0 subject upgrade.
	 *
	 * @return bool
	 */
	public static function is_ready(): bool {
		return version_compare((string) get_option('aips_db_version', '0.0.0'), '3.12.0', '>=');
	}

	/**
	 * List subjects that a new one is compared with, newest first.
	 *
	 * A subject counts when it belongs to a post or was reserved in the last hour.
	 *
	 * @param int    $template Template ID.
	 * @param int    $limit    Maximum number of subjects from the template's history.
	 * @param string $batch    Optional batch key. Subjects of that batch are always
	 *                         included, even beyond the limit.
	 * @return string[]|WP_Error Unique subjects, or an error when they cannot be read.
	 */
	public static function recent(int $template, int $limit, string $batch = '') {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_subject_runs';
		$recent = $wpdb->get_col($wpdb->prepare(
			"SELECT subject FROM $table WHERE template_id = %d AND (post_id > 0 OR created_at >= %d) ORDER BY history_id DESC LIMIT %d",
			$template,
			AIPS_DateTime::now()->timestamp() - HOUR_IN_SECONDS,
			$limit
		));

		if ($wpdb->last_error) {
			return new WP_Error('aips_subject_history_unavailable', __('Could not load recent subjects.', 'ai-post-scheduler'));
		}

		// A large batch can exceed the window, and its posts must still differ
		// from each other.
		if ('' !== $batch) {
			$current = $wpdb->get_col($wpdb->prepare(
				"SELECT subject FROM $table WHERE batch_key = %s AND template_id = %d AND (post_id > 0 OR created_at >= %d) ORDER BY history_id DESC",
				$batch,
				$template,
				AIPS_DateTime::now()->timestamp() - HOUR_IN_SECONDS
			));

			if ($wpdb->last_error) {
				return new WP_Error('aips_subject_history_unavailable', __('Could not load batch subjects.', 'ai-post-scheduler'));
			}

			$recent = array_merge($recent, $current);
		}

		return array_values(array_unique($recent));
	}

	/**
	 * Save a run, either as a reservation or as the snapshot of a post.
	 *
	 * @param AIPS_Subject_Run $run     Run to store.
	 * @param int              $post_id Post ID, or 0 while no post exists yet.
	 * @return bool False when the database write failed.
	 */
	public static function save(AIPS_Subject_Run $run, int $post_id = 0): bool {
		global $wpdb;

		// Previews have no history record, so there is nothing to store.
		if (!$run->history_id) {
			return true;
		}

		$table = $wpdb->prefix . 'aips_subject_runs';
		$existing = $wpdb->get_row($wpdb->prepare(
			"SELECT post_id, created_at FROM $table WHERE history_id = %d",
			$run->history_id
		));

		// Keep the post link and creation time when a later save has no post ID.
		if ($existing) {
			return false !== $wpdb->update($table, array(
				'template_id' => $run->template_id,
				'batch_key' => $run->batch_key,
				'post_id' => $post_id > 0 ? $post_id : (int) $existing->post_id,
				'subject' => $run->subject,
				'snapshot' => wp_json_encode($run),
			), array('history_id' => $run->history_id));
		}

		return false !== $wpdb->insert($table, array(
			'history_id' => $run->history_id,
			'template_id' => $run->template_id,
			'batch_key' => $run->batch_key,
			'post_id' => $post_id,
			'subject' => $run->subject,
			'snapshot' => wp_json_encode($run),
			'created_at' => AIPS_DateTime::now()->timestamp(),
		));
	}

	/**
	 * Take or release the lock that guards subject reservations of a template.
	 *
	 * @param int  $id      Template ID.
	 * @param bool $release True to release the lock, false to take it.
	 * @return bool Whether the lock was taken or released.
	 */
	public static function lock(int $id, bool $release = false): bool {
		global $wpdb;

		// Connection locks are server-wide, so other sites on the server need another name.
		$key = 'aips-subject-' . md5(DB_NAME . ':' . $wpdb->prefix) . '-' . $id;

		return $release ? AIPS_Lock::release_connection($key) : AIPS_Lock::acquire_connection($key);
	}
}
