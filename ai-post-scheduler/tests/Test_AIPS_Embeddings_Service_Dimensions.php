<?php
/**
 * Tests that AIPS_Embeddings_Service sends the stored vector size and keys its
 * raw-vector cache by it, so a dimensions change cannot reuse old-size vectors.
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

class Test_AIPS_Embeddings_Service_Dimensions extends WP_UnitTestCase {

	/** @var array[] Options passed to the AI service. */
	private $calls = array();

	public function setUp(): void {
		parent::setUp();
		$this->calls = array();
		update_option('aips_embeddings_enabled', 1);
		update_option('aips_embeddings_model', 'gemini-embedding-001');
		update_option('aips_embeddings_persistent_cache_enabled', 1);
		AIPS_Config::get_instance()->flush_option_cache();
	}

	public function tearDown(): void {
		foreach (array('aips_embeddings_enabled', 'aips_embeddings_model', 'aips_embeddings_dimensions', 'aips_embeddings_persistent_cache_enabled') as $option) {
			delete_option($option);
		}
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	private function make_service() {
		$ai = $this->createMock(AIPS_AI_Service_Interface::class);
		$ai->method('is_available')->willReturn(true);
		$ai->method('supports_embeddings')->willReturn(true);
		$ai->method('generate_embedding')->willReturnCallback(function ($text, $options) {
			$this->calls[] = $options;
			return array_fill(0, !empty($options['dimensions']) && $options['dimensions'] > 0 ? (int) $options['dimensions'] : 3, 0.5);
		});

		return new AIPS_Embeddings_Service($ai, new AIPS_Logger());
	}

	public function test_passes_stored_dimensions_and_model_to_the_provider() {
		update_option('aips_embeddings_dimensions', 768);
		AIPS_Config::get_instance()->flush_option_cache();

		$vector = $this->make_service()->generate_embedding('Dimensions text ' . wp_generate_password(8, false));

		$this->assertCount(768, $vector);
		$this->assertSame(768, $this->calls[0]['dimensions']);
		$this->assertSame('gemini-embedding-001', $this->calls[0]['model']);
	}

	public function test_dimension_change_bypasses_cached_vectors_of_the_old_size() {
		$text = 'Cached text ' . wp_generate_password(8, false);

		update_option('aips_embeddings_dimensions', 768);
		AIPS_Config::get_instance()->flush_option_cache();
		$this->make_service()->generate_embedding($text);

		update_option('aips_embeddings_dimensions', 1536);
		AIPS_Config::get_instance()->flush_option_cache();
		$vector = $this->make_service()->generate_embedding($text);

		$this->assertCount(2, $this->calls, 'The second size must not be served from the first size\'s cache.');
		$this->assertCount(1536, $vector);
	}

	public function test_explicit_dimensions_option_wins() {
		update_option('aips_embeddings_dimensions', 768);
		AIPS_Config::get_instance()->flush_option_cache();

		$this->make_service()->generate_embedding('Explicit ' . wp_generate_password(8, false), array('dimensions' => 256));

		$this->assertSame(256, $this->calls[0]['dimensions']);
	}
	public function test_same_instance_does_not_reuse_vectors_across_dimension_changes() {
		$text    = 'Same instance ' . wp_generate_password(8, false);
		$service = $this->make_service();

		$service->generate_embedding($text, array('dimensions' => 768));
		$vector = $service->generate_embedding($text, array('dimensions' => 1536));

		$this->assertCount(2, $this->calls, 'The in-memory cache must be keyed by dimensions.');
		$this->assertCount(1536, $vector);
	}

	public function test_same_instance_does_not_reuse_vectors_across_model_changes() {
		$text    = 'Same instance model ' . wp_generate_password(8, false);
		$service = $this->make_service();

		$service->generate_embedding($text, array('model' => 'gemini-embedding-001'));
		$service->generate_embedding($text, array('model' => 'gemini-embedding-2'));

		$this->assertCount(2, $this->calls, 'The in-memory cache must be keyed by model.');
	}

	public function test_empty_model_setting_still_sends_the_active_model() {
		update_option('aips_embeddings_model', '');
		AIPS_Config::get_instance()->flush_option_cache();

		$this->make_service()->generate_embedding('Empty model ' . wp_generate_password(8, false));

		$this->assertSame('text-embedding-3-small', $this->calls[0]['model']);
	}

	public function test_negative_dimensions_share_the_default_size_cache_entry() {
		$text    = 'Negative ' . wp_generate_password(8, false);
		$service = $this->make_service();

		$service->generate_embedding($text, array('dimensions' => 0));
		$service->generate_embedding($text, array('dimensions' => -5));

		$this->assertCount(1, $this->calls, 'Negative sizes mean "model default", like 0.');
	}

	public function test_identical_embedding_failures_are_logged_once_per_window() {
		$logger = new class implements AIPS_Logger_Interface {
			public $lines = array();
			public function log($message, $level = 'info', $context = array()) {
				$this->lines[] = array($level, $message);
			}
			public function addSeparator($text) {}
		};

		$ref     = new ReflectionClass(AIPS_Embeddings_Service::class);
		$service = $ref->newInstanceWithoutConstructor();
		$prop    = $ref->getProperty('logger');
		$prop->setAccessible(true);
		$prop->setValue($service, $logger);
		$method = $ref->getMethod('log_embedding_failure');
		$method->setAccessible(true);

		delete_transient('aips_emb_err_' . md5('provider paused'));

		$method->invoke($service, 'provider paused');
		$method->invoke($service, 'provider paused');
		$method->invoke($service, 'other failure');

		$this->assertCount(2, $logger->lines);
		delete_transient('aips_emb_err_' . md5('provider paused'));
		delete_transient('aips_emb_err_' . md5('other failure'));
	}
}
