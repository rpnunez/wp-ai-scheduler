<?php
/**
 * Sources Cron Handler
 *
 * Manages WP-CRON scheduling for the periodic source-fetching loop.
 * Reconciles earliest-due single events and dispatches fetch jobs to
 * AIPS_Sources_Fetcher for each source that is due for a refresh.
 *
 * @package AI_Post_Scheduler
 * @since 2.4.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Sources_Cron
 *
 * Hooks into WordPress cron to periodically fetch content for all
 * sources that have a fetch_interval configured and whose next_fetch_at
 * time has passed.
 */
class AIPS_Sources_Cron {

	/**
	 * WP-CRON action name for the fetch loop.
	 *
	 * @var string
	 */
	const HOOK = 'aips_fetch_sources';

	const CONTINUATION_HOOK = 'aips_fetch_sources_continue';
	const RUN_BUDGET = 20;

	/**
	 * Autoloaded option recording the last reconciled scheduling state for this plugin
	 * version ("<version>:idle" = no eligible sources, "<version>:active" = event expected).
	 * Lets ordinary requests skip the lease and the database reconcile.
	 */
	const STATE_OPTION = 'aips_sources_cron_state';

	/**
	 * Maximum sources processed per cron run to prevent timeouts.
	 *
	 * @var int
	 */
	const MAX_PER_RUN = 10;

	/**
	 * @var self|null Singleton instance.
	 */
	private static $instance = null;

	/**
	 * Get the shared singleton instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * @var AIPS_Sources_Repository
	 */
	private $sources_repo;

	/**
	 * @var AIPS_Sources_Fetcher
	 */
	private $fetcher;

	/**
	 * @var AIPS_Logger
	 */
	private $logger;
	private $lease;

	/**
	 * @var AIPS_Cron_Manager
	 */
	private $cron_manager;

	/**
	 * @param AIPS_Sources_Repository|null $sources_repo Optional (injectable for tests).
	 * @param AIPS_Sources_Fetcher|null    $fetcher      Optional (injectable for tests).
	 * @param AIPS_Logger|null             $logger       Optional (injectable for tests).
	 * @param AIPS_Sources_Fetch_Lease|null $lease       Optional (injectable for tests).
	 * @param AIPS_Cron_Manager|null       $cron_manager Optional (injectable for tests).
	 */
	public function __construct( $sources_repo = null, $fetcher = null, $logger = null, $lease = null, ?AIPS_Cron_Manager $cron_manager = null ) {
		$container          = AIPS_Container::get_instance();
		$this->sources_repo = $sources_repo ?: new AIPS_Sources_Repository();
		$this->fetcher      = $fetcher      ?: new AIPS_Sources_Fetcher();
		$this->logger       = $logger       ?: new AIPS_Logger();

		$this->lease        = $lease ?: new AIPS_Sources_Fetch_Lease();
		$this->cron_manager = $cron_manager ?: ( $container->has( AIPS_Cron_Manager::class ) ? $container->make( AIPS_Cron_Manager::class ) : new AIPS_Cron_Manager() );
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( self::CONTINUATION_HOOK, array( $this, 'run' ) );
		add_action( 'aips_sources_changed', array( $this, 'invalidate_state' ) );

		// Reconcile only when scheduling may be out of date. Taking the shared lease and
		// querying sources on every request wrote to wp_options on every page load.
		if ( $this->needs_reconcile() ) {
			$this->schedule();
		}
	}

	/**
	 * Cheap, query-free check (autoloaded option plus the in-memory cron array).
	 *
	 * @return bool
	 */
	private function needs_reconcile(): bool {
		$state = (string) get_option( self::STATE_OPTION, '' );
		$event = wp_get_scheduled_event( self::HOOK );

		if ( $event && false !== $event->schedule ) {
			return true; // Legacy recurring dispatcher still registered.
		}
		if ( AIPS_VERSION . ':idle' === $state ) {
			return false;
		}
		if ( AIPS_VERSION . ':active' === $state ) {
			return ! $event && ! wp_next_scheduled( self::CONTINUATION_HOOK );
		}
		return true; // Unknown state: first request after install/upgrade or after a source change.
	}

	/**
	 * Forget the recorded state so the next request reconciles.
	 *
	 * @return void
	 */
	public function invalidate_state(): void {
		if ( '' !== (string) get_option( self::STATE_OPTION, '' ) ) {
			delete_option( self::STATE_OPTION );
		}
	}

	private function record_state( bool $has_eligible_sources ): void {
		update_option( self::STATE_OPTION, AIPS_VERSION . ( $has_eligible_sources ? ':active' : ':idle' ), true );
	}

	/**
	 * Reconcile the single WP-CRON event under worker ownership.
	 *
	 * Called when sources change, after each run, and via maybe_reconcile()
	 * on admin page loads.
	 *
	 * @return void
	 */
	public function schedule(): void {
		$owner = $this->lease->acquire();
		if ( false === $owner ) {
			$this->schedule_continuation();
			return;
		}
		try {
			$this->reconcile_owned();
		} finally {
			$this->lease->release( $owner );
		}
	}

