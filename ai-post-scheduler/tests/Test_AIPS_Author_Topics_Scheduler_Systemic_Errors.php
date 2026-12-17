<?php
/**
 * Tests that author topic generation keeps its due slot after a
 * system-wide provider error instead of skipping to the next slot.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Author_Topics_Scheduler_Systemic_Errors extends WP_UnitTestCase {

	/**
	 * Inject a private or protected property via reflection.
	 *
	 * @param object $object        Object instance.
	 * @param string $property_name Property name.
	 * @param mixed  $value         Property value.
	 * @return void
	 */
	private function inject_property( $object, $property_name, $value ) {
		$reflection = new ReflectionClass( $object );

		while ( $reflection && ! $reflection->hasProperty( $property_name ) ) {
			$reflection = $reflection->getParentClass();
		}

		$this->assertInstanceOf( 'ReflectionClass', $reflection );

		$property = $reflection->getProperty( $property_name );
		$property->setAccessible( true );
		$property->setValue( $object, $value );
	}

	/**
	 * Build a scheduler whose generator returns $result and whose repository
	 * records schedule writes instead of touching the database.
	 *
	 * @param mixed $result Value the topics generator returns.
	 * @return array{0:AIPS_Author_Topics_Scheduler,1:object}
	 */
	private function make_scheduler( $result ) {
		$scheduler = new AIPS_Author_Topics_Scheduler();

		$repository = new class {
			public $schedule_updates = array();

			public function update_topic_generation_schedule( $author_id, $next_run ) {
				$this->schedule_updates[] = array(
					'author_id' => (int) $author_id,
					'next_run'  => (int) $next_run,
				);
				return 1;
			}
		};

		$generator = new class( $result ) {
			private $result;

			public function __construct( $result ) {
				$this->result = $result;
			}

			public function generate_topics( $author, $apply_auto_approval = true ) {
				return $this->result;
			}
		};

		// Returning false makes record_topic_generation_history() a no-op.
		$history_service = new class {
			public function create( $type, $data = array() ) {
				return false;
			}
		};

		$this->inject_property( $scheduler, 'authors_repository', $repository );
		$this->inject_property( $scheduler, 'topics_generator', $generator );
		$this->inject_property( $scheduler, 'history_service', $history_service );

		return array( $scheduler, $repository );
	}

	/**
	 * Build an author whose daily topic slot was due an hour ago.
	 *
	 * @return object
	 */
	private function make_due_author() {
		return (object) array(
			'id'                         => 42,
			'name'                       => 'Test Author',
			'topic_generation_frequency' => 'daily',
			'topic_generation_next_run'  => AIPS_DateTime::now()->timestamp() - HOUR_IN_SECONDS,
		);
	}

	/**
	 * Systemic provider errors leave the due slot in place for the next tick.
	 *
	 * @dataProvider systemic_error_codes
	 *
	 * @param string $code Error code.
	 * @return void
	 */
	public function test_systemic_error_keeps_due_slot( $code ) {
		list( $scheduler, $repository ) = $this->make_scheduler( new WP_Error( $code, 'Provider unavailable.' ) );

		$this->assertFalse( $scheduler->generate_topics_for_author( $this->make_due_author() ) );
		$this->assertSame( array(), $repository->schedule_updates );
	}

	/**
	 * Codes that AIPS_AI_Error_Classifier treats as system-wide.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function systemic_error_codes() {
		return array(
			'quota exhausted'         => array( 'insufficient_quota' ),
			'circuit breaker open'    => array( 'circuit_breaker_open' ),
			'local rate limit'        => array( 'rate_limit_exceeded' ),
			'ai unavailable'          => array( 'ai_unavailable' ),
			'missing connector'       => array( 'no_connector' ),
			'invalid api key'         => array( 'invalid_api_key' ),
			'billing inactive'        => array( 'billing_not_active' ),
			'connector unapproved'    => array( 'wpai_connector_not_approved' ),
			'ai calls disabled'       => array( 'ai_calls_disabled' ),
			'generation rate limit'   => array( 'aips_generation_rate_limit_exceeded' ),
			'http request failed'     => array( 'http_request_failed' ),
			'too many requests'       => array( 'too_many_requests' ),
			'rate limit error'        => array( 'rate_limit_error' ),
			'overloaded error'        => array( 'overloaded_error' ),
			'server error'            => array( 'server_error' ),
			'service unavailable'     => array( 'service_unavailable' ),
			'internal server error'   => array( 'internal_server_error' ),
			'authentication error'    => array( 'authentication_error' ),
			'permission denied'       => array( 'permission_denied' ),
		);
	}

	/**
	 * Wrapped systemic cause_code also preserves the due slot, and recovery preserves phase.
	 *
	 * @return void
	 */
	public function test_wrapped_systemic_error_keeps_slot_and_recovery_preserves_phase() {
		$wrapped = new WP_Error( 'aips_generation_missing_required_content', 'Wrapped.', array( 'cause_code' => 'no_connector' ) );
		list( $scheduler, $repository ) = $this->make_scheduler( $wrapped );
		$author = $this->make_due_author();
		$author->topic_generation_next_run = AIPS_DateTime::now()->timestamp() - ( 2 * DAY_IN_SECONDS + HOUR_IN_SECONDS );

		$this->assertFalse( $scheduler->generate_topics_for_author( $author ) );
		$this->assertSame( array(), $repository->schedule_updates );

		$this->inject_property( $scheduler, 'topics_generator', new class {
			public function generate_topics( $author, $apply_auto_approval = true ) {
				return array( array( 'topic_title' => 'Recovered Topic' ) );
			}
		} );

		$this->assertTrue( $scheduler->generate_topics_for_author( $author ) );
		$this->assertCount( 1, $repository->schedule_updates );
		$this->assertSame( gmdate( 'H:i:s', $author->topic_generation_next_run ), gmdate( 'H:i:s', $repository->schedule_updates[0]['next_run'] ) );
	}

	/**
	 * An author-specific failure still advances to the next future slot.
	 *
	 * @return void
	 */
	public function test_author_specific_error_advances_schedule() {
		list( $scheduler, $repository ) = $this->make_scheduler( new WP_Error( 'topic_generation_failed', 'Bad prompt.' ) );

		$this->assertFalse( $scheduler->generate_topics_for_author( $this->make_due_author() ) );
		$this->assertCount( 1, $repository->schedule_updates );
		$this->assertSame( 42, $repository->schedule_updates[0]['author_id'] );
		$this->assertGreaterThan( AIPS_DateTime::now()->timestamp(), $repository->schedule_updates[0]['next_run'] );
	}

	/**
	 * Plain-text provider outages collapsed to generation_failed still keep the slot.
	 *
	 * @return void
	 */
	public function test_plain_text_generation_failed_rate_limit_keeps_due_slot() {
		list( $scheduler, $repository ) = $this->make_scheduler( new WP_Error( 'generation_failed', '429 Too Many Requests from upstream provider.' ) );

		$this->assertFalse( $scheduler->generate_topics_for_author( $this->make_due_author() ) );
		$this->assertSame( array(), $repository->schedule_updates );
	}

	/**
	 * Manual generate_now() preserves the slot on systemic errors.
	 *
	 * @return void
	 */
	public function test_generate_now_keeps_slot_on_systemic_error() {
		$author = $this->make_due_author();
		list( $scheduler ) = $this->make_scheduler( new WP_Error( 'service_unavailable', '503 Service Unavailable' ) );
		$repository = new class( $author ) {
			private $author;
			public $schedule_updates = array();
			public function __construct( $author ) { $this->author = $author; }
			public function get_by_id( $id ) { return $this->author; }
			public function update_topic_generation_schedule( $author_id, $next_run ) {
				$this->schedule_updates[] = array( 'author_id' => (int) $author_id, 'next_run' => (int) $next_run );
				return 1;
			}
		};
		$this->inject_property( $scheduler, 'authors_repository', $repository );

		$result = $scheduler->generate_now( 42, true );
		$this->assertWPError( $result );
		$this->assertSame( array(), $repository->schedule_updates );
	}

	/**
	 * handle_job_slice() returns a failed AIPS_Job_Slice_Result when generation fails.
	 *
	 * @return void
	 */
	public function test_handle_job_slice_returns_failure_on_error() {
		list( $scheduler ) = $this->make_scheduler( new WP_Error( 'insufficient_quota', 'No quota' ) );
		$author = $this->make_due_author();
		$repository = new class( $author ) {
			private $author;
			public function __construct( $author ) { $this->author = $author; }
			public function get_by_id( $id ) { return $this->author; }
		};
		$this->inject_property( $scheduler, 'authors_repository', $repository );

		$record = new AIPS_Job_Record( array( 'id' => 'job-1', 'job_type' => AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_SLICE, 'payload' => wp_json_encode( array( 'author_id' => 42 ) ) ) );
		$slice_result = $scheduler->handle_job_slice( new AIPS_Job_Context( $record ) );

		$this->assertTrue( $slice_result->is_failed() );
	}
}
