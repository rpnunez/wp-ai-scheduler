<?php
/**
 * Scale seeder for AIPS performance audits (dev only).
 *
 *   wp --allow-root eval-file seed-scale.php 30        # grow every table to 30x its "1x unit"
 *   wp --allow-root eval-file seed-scale.php cleanup   # delete the rows this script inserted
 *   wp --allow-root eval-file seed-scale.php status
 *
 * Idempotent and incremental: seeding to 10 and then 30 only inserts the difference.
 * The option `aips_perf_seed_baseline` records per-table baselines (max id / row count)
 * and the id range of every insert. `cleanup` deletes only those ranges, so posts and
 * plugin rows you create between or after the runs are kept. Rows the plugin itself adds
 * for seeded posts (e.g. a link scan) are not tracked. Do not use the site while it seeds.
 * Data is synthetic. It exercises query plans and volume, not business semantics.
 */

if (!defined('ABSPATH')) {
	exit;
}

global $wpdb;
$arg = isset($args[0]) ? (string) $args[0] : 'status';

// Rows per table at "1x". Tables already holding more than this keep their own count as 1x.
$unit = array(
	'history' => 5103, 'history_log' => 15309, 'templates' => 60, 'schedule' => 120, 'voices' => 8,
	'campaigns' => 10, 'campaign_templates' => 40, 'authors' => 10, 'author_topics' => 300,
	'author_topic_logs' => 400, 'topic_feedback' => 100, 'sources' => 20, 'sources_data' => 200,
	'embeddings' => 250, 'internal_links' => 800, 'link_index' => 3000, 'relationships' => 1500,
	'link_clicks' => 500, 'taxonomy' => 20, 'trending_topics' => 100, 'content_audits' => 5,
	'affiliate_links' => 20, 'affiliate_link_suggestions' => 200, 'affiliate_clicks' => 500,
	'redirects' => 100, 'notifications' => 100, 'jobs' => 40, 'bulk_batch_jobs' => 20, 'cache' => 200,
	'ai_assistance' => 200, 'post_images_generated' => 300, 'schedule_missed_runs' => 50,
	'monetization_blocks' => 10, 'ad_slot_profiles' => 5, 'ad_sets' => 20, 'post_images' => 200,
	'integration_field_mappings' => 30,
);
$post_units = array('draft' => 120, 'publish' => 200);
$pk_varchar = array('jobs' => 'job_id', 'bulk_batch_jobs' => 'job_id');
$GLOBALS['aips_seed_varchar_pk'] = $pk_varchar; // eval-file does not run in the global scope.

$baseline = get_option('aips_perf_seed_baseline');

if ($arg === 'cleanup') {
	if (!is_array($baseline)) {
		echo "Nothing to clean (no baseline recorded).\n";
		return;
	}
	if (!isset($baseline['ranges'])) {
		echo "Not cleaned: this data was seeded by an older version that did not record which rows it added.\n";
		return;
	}
	foreach ($baseline['tables'] as $t => $b) {
		$full = $wpdb->prefix . 'aips_' . $t;
		if (isset($pk_varchar[$t])) {
			$wpdb->query("DELETE FROM `$full` WHERE `{$pk_varchar[$t]}` LIKE 'qa7-%'");
		} else {
			foreach ($baseline['ranges'][$t] ?? array() as $range) {
				$wpdb->query($wpdb->prepare("DELETE FROM `$full` WHERE id > %d AND id <= %d", $range[0], $range[1]));
			}
		}
		$wpdb->query("OPTIMIZE TABLE `$full`");
		echo "cleaned $t\n";
	}
	foreach ($baseline['ranges']['posts'] ?? array() as $range) {
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id > %d AND post_id <= %d", $range[0], $range[1]));
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID > %d AND ID <= %d", $range[0], $range[1]));
	}
	delete_option('aips_perf_seed_baseline');
	echo "cleaned posts\n";
	return;
}

