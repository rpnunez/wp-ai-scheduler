<?php
/**
 * Tests for AIPS_Resilience_Service error classification.
 *
 * Focuses on the provider-abstraction guarantees: permanent capability errors
 * (raised by an adapter before any remote call) must not be retried and must
 * not count toward the circuit breaker, and permanent WP AI Client codes must
 * abort the retry loop immediately.
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

class Test_AIPS_Resilience_Service extends WP_UnitTestCase {

    /** @var AIPS_Resilience_Service */
    private $service;

    public function setUp(): void {
        parent::setUp();

        update_option('aips_enable_retry', 1);
        update_option('aips_retry_max_attempts', 3);
        update_option('aips_retry_initial_delay', 0);
        update_option('aips_enable_rate_limiting', 0);
        update_option('aips_enable_circuit_breaker', 1);
        update_option('aips_circuit_breaker_threshold', 5);

        $this->service = new AIPS_Resilience_Service();
        $this->service->reset_circuit_breaker();
    }

    public function tearDown(): void {
        $this->service->reset_circuit_breaker();

        delete_option('aips_enable_retry');
        delete_option('aips_retry_max_attempts');
        delete_option('aips_retry_initial_delay');
        delete_option('aips_enable_rate_limiting');
        delete_option('aips_enable_circuit_breaker');
        delete_option('aips_circuit_breaker_threshold');

        parent::tearDown();
    }

    /**
     * @return array<string,array{string}>
     */
    public function capability_code_provider() {
        return array(
            'text'       => array('text_generation_not_supported'),
            'image'      => array('image_generation_not_supported'),
            'embeddings' => array('embeddings_not_supported'),
        );
    }

    /**
     * @dataProvider capability_code_provider
     */
    public function test_capability_errors_are_not_retried($code) {
        $calls = 0;

        $result = $this->service->execute_with_retry(function() use (&$calls, $code) {
            $calls++;
            return new WP_Error($code, 'capability unavailable');
        }, 'text', 'prompt', array());

        $this->assertSame(1, $calls, "Closure must run exactly once for '{$code}'.");
        $this->assertInstanceOf('WP_Error', $result);
        $this->assertSame($code, $result->get_error_code());
    }

    /**
     * @dataProvider capability_code_provider
     */
    public function test_capability_errors_do_not_record_circuit_breaker_failure($code) {
        $before = $this->service->get_circuit_breaker_status();

        $result = $this->service->execute_safely(function() use ($code) {
            return new WP_Error($code, 'capability unavailable');
        }, 'text', 'prompt', array());

        $after = $this->service->get_circuit_breaker_status();

        $this->assertInstanceOf('WP_Error', $result);
        $this->assertSame($before['failures'], $after['failures'], "'{$code}' must not count as a circuit-breaker failure.");
        $this->assertSame('closed', $after['state']);
    }

    public function test_no_connector_is_non_retryable() {
        $calls = 0;

        $result = $this->service->execute_with_retry(function() use (&$calls) {
            $calls++;
            return new WP_Error('no_connector', 'No AI connector configured.');
        }, 'text', 'prompt', array());

        $this->assertSame(1, $calls);
        $this->assertInstanceOf('WP_Error', $result);
        $this->assertSame('no_connector', $result->get_error_code());
    }

    public function test_no_connector_after_a_failed_attempt_keeps_the_original_error() {
        $calls = 0;

        $result = $this->service->execute_with_retry(function() use (&$calls) {
            $calls++;
            return 1 === $calls
                ? new WP_Error('prompt_network_error', 'Upstream timed out.')
                : new WP_Error('no_connector', 'No connector available.');
        }, 'text', 'prompt', array());

        $this->assertSame(2, $calls);
        $this->assertSame('no_connector', $result->get_error_code(), 'Schedules still treat the failure as temporary.');
        $this->assertStringContainsString('No connector available.', $result->get_error_message());
        $this->assertStringContainsString('Upstream timed out.', $result->get_error_message());
    }

    public function test_no_connector_after_an_error_without_a_message_adds_nothing() {
        $calls = 0;

        $result = $this->service->execute_with_retry(function() use (&$calls) {
            $calls++;
            return 1 === $calls
                ? new WP_Error('prompt_network_error', ' ')
                : new WP_Error('no_connector', 'No connector available.');
        }, 'text', 'prompt', array());

        $this->assertSame(2, $calls);
        $this->assertSame('No connector available.', $result->get_error_message());
    }

    public function test_retryable_errors_still_retry_to_max_attempts() {
        $calls = 0;

        $result = $this->service->execute_with_retry(function() use (&$calls) {
            $calls++;
            return new WP_Error('generation_failed', 'transient upstream error');
        }, 'text', 'prompt', array());

        $this->assertSame(3, $calls, 'Unknown/transient codes must keep retrying to max attempts.');
        $this->assertInstanceOf('WP_Error', $result);
    }

    public function test_is_blocking_does_not_mutate_state() {
        update_option('aips_circuit_breaker_timeout', 60);
        set_transient('aips_circuit_breaker_state', array(
            'failures'          => 5,
            'last_failure_time' => time() - 120, // timeout elapsed
            'state'             => 'open',
        ), WEEK_IN_SECONDS);

        $service = new AIPS_Resilience_Service(new AIPS_Logger(), AIPS_Config::get_instance());

        $this->assertFalse($service->is_blocking(), 'Elapsed open timeout should not block.');
        $status = $service->get_circuit_breaker_status();
        $this->assertSame('open', $status['state'], 'is_blocking() must not mutate state to half_open.');

        set_transient('aips_circuit_breaker_state', array(
            'failures'          => 5,
            'last_failure_time' => time() - 10, // still within timeout
            'state'             => 'open',
        ), WEEK_IN_SECONDS);
        $service_open = new AIPS_Resilience_Service(new AIPS_Logger(), AIPS_Config::get_instance());
        $this->assertTrue($service_open->is_blocking(), 'Active open breaker must block.');
        $this->assertSame('open', $service_open->get_circuit_breaker_status()['state']);

        delete_option('aips_circuit_breaker_timeout');
        delete_transient('aips_circuit_breaker_state');
    }

    public function test_circuit_breaker_closed_action_fires_on_half_open_success() {
        update_option('aips_circuit_breaker_timeout', 60);
        set_transient('aips_circuit_breaker_state', array(
            'failures'          => 3,
            'last_failure_time' => time() - 120,
            'state'             => 'open',
        ), WEEK_IN_SECONDS);

        $closed_payload = null;
        $listener       = function($payload) use (&$closed_payload) {
            $closed_payload = $payload;
        };
        add_action('aips_circuit_breaker_closed', $listener);

        try {
            $service = new AIPS_Resilience_Service(new AIPS_Logger(), AIPS_Config::get_instance());
            $this->assertTrue($service->check_circuit_breaker());
            $this->assertSame('half_open', $service->get_circuit_breaker_status()['state']);

            $service->record_success();

            $this->assertSame('closed', $service->get_circuit_breaker_status()['state']);
            $this->assertIsArray($closed_payload);
            $this->assertSame(3, $closed_payload['previous_failures']);
            $this->assertSame('circuit_breaker_closed', $closed_payload['dedupe_key']);
        } finally {
            remove_action('aips_circuit_breaker_closed', $listener);
            delete_option('aips_circuit_breaker_timeout');
            delete_transient('aips_circuit_breaker_state');
            delete_transient('aips_cb_half_open_probe_lock');
        }
    }

    public function test_circuit_breaker_state_survives_past_one_hour_transient_ttl() {
        update_option('aips_circuit_breaker_threshold', 1);
        update_option('aips_circuit_breaker_timeout', 300);
        $this->service->record_failure('insufficient_quota');

        $timeout_option = get_option('_transient_timeout_aips_circuit_breaker_state');
        $this->assertNotFalse($timeout_option);
        $remaining_ttl = (int) $timeout_option - time();
        $this->assertGreaterThan(HOUR_IN_SECONDS, $remaining_ttl, 'Breaker state TTL must exceed 1 hour so it cannot silently evaporate mid-outage.');

        delete_option('aips_circuit_breaker_timeout');
    }

    public function test_half_open_probe_lock_blocks_concurrent_worker_while_owner_proceeds() {
        update_option('aips_circuit_breaker_timeout', 60);
        set_transient('aips_circuit_breaker_state', array(
            'failures'          => 5,
            'last_failure_time' => time() - 120,
            'state'             => 'open',
        ), WEEK_IN_SECONDS);

        try {
            $worker_a = new AIPS_Resilience_Service(new AIPS_Logger(), AIPS_Config::get_instance());
            $worker_b = new AIPS_Resilience_Service(new AIPS_Logger(), AIPS_Config::get_instance());

            // Worker A acquires the half-open probe lock.
            $this->assertTrue($worker_a->check_circuit_breaker(), 'First worker after timeout must acquire half-open probe.');
            $this->assertSame('half_open', $worker_a->get_circuit_breaker_status()['state']);

            // Worker B must be blocked by both is_blocking() and check_circuit_breaker() while Worker A probes.
            $this->assertTrue($worker_b->is_blocking(), 'Concurrent worker must see is_blocking() === true while half-open probe lock is held.');
            $this->assertFalse($worker_b->check_circuit_breaker(), 'Concurrent worker must not bypass half-open probe lock.');

            // Probe owner itself may continue making calls within the same probe turn.
            $this->assertFalse($worker_a->is_blocking(), 'Probe owner itself must not be blocked.');
            $this->assertTrue($worker_a->check_circuit_breaker(), 'Probe owner must remain allowed while probing.');

            // Completing the probe closes the circuit and unblocks Worker B.
            $worker_a->record_success();
            $this->assertFalse(get_transient('aips_cb_half_open_probe_lock'));
            $this->assertFalse($worker_b->is_blocking(), 'Concurrent worker must unblock once probe closes circuit.');
            $this->assertTrue($worker_b->check_circuit_breaker(), 'Concurrent worker must be allowed once circuit closes.');
        } finally {
            delete_option('aips_circuit_breaker_timeout');
            delete_transient('aips_circuit_breaker_state');
            delete_transient('aips_cb_half_open_probe_lock');
        }
    }

    public function test_cached_resilience_instance_refreshes_breaker_state_across_instances() {
        update_option('aips_circuit_breaker_timeout', 300);
        $cached_scheduler_instance = new AIPS_Resilience_Service(new AIPS_Logger(), AIPS_Config::get_instance());
        $ai_service_instance       = new AIPS_Resilience_Service(new AIPS_Logger(), AIPS_Config::get_instance());

        try {
            $this->assertFalse($cached_scheduler_instance->is_blocking());

            // Second instance opens the breaker after the first instance was already constructed.
            $ai_service_instance->record_failure('insufficient_quota');

            $this->assertTrue($cached_scheduler_instance->is_blocking(), 'Cached instance must observe breaker opened by another instance.');
            $this->assertFalse($cached_scheduler_instance->check_circuit_breaker(), 'Cached instance must reject requests while breaker is open.');
            $this->assertSame('open', $cached_scheduler_instance->get_circuit_breaker_status()['state']);

            // Resetting on the second instance must immediately be visible to the cached instance.
            $ai_service_instance->reset_circuit_breaker();
            $this->assertFalse($cached_scheduler_instance->is_blocking(), 'Cached instance must observe breaker reset by another instance.');
            $this->assertSame('closed', $cached_scheduler_instance->get_circuit_breaker_status()['state']);
        } finally {
            delete_option('aips_circuit_breaker_timeout');
            delete_transient('aips_circuit_breaker_state');
            delete_transient('aips_cb_half_open_probe_lock');
        }
    }

    public function test_half_open_probe_failure_reopens_circuit_and_clears_lock() {
        update_option('aips_circuit_breaker_timeout', 60);
        update_option('aips_circuit_breaker_threshold', 10);
        set_transient('aips_circuit_breaker_state', array(
            'failures'          => 0,
            'last_failure_time' => time() - 120,
            'state'             => 'open',
        ), WEEK_IN_SECONDS);

        try {
            $worker_a = new AIPS_Resilience_Service(new AIPS_Logger(), AIPS_Config::get_instance());
            $worker_b = new AIPS_Resilience_Service(new AIPS_Logger(), AIPS_Config::get_instance());

            $this->assertTrue($worker_a->check_circuit_breaker());
            $worker_a->record_failure('generation_failed');

            $this->assertSame('open', $worker_a->get_circuit_breaker_status()['state']);
            $this->assertFalse(get_transient('aips_cb_half_open_probe_lock'));
            $this->assertTrue($worker_b->is_blocking());
        } finally {
            delete_option('aips_circuit_breaker_timeout');
            delete_transient('aips_circuit_breaker_state');
            delete_transient('aips_cb_half_open_probe_lock');
        }
    }

    public function test_output_token_limit_reached_is_non_retryable_and_distinct_from_context_length() {
        $this->assertSame(
            'output_token_limit_reached',
            AIPS_Resilience_Service::extract_error_code_from_message('The model reached its output-token limit.')
        );
        $this->assertSame(
            'context_length_exceeded',
            AIPS_Resilience_Service::extract_error_code_from_message('This model maximum context length is 16385 tokens.')
        );

        $calls = 0;
        $result = $this->service->execute_with_retry(function() use (&$calls) {
            $calls++;
            return new WP_Error('output_token_limit_reached', 'The model reached its output-token limit.');
        }, 'text', 'prompt', array());

        $this->assertSame(1, $calls, 'output_token_limit_reached must not be blindly retried with the same max_tokens.');
        $this->assertInstanceOf('WP_Error', $result);
        $this->assertSame('output_token_limit_reached', $result->get_error_code());
    }
}
