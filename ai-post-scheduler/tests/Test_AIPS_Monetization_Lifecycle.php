<?php
/**
 * Monetization lifecycle wiring (issue #2480): Product JSON-LD output, deal
 * expiration cron, fallback validation, expired-deal injection exclusion and
 * offer-to-offer replacement.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Monetization_Lifecycle extends WP_UnitTestCase {

	/** Fixed "now" for expiration tests (2027-01-15 08:00:00 UTC). */
	const NOW = 1800000000;

	/** @var AIPS_Affiliate_Links_Repository */
	private $repo;

	/** @var object Logger stub that records entries instead of writing files. */
	private $logger;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();

		// Admins keep unfiltered_html, so kses does not rewrite test content.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->repo   = new AIPS_Affiliate_Links_Repository();
		$this->logger = new class() {
			public $entries = array();
			public function log( $message, $level = 'info', $context = array() ) {
				$this->entries[] = array( $level, $message );
			}
		};

		delete_option( AIPS_Deal_Expiration_Service::OPTION_UNPUBLISH );
		AIPS_Config::get_instance()->flush_option_cache();

		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}aips_jobs WHERE job_type = %s", AIPS_Job_Registry::TYPE_OFFER_EXPIRATION ) );
	}

	public function tearDown(): void {
		remove_all_filters( 'aips_output_product_jsonld' );
		remove_all_filters( 'aips_offer_expiration_batch_size' );
		delete_option( AIPS_Deal_Expiration_Service::OPTION_UNPUBLISH );
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function service() {
		return new AIPS_Deal_Expiration_Service( $this->repo, $this->logger );
	}

	private function make_offer( $url, $enabled = true, $cloak_slug = '' ) {
		return (int) $this->repo->insert( array(
			'tag'           => 'tag-' . wp_generate_password( 6, false ),
			'label'         => 'Offer',
			'affiliate_url' => $url,
			'enabled'       => $enabled,
			'cloak_slug'    => $cloak_slug,
		) );
	}

	private function make_deal( $expires_at, $content = '<p>Deal</p>', array $injected = array(), $fallback_id = 0, $status = 'publish' ) {
		$post_id = self::factory()->post->create( array(
			'post_status'  => $status,
			'post_content' => wp_slash( $content ),
		) );
		update_post_meta( $post_id, 'offer_expires_at', $expires_at );
		if ( ! empty( $injected ) ) {
			update_post_meta( $post_id, '_aips_affiliate_injected', $injected );
		}
		if ( $fallback_id ) {
			update_post_meta( $post_id, 'fallback_offer_id', $fallback_id );
		}
		return $post_id;
	}

	private function make_product_post( array $meta, array $post = array() ) {
		$post_id = self::factory()->post->create( array_merge( array(
			'post_status'  => 'publish',
			'post_title'   => 'Trail Shoe',
			'post_excerpt' => 'A light trail shoe.',
		), $post ) );
		foreach ( $meta as $key => $value ) {
			update_post_meta( $post_id, $key, $value );
		}
		return $post_id;
	}

	private function decode_script( $markup ) {
		$this->assertStringStartsWith( '<script type="application/ld+json">', $markup );
		$this->assertStringEndsWith( '</script>', $markup );
		$json = substr( $markup, strlen( '<script type="application/ld+json">' ), -strlen( '</script>' ) );
		$data = json_decode( $json, true );
		$this->assertIsArray( $data );
		return $data;
	}

	// -------------------------------------------------------------------------
	// JSON-LD
	// -------------------------------------------------------------------------

	public function test_jsonld_omits_offer_without_currency_and_emits_nothing_without_offer_or_rating() {
		$service = new AIPS_Schema_Jsonld_Service();
		$post_id = $this->make_product_post( array( 'price' => '19.99' ) );

		// No currency: no Offer (Google requires priceCurrency) and nothing else genuine to describe.
		$this->assertNull( $service->build_schema_for_post( $post_id ) );
		$this->assertSame( '', $service->render_script_tag( $post_id ) );
	}

	public function test_jsonld_does_not_invent_currency_availability_or_rating() {
		$service = new AIPS_Schema_Jsonld_Service();
		$post_id = $this->make_product_post( array(
			'price'    => '19.99',
			'currency' => 'eur',
			'rating'   => '4.5', // No rating_count: must not fabricate a count.
		) );

		$schema = $service->build_schema_for_post( $post_id );

		$this->assertSame( 'Product', $schema['@type'] );
		$this->assertSame( 'EUR', $schema['offers']['priceCurrency'] );
		$this->assertSame( '19.99', $schema['offers']['price'] );
		$this->assertArrayNotHasKey( 'availability', $schema['offers'] );
		$this->assertArrayNotHasKey( 'priceValidUntil', $schema['offers'] );
		$this->assertArrayNotHasKey( 'aggregateRating', $schema );
		$this->assertArrayNotHasKey( 'sku', $schema );
		$this->assertArrayNotHasKey( 'brand', $schema );
		$this->assertArrayNotHasKey( 'image', $schema );
		$this->assertSame( 'A light trail shoe.', $schema['description'] );
		$this->assertStringNotContainsString( 'USD', wp_json_encode( $schema ) );
		$this->assertStringNotContainsString( 'InStock', wp_json_encode( $schema ) );
	}

	public function test_jsonld_maps_present_fields_and_price_valid_until() {
		$service = new AIPS_Schema_Jsonld_Service();
		$post_id = $this->make_product_post( array(
			'price'            => '49',
			'currency'         => 'USD',
			'availability'     => 'in_stock',
			'sku'              => 'TS-1',
			'brand'            => 'Acme',
			'affiliate_url'    => 'https://shop.example.com/ts1?aff=9',
			'rating'           => '4.2',
			'rating_count'     => '12',
			'offer_expires_at' => '2099-12-31',
		) );

		$schema = $service->build_schema_for_post( $post_id );

		$this->assertSame( 'https://schema.org/InStock', $schema['offers']['availability'] );
		$this->assertSame( '2099-12-31', $schema['offers']['priceValidUntil'] );
		$this->assertSame( 'https://shop.example.com/ts1?aff=9', $schema['offers']['url'] );
		$this->assertSame( 'TS-1', $schema['sku'] );
		$this->assertSame( array( '@type' => 'Brand', 'name' => 'Acme' ), $schema['brand'] );
		$this->assertSame( 12, $schema['aggregateRating']['ratingCount'] );
		$this->assertEquals( 4.2, $schema['aggregateRating']['ratingValue'] );
		$this->assertArrayNotHasKey( 'bestRating', $schema['aggregateRating'] );
	}

	public function test_jsonld_unknown_availability_is_omitted() {
		$service = new AIPS_Schema_Jsonld_Service();
		$post_id = $this->make_product_post( array( 'price' => '5', 'currency' => 'GBP', 'availability' => 'maybe' ) );

		$this->assertArrayNotHasKey( 'availability', $service->build_schema_for_post( $post_id )['offers'] );
	}

	public function test_jsonld_expired_deal_omits_offer() {
		$service = new AIPS_Schema_Jsonld_Service();
		$expired = $this->make_product_post( array( 'price' => '5', 'currency' => 'USD', 'offer_expires_at' => '2001-01-01' ) );
		$rated   = $this->make_product_post( array( 'price' => '5', 'currency' => 'USD', 'offer_expires_at' => '2001-01-01', 'rating' => '4', 'rating_count' => '3' ) );

		$this->assertNull( $service->build_schema_for_post( $expired ) );
		$schema = $service->build_schema_for_post( $rated );
		$this->assertArrayNotHasKey( 'offers', $schema );
		$this->assertArrayHasKey( 'aggregateRating', $schema );
	}

	public function test_jsonld_script_close_in_values_is_safely_encoded() {
		$service = new AIPS_Schema_Jsonld_Service();
		$payload = '</script><script>alert(1)</script>';
		$post_id = $this->make_product_post(
			array( 'price' => '1', 'currency' => 'USD', 'sku' => $payload, 'brand' => 'A & B' ),
			array( 'post_title' => 'Deal ' . $payload )
		);

		$markup = $service->render_script_tag( $post_id );

		// Only the element's own closing tag may appear.
		$this->assertSame( 1, substr_count( strtolower( $markup ), '</script' ) );
		$this->assertStringContainsString( '\u003C', $markup );
		$this->assertStringContainsString( '\u0026', $markup );

		$data = $this->decode_script( $markup );
		$this->assertSame( $payload, $data['sku'] );
		$this->assertSame( 'A & B', $data['brand']['name'] );
	}

	public function test_jsonld_printed_in_head_for_singular_post_and_suppressible_by_filter() {
		$service = new AIPS_Schema_Jsonld_Service();
		$post_id = $this->make_product_post( array( 'price' => '10', 'currency' => 'USD' ) );

		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( $service->should_output_for_post( $post_id ) );

		ob_start();
		$service->print_head_markup();
		$output = ob_get_clean();
		$this->assertStringContainsString( 'application/ld+json', $output );
		$this->assertSame( 1, substr_count( $output, 'application/ld+json' ) );

		add_filter( 'aips_output_product_jsonld', '__return_false' );
		$this->assertFalse( $service->should_output_for_post( $post_id ) );

		ob_start();
		$service->print_head_markup();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_jsonld_not_printed_on_non_singular_views() {
		$service = new AIPS_Schema_Jsonld_Service();
		$this->make_product_post( array( 'price' => '10', 'currency' => 'USD' ) );

		$this->go_to( home_url( '/' ) );

		ob_start();
		$service->print_head_markup();
		$this->assertSame( '', ob_get_clean() );
	}

	// -------------------------------------------------------------------------
	// Expiry parsing and boundaries
	// -------------------------------------------------------------------------

	public function test_parse_expiry_formats_and_timezones() {
		update_option( 'timezone_string', 'America/New_York' );

		$this->assertSame( 1700000000, AIPS_Deal_Expiration_Service::parse_expiry( '1700000000' ) );
		$this->assertSame( 1700000000, AIPS_Deal_Expiration_Service::parse_expiry( 1700000000 ) );
		// Date only: valid through the end of that day, site time (EST = UTC-5).
		$this->assertSame( gmmktime( 4, 59, 59, 1, 1, 2027 ), AIPS_Deal_Expiration_Service::parse_expiry( '2026-12-31' ) );
		// Naive date-time: site time.
		$this->assertSame( gmmktime( 15, 0, 0, 12, 31, 2026 ), AIPS_Deal_Expiration_Service::parse_expiry( '2026-12-31 10:00' ) );
		// Explicit offset wins over the site timezone.
		$this->assertSame( gmmktime( 10, 0, 0, 12, 31, 2026 ), AIPS_Deal_Expiration_Service::parse_expiry( '2026-12-31T10:00:00Z' ) );
		$this->assertSame( gmmktime( 8, 0, 0, 12, 31, 2026 ), AIPS_Deal_Expiration_Service::parse_expiry( '2026-12-31T10:00:00+02:00' ) );

		foreach ( array( '', '0', 'next week', '12/31/2026', '2026-02-30', '2026-02-30 10:00', 'soon' ) as $invalid ) {
			$this->assertNull( AIPS_Deal_Expiration_Service::parse_expiry( $invalid ), "'{$invalid}' must be invalid" );
		}
	}

	public function test_expiry_boundaries_exactly_now_past_and_future() {
		$service = $this->service();

		$exact  = $this->make_deal( (string) self::NOW );
		$past   = $this->make_deal( (string) ( self::NOW - 1 ) );
		$future = $this->make_deal( (string) ( self::NOW + 1 ) );

		$this->assertSame( 'expired', $service->process_post_expiration( $exact, self::NOW ) );
		$this->assertSame( 'expired', $service->process_post_expiration( $past, self::NOW ) );
		$this->assertSame( 'none', $service->process_post_expiration( $future, self::NOW ) );
		$this->assertTrue( AIPS_Deal_Expiration_Service::is_expired( $exact, self::NOW ) );
		$this->assertFalse( AIPS_Deal_Expiration_Service::is_expired( $future, self::NOW ) );
	}

	public function test_string_date_expiry() {
		$service = $this->service();
		$deal    = $this->make_deal( '2027-01-15T08:00:00Z' );

		$this->assertSame( 'none', $service->process_post_expiration( $deal, self::NOW - 1 ) );
		$this->assertSame( 'expired', $service->process_post_expiration( $deal, self::NOW ) );
	}

	public function test_invalid_date_never_expires() {
		$deal = $this->make_deal( 'whenever' );

		$this->assertSame( 'none', $this->service()->process_post_expiration( $deal, self::NOW ) );
		$this->assertSame( 'publish', get_post_status( $deal ) );
	}

	// -------------------------------------------------------------------------
	// No-fallback policy
	// -------------------------------------------------------------------------

	public function test_default_policy_marks_expired_and_does_not_unpublish() {
		$content = '<p>Grab it at <a href="https://shop.example.com/x">Shop</a></p>';
		$deal    = $this->make_deal( (string) ( self::NOW - 60 ), $content );

		$this->assertSame( 'expired', $this->service()->process_post_expiration( $deal, self::NOW ) );

		$post = get_post( $deal );
		$this->assertSame( 'publish', $post->post_status );
		$this->assertSame( $content, $post->post_content );
		$this->assertSame( (string) self::NOW, get_post_meta( $deal, AIPS_Deal_Expiration_Service::META_EXPIRED_AT, true ) );
		$this->assertSame( 'expired', get_post_meta( $deal, AIPS_Deal_Expiration_Service::META_EXPIRY_ACTION, true ) );
		// The original expiry is preserved, never deleted.
		$this->assertSame( (string) ( self::NOW - 60 ), get_post_meta( $deal, 'offer_expires_at', true ) );
	}

	public function test_unpublish_setting_moves_expired_deal_to_draft() {
		update_option( AIPS_Deal_Expiration_Service::OPTION_UNPUBLISH, 1 );
		AIPS_Config::get_instance()->flush_option_cache();

		$deal = $this->make_deal( (string) ( self::NOW - 60 ) );

		$this->assertSame( 'archived', $this->service()->process_post_expiration( $deal, self::NOW ) );
		$this->assertSame( 'draft', get_post_status( $deal ) );
		$this->assertSame( 'archived', get_post_meta( $deal, AIPS_Deal_Expiration_Service::META_EXPIRY_ACTION, true ) );
	}

	public function test_unpublish_setting_defaults_to_off() {
		$defaults = AIPS_Config::get_instance()->get_default_options();
		$this->assertArrayHasKey( AIPS_Deal_Expiration_Service::OPTION_UNPUBLISH, $defaults );
		$this->assertEmpty( $defaults[ AIPS_Deal_Expiration_Service::OPTION_UNPUBLISH ] );
	}

	// -------------------------------------------------------------------------
	// Fallback
	// -------------------------------------------------------------------------

	public function test_valid_fallback_rewrites_only_retired_links_and_preserves_blocks() {
		$old_id = $this->make_offer( 'https://old.example.com/deal?aff=1' );
		$new_id = $this->make_offer( 'https://new.example.com/deal?aff=2', true, 'new-deal' );
		$new    = home_url( '/go/new-deal' );

		$content = '<!-- wp:paragraph {"note":"a\u0026b"} -->' . "\n"
			. '<p><a href="https://old.example.com/deal?aff=1" rel="nofollow sponsored noopener" target="_blank">Old deal</a></p>' . "\n"
			. '<!-- /wp:paragraph -->' . "\n"
			. '<p><a href="https://old.example.com/deal?aff=1&amp;utm=x">Tracked variant</a> '
			. '<a href="https://other.example.com/">Other</a></p>';

		$deal = $this->make_deal( (string) ( self::NOW - 1 ), $content, array( $old_id ), $new_id );

		$this->assertSame( 'swapped', $this->service()->process_post_expiration( $deal, self::NOW ) );

		$updated = get_post( $deal )->post_content;
		$this->assertStringContainsString( 'href="' . esc_url( $new ) . '"', $updated );
		$this->assertStringContainsString( 'rel="nofollow sponsored noopener" target="_blank"', $updated );
		$this->assertStringNotContainsString( 'href="https://old.example.com/deal?aff=1"', $updated );
		// Links that are not exactly the retired URL are untouched.
		$this->assertStringContainsString( 'https://old.example.com/deal?aff=1&amp;utm=x', $updated );
		$this->assertStringContainsString( 'https://other.example.com/', $updated );
		// Backslashes in block attributes survive wp_update_post().
		$this->assertStringContainsString( '{"note":"a\u0026b"}', $updated );

		$this->assertSame( array( $new_id ), get_post_meta( $deal, '_aips_affiliate_injected', true ) );
		$this->assertSame( (string) $new_id, get_post_meta( $deal, AIPS_Deal_Expiration_Service::META_FALLBACK_APPLIED, true ) );
		$this->assertSame( 'publish', get_post_status( $deal ) );
	}

	public function test_fallback_validation_rejects_self_missing_and_disabled() {
		$service  = $this->service();
		$active   = $this->make_offer( 'https://a.example.com/' );
		$disabled = $this->make_offer( 'https://b.example.com/', false );

		$self = $service->validate_fallback( $active, array( $active ) );
		$this->assertWPError( $self );
		$this->assertSame( 'aips_fallback_self', $self->get_error_code() );

		$missing = $service->validate_fallback( 999999, array() );
		$this->assertWPError( $missing );
		$this->assertSame( 'aips_fallback_missing', $missing->get_error_code() );

		$inactive = $service->validate_fallback( $disabled, array() );
		$this->assertWPError( $inactive );
		$this->assertSame( 'aips_fallback_inactive', $inactive->get_error_code() );

		$this->assertTrue( $service->validate_fallback( $active, array( $disabled ) ) );
	}

	public function test_invalid_fallback_falls_back_to_default_policy() {
		$old_id  = $this->make_offer( 'https://old.example.com/' );
		$content = '<p><a href="https://old.example.com/">Old</a></p>';

		// Self-replacement: the fallback is the offer being retired.
		$self_deal = $this->make_deal( (string) ( self::NOW - 1 ), $content, array( $old_id ), $old_id );
		// Missing fallback offer.
		$missing_deal = $this->make_deal( (string) ( self::NOW - 1 ), $content, array( $old_id ), 999999 );

		foreach ( array( $self_deal, $missing_deal ) as $deal ) {
			$this->assertSame( 'expired', $this->service()->process_post_expiration( $deal, self::NOW ) );
			$this->assertSame( $content, get_post( $deal )->post_content );
			$this->assertSame( array( $old_id ), get_post_meta( $deal, '_aips_affiliate_injected', true ) );
			$this->assertSame( 'publish', get_post_status( $deal ) );
		}
	}

	public function test_swapped_deal_is_never_reprocessed_so_no_replacement_chain_forms() {
		$old_id = $this->make_offer( 'https://old.example.com/' );
		$new_id = $this->make_offer( 'https://new.example.com/' );
		$deal   = $this->make_deal( (string) ( self::NOW - 1 ), '<p><a href="https://old.example.com/">x</a></p>', array( $old_id ), $new_id );

		$service = $this->service();
		$this->assertSame( 'swapped', $service->process_post_expiration( $deal, self::NOW ) );
		$after_first = get_post( $deal )->post_content;

		// Even if someone points the fallback back at the original offer, the
		// processed marker stops a second (cyclic) swap.
		update_post_meta( $deal, 'fallback_offer_id', $old_id );
		$this->assertSame( 'none', $service->process_post_expiration( $deal, self::NOW + HOUR_IN_SECONDS ) );
		$this->assertSame( $after_first, get_post( $deal )->post_content );
		$this->assertSame( array( $new_id ), get_post_meta( $deal, '_aips_affiliate_injected', true ) );
	}

	// -------------------------------------------------------------------------
	// Cron run
	// -------------------------------------------------------------------------

	/**
	 * Start an offer_expiration job through the hourly entry point and drive
	 * it through AIPS_Job_Manager until it stops.
	 *
	 * @param int $now Run time (UTC).
	 * @return array The run summary plus `status` and `job_id`, or the
	 *               run_scheduled() result when no job was started.
	 */
	private function run_expiry( $now ) {
		$started = $this->service()->run_scheduled( $now );
		if ( 'dispatched' !== $started['status'] ) {
			return $started;
		}

		$manager = AIPS_Container::get_instance()->get_job_manager();
		$jobs    = AIPS_Container::get_instance()->get_job_repository();
		for ( $i = 0; $i < 50; $i++ ) {
			$record = $jobs->find( $started['job_id'] );
			if ( ! $record || ! in_array( $record->get_status(), array( AIPS_Job_Record::STATUS_PENDING, AIPS_Job_Record::STATUS_RUNNING ), true ) ) {
				break;
			}
			$manager->handle_tick( $started['job_id'] );
		}

		$record = $jobs->find( $started['job_id'] );
		return array_merge(
			$record->get_result(),
			array(
				'status' => $record->get_status(),
				'job_id' => $started['job_id'],
			)
		);
	}

	public function test_run_scheduled_processes_due_deals_and_is_idempotent() {
		$a      = $this->make_deal( (string) ( self::NOW - 10 ) );
		$b      = $this->make_deal( '2020-01-01 00:00:00' );
		$future = $this->make_deal( '2099-01-01 00:00:00' );
		$draft  = $this->make_deal( (string) ( self::NOW - 10 ), '<p>x</p>', array(), 0, 'draft' );

		$this->assertSame( 2, $this->service()->count_remaining( self::NOW ) );

		$first = $this->run_expiry( self::NOW );
		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $first['status'] );
		$this->assertSame( 2, $first['expired'] );
		$this->assertSame( 1, $first['not_due'] );
		$this->assertSame( 'expired', get_post_meta( $a, AIPS_Deal_Expiration_Service::META_EXPIRY_ACTION, true ) );
		$this->assertSame( 'expired', get_post_meta( $b, AIPS_Deal_Expiration_Service::META_EXPIRY_ACTION, true ) );
		$this->assertSame( '', get_post_meta( $future, AIPS_Deal_Expiration_Service::META_EXPIRED_AT, true ) );
		// Only published deals are processed.
		$this->assertSame( '', get_post_meta( $draft, AIPS_Deal_Expiration_Service::META_EXPIRED_AT, true ) );

		// Nothing is due an hour later, so no job is started.
		$second = $this->run_expiry( self::NOW + 60 );
		$this->assertSame( 'nothing_to_do', $second['status'] );
		$this->assertSame( (string) self::NOW, get_post_meta( $a, AIPS_Deal_Expiration_Service::META_EXPIRED_AT, true ) );
	}

	public function test_run_scheduled_is_bounded_and_resumes() {
		add_filter( 'aips_offer_expiration_batch_size', static function () {
			return 2;
		} );

		$deals = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$deals[] = $this->make_deal( (string) ( self::NOW - 10 ) );
		}

		$started = $this->service()->run_scheduled( self::NOW );
		$this->assertSame( 'dispatched', $started['status'] );
		$this->assertSame( 3, $started['total'] );

		$manager = AIPS_Container::get_instance()->get_job_manager();
		$jobs    = AIPS_Container::get_instance()->get_job_repository();

		$manager->handle_tick( $started['job_id'] );
		$record = $jobs->find( $started['job_id'] );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $record->get_status() );
		$this->assertSame( 2, $record->get_processed() );
		$this->assertSame( 2, $record->get_payload()['summary']['expired'] );

		$manager->handle_tick( $started['job_id'] );
		$record = $jobs->find( $started['job_id'] );
		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $record->get_status() );
		$this->assertSame( 3, $record->get_processed() );
		$this->assertSame( 3, $record->get_result()['expired'] );

		foreach ( $deals as $deal ) {
			$this->assertTrue( AIPS_Deal_Expiration_Service::is_expired( $deal, self::NOW ) );
		}
	}

	public function test_open_job_prevents_a_second_run() {
		$deal = $this->make_deal( (string) ( self::NOW - 10 ) );

		$started = $this->service()->run_scheduled( self::NOW );
		$this->assertSame( 'dispatched', $started['status'] );

		$again = $this->service()->run_scheduled( self::NOW );
		$this->assertSame( 'already_open', $again['status'] );
		$this->assertSame( '', $again['job_id'] );
		$this->assertCount( 1, AIPS_Container::get_instance()->get_job_repository()->get_open_jobs( AIPS_Job_Registry::TYPE_OFFER_EXPIRATION ) );
		$this->assertSame( '', get_post_meta( $deal, AIPS_Deal_Expiration_Service::META_EXPIRED_AT, true ) );

		AIPS_Container::get_instance()->get_job_manager()->handle_tick( $started['job_id'] );
		$this->assertSame( (string) self::NOW, get_post_meta( $deal, AIPS_Deal_Expiration_Service::META_EXPIRED_AT, true ) );
	}

	public function test_offer_expiration_job_type_is_registered() {
		$type = ( new AIPS_Job_Registry() )->get( AIPS_Job_Registry::TYPE_OFFER_EXPIRATION );

		$this->assertNotNull( $type );
		$this->assertSame( 'AIPS_Deal_Expiration_Service', $type->get_handler() );
		$this->assertSame( AIPS_Job_Registry::DEFAULT_TICK_HOOK, $type->get_hook() );
		$this->assertSame( AIPS_Deal_Expiration_Service::KEY, AIPS_Job_Registry::TYPE_OFFER_EXPIRATION );
	}

	public function test_cron_hook_is_registered_hourly_with_dispatch_handler() {
		$registry = new AIPS_Cron_Registry();
		$events   = $registry->get_recurring_events();

		$this->assertArrayHasKey( AIPS_Deal_Expiration_Service::CRON_HOOK, $events );
		$this->assertSame( 'hourly', $events[ AIPS_Deal_Expiration_Service::CRON_HOOK ]['recurrence'] );
		$this->assertContains( AIPS_Deal_Expiration_Service::CRON_HOOK, $registry->get_all_hooks() );
		$this->assertArrayHasKey( AIPS_Deal_Expiration_Service::CRON_HOOK, $registry->get_dispatch_handlers( 'cron' ) );
	}

	// -------------------------------------------------------------------------
	// Injection exclusion
	// -------------------------------------------------------------------------

	public function test_expired_deal_posts_receive_no_new_injection() {
		$this->repo->insert( array(
			'tag'           => 'trail-gear',
			'label'         => 'Gear',
			'affiliate_url' => 'https://gear.example.com/?aff=1',
			'cta_html'      => '<p class="aips-cta"><a href="{{affiliate_url}}">Buy</a></p>',
			'cta_position'  => 'append',
			'enabled'       => 1,
		) );

		$live    = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => '<p>Live</p>', 'tags_input' => array( 'trail-gear' ) ) );
		$expired = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => '<p>Expired</p>', 'tags_input' => array( 'trail-gear' ) ) );
		update_post_meta( $expired, 'offer_expires_at', '2001-01-01' );

		$service = new AIPS_Affiliate_Links_Service( $this->repo, $this->logger );
		$service->inject_for_post( $live );
		$service->inject_for_post( $expired );

		$this->assertStringContainsString( 'aips-cta', get_post( $live )->post_content );
		$this->assertSame( '<p>Expired</p>', get_post( $expired )->post_content );
		$this->assertSame( '', get_post_meta( $expired, '_aips_affiliate_injected', true ) );
	}

	// -------------------------------------------------------------------------
	// Offer-to-offer replacement
	// -------------------------------------------------------------------------

	public function test_url_replacement_is_exact_and_keeps_attributes() {
		$replacer = new AIPS_Affiliate_Url_Replace_Process();
		$content  = '<a class="btn" href="https://a.example.com/p?x=1" rel="sponsored">A</a>'
			. '<a href="https://a.example.com/p?x=1&amp;y=2">A2</a>'
			. ' See https://a.example.com/p?x=1 today.';

		$out = $replacer->replace_url_in_content( $content, 'https://a.example.com/p?x=1', 'https://b.example.com/q' );

		$this->assertStringContainsString( '<a class="btn" rel="sponsored" href="https://b.example.com/q">A</a>', $out );
		$this->assertStringContainsString( 'https://a.example.com/p?x=1&amp;y=2', $out );
		$this->assertStringContainsString( 'See https://b.example.com/q today.', $out );
		$this->assertSame( $content, $replacer->replace_url_in_content( $content, 'https://a.example.com/p?x=1', 'https://a.example.com/p?x=1' ) );
	}

	public function test_replace_offer_previews_rewrites_meta_and_dispatches_content_job() {
		$source_id = $this->make_offer( 'https://old-offer.example.com/deal' );
		$target_id = $this->make_offer( 'https://new-offer.example.com/deal' );
		$post_id   = self::factory()->post->create( array(
			'post_status'  => 'publish',
			'post_content' => '<p><a href="https://old-offer.example.com/deal">Deal</a> <a href="https://unrelated.example.com/">U</a></p>',
		) );
		update_post_meta( $post_id, '_aips_affiliate_injected', array( $source_id ) );

		$service = new AIPS_Affiliate_Links_Service( $this->repo, $this->logger );

		$preview = $service->replace_offer( $source_id, $target_id, true, true );
		$this->assertTrue( $preview['dry_run'] );
		$this->assertSame( 1, $preview['meta_posts'] );
		$this->assertSame( 1, $preview['content_matches']['https://old-offer.example.com/deal'] );
		$this->assertSame( array( $source_id ), get_post_meta( $post_id, '_aips_affiliate_injected', true ) );

		$result = $service->replace_offer( $source_id, $target_id, true, false );
		$this->assertSame( 1, $result['updated'] );
		$this->assertSame( array( $target_id ), get_post_meta( $post_id, '_aips_affiliate_injected', true ) );
		$this->assertArrayHasKey( 'https://old-offer.example.com/deal', $result['jobs'] );

		$job_id = $result['jobs']['https://old-offer.example.com/deal'];
		$record = AIPS_Container::get_instance()->get_job_repository()->find( $job_id );
		$this->assertInstanceOf( AIPS_Job_Record::class, $record );

		( new AIPS_Affiliate_Url_Replace_Process() )->handle_job_slice( new AIPS_Job_Context( $record ) );
		$content = get_post( $post_id )->post_content;
		$this->assertStringContainsString( 'https://new-offer.example.com/deal', $content );
		$this->assertStringNotContainsString( 'https://old-offer.example.com/deal', $content );
		$this->assertStringContainsString( 'https://unrelated.example.com/', $content );

		AIPS_Container::get_instance()->get_job_manager()->cancel( $job_id );
	}

	public function test_replace_offer_rejects_disabled_target_and_self() {
		$service   = new AIPS_Affiliate_Links_Service( $this->repo, $this->logger );
		$source_id = $this->make_offer( 'https://s.example.com/' );
		$disabled  = $this->make_offer( 'https://t.example.com/', false );

		$this->assertSame( 'aips_target_inactive', $service->replace_offer( $source_id, $disabled )->get_error_code() );
		$this->assertSame( 'aips_invalid_offers', $service->replace_offer( $source_id, $source_id )->get_error_code() );
		$this->assertSame( 'aips_target_missing', $service->replace_offer( $source_id, 999999 )->get_error_code() );
	}
}