if ($arg === 'status') {
	foreach (array_keys($unit) as $t) {
		echo str_pad($t, 30) . (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$wpdb->prefix}aips_$t`") . "\n";
	}
	echo str_pad('posts', 30) . (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts}") . "\n";
	return;
}

$mult = max(1, (int) $arg);

if (!is_array($baseline)) {
	$baseline = array('ranges' => array(), 'tables' => array(), 'posts_max_id' => (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}"));
	foreach (array_keys($unit) as $t) {
		$full = $wpdb->prefix . 'aips_' . $t;
		$col = isset($pk_varchar[$t]) ? null : 'id';
		$baseline['tables'][$t] = array(
			'count'  => (int) $wpdb->get_var("SELECT COUNT(*) FROM `$full`"),
			'max_id' => $col ? (int) $wpdb->get_var("SELECT COALESCE(MAX(id),0) FROM `$full`") : 0,
		);
	}
	update_option('aips_perf_seed_baseline', $baseline, false);
}
if (!isset($baseline['ranges'])) {
	echo "Not seeded: this site was seeded by an older version that did not record which rows it added.\n";
	return;
}

/** Run one INSERT and record the ids it added, so cleanup can delete exactly those. */
function aips_seed_insert($key, $full, $sql) {
	global $wpdb;
	$before = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM `$full`");
	$result = $wpdb->query($sql);
	$after  = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM `$full`");
	if ($after > $before) {
		$baseline = get_option('aips_perf_seed_baseline');
		$baseline['ranges'][$key][] = array($before, $after);
		update_option('aips_perf_seed_baseline', $baseline, false);
	}
	return $result;
}

/** Insert rows $from..$to (inclusive) into $table using column overrides ({s} = sequence number). */
function aips_seed_table($table, $from, $to, array $over, $chunk = 100000, $ignore = false) {
	global $wpdb;
	if ($to < $from) {
		return 0;
	}
	$full = $wpdb->prefix . 'aips_' . $table;
	$cols = $wpdb->get_results($wpdb->prepare(
		'SELECT column_name n, data_type dt, column_type ct, is_nullable nl, column_default df, extra ex, character_maximum_length ml
		 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = %s ORDER BY ordinal_position', $full));
	$names = array();
	$exprs = array();
	foreach ($cols as $c) {
		if (false !== strpos($c->ex, 'auto_increment') && !isset($over[$c->n])) {
			continue;
		}
		if (isset($over[$c->n])) {
			$expr = $over[$c->n];
		} elseif ($c->nl === 'YES' || $c->df !== null) {
			continue; // default or NULL applies
		} else {
			$dt = strtolower($c->dt);
			if (in_array($dt, array('tinyint', 'smallint', 'int', 'bigint', 'mediumint', 'decimal', 'float', 'double'), true)) {
				$expr = '0';
			} elseif (in_array($dt, array('varchar', 'char'), true)) {
				$expr = "LEFT(CONCAT('qa7-{$c->n}-', {s}), " . max(1, (int) $c->ml) . ')';
				if ($dt === 'char' && (int) $c->ml === 32) {
					$expr = 'MD5({s})';
				}
			} elseif (in_array($dt, array('datetime', 'timestamp'), true)) {
				$expr = 'NOW()';
			} elseif ($dt === 'date') {
				$expr = 'CURDATE()';
			} else {
				$expr = "''"; // text/blob family
			}
		}
		$names[] = "`{$c->n}`";
		$exprs[] = $expr;
	}
	$sel = str_replace('{s}', 's.seq', implode(', ', $exprs));
	$total = 0;
	for ($a = $from; $a <= $to; $a += $chunk) {
		$b = min($to, $a + $chunk - 1);
		$sql = "INSERT " . ($ignore ? "IGNORE " : "") . "INTO `$full` (" . implode(',', $names) . ") SELECT $sel FROM seq_{$a}_to_{$b} s";
		$r = isset($GLOBALS['aips_seed_varchar_pk'][$table]) ? $wpdb->query($sql) : aips_seed_insert($table, $full, $sql);
		if ($r === false) {
			echo "FAILED $table: {$wpdb->last_error}\n";
			return $total;
		}
		$total += (int) $r;
	}
	return $total;
}

$now = 'UNIX_TIMESTAMP()';
$ts = "($now - ({s} % 365) * 86400 - ({s} % 86400))";

// ---- Posts (drafts and published), needed for history/draft counts/embeddings/internal links ----
$post_target = array('draft' => $post_units['draft'] * $mult, 'publish' => $post_units['publish'] * $mult);
$seeded_posts_have = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID > %d AND post_name LIKE 'qa7-post-%%'", $baseline['posts_max_id']));
$base_drafts = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID <= %d AND post_type='post' AND post_status='draft'", $baseline['posts_max_id']));
$want_drafts = max(0, $post_target['draft'] - $base_drafts);
$want_pub = $post_target['publish'];
$want_posts = $want_drafts + $want_pub;
if ($want_posts > $seeded_posts_have) {
	$from = $seeded_posts_have + 1;
	$to = $want_posts;
	aips_seed_insert(
		'posts',
		$wpdb->posts,
		"INSERT INTO {$wpdb->posts} (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_name, post_modified, post_modified_gmt, post_type, to_ping, pinged, post_content_filtered, guid)
		 SELECT 1, FROM_UNIXTIME($now - (s.seq % 365)*86400), FROM_UNIXTIME($now - (s.seq % 365)*86400), CONCAT('Synthetic body ', s.seq, ' ', REPEAT('lorem ipsum ', 60)), CONCAT('QA7 Post ', s.seq), '',
		        IF(s.seq % 8 < 3, 'draft', 'publish'), 'closed', 'closed', CONCAT('qa7-post-', s.seq), NOW(), NOW(), 'post', '', '', '', CONCAT('http://localhost/?qa7=', s.seq)
		 FROM seq_{$from}_to_{$to} s"
	);
	$wpdb->query($wpdb->prepare(
		"INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT ID, '_aips_generated', '1' FROM {$wpdb->posts} WHERE ID > %d AND post_name LIKE 'qa7-post-%%' AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = {$wpdb->posts}.ID AND pm.meta_key='_aips_generated')",
		$baseline['posts_max_id']
	));
}
$pmin = (int) $wpdb->get_var($wpdb->prepare("SELECT MIN(ID) FROM {$wpdb->posts} WHERE ID > %d AND post_type='post'", $baseline['posts_max_id']));
$pmax = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}");
$pspan = max(1, $pmax - $pmin + 1);
$pool = "($pmin + ({s} % $pspan))";
echo "posts seeded: " . (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID > %d", $baseline['posts_max_id'])) . "\n";

// Row counts used for cross references (read after each table is grown).
$cnt = function ($t) use ($wpdb) {
	return max(1, (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$wpdb->prefix}aips_$t`"));
};

$order = array('voices', 'templates', 'campaigns', 'authors', 'sources', 'schedule', 'history', 'history_log', 'author_topics');
$rest = array_diff(array_keys($unit), $order);
$order = array_merge($order, $rest);

foreach ($order as $t) {
	$target = max($unit[$t], $baseline['tables'][$t]['count']) * $mult;
	if ($baseline['tables'][$t]['count'] > $unit[$t]) {
		$target = $baseline['tables'][$t]['count'] * $mult;
	}
	$have = $cnt($t) - ($cnt($t) === 1 && (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$wpdb->prefix}aips_$t`") === 0 ? 1 : 0);
	$have = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$wpdb->prefix}aips_$t`");
	if ($have >= $target) {
		continue;
	}
	$from = $have + 1;
	$over = array();
	switch ($t) {
		case 'history':
			$tpl = $cnt('templates'); $au = $cnt('authors'); $cm = $cnt('campaigns');
			$over = array(
				'uuid' => 'UUID()', 'correlation_id' => 'UUID()', 'post_id' => $pool, 'post_type' => "'post'",
				'template_id' => "1 + ({s} % $tpl)", 'campaign_id' => "IF({s} % 7 = 0, 1 + ({s} % $cm), NULL)",
				'author_id' => "IF({s} % 5 = 0, 1 + ({s} % $au), NULL)", 'topic_id' => "IF({s} % 5 = 0, 1 + ({s} % 300), NULL)",
				'creation_method' => "ELT(1 + ({s} % 5), 'manual','scheduled','author_post','bulk','campaign')",
				'record_kind' => "CASE WHEN {s} % 20 < 16 THEN 'generation' WHEN {s} % 20 < 19 THEN 'event' ELSE 'job' END",
				'status' => "CASE WHEN {s} % 20 < 14 THEN 'completed' WHEN {s} % 20 < 16 THEN 'failed' WHEN {s} % 20 < 17 THEN 'partial' WHEN {s} % 20 < 18 THEN 'pending' ELSE 'processing' END",
				'prompt' => "CONCAT('Synthetic prompt ', {s})", 'generated_title' => "CONCAT('QA7 Run ', {s})",
				'generated_content' => "CONCAT('Synthetic content ', {s}, REPEAT(' x', 200))", 'created_at' => $ts, 'completed_at' => "$ts + 20",
			);
			break;
		case 'history_log':
			$h = $cnt('history');
			$over = array('history_id' => "1 + ({s} % $h)", 'history_type_id' => '1 + ({s} % 4)', 'event_type' => "ELT(1 + ({s} % 4), 'prompt','ai_response','post_created','error')",
				'event_status' => "ELT(1 + ({s} % 3), 'success','success','failed')", 'timestamp' => $ts, 'details' => "CONCAT('{\"n\":', {s}, '}')");
			break;
		case 'templates':
			$over = array('name' => "CONCAT('QA7 Template ', {s})", 'prompt_template' => "CONCAT('Write about topic {s} ', REPEAT('detail ', 20))", 'is_active' => '1', 'post_status' => "'draft'", 'post_type' => "'post'", 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'schedule':
			$tpl = $cnt('templates');
			$over = array('template_id' => "1 + ({s} % $tpl)", 'title' => "CONCAT('QA7 Schedule ', {s})", 'frequency' => "ELT(1 + ({s} % 3), 'daily','weekly','hourly')", 'topic' => "CONCAT('topic {s}')",
				'next_run' => "$now + ({s} % 100000)", 'last_run' => $ts, 'is_active' => '0', 'status' => "'inactive'", 'schedule_type' => "'template'", 'circuit_state' => "'closed'", 'created_at' => $ts, 'last_success_run' => $ts);
			break;
		case 'campaigns':
			$over = array('name' => "CONCAT('QA7 Campaign ', {s})", 'content_goal' => "'Goal'", 'is_active' => '1', 'is_archived' => '0', 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'campaign_templates':
			$cm = $cnt('campaigns'); $tpl = $cnt('templates');
			$over = array('campaign_id' => "1 + ({s} % $cm)", 'template_id' => "1 + ({s} % $tpl)", 'sort_order' => '{s} % 10', 'created_at' => $ts);
			break;
		case 'authors':
			$over = array('name' => "CONCAT('QA7 Author ', {s})", 'field_niche' => "CONCAT('niche ', {s} % 15)", 'created_at' => $ts, 'updated_at' => $ts, 'topic_generation_next_run' => "$now + {s}", 'post_generation_next_run' => "$now + {s}");
			break;
		case 'author_topics':
			$au = $cnt('authors');
			$over = array('author_id' => "1 + ({s} % $au)", 'topic_title' => "CONCAT('QA7 Topic ', {s})", 'status' => "ELT(1 + ({s} % 4), 'pending','approved','rejected','generated')", 'score' => '{s} % 100', 'generated_at' => $ts);
			break;
		case 'author_topic_logs':
			$tp = $cnt('author_topics');
			$over = array('author_topic_id' => "1 + ({s} % $tp)", 'action' => "'status_change'", 'created_at' => $ts);
			break;
		case 'topic_feedback':
			$tp = $cnt('author_topics');
			$over = array('author_topic_id' => "1 + ({s} % $tp)", 'action' => "ELT(1 + ({s} % 2), 'approved','rejected')", 'created_at' => $ts);
			break;
		case 'sources':
			$over = array('url' => "CONCAT('https://example.com/feed/', {s})", 'label' => "CONCAT('QA7 Source ', {s})", 'is_active' => '1', 'fetch_interval' => "'daily'", 'next_fetch_at' => "$now + ({s} % 86400) * 30", 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'sources_data':
			$so = $cnt('sources');
			$over = array('source_id' => "1 + ({s} % $so)", 'url' => "CONCAT('https://example.com/page/', {s})", 'page_title' => "CONCAT('Page ', {s})", 'extracted_text' => "REPEAT(CONCAT('text ', {s}, ' '), 150)", 'char_count' => '1500', 'content_hash' => 'MD5({s})', 'fetch_status' => "'success'", 'fetched_at' => $ts, 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'embeddings':
			$over = array('object_type' => "'post'", 'object_post_type' => "'post'", 'object_id' => $pool, 'content_hash' => 'MD5({s})', 'embedding' => "REPEAT('ab', 1536)", 'dimensions' => '768', 'model' => "'qa7'", 'indexed_at' => $ts);
			break;
		case 'internal_links':
			$over = array('source_post_id' => $pool, 'target_post_id' => "($pmin + (({s} % $pspan) + 1 + FLOOR({s} / $pspan)) % $pspan)", 'similarity_score' => '0.5 + ({s} % 50) / 100', 'anchor_text' => "CONCAT('anchor ', {s})", 'status' => "ELT(1 + ({s} % 3), 'pending','applied','rejected')", 'origin' => "'ai'", 'confidence' => '0.5', 'anchor_source' => "'ai'", 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'link_index':
			$over = array('source_post_id' => $pool, 'target_post_id' => "($pmin + (({s} * 11 + 5) % $pspan))", 'target_url' => "CONCAT('http://localhost/?qa7=', {s})", 'url_hash' => 'MD5({s})', 'link_type' => "'internal'", 'position' => '{s} % 20', 'created_at' => $ts);
			break;
		case 'relationships':
			$over = array('source_type' => "'post'", 'source_id' => $pool, 'target_type' => "'post'", 'target_id' => "($pmin + (({s} % $pspan) + 1 + FLOOR({s} / $pspan)) % $pspan)", 'similarity' => '0.5 + ({s} % 50) / 100', 'relation_type' => "'related'", 'updated_at' => $ts);
			break;
		case 'link_clicks':
			$over = array('source_post_id' => $pool, 'target_post_id' => "($pmin + (({s} * 5 + 1) % $pspan))", 'day_start' => "($now - ({s} % 90) * 86400)", 'clicks' => '1 + ({s} % 20)');
			break;
		case 'taxonomy':
			$over = array('name' => "CONCAT('QA7 Term ', {s})", 'taxonomy_type' => "'category'", 'status' => "'pending'", 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'trending_topics':
			$over = array('niche' => "CONCAT('niche ', {s} % 15)", 'topic' => "CONCAT('QA7 Trend ', {s})", 'score' => '{s} % 100', 'status' => "'new'", 'researched_at' => $ts);
			break;
		case 'content_audits':
			$over = array('niche' => "CONCAT('niche ', {s} % 15)", 'audit_report' => "REPEAT('{\"k\":1}', 200)", 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'affiliate_links':
			$over = array('tag' => "CONCAT('qa7-', {s})", 'label' => "CONCAT('QA7 Link ', {s})", 'affiliate_url' => "CONCAT('https://example.com/aff/', {s})", 'enabled' => '1', 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'affiliate_link_suggestions':
			$al = $cnt('affiliate_links');
			$over = array('post_id' => $pool, 'affiliate_link_id' => "1 + ({s} % $al)", 'anchor_text' => "CONCAT('a ', {s})", 'status' => "ELT(1 + ({s} % 3), 'pending','applied','rejected')", 'match_type' => "'keyword'", 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'affiliate_clicks':
			$al = $cnt('affiliate_links');
			$over = array('offer_id' => "1 + ({s} % $al)", 'post_id' => $pool, 'event_type' => "'click'", 'created_at' => $ts);
			break;
		case 'redirects':
			$over = array('source_path' => "CONCAT('/old-', {s})", 'source_hash' => 'MD5({s})', 'target_url' => "CONCAT('/new-', {s})", 'status_code' => '301', 'provider' => "'native'", 'origin' => "'manual'", 'enabled' => '1', 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'notifications':
			$over = array('type' => "'info'", 'title' => "CONCAT('Note ', {s})", 'message' => "CONCAT('Message ', {s})", 'level' => "'info'", 'dedupe_key' => "CONCAT('qa7-', {s})", 'is_read' => '{s} % 2', 'created_at' => $ts);
			break;
		case 'jobs':
			$over = array('job_id' => "CONCAT('qa7-', LPAD({s}, 8, '0'))", 'job_type' => "ELT(1 + ({s} % 3), 'post_generation','embedding_index','link_index')", 'group_name' => "'qa7'",
				'status' => "ELT(1 + ({s} % 5), 'completed','completed','failed','running','queued')", 'total' => '10', 'processed' => '{s} % 10', 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'bulk_batch_jobs':
			$over = array('job_id' => "CONCAT('qa7-', LPAD({s}, 8, '0'))", 'job_type' => "'bulk'", 'items_json' => "'[]'", 'options_json' => "'{}'", 'status' => "'completed'", 'total' => '3', 'processed' => '3', 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'cache':
			$over = array('cache_key' => "CONCAT('qa7-', {s})", 'cache_group' => "'qa7'", 'value' => "'{}'", 'expires_at' => "$now + 3600", 'updated_at' => $ts);
			break;
		case 'ai_assistance':
			$over = array('session_id' => "CONCAT('qa7-', {s} % 50)", 'form_context' => "'template'", 'field_key' => "'title'", 'request_object' => "'{}'", 'prompt' => "'p'", 'response' => "'r'", 'created_at' => $ts);
			break;
		case 'post_images_generated':
			$over = array('post_id' => $pool, 'image_index' => '{s} % 3', 'attachment_id' => '0', 'image_source' => "'ai'", 'status' => "'completed'", 'created_at' => $ts, 'updated_at' => $ts);
			break;
		case 'schedule_missed_runs':
			$sc = $cnt('schedule');
			$over = array('schedule_id' => "1 + ({s} % $sc)", 'slot_time' => $ts, 'reason' => "'missed'", 'status' => "'pending'", 'created_at' => $ts);
			break;
		default:
			break; // generic filler
	}
	if (in_array($t, array('internal_links', 'relationships'), true)) {
		// Unique (source,target) pairs can collide as the post pool grows: IGNORE and top up with fresh sequence ranges.
		$n = 0;
		for ($round = 0; $round < 12; $round++) {
			$have_now = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$wpdb->prefix}aips_$t`");
			if ($have_now >= $target) {
				break;
			}
			$start = $round === 0 ? $from : $target * (1 + $round);
			$n += aips_seed_table($t, $start, $start + ($target - $have_now) * 2, $over, 100000, true);
		}
	} else {
		$n = aips_seed_table($t, $from, $target, $over);
	}
	echo str_pad($t, 30) . "+$n => " . (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$wpdb->prefix}aips_$t`") . "\n";
}

$wpdb->query("ANALYZE TABLE {$wpdb->posts}, {$wpdb->postmeta}");
foreach (array_keys($unit) as $t) {
	$wpdb->query("ANALYZE TABLE `{$wpdb->prefix}aips_$t`");
}
echo "done: {$mult}x\n";
