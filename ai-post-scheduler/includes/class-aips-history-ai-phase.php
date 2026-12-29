<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Classifies History log entries as AI requests/responses and works out which
 * generation phase (title, content, image, ...) each one belongs to.
 */
final class AIPS_History_Ai_Phase {
	/**
	 * Determine whether a normalized log entry is an AI request.
	 *
	 * @param array<string,mixed> $log Normalized log entry.
	 * @return bool
	 */
	public static function is_request($log) {
		return (int) $log['history_type_id'] === AIPS_History_Type::AI_REQUEST;
	}

	/**
	 * Determine whether a normalized log entry is an AI response.
	 *
	 * @param array<string,mixed> $log Normalized log entry.
	 * @return bool
	 */
	public static function is_response($log) {
		return (int) $log['history_type_id'] === AIPS_History_Type::AI_RESPONSE;
	}

	/**
	 * Determine whether the log set contains AI activity.
	 *
	 * @param array<int,array<string,mixed>> $logs Normalized logs.
	 * @return bool
	 */
	public static function has_ai_activity($logs) {
		foreach ($logs as $log) {
			if (self::is_request($log) || self::is_response($log)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Infer the AI phase key for a log entry.
	 *
	 * Uses nested component metadata first, then falls back to message heuristics.
	 *
	 * @param array<string,mixed> $log Normalized log entry.
	 * @return string
	 */
	public static function derive_key($log) {
		$details = !empty($log['details']) && is_array($log['details']) ? $log['details'] : array();
		$context = isset($details['context']) && is_array($details['context']) ? $details['context'] : array();
		$input = isset($details['input']) && is_array($details['input']) ? $details['input'] : array();
		$input_context = isset($input['context']) && is_array($input['context']) ? $input['context'] : array();
		$output = isset($details['output']) && is_array($details['output']) ? $details['output'] : array();

		$candidates = array(
			isset($context['component']) ? $context['component'] : '',
			isset($input_context['component']) ? $input_context['component'] : '',
			isset($details['phase']) ? $details['phase'] : '',
			isset($details['component']) ? $details['component'] : '',
			isset($details['content_type']) ? $details['content_type'] : '',
			isset($details['request_type']) ? $details['request_type'] : '',
			isset($details['target']) ? $details['target'] : '',
			isset($details['section']) ? $details['section'] : '',
			isset($details['field']) ? $details['field'] : '',
			isset($details['item_type']) ? $details['item_type'] : '',
			isset($details['stage']) ? $details['stage'] : '',
			isset($output['component']) ? $output['component'] : '',
		);

		foreach ($candidates as $candidate) {
			$normalized = self::normalize_key($candidate);
			if ($normalized !== '') {
				return $normalized;
			}
		}

		$message = isset($details['message']) ? strtolower((string) $details['message']) : '';
		if (preg_match('/for\s+(.+?)(?:[\.:]|$)/i', $message, $matches)) {
			$normalized = self::normalize_key($matches[1]);
			if ($normalized !== '') {
				return $normalized;
			}
		}

		if (strpos($message, 'slug') !== false) {
			return 'post_slug';
		}
		if (strpos($message, 'title') !== false) {
			return 'post_title';
		}
		if (strpos($message, 'excerpt') !== false) {
			return 'post_excerpt';
		}
		if (strpos($message, 'featured image') !== false || strpos($message, 'image') !== false) {
			return 'featured_image';
		}
		if (strpos($message, 'content') !== false || strpos($message, 'article') !== false) {
			return 'post_content';
		}

		return 'general';
	}

	/**
	 * Normalize a freeform phase string into a stable key.
	 *
	 * @param mixed $value Raw phase value.
	 * @return string
	 */
	public static function normalize_key($value) {
		return trim((string) preg_replace('/_+/', '_', preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $value))), '_');
	}

	/**
	 * Convert a normalized AI phase key into a user-friendly label.
	 *
	 * @param string $phase_key Normalized phase key.
	 * @return string
	 */
	public static function label($phase_key) {
		$normalized = self::normalize_key($phase_key ?: 'general');
		$map = array(
			'post_title' => __('Post Title', 'ai-post-scheduler'),
			'title' => __('Post Title', 'ai-post-scheduler'),
			'post_content' => __('Post Content', 'ai-post-scheduler'),
			'content' => __('Post Content', 'ai-post-scheduler'),
			'article' => __('Post Content', 'ai-post-scheduler'),
			'body' => __('Post Content', 'ai-post-scheduler'),
			'post_excerpt' => __('Post Excerpt', 'ai-post-scheduler'),
			'excerpt' => __('Post Excerpt', 'ai-post-scheduler'),
			'post_slug' => __('Post Slug', 'ai-post-scheduler'),
			'slug' => __('Post Slug', 'ai-post-scheduler'),
			'featured_image' => __('Featured Image', 'ai-post-scheduler'),
			'post_images' => __('Post Images', 'ai-post-scheduler'),
			'image' => __('Featured Image', 'ai-post-scheduler'),
			'topic' => __('Topic', 'ai-post-scheduler'),
			'research' => __('Research', 'ai-post-scheduler'),
			'general' => __('General', 'ai-post-scheduler'),
		);

		if (isset($map[$normalized])) {
			return $map[$normalized];
		}

		return ucwords(str_replace('_', ' ', $normalized));
	}
}
