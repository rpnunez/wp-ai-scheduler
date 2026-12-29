<?php
/**
 * Session audit log for AI calls made through AIPS_AI_Service.
 *
 * Keeps the in-memory call list, the lifetime per-provider counter update, and
 * the conversation-transcript redaction that used to live inside the service.
 * The service still decides when a call is logged; this class only records it.
 *
 * @package AI_Post_Scheduler
 * @since   3.8.1
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_AI_Call_Log
 */
class AIPS_AI_Call_Log {

	/**
	 * Error codes raised before any request reaches the provider.
	 *
	 * Calls ending with these are still written to the session log, but they
	 * are not counted as AI calls.
	 */
	const UNSENT_CALL_ERROR_CODES = array(
		'ai_unavailable',
		'embeddings_not_supported',
		'circuit_breaker_open',
		'rate_limit_exceeded',
		'ai_output_budget_invalid',
	);

	/**
	 * In-memory entries for the current PHP request.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $entries = array();

	/**
	 * Logger that receives the same payload the service used to write.
	 *
	 * @var AIPS_Logger_Interface
	 */
	private $logger;

	/**
	 * @param AIPS_Logger_Interface|null $logger Logger. Defaults to AIPS_Logger::instance().
	 */
	public function __construct(?AIPS_Logger_Interface $logger = null) {
		$this->logger = $logger ?: AIPS_Logger::instance();
	}

	/**
	 * Record one AI call.
	 *
	 * Unsent errors (provider unavailable, circuit open, rate limit, embeddings
	 * unsupported) are omitted from AIPS_AI_Call_Counter. A conversation
	 * transcript in $options is replaced with a short summary before the entry
	 * is stored or written to the logger. The prompt and response text are kept.
	 *
	 * @param string                              $type     Call type (text, json, image, embedding).
	 * @param string                              $prompt   Prompt sent to the provider.
	 * @param mixed                               $options  Request options. Non-arrays are stored as an empty array.
	 * @param WP_Error|Exception|string|null      $error    Failure, or null on success.
	 * @param string|null                         $response Provider response, when the call succeeded.
	 * @param AIPS_AI_Provider_Interface|null     $provider Provider that served the call. Required to increment the counter.
	 * @param array                               $outcome  Observed provider request metadata.
	 * @return void
	 */
	public function record($type, $prompt, $options, $error = null, $response = null, $provider = null, array $outcome = array()) {
		if (($outcome['submitted'] ?? null) !== false) {
			$this->count_call($type, $error, $provider);
		}

		$prompt_for_length   = (string) $prompt;
		$response_for_length = (string) $response;
		$options             = $this->summarize_conversation_option($options);
		unset($options['api_key'], $options['apiKey']);

		if ($error instanceof WP_Error) {
			$error_message = $error->get_error_message();
		} elseif ($error instanceof Exception) {
			$error_message = $error->getMessage();
		} else {
			$error_message = $error;
		}

		$this->entries[] = array(
			'type'      => $type,
			'timestamp' => AIPS_DateTime::now()->toIso8601(),
			'request'   => array(
				'prompt'  => $prompt,
				'options' => $options,
			),
			'response'  => array(
				'success' => $error_message === null,
				'content' => $response,
				'error'   => $error_message,
			),
		) + ($outcome === array() ? array() : array('provider_outcome' => $outcome));

		// Match the entry's success flag: any non-null error (even '') is a failure.
		$failed  = null !== $error_message;
		$level   = $failed ? 'error' : 'info';
		$message = $failed ? "AI {$type} generation failed: {$error_message}" : "AI {$type} generation successful";

		$this->logger->log($message, $level, array(
			'type'            => $type,
			'prompt_length'   => strlen($prompt_for_length),
			'prompt'          => $prompt,
			'response_length' => strlen($response_for_length),
			'response'        => $response,
			'options'         => $options,
			'error_message'   => $error_message,
		) + ($outcome === array() ? array() : array('provider_outcome' => $outcome)));
	}

	/**
	 * Entries recorded since this object was constructed or last cleared.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_entries() {
		return $this->entries;
	}

	/**
	 * Drop the in-memory entries. The lifetime counter is left unchanged.
	 *
	 * @return void
	 */
	public function clear() {
		$this->entries = array();
	}

	/**
	 * Session totals derived from the in-memory entries.
	 *
	 * @return array{total:int, successes:int, failures:int, by_type:array<string, int>}
	 */
	public function get_statistics() {
		$total     = count($this->entries);
		$successes = 0;
		$failures  = 0;
		$types     = array();

		foreach ($this->entries as $call) {
			if ($call['response']['success']) {
				$successes++;
			} else {
				$failures++;
			}

			$type = $call['type'];
			if (!isset($types[$type])) {
				$types[$type] = 0;
			}
			$types[$type]++;
		}

		return array(
			'total'      => $total,
			'successes'  => $successes,
			'failures'   => $failures,
			'by_type'    => $types,
		);
	}

	/**
	 * Increment the lifetime counter unless the call never reached a provider.
	 *
	 * @param string                          $type     Call type.
	 * @param WP_Error|Exception|string|null  $error    Error, if the call failed.
	 * @param AIPS_AI_Provider_Interface|null $provider Provider that served the call.
	 * @return void
	 */
	private function count_call($type, $error, $provider) {
		if ($error instanceof WP_Error && in_array($error->get_error_code(), self::UNSENT_CALL_ERROR_CODES, true)) {
			return;
		}

		if (!($provider instanceof AIPS_AI_Provider_Interface)) {
			return;
		}

		AIPS_AI_Call_Counter::increment($provider->get_id(), $type, null === $error);
	}

	/**
	 * Replace a conversation transcript in an options array with a summary.
	 *
	 * @param mixed $options Options array as supplied by the caller.
	 * @return array Options safe to serialize into logs and history records.
	 */
	private function summarize_conversation_option($options) {
		if (!is_array($options) || !isset($options['conversation'])) {
			return is_array($options) ? $options : array();
		}

		$conversation = $options['conversation'];

		if ($conversation instanceof AIPS_AI_Conversation) {
			$options['conversation'] = sprintf(
				'[conversation: %d exchanges, ~%d tokens]',
				$conversation->count_exchanges(),
				$conversation->estimated_tokens()
			);
		}

		return $options;
	}
}
