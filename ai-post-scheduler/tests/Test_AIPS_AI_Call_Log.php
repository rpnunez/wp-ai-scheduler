<?php
/**
 * Session audit behavior extracted from AIPS_AI_Service into AIPS_AI_Call_Log.
 *
 * @package AI_Post_Scheduler
 */

/**
 * Logger double that records the last entry written by the call log.
 */
class AIPS_AI_Call_Log_Test_Logger implements AIPS_Logger_Interface {

	/** @var array<int, array{message:string, level:string, context:array}> */
	public $entries = array();

	/**
	 * @param string $message Message.
	 * @param string $level   Level.
	 * @param array  $context Context.
	 * @return void
	 */
	public function log($message, $level = 'info', $context = array()) {
		$this->entries[] = array(
			'message' => $message,
			'level'   => $level,
			'context' => $context,
		);
	}

	/**
	 * @param string $text Separator text.
	 * @return void
	 */
	public function addSeparator($text) {
	}
}

/**
 * Provider double with a fixed id for the lifetime counter and a settable text reply.
 */
class AIPS_AI_Call_Log_Test_Provider implements AIPS_AI_Provider_Interface {

	/**
	 * Text returned by generate_text().
	 *
	 * @var string
	 */
	public $text = '';

	/**
	 * @return string
	 */
	public function get_id(): string {
		return 'call_log_stub';
	}

	/**
	 * @return string
	 */
	public function get_label(): string {
		return 'Call log stub';
	}

	/**
	 * @return bool
	 */
	public function is_available(): bool {
		return true;
	}

	/**
	 * @return string
	 */
	public function get_unavailable_reason(): string {
		return '';
	}

	/**
	 * @param string $prompt Prompt.
	 * @param array  $params Params.
	 * @return string
	 */
	public function generate_text(string $prompt, array $params): string {
		return $this->text;
	}

	/**
	 * @param string|null $prompt Prompt.
	 * @param array       $params Params.
	 * @return array|null
	 */
	public function generate_json(?string $prompt, array $params): ?array {
		return null;
	}

	/**
	 * @param string $prompt Prompt.
	 * @param array  $params Params.
	 * @return string
	 */
	public function generate_image(string $prompt, array $params): string {
		return '';
	}

	/**
	 * @param string $text   Text.
	 * @param array  $params Params.
	 * @return array
	 */
	public function generate_embedding(string $text, array $params): array {
		return array();
	}

	/**
	 * @return bool
	 */
	public function supports_native_json(): bool {
		return false;
	}

	/**
	 * @return bool
	 */
	public function supports_embeddings(): bool {
		return false;
	}

	/**
	 * @return bool
	 */
	public function supports_conversation(): bool {
		return false;
	}

	/**
	 * @param string $message Message.
	 * @return string
	 */
	public function extract_error_code(string $message): string {
		return '';
	}
}

/**
 * @group ai-call-log
 */
class Test_AIPS_AI_Call_Log extends WP_UnitTestCase {

	/**
	 * @var AIPS_AI_Call_Log_Test_Logger
	 */
	private $logger;

	/**
	 * @var AIPS_AI_Call_Log
	 */
	private $log;

	/**
	 * @var AIPS_AI_Call_Log_Test_Provider
	 */
	private $provider;

	public function setUp(): void {
		parent::setUp();
		delete_option(AIPS_AI_Call_Counter::OPTION); AIPS_AI_Call_Counter::reset_pending();
		$this->logger   = new AIPS_AI_Call_Log_Test_Logger();
		$this->log      = new AIPS_AI_Call_Log($this->logger);
		$this->provider = new AIPS_AI_Call_Log_Test_Provider();
	}

	public function tearDown(): void {
		delete_option(AIPS_AI_Call_Counter::OPTION); AIPS_AI_Call_Counter::reset_pending();
		parent::tearDown();
	}

	public function test_successful_call_is_stored_and_logged() {
		$this->log->record('text', 'Write a post', array('model' => 'gpt-test'), null, 'Hello', $this->provider);

		$entries = $this->log->get_entries();
		$this->assertCount(1, $entries);
		$this->assertSame('text', $entries[0]['type']);
		$this->assertSame('Write a post', $entries[0]['request']['prompt']);
		$this->assertSame(array('model' => 'gpt-test'), $entries[0]['request']['options']);
		$this->assertTrue($entries[0]['response']['success']);
		$this->assertSame('Hello', $entries[0]['response']['content']);
		$this->assertNull($entries[0]['response']['error']);
		// AIPS_DateTime::toIso8601() uses format('c'): 2026-01-01T12:00:00+00:00.
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $entries[0]['timestamp']);

		$this->assertSame('info', $this->logger->entries[0]['level']);
		$this->assertSame('AI text generation successful', $this->logger->entries[0]['message']);
		$this->assertSame(12, $this->logger->entries[0]['context']['prompt_length']);

