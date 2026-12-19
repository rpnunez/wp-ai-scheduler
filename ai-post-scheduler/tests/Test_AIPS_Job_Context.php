<?php
/**
 * Tests for AIPS_Job_Context memory-limit resolution.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Job_Context extends WP_UnitTestCase {

	/** @var string|false */
	private $original_memory_limit;

	public function setUp(): void {
		parent::setUp();
		$this->original_memory_limit = ini_get( 'memory_limit' );
	}

	public function tearDown(): void {
		if ( false !== $this->original_memory_limit ) {
			ini_set( 'memory_limit', $this->original_memory_limit );
		}
		parent::tearDown();
	}

	/**
	 * Build a context under the given memory_limit and return its resolved byte limit.
	 *
	 * @param string $memory_limit php.ini shorthand value.
	 * @return int
	 */
	private function resolve_memory_limit_bytes( string $memory_limit ): int {
		$this->assertNotFalse( ini_set( 'memory_limit', $memory_limit ), "ini_set( memory_limit, {$memory_limit} ) failed." );

		$record  = new AIPS_Job_Record( array( 'job_id' => 'test-id', 'job_type' => 'test-type' ) );
		$context = new AIPS_Job_Context( $record, null, 300 );

		$property = new ReflectionProperty( AIPS_Job_Context::class, 'memory_limit_bytes' );
		$property->setAccessible( true );

		return $property->getValue( $context );
	}

	/**
	 * @dataProvider memory_limit_provider
	 *
	 * @param string $memory_limit php.ini shorthand value.
	 * @param int    $expected     Expected byte limit.
	 */
	public function test_memory_limit_is_converted_to_bytes( string $memory_limit, int $expected ) {
		$this->assertSame( $expected, $this->resolve_memory_limit_bytes( $memory_limit ) );
	}

	public function memory_limit_provider(): array {
		return array(
			'unlimited maps to 0' => array( '-1', 0 ),
			'gigabytes'           => array( '2G', 2147483648 ),
			'megabytes'           => array( '3072M', 3221225472 ),
			'kilobytes'           => array( '4194304K', 4294967296 ),
		);
	}

	public function test_unlimited_memory_disables_memory_guard() {
		$this->assertSame( 0, $this->resolve_memory_limit_bytes( '-1' ) );

		$record  = new AIPS_Job_Record( array( 'job_id' => 'test-id', 'job_type' => 'test-type' ) );
		$context = new AIPS_Job_Context( $record, null, 300 );

		$this->assertFalse( $context->should_yield( 1 ) );
	}
}