	/** Re-read due state while the caller holds the shared worker lease. */
	public function reconcile_owned( $after_run = false ): void {
		try {
			$next = $this->sources_repo->get_next_fetch_at();
		} catch ( RuntimeException $e ) {
			// Unknown is not "no sources": keep the events and forget the state, so
			// the next request tries again instead of leaving fetching switched off.
			$this->invalidate_state();
			$this->logger->log( $e->getMessage() . ' Source scheduling will be retried.', 'warning' );
			return;
		}
		$now = AIPS_DateTime::now()->timestamp();
		$this->record_state( null !== $next );
		if ( null === $next ) {
			$this->cron_manager->clear_hook( self::HOOK );
			$this->cron_manager->clear_hook( self::CONTINUATION_HOOK );
			return;
		}
		if ( $next <= $now && ( $after_run || $this->cron_manager->next_scheduled( self::CONTINUATION_HOOK ) ) ) {
			$this->cron_manager->clear_hook( self::HOOK );
			$this->schedule_continuation();
			return;
		}
		$this->cron_manager->clear_hook( self::CONTINUATION_HOOK );
		$target = max( $now, $next );
		$event = wp_get_scheduled_event( self::HOOK );
		if ( $event && false === $event->schedule && (int) $event->timestamp === $target ) { return; }
		// This also removes the legacy recurring dispatcher on existing sites.
		$this->cron_manager->clear_hook( self::HOOK );
		$this->cron_manager->schedule_single( self::HOOK, $target, array(), false );
	}

	private function schedule_continuation(): void {
		if ( ! $this->cron_manager->next_scheduled( self::CONTINUATION_HOOK ) ) {
			$this->cron_manager->schedule_single( self::CONTINUATION_HOOK, AIPS_DateTime::now()->timestamp() + 60, array(), false );
		}
	}

	/**
	 * Cron callback: fetch content for all sources that are due.
	 *
	 * Processes at most `aips_sources_cron_max_per_run` sources per invocation
	 * (default: MAX_PER_RUN = 10) to avoid HTTP timeouts. Sources are ordered
	 * by next_fetch_at ascending so the most overdue ones are handled first.
	 *
	 * @return void
	 */
	public function run() {
		$owner = $this->lease->acquire();
		if ( false === $owner ) {
			$this->schedule_continuation();
			return;
		}
		try {
			$this->run_owned();
		} finally {
			try { $this->reconcile_owned( true ); }
			finally { $this->lease->release( $owner ); }
		}
	}

	private function run_owned(): void {
		$started = microtime( true );
		/**
		 * Filters the maximum number of sources processed per cron run.
		 *
		 * @since 2.6.0
		 * @param int $max Default maximum. Default AIPS_Sources_Cron::MAX_PER_RUN (10).
		 */
		$max_per_run = max(1, (int) apply_filters('aips_sources_cron_max_per_run', self::MAX_PER_RUN));
		$due_sources = $this->sources_repo->get_due_for_fetch( $max_per_run );

		if ( empty( $due_sources ) ) {
			return;
		}

		$this->logger->log(
			sprintf( 'AIPS_Sources_Cron: processing %d due source(s).', count( $due_sources ) ),
			'info'
		);

		$fetched_ids = array();
		$failed      = array();

		foreach ( $due_sources as $source ) {
			if ( microtime( true ) - $started >= self::RUN_BUDGET ) { break; }
			try {
				$result = $this->fetcher->fetch( $source );
			} catch ( Throwable $error ) {
				$result = new WP_Error( 'fetch_exception', $error->getMessage() );
				$this->sources_repo->update_after_fetch( $source->id, false, $error->getMessage() );
			}

			if ( ! is_wp_error( $result ) ) {
				$fetched_ids[] = (int) $source->id;
			} else {
				$failed[ (int) $source->id ] = $result->get_error_message();

				$this->logger->log(
					sprintf(
						'AIPS_Sources_Cron: fetch failed for source #%d — %s',
						(int) $source->id,
						$result->get_error_message()
					),
					'warning'
				);
			}
		}

		// One History container per cron run (not per source) to keep the log small.
		AIPS_History_Event_Recorder::instance()->record_simple(
			AIPS_History_Event_Type::SOURCE_FETCHED,
			empty( $failed ),
			sprintf(
				/* translators: 1: sources fetched, 2: sources due, 3: sources that failed */
				__( 'Fetched %1$d of %2$d due sources (%3$d failed)', 'ai-post-scheduler' ),
				count( $fetched_ids ),
				count( $fetched_ids ) + count( $failed ),
				count( $failed )
			),
			'source_fetch',
			array( 'event' => __( 'Source fetch', 'ai-post-scheduler' ), 'detail' => __( 'Scheduled run', 'ai-post-scheduler' ) ),
			'scheduled',
			array( 'fetched_source_ids' => $fetched_ids, 'failed' => $failed )
		);
	}
}
