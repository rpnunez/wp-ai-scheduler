<?php
/**
 * Tests for AIPS_Cron_Registry — the declarative single source of truth for
 * plugin cron hooks (issue #2369).
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Cron_Registry extends WP_UnitTestCase {

	/** @var AIPS_Cron_Registry */
	private $registry;

	public function setUp(): void {
		parent::setUp();
		$this->registry = new AIPS_Cron_Registry();
	}

	public function tearDown(): void {
		wp_unschedule_hook( 'aips_process_catchup' );
		delete_option( 'aips_auto_prune_enabled' );
		delete_option( 'aips_notif_digest_enabled' );
		delete_option( 'aips_db_prune_interval' );
		delete_option( 'aips_catchup_mode' );
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	// -------------------------------------------------------------------------
	// Recurring events
	// -------------------------------------------------------------------------

	public function test_recurring_events_include_every_unconditional_hook() {
		$hooks = array_keys( $this->registry->get_recurring_events() );

		foreach ( array(
			'aips_generate_scheduled_posts',
			'aips_generate_author_topics',
			'aips_generate_author_posts',
			'aips_scheduled_research',
			'aips_notification_rollups',
			'aips_cleanup_export_files',
			'aips_cleanup_bulk_batch_jobs',
			'aips_database_prune_cleanup',
			'aips_notif_digest_cron',
		) as $expected ) {
			$this->assertContains( $expected, $hooks, "Recurring registry must declare {$expected}" );
		}
	}

	public function test_recurring_hooks_are_always_listed_regardless_of_flags() {
		// Full list must include the conditional hooks even when disabled, so
		// deactivation/diagnostics never miss them.
		update_option( 'aips_auto_prune_enabled', 0 );
		update_option( 'aips_notif_digest_enabled', 0 );

		$hooks = $this->registry->get_recurring_hooks();

		$this->assertContains( 'aips_database_prune_cleanup', $hooks );
		$this->assertContains( 'aips_notif_digest_cron', $hooks );
	}

	public function test_active_recurring_events_exclude_disabled_conditional_hooks() {
		update_option( 'aips_auto_prune_enabled', 0 );
		update_option( 'aips_notif_digest_enabled', 0 );

		$active = $this->registry->get_active_recurring_events();

		$this->assertArrayNotHasKey( 'aips_database_prune_cleanup', $active );
		$this->assertArrayNotHasKey( 'aips_notif_digest_cron', $active );
		// Unconditional hooks remain present.
		$this->assertArrayHasKey( 'aips_generate_scheduled_posts', $active );
		$this->assertSame( 'hourly', $active['aips_generate_scheduled_posts']['schedule'] );
	}

	public function test_active_recurring_events_include_enabled_conditional_hooks() {
		update_option( 'aips_auto_prune_enabled', 1 );
		update_option( 'aips_db_prune_interval', 'weekly' );
		update_option( 'aips_notif_digest_enabled', 1 );

		$active = $this->registry->get_active_recurring_events();

		$this->assertArrayHasKey( 'aips_database_prune_cleanup', $active );
		$this->assertSame( 'weekly', $active['aips_database_prune_cleanup']['schedule'] );
		$this->assertArrayHasKey( 'aips_notif_digest_cron', $active );
		$this->assertSame( 'fifteen_minutes', $active['aips_notif_digest_cron']['schedule'] );
	}

	public function test_prune_recurrence_falls_back_to_daily_for_invalid_interval() {
		update_option( 'aips_auto_prune_enabled', 1 );
		update_option( 'aips_db_prune_interval', 'nonsense-interval' );

		$active = $this->registry->get_active_recurring_events();

		$this->assertSame( 'daily', $active['aips_database_prune_cleanup']['schedule'] );
	}

	// -------------------------------------------------------------------------
	// Single / tick + aggregate views
	// -------------------------------------------------------------------------

	public function test_single_event_hooks_cover_parameterised_slices() {
		$hooks = array_keys( $this->registry->get_single_event_hooks() );

		foreach ( array(
			AIPS_Batch_Queue_Service::HOOK,
			'aips_resume_terminated_batches',
			'aips_process_author_topics_slice',
			'aips_retry_failed_author_slices_topics',
			'aips_process_author_post_slice',
			'aips_retry_failed_author_slices_posts',
			'aips_process_author_embeddings',
			AIPS_Publish_Linking_Service::CRON_HOOK,
			AIPS_Job_Registry::DEFAULT_TICK_HOOK,
			'aips_index_posts_batch',
		) as $expected ) {
			$this->assertContains( $expected, $hooks, "Single-event registry must declare {$expected}" );
		}

		$this->assertNotContains( 'aips_link_index_scan_tick', $hooks );
		$this->assertNotContains( 'aips_autolink_run_tick', $hooks );
		$this->assertNotContains( 'aips_process_pending_indexer_queue', $hooks );
		$this->assertContains( 'aips_bg_process_tick', $this->registry->get_legacy_hooks() );
		$this->assertContains( 'aips_link_index_scan_tick', $this->registry->get_legacy_hooks() );
		$this->assertContains( 'aips_autolink_run_tick', $this->registry->get_legacy_hooks() );
		$this->assertContains( 'aips_process_pending_indexer_queue', $this->registry->get_legacy_hooks() );
	}

	public function test_single_event_hook_docs_name_the_manager_clear_methods() {
		$doc = ( new ReflectionMethod( AIPS_Cron_Registry::class, 'get_single_event_hooks' ) )->getDocComment();
		$this->assertIsString( $doc );
		$this->assertStringContainsString( 'AIPS_Cron_Manager::unschedule_all_for_hook()', $doc );
		$this->assertStringContainsString( 'AIPS_Cron_Manager::clear_hook()', $doc );
	}

	public function test_all_hooks_is_union_of_every_category() {
		update_option( 'aips_auto_prune_enabled', 0 );
		update_option( 'aips_notif_digest_enabled', 0 );

		$all = $this->registry->get_all_hooks();

		// Recurring (even disabled conditional ones).
		$this->assertContains( 'aips_database_prune_cleanup', $all );
		$this->assertContains( 'aips_notif_digest_cron', $all );
		// Optional leaf-scheduled.
		$this->assertContains( AIPS_Duplicate_Group_Service::CRON_HOOK, $all );
		$this->assertContains( AIPS_GSC_Keywords_Service::CRON_HOOK, $all );
		$this->assertContains( AIPS_Sources_Cron::HOOK, $all );
		$this->assertContains( AIPS_Sources_Maintenance::HOOK, $all );
		// Parameterised single/tick.
		$this->assertContains( AIPS_Job_Registry::DEFAULT_TICK_HOOK, $all );
		$this->assertContains( 'aips_process_author_topics_slice', $all );
		// Legacy clear-only.
		$this->assertContains( 'aips_daily_rollup_insights', $all );
		$this->assertContains( 'aips_process_bulk_batch', $all );
		$this->assertContains( 'aips_process_single_due_schedule', $all );
		$this->assertContains( 'aips_link_index_scan_tick', $all );
		$this->assertContains( 'aips_autolink_run_tick', $all );
		$this->assertContains( 'aips_process_pending_indexer_queue', $all );
	}

	public function test_all_hooks_has_no_duplicates() {
		$all = $this->registry->get_all_hooks();
		$this->assertSame( array_values( array_unique( $all ) ), $all );
	}

	// -------------------------------------------------------------------------
	// Dispatch handlers
	// -------------------------------------------------------------------------

	public function test_cron_dispatch_handlers_are_callable_with_declared_arg_counts() {
		$handlers = $this->registry->get_dispatch_handlers( 'cron' );

		$this->assertArrayHasKey( 'aips_generate_scheduled_posts', $handlers );
		foreach ( $handlers as $hook => $handler ) {
			$this->assertIsCallable( $handler['callback'], "Handler for {$hook} must be callable" );
			$this->assertGreaterThanOrEqual( 1, $handler['accepted_args'], "Handler for {$hook} must accept >= 1 arg" );
		}

		// Multi-arg slices must declare their full argument count.
		$this->assertSame( 5, $handlers[ AIPS_Batch_Queue_Service::HOOK ]['accepted_args'] );
		$this->assertSame( 2, $handlers['aips_process_author_topics_slice']['accepted_args'] );
		$this->assertSame( 2, $handlers['aips_retry_failed_author_slices_posts']['accepted_args'] );
		$this->assertArrayNotHasKey( 'aips_link_index_scan_tick', $handlers );
		$this->assertArrayNotHasKey( 'aips_autolink_run_tick', $handlers );
	}

	public function test_common_dispatch_handlers_cover_cross_context_hooks() {
		$handlers = $this->registry->get_dispatch_handlers( 'common' );

		$this->assertArrayNotHasKey( 'aips_process_pending_indexer_queue', $handlers );
		$this->assertArrayHasKey( AIPS_Job_Registry::DEFAULT_TICK_HOOK, $handlers );
	}

	public function test_cron_and_common_dispatch_handlers_do_not_overlap() {
		$cron   = array_keys( $this->registry->get_dispatch_handlers( 'cron' ) );
		$common = array_keys( $this->registry->get_dispatch_handlers( 'common' ) );

		$this->assertEmpty( array_intersect( $cron, $common ), 'A hook must be dispatched in exactly one context' );
	}

	public function test_externally_owned_recurring_hooks_are_not_self_dispatched() {
		// aips_scheduled_research (AIPS_Research_Controller) and
		// aips_notification_rollups (AIPS_Notifications_Event_Handler) register
		// their own callbacks, so the registry must not double-dispatch them.
		$cron = array_keys( $this->registry->get_dispatch_handlers( 'cron' ) );

		$this->assertNotContains( 'aips_scheduled_research', $cron );
		$this->assertNotContains( 'aips_notification_rollups', $cron );
	}

	public function test_unknown_dispatch_context_returns_empty() {
		$this->assertSame( array(), $this->registry->get_dispatch_handlers( 'frontend' ) );
	}

	public function test_action_scheduler_groups_include_schedules_and_all_job_registry_groups() {
		$as_groups  = $this->registry->get_action_scheduler_groups();
		$job_groups = ( new AIPS_Job_Registry() )->get_groups();

		$this->assertContains( AIPS_Cron_Registry::GROUP_SCHEDULES, $as_groups );
		foreach ( $job_groups as $group ) {
			$this->assertContains( $group, $as_groups, "ActionScheduler deactivation groups must include job group {$group}" );
		}
	}

	public function test_circuit_breaker_closed_schedules_recovery_event_even_when_recurring_is_far_away() {
		$handlers = $this->registry->get_dispatch_handlers( 'common' );
		$this->assertArrayHasKey( 'aips_circuit_breaker_closed', $handlers );
		$callback = $handlers['aips_circuit_breaker_closed']['callback'];

		$intervals_filter = function( $schedules ) {
			return AIPS_Scheduler::instance()->add_cron_intervals( $schedules );
		};
		add_filter( 'cron_schedules', $intervals_filter );
		wp_unschedule_hook( 'aips_process_catchup' );

		try {
			// Mode off: does nothing.
			update_option( 'aips_catchup_mode', 'off' );
			AIPS_Config::get_instance()->flush_option_cache();
			call_user_func( $callback );
			$this->assertFalse( wp_next_scheduled( 'aips_process_catchup', array( 'circuit_breaker_closed' ) ) );

			// Mode auto with 15-minute recurring event 600s away (> +90s): schedules +60s single recovery event with distinct args.
			update_option( 'aips_catchup_mode', 'auto' );
			AIPS_Config::get_instance()->flush_option_cache();
			wp_schedule_event( time() + 600, 'fifteen_minutes', 'aips_process_catchup' );

			call_user_func( $callback );
			$recovery_ts = wp_next_scheduled( 'aips_process_catchup', array( 'circuit_breaker_closed' ) );
			$this->assertIsInt( $recovery_ts );
			$this->assertLessThanOrEqual( time() + 65, $recovery_ts );

			// Calling again does not duplicate, and when recurring is already <= +90s away it does not schedule a second recovery event.
			wp_unschedule_hook( 'aips_process_catchup' );
			wp_schedule_event( time() + 30, 'fifteen_minutes', 'aips_process_catchup' );
			call_user_func( $callback );
			$this->assertFalse( wp_next_scheduled( 'aips_process_catchup', array( 'circuit_breaker_closed' ) ) );
		} finally {
			wp_unschedule_hook( 'aips_process_catchup' );
			remove_filter( 'cron_schedules', $intervals_filter );
		}
	}
}
