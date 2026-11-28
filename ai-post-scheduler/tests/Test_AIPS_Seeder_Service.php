<?php
/**
 * Tests for AIPS_Seeder_Service.
 *
 * Pins the public seed() contract without making any AI calls.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Seeder_Service extends WP_UnitTestCase {

	/**
	 * Build a seeder whose generator reports the AI Engine as unavailable.
	 *
	 * @return AIPS_Seeder_Service
	 */
	private function make_service_with_unavailable_ai() {
		$ai_service = $this->createMock( AIPS_AI_Service_Interface::class );
		$ai_service->expects( $this->never() )->method( 'generate_json' );

		$generator = $this->getMockBuilder( AIPS_Generator::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'is_available' ) )
			->getMock();
		$generator->method( 'is_available' )->willReturn( false );

		return new AIPS_Seeder_Service( $ai_service, $generator );
	}

	/**
	 * Verify that a count of 0 short-circuits with success and a count of 0.
	 */
	public function test_seed_with_zero_count_returns_success_and_zero() {
		$service = $this->make_service_with_unavailable_ai();

		$result = $service->seed( 'voices', 0 );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 0, $result['count'] );
		$this->assertArrayHasKey( 'message', $result );
	}

	/**
	 * Verify that an unknown type returns a failure with "Invalid type.".
	 */
	public function test_seed_with_unknown_type_returns_invalid_type() {
		$service = $this->make_service_with_unavailable_ai();

		$result = $service->seed( 'not-a-type', 3 );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'Invalid type.', $result['message'] );
		$this->assertArrayNotHasKey( 'count', $result );
	}

	/**
	 * Provide the AI-backed seed types.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function ai_backed_types_provider() {
		return array(
			'voices'    => array( 'voices' ),
			'templates' => array( 'templates' ),
			'planner'   => array( 'planner' ),
		);
	}

	/**
	 * Verify that AI-backed types fail when the AI Engine is unavailable.
	 *
	 * @dataProvider ai_backed_types_provider
	 *
	 * @param string $type Seed type.
	 */
	public function test_seed_ai_backed_type_fails_when_ai_unavailable( $type ) {
		$service = $this->make_service_with_unavailable_ai();

		$result = $service->seed( $type, 2, 'keywords' );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'AI Engine not available.', $result['message'] );
	}
}