		$counts = AIPS_AI_Call_Counter::get_counts();
		$this->assertSame(1, $counts['providers']['call_log_stub']['total']);
		$this->assertSame(0, $counts['providers']['call_log_stub']['failed']);
	}

	public function test_wp_error_and_exception_are_normalized() {
		$this->log->record('json', 'List topics', array(), new WP_Error('generation_failed', 'bad json'), null, $this->provider);
		$this->log->record('image', 'Draw', array(), new Exception('boom'), null, $this->provider);

		$entries = $this->log->get_entries();
		$this->assertSame('bad json', $entries[0]['response']['error']);
		$this->assertFalse($entries[0]['response']['success']);
		$this->assertSame('boom', $entries[1]['response']['error']);
		$this->assertSame('error', $this->logger->entries[0]['level']);
		$this->assertSame('AI json generation failed: bad json', $this->logger->entries[0]['message']);

		$stats = $this->log->get_statistics();
		$this->assertSame(2, $stats['total']);
		$this->assertSame(0, $stats['successes']);
		$this->assertSame(2, $stats['failures']);
		$this->assertSame(1, $stats['by_type']['json']);
		$this->assertSame(1, $stats['by_type']['image']);

		$counts = AIPS_AI_Call_Counter::get_counts();
		$this->assertSame(2, $counts['providers']['call_log_stub']['failed']);
	}

	public function test_conversation_transcript_is_summarized_and_prompt_is_kept() {
		$conversation = new AIPS_AI_Conversation();
		$conversation->add_exchange('Draft the article', str_repeat('word ', 40));

		$this->log->record(
			'text',
			'Write a title',
			array(
				'model'        => 'gpt-test',
				'conversation' => $conversation,
			),
			null,
			'A title',
			$this->provider
		);

		$options = $this->log->get_entries()[0]['request']['options'];
		$this->assertSame('Write a title', $this->log->get_entries()[0]['request']['prompt']);
		$this->assertSame('gpt-test', $options['model']);
		$this->assertIsString($options['conversation']);
		$this->assertStringStartsWith('[conversation: 1 exchanges, ~', $options['conversation']);
		$this->assertSame($options['conversation'], $this->logger->entries[0]['context']['options']['conversation']);
	}

	public function test_non_array_options_become_an_empty_array() {
		$this->log->record('text', 'Prompt', 'not-an-array', null, 'ok', $this->provider);
		$this->assertSame(array(), $this->log->get_entries()[0]['request']['options']);
	}

	public function test_unsent_errors_are_logged_but_not_counted() {
		foreach (AIPS_AI_Call_Log::UNSENT_CALL_ERROR_CODES as $code) {
			$this->log->record('embedding', 'Embed me', array(), new WP_Error($code, 'skipped'), null, $this->provider);
		}

		$this->assertCount(count(AIPS_AI_Call_Log::UNSENT_CALL_ERROR_CODES), $this->log->get_entries());
		$this->assertSame(array(), AIPS_AI_Call_Counter::get_counts()['providers']);

		$this->log->clear();
		$this->assertSame(array(), $this->log->get_entries());
		$stats = $this->log->get_statistics();
		$this->assertSame(0, $stats['total']);
		$this->assertSame(array(), $stats['by_type']);
	}

	public function test_service_delegates_the_session_log() {
		$service = new AIPS_AI_Service($this->logger, null, null, $this->provider, $this->log);
		$this->log->record('text', 'direct', array(), null, 'kept', $this->provider);

		$this->assertSame('direct', $service->get_call_log()[0]['request']['prompt']);
		$service->clear_call_log();
		$this->assertSame(array(), $service->get_call_log());
		$this->assertSame(0, $service->get_call_statistics()['total']);
	}

	public function test_service_generation_records_through_log_call_with_active_provider() {
		$this->provider->text = 'Generated body';
		$service              = new AIPS_AI_Service($this->logger, null, null, $this->provider, $this->log);

		// generate_text() calls log_call() without a provider, so the service
		// must fall back to its active provider for the lifetime counter.
		$result = $service->generate_text('Write via service');

		$this->assertSame('Generated body', $result);

		$entries = $service->get_call_log();
		$this->assertCount(1, $entries);
		$this->assertSame($entries, $this->log->get_entries());
		$this->assertSame('text', $entries[0]['type']);
		$this->assertSame('Write via service', $entries[0]['request']['prompt']);
		$this->assertTrue($entries[0]['response']['success']);
		$this->assertSame('Generated body', $entries[0]['response']['content']);

		$counts = AIPS_AI_Call_Counter::get_counts();
		$this->assertSame(1, $counts['providers']['call_log_stub']['total']);
		$this->assertSame(1, $counts['providers']['call_log_stub']['by_type']['text']);
		$this->assertSame(0, $counts['providers']['call_log_stub']['failed']);
	}

	public function test_empty_string_error_is_logged_as_failure() {
		$this->log->record('text', 'Prompt', array(), '', null, $this->provider);

		$entry = $this->log->get_entries()[0];
		$this->assertFalse($entry['response']['success']);
		$this->assertSame('error', $this->logger->entries[0]['level']);
		$this->assertSame('AI text generation failed: ', $this->logger->entries[0]['message']);
	}

	public function test_counter_buffers_increments_until_flushed() {
		global $wpdb;
		AIPS_AI_Call_Counter::increment('buffered', 'text');
		AIPS_AI_Call_Counter::increment('buffered', 'text', false);

		$before = $wpdb->num_queries;
		$this->assertNull(get_option(AIPS_AI_Call_Counter::OPTION, null), 'Nothing is persisted before flush.');

		AIPS_AI_Call_Counter::flush();
		$stored = get_option(AIPS_AI_Call_Counter::OPTION);
		$this->assertSame(2, $stored['providers']['buffered']['total']);
		$this->assertSame(1, $stored['providers']['buffered']['failed']);
		$this->assertSame(2, $stored['providers']['buffered']['by_type']['text']);
		$this->assertGreaterThan($before, $wpdb->num_queries);
	}

	public function test_counter_get_counts_includes_unflushed_calls_and_flush_is_idempotent() {
		AIPS_AI_Call_Counter::increment('buffered', 'image');
		$this->assertSame(1, AIPS_AI_Call_Counter::get_counts()['providers']['buffered']['total']);

		AIPS_AI_Call_Counter::flush();
		AIPS_AI_Call_Counter::flush();
		$this->assertSame(1, AIPS_AI_Call_Counter::get_counts()['providers']['buffered']['total']);
	}
}
