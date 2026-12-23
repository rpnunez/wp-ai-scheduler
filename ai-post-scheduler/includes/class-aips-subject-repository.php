<?php
if (!defined('ABSPATH')) { exit; }

/** Per-generation snapshots and template-scoped subject reservations. */
final class AIPS_Subject_Repository {
	public static function migrate_prompts(): bool {
		global $wpdb;
		$tables = AIPS_DB_Manager::get_full_table_names();
		foreach (array('aips_templates' => 'subject_prompt', 'aips_schedule' => 'schedule_subject_policy', 'aips_subject_runs' => 'snapshot') as $key => $field) {
			if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$tables[$key]} LIKE %s", $field))) {
				return false;
			}
		}
		if (!$wpdb->get_var("SHOW COLUMNS FROM {$tables['aips_templates']} LIKE 'subject_policy'")) {
			return false;
		}
		$report = (array) get_option('aips_312_subject_migration', array());
		foreach (array('aips_templates', 'aips_voices') as $key) {
			$table = $tables[$key];
			$body = 'aips_templates' === $key ? 'prompt_template' : 'content_instructions';
			$rows = $wpdb->get_results("SELECT id, title_prompt, $body AS body FROM $table WHERE title_prompt LIKE '%{{%' OR $body LIKE '%{{%'");
			if ($wpdb->last_error) {
				return false;
			}
			foreach ($rows as $row) {
				if (preg_match('/\{\{\s*subject\s*\}\}/', $row->title_prompt . $row->body)) {
					$report[$key][$row->id]['subject'] = true;
				}
				$title = AIPS_Subject_Run::migrate_title((string) $row->title_prompt);
				if ($title === (string) $row->title_prompt) {
					continue;
				}
				$report[$key][$row->id]['migrated'] = true;
				$backup = 'aips_312_original_' . $key . '_' . $row->id;
				if (!add_option($backup, $row->title_prompt, '', false) && get_option($backup) !== $row->title_prompt) {
					return false;
				}
				if (false === $wpdb->update($table, array('title_prompt' => $title), array('id' => $row->id, 'title_prompt' => $row->title_prompt))) {
					return false;
				}
			}
		}
		update_option('aips_312_subject_migration', $report, false);
		return true;
	}

	public static function load(int $history_id, int $post_id = 0): array {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_subject_runs';
		$row = $wpdb->get_var($wpdb->prepare("SELECT snapshot FROM $table WHERE history_id = %d", $history_id));
		if (!$row && $post_id) {
			$row = $wpdb->get_var($wpdb->prepare("SELECT snapshot FROM $table WHERE post_id = %d ORDER BY history_id DESC LIMIT 1", $post_id));
		}
		return json_decode((string) $row, true) ?: array();
	}

	public static function recent(int $template, int $limit, string $batch = ''): array {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_subject_runs';
		$recent = $wpdb->get_col($wpdb->prepare("SELECT subject FROM $table WHERE template_id = %d AND (post_id > 0 OR created_at >= %d) ORDER BY history_id DESC LIMIT %d", $template, AIPS_DateTime::now()->timestamp() - HOUR_IN_SECONDS, $limit));
		if ('' !== $batch) {
			$current = $wpdb->get_col($wpdb->prepare("SELECT subject FROM $table WHERE batch_key = %s AND template_id = %d AND (post_id > 0 OR created_at >= %d) ORDER BY history_id DESC", $batch, $template, AIPS_DateTime::now()->timestamp() - HOUR_IN_SECONDS));
			$recent = array_merge($recent, $current);
		}
		return array_values(array_unique($recent));
	}

	public static function save(AIPS_Subject_Run $run, int $post_id = 0): bool {
		global $wpdb;
		if (!$run->history_id) {
			return true;
		}
		return false !== $wpdb->replace($wpdb->prefix . 'aips_subject_runs', array(
			'history_id' => $run->history_id,
			'template_id' => $run->template_id,
			'batch_key' => $run->batch_key,
			'post_id' => $post_id,
			'subject' => $run->subject,
			'snapshot' => wp_json_encode($run),
			'created_at' => AIPS_DateTime::now()->timestamp(),
		));
	}

	public static function lock(int $id, bool $release = false): bool {
		global $wpdb;
		$key = 'aips-subject-' . get_current_blog_id() . '-' . $id;
		return (bool) $wpdb->get_var($wpdb->prepare($release ? 'SELECT RELEASE_LOCK(%s)' : 'SELECT GET_LOCK(%s, 5)', $key));
	}
}
