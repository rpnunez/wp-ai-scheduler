<?php
/**
 * Versioned database migrations for the AI Post Scheduler plugin.
 *
 * Two-layer DB contract
 * ─────────────────────
 * Layer 1 — AIPS_DB_Manager  (schema truth via dbDelta)
 *   Handles CREATE TABLE, ADD COLUMN, and column widening.
 *   Called by run_upgrade() after all migrations complete, ensuring new
 *   schema objects are applied on BOTH the activation path and the
 *   plugins_loaded path (WordPress auto-updates skip activation).
 *
 * Layer 2 — AIPS_DB_Migrations  (this class)
 *   Handles structural changes that WordPress's dbDelta() CANNOT perform:
 *     - Column renames and type changes (e.g. DATETIME → BIGINT UNSIGNED)
 *     - DROP INDEX / ADD INDEX / CHANGE INDEX
 *     - Data backfills
 *
 *   Migrations always run BEFORE dbDelta so the schema is in a consistent
 *   state before Layer 1 normalises it. Schema definitions live exclusively
 *   in AIPS_DB_Manager::get_schema(); no CREATE TABLE SQL belongs here.
 *
 * Adding a new migration
 * ──────────────────────
 * 1. Add a private migrate_to_X_Y_Z() method.
 * 2. Add the corresponding version_compare() gate in run_upgrade().
 * 3. Guard every ALTER with SHOW COLUMNS / SHOW INDEX so the method is
 *    always a no-op on fresh installs where dbDelta has already applied
 *    the target schema.
 *
 * @package AI_Post_Scheduler
 * @since   2.3.1
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_DB_Migrations {

	/**
	 * @var AIPS_Logger
	 */
	private $logger;

	public function __construct() {
		$this->logger = new AIPS_Logger();
	}

	/**
	 * Run any pending versioned migrations.
	 *
	 * Called on plugin activation (via AI_Post_Scheduler::check_upgrades()) and
	 * on every page load via the plugins_loaded hook. The version gate ensures
	 * this is a fast no-op for sites that are already up-to-date.
	 *
	 * @return void
	 */
	public static function check_and_run() {
		$current_version = AIPS_Config::get_instance()->get_option( 'aips_db_version' );

		if ( empty( $current_version ) || version_compare( $current_version, AIPS_VERSION, '<' ) || ! self::critical_tables_verified() ) {
			global $wpdb;
			// Admin and cron requests may see the old version at the same time.
			// Use a connection lock so an interrupted migration can retry.
			$key = 'aips-upgrade-' . md5(DB_NAME . ':' . $wpdb->prefix);
			if (!AIPS_Lock::acquire_connection($key, 5, 15 * MINUTE_IN_SECONDS)) {
				(new AIPS_Logger())->log('Database upgrade lock unavailable. Upgrade will retry.', 'warning');
				return;
			}
			try {
				// A request that waited for the lock can still have the old option cached.
				$stored = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'aips_db_version'");
				if ($wpdb->last_error) {
					return;
				}
				if ($stored !== $current_version) {
					wp_cache_delete('aips_db_version', 'options');
					wp_cache_delete('alloptions', 'options');
				}
				if (version_compare((string) $stored, AIPS_VERSION, '<') || !self::critical_tables_exist()) {
					$instance = new self();
					$instance->run_upgrade((string) $stored);
				}
			} finally {
				AIPS_Lock::release_connection($key);
			}
		}
	}

	/**
	 * Option holding "<AIPS_VERSION>|<unix time>" of the last successful critical-table check.
	 */
	const TABLES_VERIFIED_OPTION = 'aips_critical_tables_verified';
	const HAS_CONTEXT_LOCK_OPTION = 'aips_history_has_context_lock';
	const HAS_CONTEXT_ATTEMPTS_OPTION = 'aips_history_has_context_attempts';
	const HAS_CONTEXT_MAX_ATTEMPTS = 3;

	/**
	 * Failed attempts at the batched aips_history index change. Absent once it succeeded.
	 */
	const HISTORY_INDEX_ATTEMPTS_OPTION = 'aips_history_index_attempts';
	const HISTORY_INDEX_MAX_ATTEMPTS    = 3;
	const HISTORY_INDEX_RETRY_HOOK      = 'aips_retry_history_indexes';

	/**
	 * Re-verify critical tables at most once a day per plugin version.
	 *
	 * The raw check costs two SHOW TABLES queries, which used to run on every
	 * request. A positive result is cached in an autoloaded option (no query on
	 * ordinary requests); a missing table still self-heals within a day, and
	 * immediately after any version change.
	 *
	 * @return bool
	 */
	public static function critical_tables_verified(): bool {
		$cached = (string) get_option( self::TABLES_VERIFIED_OPTION, '' );
		if ( '' !== $cached ) {
			$parts = explode( '|', $cached, 2 );
			if ( AIPS_VERSION === $parts[0] && isset( $parts[1] ) && ( time() - (int) $parts[1] ) < DAY_IN_SECONDS ) {
				return true;
			}
		}

		if ( ! self::critical_tables_exist() ) {
			delete_option( self::TABLES_VERIFIED_OPTION );
			return false;
		}

		// Optimisation columns are created by migrations that run once per version. If
		// one lost a race or hit a lock timeout, retry it on the daily verification.
		if (
			'1' !== (string) get_option( self::HISTORY_CONTEXT_OPTION, '0' )
			&& (int) get_option( self::HAS_CONTEXT_ATTEMPTS_OPTION, 0 ) < self::HAS_CONTEXT_MAX_ATTEMPTS
			&& ! wp_next_scheduled( 'aips_migrate_history_has_context' )
		) {
			wp_schedule_single_event( time() + 5, 'aips_migrate_history_has_context' );
		}

		update_option( self::TABLES_VERIFIED_OPTION, AIPS_VERSION . '|' . time(), true );
		return true;
	}

	/**
	 * Check if critical plugin tables exist in database.
	 *
	 * @return bool
	 */
	public static function critical_tables_exist(): bool {
		global $wpdb;
		// A missing critical table forces a reinstall (dbDelta) even when the
		// stored version already equals AIPS_VERSION — this is what lets a site
		// that received new schema without a version bump self-heal. aips_jobs
		// (the unified job store) is included so it is created on sites that
		// predate it. See #2419.
		foreach ( array( 'aips_embeddings', 'aips_jobs', 'aips_subject_runs' ) as $table ) {
			$required_table = $wpdb->prefix . $table;
			$found          = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $required_table ) );
			if ( $found !== $required_table ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Run every migration whose target version is above $from_version, apply
	 * the dbDelta schema (Layer 1), then persist the new DB version so
	 * subsequent calls are skipped.
	 *
	 * Call order (must not be changed):
	 *   1. Structural migrations run first — they handle changes that dbDelta
	 *      cannot (column renames, type changes, index drops/adds). The schema
	 *      must be in a consistent state before dbDelta runs.
	 *   2. AIPS_DB_Manager::install_tables() runs second — dbDelta applies
	 *      CREATE TABLE and ADD COLUMN for any new schema objects introduced in
	 *      the current plugin version.
	 *   3. Data-backfill migrations that depend on newly-created tables or
	 *      columns run after install_tables(). These are an intentional
	 *      exception to the "migrations before dbDelta" rule: they require the
	 *      schema to be fully up-to-date before they can operate safely. All
	 *      such migrations must guard themselves with SHOW COLUMNS / SHOW TABLES
	 *      checks so they are no-ops when the target schema is absent.
	 *   4. aips_db_version is stamped to AIPS_VERSION via AIPS_Config::set_option()
	 *      so the Config in-memory cache is kept in sync and subsequent reads
	 *      within the same request see the updated value.
	 *
	 * install_tables() is idempotent (dbDelta is safe to run multiple times), so
	 * calling it here is harmless even when activate() also calls it directly
	 * afterward for the re-activation / fresh-install edge case.
	 *
	 * @param string $from_version The currently stored DB version.
	 * @return void
	 */
	private function run_upgrade( $from_version ) {
		global $wpdb;

		if ( version_compare( $from_version, '2.3.1', '<' ) ) {
			$this->migrate_to_2_3_1();
		}

		if ( version_compare( $from_version, '2.4.0', '<' ) ) {
			$this->migrate_to_2_4_0();
		}

		if ( version_compare( $from_version, '2.4.1', '<' ) ) {
			$this->migrate_to_2_4_1();
		}

		if ( version_compare( $from_version, '2.5.0', '<' ) ) {
			$this->migrate_to_2_5_0();
		}

		if ( version_compare( $from_version, '3.4.2', '<' ) ) {
			$this->migrate_to_3_4_2();
		}

		// Batch the performance-audit index changes (3.12.3) into one ALTER
		// TABLE before dbDelta runs so large existing sites scan aips_history once.
		// It must run first: dbDelta cannot change the columns of an existing index.
		// Fresh installs have no table yet and get every index in CREATE TABLE.
		if ( version_compare( $from_version, '3.12.3', '<' ) ) {
			$this->migrate_performance_audit_indexes();
		}

		// Apply Layer-1 schema changes (new tables / new columns) so that plugin
		// updates delivered via WordPress auto-update — which skip activate() —
		// still get a complete, up-to-date schema.
		$install_result = AIPS_DB_Manager::install_tables(false);

		if ( is_wp_error( $install_result ) ) {
			$this->logger->log(
				'install_tables() failed during upgrade from ' . $from_version . ': ' . $install_result->get_error_message(),
				'error'
			);

			if ( class_exists( 'AIPS_Notifications' ) ) {
				( new AIPS_Notifications() )->system_error( array(
					'title'         => __( 'Database upgrade failed', 'ai-post-scheduler' ),
					'error_code'    => $install_result->get_error_code(),
					'error_message' => $install_result->get_error_message(),
					'from_version'  => $from_version,
					'url'           => admin_url( 'admin.php?page=aips-status' ),
					'dedupe_key'    => 'db_upgrade_failed_' . sanitize_key( (string) $from_version ),
					'dedupe_window' => 1800,
				) );
			}

			// Return without stamping the version so the next request retries.
			return;
		}

		// migrate_to_2_8_2() is a data-backfill migration that requires the
		// aips_campaigns table and the campaign_id columns introduced in this
		// release to already exist (created above by install_tables()). It must
		// therefore run after install_tables() rather than before it.
		if ( version_compare( $from_version, '2.8.2', '<' ) ) {
			$this->migrate_to_2_8_2();
		}

		if ( version_compare( $from_version, '2.8.3', '<' ) ) {
			$this->migrate_to_2_8_3();
		}

		if ( version_compare( $from_version, '2.9.1', '<' ) ) {
			$this->migrate_to_2_9_1();
		}

		if ( version_compare( $from_version, '3.0.1', '<' ) ) {
			$this->migrate_to_3_0_1();
		}

		if ( version_compare( $from_version, '3.1.0', '<' ) ) {
			$this->migrate_to_3_1_0();
		}

		// migrate_to_3_4_0() is a data-backfill migration that requires the
		// post_type column introduced in this release to already exist
		// (created above by install_tables()). It must therefore run after
		// install_tables() rather than before it.
		if ( version_compare( $from_version, '3.4.0', '<' ) ) {
			$this->migrate_to_3_4_0();
		}
    
    // migrate_to_3_5_0() is a data-backfill migration that depends on the
		// event_type / event_status columns added to aips_history_log by
		// install_tables() above, so it runs after the Layer-1 schema apply.
		if ( version_compare( $from_version, '3.5.0', '<' ) ) {
			$this->migrate_to_3_5_0();
		}

		if ( version_compare( $from_version, '3.6.5', '<' ) ) {
			$this->migrate_to_3_6_5();
		}

		if ( version_compare( $from_version, '3.6.7', '<' ) ) {
			$this->migrate_to_3_6_7();
		}

		// migrate_to_3_7_8() drops log-table indexes made redundant by the
		// history_type_timestamp compound index, which install_tables() adds
		// above. It must run after the Layer-1 schema apply so the covering
		// index always exists before its prefixes are removed.
		if ( version_compare( $from_version, '3.7.8', '<' ) ) {
			$this->migrate_to_3_7_8();
		}

		// migrate_to_3_7_12() closes History rows that one-shot event containers
		// left in 'processing'. It reads the indexed event_status log column, so it
		// runs after the Layer-1 schema apply.
		if ( version_compare( $from_version, '3.7.12', '<' ) && ! $this->migrate_to_3_7_12() ) {
			// Return without stamping the version so the next request retries the close.
			return;
		}

		// migrate_to_3_7_13() reads post meta, so it also runs after the schema apply.
		if ( version_compare( $from_version, '3.7.13', '<' ) ) {
			$this->migrate_to_3_7_13();
		}

		// migrate_to_3_7_14() adds post_generation_lock to aips_authors and
		// claimed_at to aips_author_topics for claim-first mutual exclusion.
		if ( version_compare( $from_version, '3.7.14', '<' ) ) {
			$this->migrate_to_3_7_14();
		}

		// migrate_to_3_7_15() fills aips_history.post_type for generation runs written
		// before the write path populated it, so History filters and the Pending Review
		// and Partial Generations tabs can rely on it.
		if ( version_compare( $from_version, '3.7.15', '<' ) ) {
			$this->migrate_to_3_7_15();
		}

		// migrate_to_3_7_16() repairs History statuses the sync wrote to the wrong row
		// (a post's content_indexing row instead of its generation run). It reads post
		// meta, so it runs after the schema apply.
		if ( version_compare( $from_version, '3.7.16', '<' ) && ! $this->migrate_to_3_7_16() ) {
			// Return without stamping the version so the next request retries the repair.
			return;
		}

		// migrate_to_3_7_17() classifies existing History rows now that record_kind exists
		// (added with the default 'event' by the schema apply above), then re-runs the
		// post_type and status repairs, whose queries filter on record_kind.
		if ( version_compare( $from_version, '3.7.17', '<' ) && ! $this->migrate_to_3_7_17() ) {
			// Return without stamping the version so the next request retries.
			return;
		}

		// migrate_to_3_7_18() backfills the topic_auto_approval_min_relevance
		// column added by install_tables() above, so it runs after the
		// Layer-1 schema apply.
		if ( version_compare( $from_version, '3.7.18', '<' ) ) {
			$this->migrate_to_3_7_18();
		}

		if ( version_compare( $from_version, '3.7.19', '<' ) && ! $this->migrate_to_3_7_19() ) {
			// Keep the previous gate so a failed structural ALTER is retried next request.
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Source attempt-state migration failed; database upgrade will retry.', 'error' );
			return;
		}

		if ( version_compare( $from_version, '3.7.20', '<' ) && ! $this->migrate_to_3_7_20() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'AI errors index migration failed; database upgrade will retry.', 'error' );
			return;
		}

		// migrate_to_3_7_22() consolidates redundant indexes, strips cached
		// embeddings, clears the embeddings cache group, and deletes orphaned
		// history_log rows. It stays below the slug migration and the post-image
		// migration. It reads the schema install_tables() has just normalised,
		// so it runs after the Layer-1 apply. A false return leaves the version
		// unstamped so the next request retries.
		if ( version_compare( $from_version, '3.7.22', '<' ) && ! $this->migrate_to_3_7_22() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Index consolidation migration failed; database upgrade will retry.', 'error' );
			return;
		}

		// migrate_to_3_7_23() adds generate_slug and slug_prompt to templates and
		// authors. It is gated above 3.7.22 so a site already stamped with main's
		// index-consolidation release still receives the slug columns. The ALTERs
		// are idempotent when dbDelta has already added the columns.
		if ( version_compare( $from_version, '3.7.23', '<' ) && ! $this->migrate_to_3_7_23() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Slug settings migration failed; database upgrade will retry.', 'error' );
			return;
		}

		// migrate_to_3_7_24() adds the author featured-image columns and confirms
		// the post-image tables. It is gated above 3.7.23 so a site already
		// stamped 3.7.22 (main) or 3.7.23 (slug) still receives this schema. A
		// gate below 3.7.21 would never run on those sites. The ALTERs are
		// idempotent when dbDelta has already applied the schema.
		if ( version_compare( $from_version, '3.7.24', '<' ) && ! $this->migrate_to_3_7_24() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Post images migration failed; database upgrade will retry.', 'error' );
			return;
		}

		// migrate_to_3_8_0() copies pending/processing/paused bulk and background-process
		// rows into aips_jobs while retaining the legacy source tables (Issue #2390).
		if ( version_compare( $from_version, '3.8.0', '<' ) && ! $this->migrate_to_3_8_0() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Bulk batch jobs migration failed; database upgrade will retry.', 'error' );
			return;
		}

		// Telemetry / Cache Monitor removal is stamped as 3.8.1 so sites already
		// on main's 3.8.0 still receive the DROP TABLE pass. The helper remains
		// migrate_to_3_7_26() (idempotent IF EXISTS / delete_option / clear hook).
		if ( version_compare( $from_version, '3.8.1', '<' ) && ! $this->migrate_to_3_7_26() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Telemetry and Cache Monitor removal failed; database upgrade will retry.', 'error' );
			return;
		}

		// migrate_to_3_8_2() gives auto-link runs that 3.8.0 copied as bulk
		// generation jobs their autolink_run type back (idempotent: it only
		// touches bulk_post_generation rows whose strategy is autolink_run).
		if ( version_compare( $from_version, '3.8.2', '<' ) && ! $this->migrate_to_3_8_2() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Auto-link run repair migration failed; database upgrade will retry.', 'error' );
			return;
		}

		if ( version_compare( $from_version, '3.8.3', '<' ) && ! $this->migrate_to_3_8_3() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Affiliate marketing schema migration failed; database upgrade will retry.', 'error' );
			return;
		}

		if ( version_compare( $from_version, '3.8.4', '<' ) && ! $this->migrate_to_3_8_4() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Schedule last_success_run migration failed; database upgrade will retry.', 'error' );
			return;
		}

		if ( version_compare( $from_version, '3.8.5', '<' ) && ! $this->migrate_to_3_8_5() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Author topics attempt tracking migration failed; database upgrade will retry.', 'error' );
			return;
		}

		if ( version_compare( $from_version, '3.8.6', '<' ) && ! $this->migrate_to_3_8_6() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Missed runs ledger migration failed; database upgrade will retry.', 'error' );
			return;
		}

		if ( version_compare( $from_version, '3.9.0', '<' ) && ! $this->migrate_to_3_9_0() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Monetization roadmap 3.9.0 schema migration failed; database upgrade will retry.', 'error' );
			return;
		}

		// migrate_to_3_10_0() adds offer-level expiry (expires_at, fallback_offer_id,
		// expiry_swept_sig and the expires_at index) to aips_affiliate_links and syncs recurring
		// cron schedules so existing installs get aips_process_offer_expirations
		// (issue #2480). The ALTERs are no-ops once dbDelta has added the schema.
		if ( version_compare( $from_version, '3.10.0', '<' ) && ! $this->migrate_to_3_10_0() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Offer expiry schema migration failed; database upgrade will retry.', 'error' );
			return;
		}

		// migrate_to_3_11_0() moves template-campaign links into the
		// aips_campaign_templates pivot, adds campaign directives/defaults and the
		// topic-silo columns to aips_campaigns, and drops aips_templates.campaign_id
		// (PR #2308). Every step is idempotent so a failed run retries cleanly.
		if ( version_compare( $from_version, '3.11.0', '<' ) && ! $this->migrate_to_3_11_0() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Campaign container migration failed; database upgrade will retry.', 'error' );
			return;
		}

		if ( version_compare( $from_version, '3.11.1', '<' ) && ! $this->migrate_to_3_11_1() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Duplicate index cleanup migration failed; database upgrade will retry.', 'error' );
			return;
		}

		if ( version_compare( $from_version, '3.12.0', '<' ) && ! AIPS_Subject_Repository::migrate_prompts() ) {
			update_option('aips_subject_upgrade_failed', 1, false);
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Subject migration failed. Upgrade will retry.', 'error' );
			return;
		}

		// Runs once only: a second run would turn on schedules the user paused since.
		if ( version_compare( $from_version, '3.12.1', '<' ) && ! $this->migrate_to_3_12_1() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Paused campaign migration failed; database upgrade will retry.', 'error' );
			return;
		}

		// Links history records to the background job that created them and stores
		// what started each job.
		if ( version_compare( $from_version, '3.12.2', '<' ) && ! $this->migrate_to_3_12_2() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Job history link migration failed; database upgrade will retry.', 'error' );
			return;
		}

		// migrate_to_3_11_3() (gated at 3.12.3) adds the generated
		// aips_history.has_context column and its index. It is an optimisation only
		// (queries fall back to the long expression), so a database that cannot create
		// it never blocks the upgrade.
		if ( version_compare( $from_version, '3.12.3', '<' ) ) {
			if ( ! wp_next_scheduled( 'aips_migrate_history_has_context' ) ) {
				wp_schedule_single_event( time() + 5, 'aips_migrate_history_has_context' );
			}
		}

		// Indexes that the wider 3.12.3 indexes made redundant. Runs after dbDelta,
		// which adds the covering index where it was missing. An index that cannot be
		// dropped only costs space, so a failure never blocks the upgrade.
		if ( version_compare( $from_version, '3.12.3', '<' ) ) {
			$this->drop_redundant_index( $wpdb->prefix . 'aips_history', 'campaign_id', 'campaign_cover' );
			$this->drop_redundant_index( $wpdb->prefix . 'aips_link_index', 'link_type', 'link_summary' );
		}

		if ( version_compare( $from_version, '3.12.4', '<' ) && ! $this->migrate_to_3_12_4() ) {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
			$this->logger->log( 'Template excerpt prompt migration failed; database upgrade will retry.', 'error' );
			return;
		}

		// Use AIPS_Config::set_option() so the per-request option cache is
		// invalidated immediately; bare update_option() would leave the cache
		// stale for the rest of this request.
		AIPS_Config::get_instance()->set_option( 'aips_db_version', AIPS_VERSION );
		$this->logger->log( 'Database upgraded from version ' . $from_version . ' to ' . AIPS_VERSION, 'info' );
	}

	/**
	 * Migration for version 2.3.1.
	 *
	 * Adds composite indexes to aips_notifications that were missing in older
	 * schema versions:
	 *   - is_read_created_at (is_read, created_at) — speeds up get_unread() / count_unread()
	 *   - dedupe_key_created_at (dedupe_key, created_at) — speeds up was_recently_sent()
	 *
	 * Both checks are guarded with SHOW INDEX so the ALTER is a no-op on fresh
	 * installs where dbDelta has already created the indexes from get_schema().
	 */
	private function migrate_to_2_3_1() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_notifications';

		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table_exists !== $table ) {
			return;
		}

		$indexes = array(
			'is_read_created_at'    => 'ADD KEY is_read_created_at (is_read, created_at)',
			'dedupe_key_created_at' => 'ADD KEY dedupe_key_created_at (dedupe_key, created_at)',
		);

		foreach ( $indexes as $key_name => $add_clause ) {
			$exists = $wpdb->get_row( $wpdb->prepare(
				"SHOW INDEX FROM `{$table}` WHERE Key_name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$key_name
			) );

			if ( ! $exists ) {
				$wpdb->query( "ALTER TABLE `{$table}` {$add_clause}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			}
		}
	}

	/**
	 * Migration for version 2.4.0.
	 *
	 * Adds three new columns to aips_sources for scheduled-fetch support:
	 *   - fetch_interval  varchar(50)  — frequency key (e.g. 'daily')
	 *   - last_fetched_at datetime     — timestamp of last successful fetch
	 *   - next_fetch_at   datetime     — pre-computed next fetch time
	 *
	 * Each ADD is guarded with a SHOW COLUMNS check so the ALTER is a no-op
	 * on fresh installs (where dbDelta has already created the columns).
	 *
	 * The new aips_sources_data table is created via dbDelta in install_tables().
	 */
	private function migrate_to_2_4_0() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_sources';

		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table_exists !== $table ) {
			return;
		}

		$columns = array(
			'fetch_interval'  => 'ADD COLUMN fetch_interval varchar(50) DEFAULT NULL AFTER is_active',
			'last_fetched_at' => 'ADD COLUMN last_fetched_at datetime DEFAULT NULL AFTER fetch_interval',
			'next_fetch_at'   => 'ADD COLUMN next_fetch_at datetime DEFAULT NULL AFTER last_fetched_at',
		);

		foreach ( $columns as $col_name => $add_clause ) {
			$exists = $wpdb->get_row( $wpdb->prepare(
				"SHOW COLUMNS FROM `{$table}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$col_name
			) );

			if ( ! $exists ) {
				$wpdb->query( "ALTER TABLE `{$table}` {$add_clause}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			}
		}

		// Rename word_count → char_count on aips_sources_data if it exists with the old name.
		$table_sources_data  = $wpdb->prefix . 'aips_sources_data';
		$sources_data_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_sources_data ) );
		if ( $sources_data_exists === $table_sources_data ) {
			$old_col = $wpdb->get_row( $wpdb->prepare(
				"SHOW COLUMNS FROM `{$table_sources_data}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'word_count'
			) );
			if ( $old_col ) {
				$wpdb->query( "ALTER TABLE `{$table_sources_data}` CHANGE COLUMN `word_count` `char_count` int NOT NULL DEFAULT 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
		}
	}

	/**
	 * Migration for version 2.4.1.
	 *
	 * Converts aips_sources_data from a single-snapshot-per-source model to a
	 * growing archive model:
	 *
	 *  - Adds content_hash varchar(64) — SHA-256 of extracted_text for deduplication.
	 *  - Adds num_used int              — prompt usage counter for round-robin selection.
	 *  - Drops the UNIQUE KEY source_id (source_id) that prevented multiple rows per source.
	 *  - Adds UNIQUE KEY source_content_hash (source_id, content_hash) for deduplication.
	 *  - Adds KEY num_used (num_used) for efficient ordering.
	 *
	 * All ALTER statements are guarded with SHOW COLUMNS / SHOW INDEX checks so
	 * they are no-ops on fresh installs where dbDelta has already applied the
	 * new schema.
	 */
	private function migrate_to_2_4_1() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_sources_data';

		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table_exists !== $table ) {
			return;
		}

		// Add content_hash column.
		$has_hash = $wpdb->get_row( $wpdb->prepare(
			"SHOW COLUMNS FROM `{$table}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'content_hash'
		) );
		if ( ! $has_hash ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN content_hash varchar(64) DEFAULT NULL AFTER char_count" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		// Add num_used column.
		$has_num_used = $wpdb->get_row( $wpdb->prepare(
			"SHOW COLUMNS FROM `{$table}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'num_used'
		) );
		if ( ! $has_num_used ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN num_used int NOT NULL DEFAULT 0 AFTER content_hash" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		// Backfill content_hash for any existing success rows that have extracted_text.
		$wpdb->query(
			"UPDATE `{$table}` SET content_hash = SHA2(extracted_text, 256) WHERE content_hash IS NULL AND extracted_text IS NOT NULL AND extracted_text != '' AND fetch_status = 'success'" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);

		// Drop the old single-row-per-source unique key if it still exists.
		$has_old_unique = $wpdb->get_row(
			"SHOW INDEX FROM `{$table}` WHERE Key_name = 'source_id' AND Non_unique = 0" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
		if ( $has_old_unique ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX source_id" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		// Add non-unique source_id key if not present (replacing the dropped unique one).
		$has_source_key = $wpdb->get_row(
			"SHOW INDEX FROM `{$table}` WHERE Key_name = 'source_id' AND Non_unique = 1" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
		if ( ! $has_source_key ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD KEY source_id (source_id)" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		// Add composite deduplication unique key if not present.
		$has_dedup_key = $wpdb->get_row(
			"SHOW INDEX FROM `{$table}` WHERE Key_name = 'source_content_hash'" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
		if ( ! $has_dedup_key ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD UNIQUE KEY source_content_hash (source_id, content_hash)" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		// Add num_used index for efficient ordering if not present.
		$has_num_used_key = $wpdb->get_row(
			"SHOW INDEX FROM `{$table}` WHERE Key_name = 'num_used'" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
		if ( ! $has_num_used_key ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD KEY num_used (num_used)" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	/**
	 * Migration for version 2.5.0.
	 *
	 * Converts every DATETIME column in the plugin schema to BIGINT UNSIGNED
	 * storing Unix timestamps. This standardises all date/time handling on a
	 * single UTC-based integer representation so AIPS_DateTime is the single
	 * entry point for all date/time operations.
	 *
	 * All live sites running versions prior to 2.5.0 have had this migration
	 * applied. The SHOW COLUMNS guards in AIPS_DB_Manager::convert_datetime_column_to_bigint()
	 * make each column conversion a no-op when the column is already BIGINT.
	 *
	 * @deprecated 2.5.0 Permanently historical — all sites have already migrated.
	 *             Kept to protect the edge case of a very old install upgrading
	 *             directly to a post-2.5.0 version.
	 */
	private function migrate_to_2_5_0() {
		global $wpdb;

		foreach ( AIPS_DB_Manager::get_datetime_column_map() as $table_slug => $columns ) {
			$table = $wpdb->prefix . $table_slug;

			$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			if ( $table_exists !== $table ) {
				continue;
			}

			foreach ( $columns as $col_def ) {
				AIPS_DB_Manager::convert_datetime_column_to_bigint( $table, $col_def[0] );
			}
		}
	}

	/**
	 * Migration for version 2.8.2.
	 *
	 * Adds the canonical campaigns parent table plus campaign ownership
	 * columns on templates, schedules, and history. Existing campaign-style
	 * template schedules are backfilled into parent campaign rows for the
	 * current local installation.
	 *
	 * @return void
	 */
	private function migrate_to_2_8_2() {
		global $wpdb;

		$table_campaigns = $wpdb->prefix . 'aips_campaigns';
		$table_templates = $wpdb->prefix . 'aips_templates';
		$table_schedule  = $wpdb->prefix . 'aips_schedule';
		$table_history   = $wpdb->prefix . 'aips_history';

		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_schedule ) );
		if ( $table_exists !== $table_schedule ) {
			return;
		}

		$template_campaign_column = $wpdb->get_row( $wpdb->prepare(
			"SHOW COLUMNS FROM `{$table_templates}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'campaign_id'
		) );
		$schedule_campaign_column = $wpdb->get_row( $wpdb->prepare(
			"SHOW COLUMNS FROM `{$table_schedule}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'campaign_id'
		) );
		$history_campaign_column = $wpdb->get_row( $wpdb->prepare(
			"SHOW COLUMNS FROM `{$table_history}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'campaign_id'
		) );

		// Since 3.11.0 the schema no longer defines aips_templates.campaign_id,
		// so a site upgrading from before 2.8.2 reaches this point without it.
		// Add it back temporarily: migrate_to_3_11_0() copies it into the
		// aips_campaign_templates pivot and then drops it.
		if ( ! $template_campaign_column ) {
			if ( false === $wpdb->query( "ALTER TABLE `{$table_templates}` ADD COLUMN `campaign_id` bigint(20) DEFAULT NULL" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return;
			}
			$template_campaign_column = true;
		}

		if ( ! $template_campaign_column || ! $schedule_campaign_column || ! $history_campaign_column ) {
			return;
		}

		$campaigns_table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_campaigns ) );
		if ( $campaigns_table_exists !== $table_campaigns ) {
			return;
		}

		$existing_campaign_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table_campaigns}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $existing_campaign_count > 0 ) {
			$wpdb->query(
				"UPDATE {$table_history} h
				INNER JOIN {$table_templates} t ON h.template_id = t.id
				SET h.campaign_id = t.campaign_id
				WHERE h.campaign_id IS NULL
				AND t.campaign_id IS NOT NULL" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			);
			return;
		}

		$schedules = $wpdb->get_results(
			"SELECT s.*, t.name AS template_name
			FROM {$table_schedule} s
			LEFT JOIN {$table_templates} t ON s.template_id = t.id
			WHERE s.schedule_type = 'post_generation'", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		if ( empty( $schedules ) ) {
			return;
		}

		foreach ( $schedules as $schedule ) {
			$created_at = ! empty( $schedule['created_at'] ) ? absint( $schedule['created_at'] ) : AIPS_DateTime::now()->timestamp();
			$updated_at = AIPS_DateTime::now()->timestamp();
			$campaign_name = ! empty( $schedule['title'] ) ? $schedule['title'] : ( ! empty( $schedule['template_name'] ) ? $schedule['template_name'] : sprintf( 'Campaign %d', absint( $schedule['id'] ) ) );
			$content_goal = isset( $schedule['topic'] ) ? (string) $schedule['topic'] : '';
			$campaign_mode = ! empty( $schedule['campaign_mode'] ) ? sanitize_key( $schedule['campaign_mode'] ) : 'template';
			$is_active = ! empty( $schedule['is_active'] ) ? 1 : 0;
			$is_archived = ( isset( $schedule['status'] ) && 'archived' === $schedule['status'] ) ? 1 : 0;

			$wpdb->insert(
				$table_campaigns,
				array(
					'name'          => sanitize_text_field( $campaign_name ),
					'content_goal'  => sanitize_textarea_field( $content_goal ),
					'campaign_mode' => $campaign_mode,
					'is_active'     => $is_active,
					'is_archived'   => $is_archived,
					'created_at'    => $created_at,
					'updated_at'    => $updated_at,
				),
				array( '%s', '%s', '%s', '%d', '%d', '%d', '%d' )
			);

			$campaign_id = (int) $wpdb->insert_id;
			if ( ! $campaign_id ) {
				continue;
			}

			$wpdb->update(
				$table_schedule,
				array( 'campaign_id' => $campaign_id ),
				array( 'id' => absint( $schedule['id'] ) ),
				array( '%d' ),
				array( '%d' )
			);

			if ( ! empty( $schedule['template_id'] ) ) {
				$wpdb->update(
					$table_templates,
					array( 'campaign_id' => $campaign_id ),
					array( 'id' => absint( $schedule['template_id'] ) ),
					array( '%d' ),
					array( '%d' )
				);
			}
		}

		$wpdb->query(
			"UPDATE {$table_history} h
			INNER JOIN {$table_templates} t ON h.template_id = t.id
			SET h.campaign_id = t.campaign_id
			WHERE h.campaign_id IS NULL
			AND t.campaign_id IS NOT NULL"
		);
	}

	/**
	 * Migration for version 2.8.3.
	 *
	 * Repairs corrupted scheduling timestamps left behind by legacy writes that
	 * stored MySQL datetime strings in BIGINT-backed schedule columns. This
	 * reuses the central date/time repair utility for poisoned next-run values,
	 * then backfills template schedule last_run from run_state.timestamp when
	 * the stored last_run value is clearly invalid.
	 *
	 * @return void
	 */
	private function migrate_to_2_8_3() {
		$summary = ( new AIPS_Date_Time_DB_Repair() )->run();
		$fixed_last_runs = $this->repair_schedule_last_run_from_run_state();
		$fixed_template_alignments = $this->repair_template_schedule_next_runs_from_last_run();
		$fixed_author_alignments   = $this->repair_author_schedule_next_runs_from_last_run();

		$this->logger->log(
			sprintf(
				'2.8.3 schedule repair: normalized=%d, fixed_schedule_next_runs=%d, fixed_author_next_runs=%d, fixed_source_next_runs=%d, fixed_schedule_last_runs=%d, fixed_template_alignments=%d, fixed_author_alignments=%d',
				isset( $summary['normalized_null_values'] ) ? (int) $summary['normalized_null_values'] : 0,
				isset( $summary['fixed_schedule_next_runs'] ) ? (int) $summary['fixed_schedule_next_runs'] : 0,
				isset( $summary['fixed_author_next_runs'] ) ? (int) $summary['fixed_author_next_runs'] : 0,
				isset( $summary['fixed_source_next_runs'] ) ? (int) $summary['fixed_source_next_runs'] : 0,
				$fixed_last_runs,
				$fixed_template_alignments,
				$fixed_author_alignments
			),
			'info'
		);
	}

	/**
	 * Backfill invalid schedule.last_run values from run_state.timestamp.
	 *
	 * @return int Number of schedule rows updated.
	 */
	private function repair_schedule_last_run_from_run_state() {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_schedule';

		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table_exists !== $table ) {
			return 0;
		}

		$rows = $wpdb->get_results(
			"SELECT id, last_run, run_state FROM `{$table}` WHERE run_state IS NOT NULL AND run_state != ''", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return 0;
		}

		$updated = 0;

		foreach ( $rows as $row ) {
			$current_last_run = isset( $row['last_run'] ) ? (int) $row['last_run'] : 0;
			if ( $current_last_run >= AIPS_Date_Time_DB_Repair::MIN_VALID_TIMESTAMP ) {
				continue;
			}

			$state = json_decode( (string) $row['run_state'], true );
			if ( ! is_array( $state ) || empty( $state['timestamp'] ) ) {
				continue;
			}

			$run_at_ts = $this->normalize_run_state_timestamp( $state['timestamp'] );
			if ( $run_at_ts < AIPS_Date_Time_DB_Repair::MIN_VALID_TIMESTAMP ) {
				continue;
			}

			$result = $wpdb->update(
				$table,
				array( 'last_run' => $run_at_ts ),
				array( 'id' => absint( $row['id'] ) ),
				array( '%d' ),
				array( '%d' )
			);

			if ( false !== $result ) {
				$updated++;
			}
		}

		return $updated;
	}

	/**
	 * Realign template schedule next_run values from last_run using 2.8.3 rules.
	 *
	 * @return int
	 */
	private function repair_template_schedule_next_runs_from_last_run() {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_schedule';

		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table_exists !== $table ) {
			return 0;
		}

		$rows = $wpdb->get_results(
			"SELECT id, frequency, next_run, last_run FROM `{$table}`", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return 0;
		}

		$calculator = new AIPS_Interval_Calculator();
		$updated    = 0;

		foreach ( $rows as $row ) {
			$last_run = $this->normalize_timestamp_value( $row['last_run'] ?? 0 );
			if ( $last_run < AIPS_Date_Time_DB_Repair::MIN_VALID_TIMESTAMP ) {
				continue;
			}

			$frequency = isset( $row['frequency'] ) ? (string) $row['frequency'] : '';
			if ( ! $calculator->is_valid_frequency( $frequency ) ) {
				continue;
			}

			$expected_next_run = (int) $calculator->calculate_next_run( $frequency, $last_run );
			$current_next_run  = $this->normalize_timestamp_value( $row['next_run'] ?? 0 );

			if ( $current_next_run === $expected_next_run ) {
				continue;
			}

			$result = $wpdb->update(
				$table,
				array( 'next_run' => $expected_next_run ),
				array( 'id' => absint( $row['id'] ) ),
				array( '%d' ),
				array( '%d' )
			);

			if ( false !== $result ) {
				$updated++;
			}
		}

		return $updated;
	}

	/**
	 * Realign author topic/post next_run values from last_run using 2.8.3 rules.
	 *
	 * @return int
	 */
	private function repair_author_schedule_next_runs_from_last_run() {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_authors';

		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table_exists !== $table ) {
			return 0;
		}

		$rows = $wpdb->get_results(
			"SELECT id, topic_generation_frequency, topic_generation_next_run, topic_generation_last_run, post_generation_frequency, post_generation_next_run, post_generation_last_run FROM `{$table}`", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return 0;
		}

		$calculator = new AIPS_Interval_Calculator();
		$updated    = 0;

		foreach ( $rows as $row ) {
			$update_data   = array();
			$update_format = array();

			$topic_last_run = $this->normalize_timestamp_value( $row['topic_generation_last_run'] ?? 0 );
			if ( $topic_last_run >= AIPS_Date_Time_DB_Repair::MIN_VALID_TIMESTAMP ) {
				$frequency = isset( $row['topic_generation_frequency'] ) ? (string) $row['topic_generation_frequency'] : '';
				if ( $calculator->is_valid_frequency( $frequency ) ) {
					$expected_topic_next = (int) $calculator->calculate_next_run( $frequency, $topic_last_run );
					$current_topic_next  = $this->normalize_timestamp_value( $row['topic_generation_next_run'] ?? 0 );

					if ( $current_topic_next !== $expected_topic_next ) {
						$update_data['topic_generation_next_run'] = $expected_topic_next;
						$update_format[]                          = '%d';
					}
				}
			}

			$post_last_run = $this->normalize_timestamp_value( $row['post_generation_last_run'] ?? 0 );
			if ( $post_last_run >= AIPS_Date_Time_DB_Repair::MIN_VALID_TIMESTAMP ) {
				$frequency = isset( $row['post_generation_frequency'] ) ? (string) $row['post_generation_frequency'] : '';
				if ( $calculator->is_valid_frequency( $frequency ) ) {
					$expected_post_next = (int) $calculator->calculate_next_run( $frequency, $post_last_run );
					$current_post_next  = $this->normalize_timestamp_value( $row['post_generation_next_run'] ?? 0 );

					if ( $current_post_next !== $expected_post_next ) {
						$update_data['post_generation_next_run'] = $expected_post_next;
						$update_format[]                         = '%d';
					}
				}
			}

			if ( empty( $update_data ) ) {
				continue;
			}

			$result = $wpdb->update(
				$table,
				$update_data,
				array( 'id' => absint( $row['id'] ) ),
				$update_format,
				array( '%d' )
			);

			if ( false !== $result ) {
				$updated += count( $update_data );
			}
		}

		return $updated;
	}

	/**
	 * Normalize mixed timestamp-like values to integers.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	private function normalize_timestamp_value( $value ) {
		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * Migration for version 2.9.1.
	 *
	 * Converts the `post_category` column in `aips_templates` from a single
	 * BIGINT category ID to a TEXT column storing a JSON-encoded array of
	 * category IDs, enabling templates to be assigned to multiple categories.
	 *
	 * Steps:
	 *   1. Check the column still has a BIGINT-like type (no-op on fresh installs
	 *      where dbDelta has already created it as TEXT).
	 *   2. Migrate existing non-null, non-zero values to single-element JSON arrays
	 *      (e.g. 5 → [5]).
	 *   3. NULL and 0 values are set to NULL to preserve the "no category" state.
	 *   4. ALTER COLUMN to TEXT.
	 *
	 * @return void
	 */
	private function migrate_to_2_9_1() {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_templates';

		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table_exists !== $table ) {
			return;
		}

		// Check the current column type. If it is already TEXT/LONGTEXT the
		// migration has been applied (e.g. fresh install via dbDelta).
		$col_info = $wpdb->get_row( $wpdb->prepare(
			"SHOW COLUMNS FROM `{$table}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'post_category'
		) );

		if ( ! $col_info ) {
			return; // Column doesn't exist at all — nothing to do.
		}

		// If the Type is already a text-family type the data migration is done.
		$col_type = strtolower( (string) ( $col_info->Type ?? '' ) );
		if ( strpos( $col_type, 'text' ) !== false || strpos( $col_type, 'varchar' ) !== false ) {
			return;
		}

		// Step 1: Wrap existing non-zero integer values as JSON arrays.
		$wpdb->query(
			"UPDATE `{$table}` SET post_category = CONCAT('[', post_category, ']') WHERE post_category IS NOT NULL AND post_category != '0'" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);

		// Step 2: Normalise zero values to NULL (zero means "no category").
		$wpdb->query(
			"UPDATE `{$table}` SET post_category = NULL WHERE post_category = '0'" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);

		// Step 3: Change the column type from BIGINT to TEXT.
		$wpdb->query(
			"ALTER TABLE `{$table}` MODIFY COLUMN post_category text DEFAULT NULL" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	/**
	 * Migration for version 3.0.1.
	 *
	 * Normalizes plugin-owned post meta to the private `_aips_*` convention and
	 * backfills a generated-post marker for existing plugin-created posts.
	 *
	 * @return void
	 */
	private function migrate_to_3_0_1() {
		global $wpdb;

		$postmeta_table = $wpdb->postmeta;
		$posts_table    = $wpdb->posts;
		$history_table  = $wpdb->prefix . 'aips_history';
		$rename_map     = array(
			'aips_post_generation_component_statuses' => AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES,
			'aips_post_generation_incomplete'         => AIPS_Post_Manager::META_GENERATION_INCOMPLETE,
			'aips_post_generation_had_partial'        => AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL,
		);

		foreach ( $rename_map as $legacy_key => $canonical_key ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE legacy_pm
					FROM {$postmeta_table} legacy_pm
					INNER JOIN {$postmeta_table} canonical_pm
						ON canonical_pm.post_id = legacy_pm.post_id
						AND canonical_pm.meta_key = %s
					WHERE legacy_pm.meta_key = %s",
					$canonical_key,
					$legacy_key
				)
			);

			$wpdb->update(
				$postmeta_table,
				array( 'meta_key' => $canonical_key ),
				array( 'meta_key' => $legacy_key ),
				array( '%s' ),
				array( '%s' )
			);
		}

		$history_table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $history_table ) );
		if ( $history_table_exists === $history_table ) {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$postmeta_table} (post_id, meta_key, meta_value)
					SELECT DISTINCT h.post_id, %s, '1'
					FROM {$history_table} h
					INNER JOIN {$posts_table} p ON p.ID = h.post_id
					LEFT JOIN {$postmeta_table} existing_pm
						ON existing_pm.post_id = h.post_id
						AND existing_pm.meta_key = %s
					WHERE h.post_id IS NOT NULL
					AND h.post_id > 0
					AND existing_pm.meta_id IS NULL",
					AIPS_Post_Manager::META_GENERATED_POST,
					AIPS_Post_Manager::META_GENERATED_POST
				)
			);
		}

		$source_keys   = array_values(
			array_filter(
				AIPS_Post_Manager::CANONICAL_PLUGIN_POST_META_KEYS,
				function ( $meta_key ) {
					return AIPS_Post_Manager::META_GENERATED_POST !== $meta_key;
				}
			)
		);
		$placeholders = implode( ', ', array_fill( 0, count( $source_keys ), '%s' ) );
		$query_args   = array_merge(
			array(
				AIPS_Post_Manager::META_GENERATED_POST,
				AIPS_Post_Manager::META_GENERATED_POST,
			),
			$source_keys
		);

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$postmeta_table} (post_id, meta_key, meta_value)
				SELECT DISTINCT source_pm.post_id, %s, '1'
				FROM {$postmeta_table} source_pm
				INNER JOIN {$posts_table} p ON p.ID = source_pm.post_id
				LEFT JOIN {$postmeta_table} generated_pm
					ON generated_pm.post_id = source_pm.post_id
					AND generated_pm.meta_key = %s
				WHERE source_pm.meta_key IN ({$placeholders})
				AND generated_pm.meta_id IS NULL",
				$query_args
			)
		);
	}

	/**
	 * Migration for version 3.1.0.
	 *
	 * Drops the `log_type` column from `aips_history_log`. The semantic label
	 * previously stored there is moved into the `details` JSON payload under the
	 * `log_subtype` key by the container layer before every insert, so existing
	 * rows are backfilled in batches before the column is dropped.
	 *
	 * Guarded by SHOW COLUMNS so it is a no-op on fresh installs where dbDelta
	 * has already applied the target schema without the column.
	 */
	private function migrate_to_3_1_0() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_history_log';

		// No-op if the table doesn't exist yet.
		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table_exists !== $table ) {
			return;
		}

		// No-op if log_type was already dropped (fresh install / re-run guard).
		$column_exists = $wpdb->get_var(
			$wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'log_type' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( ! $column_exists ) {
			return;
		}

		// Backfill: copy log_type into details JSON as log_subtype, in batches.
		$batch_size = 500;
		$last_id    = 0;
		$updated    = 0;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, log_type, details FROM `{$table}` WHERE id > %d ORDER BY id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$last_id,
					$batch_size
				)
			);

			foreach ( $rows as $row ) {
				$details = json_decode( $row->details, true );
				if ( ! is_array( $details ) ) {
					$details = array();
				}

				// Only write if not already backfilled.
				if ( ! isset( $details['log_subtype'] ) ) {
					$details['log_subtype'] = (string) $row->log_type;
					$wpdb->update(
						$table,
						array( 'details' => wp_json_encode( $details ) ),
						array( 'id' => (int) $row->id ),
						array( '%s' ),
						array( '%d' )
					);
					++$updated;
				}
			}

			if ( ! empty( $rows ) ) {
				$last_id = (int) end( $rows )->id;
			}
		} while ( ! empty( $rows ) );

		// Drop the column now that data is safely in details JSON.
		$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN log_type" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$this->logger->log(
			"migrate_to_3_1_0: backfilled {$updated} rows, dropped log_type column from {$table}",
			'info'
		);
	}

	/**
	 * Migration for version 3.5.0.
	 *
	 * Backfills the indexed `event_type` and `event_status` columns on
	 * `aips_history_log` from the serialized `details.input` block, so that
	 * repositories can filter events with an indexed column lookup instead of a
	 * `LIKE '%"event_type":"…"%'` scan over the JSON payload.
	 *
	 * The columns themselves are created by dbDelta in install_tables(); this
	 * migration only populates historical rows. Guarded with SHOW COLUMNS so it
	 * is a no-op when the target schema is absent, and it only touches rows whose
	 * columns are still NULL so it is safe to re-run and cheap once complete.
	 *
	 * @return void
	 */
	private function migrate_to_3_5_0() {
    global $wpdb;
		$table = $wpdb->prefix . 'aips_history_log';

		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table_exists !== $table ) {
			return;
		}
	
    // No-op unless both target columns exist (dbDelta must have run first).
		$has_type = $wpdb->get_var(
			$wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'event_type' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		$has_status = $wpdb->get_var(
			$wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'event_status' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( ! $has_type || ! $has_status ) {
			return;
		}

		$batch_size = 500;
		$last_id    = 0;
		$updated    = 0;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, details FROM `{$table}`
					WHERE id > %d AND event_type IS NULL AND event_status IS NULL
					ORDER BY id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$last_id,
					$batch_size
				)
			);

			foreach ( $rows as $row ) {
				$last_id = (int) $row->id;

				$details = json_decode( (string) $row->details, true );
				if ( ! is_array( $details ) || ! isset( $details['input'] ) || ! is_array( $details['input'] ) ) {
					continue;
				}

				$input        = $details['input'];
				$event_type   = isset( $input['event_type'] ) && '' !== $input['event_type']
					? substr( sanitize_text_field( (string) $input['event_type'] ), 0, 64 )
					: null;
				$event_status = isset( $input['event_status'] ) && '' !== $input['event_status']
					? substr( sanitize_text_field( (string) $input['event_status'] ), 0, 32 )
					: null;

				if ( null === $event_type && null === $event_status ) {
					continue;
				}

				$wpdb->update(
					$table,
					array(
						'event_type'   => $event_type,
						'event_status' => $event_status,
					),
					array( 'id' => (int) $row->id ),
					array( '%s', '%s' ),
					array( '%d' )
				);
				++$updated;
			}
		} while ( ! empty( $rows ) );

		$this->logger->log(
			"migrate_to_3_5_0: backfilled event_type/event_status on {$updated} history log rows",
			'info'
		);
	
	}

	/**
	 * Migration for version 3.4.0.
	 *
	 * Backfills the new aips_history.post_type column for existing rows.
	 * New rows are populated at write time by AIPS_Generator (via
	 * AIPS_History_Container::complete_success()); this migration only
	 * covers history rows created before that column existed. A single
	 * INNER JOIN UPDATE derives post_type from the linked wp_posts row,
	 * touching only rows where post_id is set and post_type is still NULL,
	 * so it's naturally idempotent and safe to leave in run_upgrade()
	 * permanently.
	 */
	private function migrate_to_3_4_0() {
		global $wpdb;

		$table_history = $wpdb->prefix . 'aips_history';

		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_history ) );
		if ( $table_exists !== $table_history ) {
			return;
		}

		$post_type_column = $wpdb->get_row( $wpdb->prepare(
			"SHOW COLUMNS FROM `{$table_history}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'post_type'
		) );
		if ( ! $post_type_column ) {
			return;
		}

		$updated = $wpdb->query(
			"UPDATE {$table_history} h
			INNER JOIN {$wpdb->posts} p ON h.post_id = p.ID
			SET h.post_type = p.post_type
			WHERE h.post_id IS NOT NULL AND h.post_type IS NULL" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);

		if ( $updated ) {
			$this->logger->log( "migrate_to_3_4_0: backfilled post_type for {$updated} aips_history rows", 'info' );
		}
	}

	/**
	 * Migration for version 3.4.2.
	 *
	 * Restores the composite index on aips_history_log. The schema previously
	 * declared this index over a non-existent `log_type` column — a leftover
	 * from migrate_to_3_1_0(), which dropped the `log_type` column (and, with
	 * it, MySQL implicitly dropped this index). The stale definition made
	 * dbDelta fail on fresh installs ("Key column 'log_type' doesn't exist"),
	 * aborting creation of every table defined after aips_history_log. The
	 * schema now correctly targets `history_type_id`; this migration adds the
	 * corrected index to sites that upgraded through 3.1.0 and therefore lost it.
	 *
	 * Guarded by SHOW TABLES / SHOW INDEX so it is a no-op on fresh installs
	 * (where dbDelta has already created the corrected index) and on any site
	 * that already has it.
	 *
	 * @return void
	 */
	private function migrate_to_3_4_2() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_history_log';

		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table_exists !== $table ) {
			return;
		}

		$exists = $wpdb->get_row( $wpdb->prepare(
			"SHOW INDEX FROM `{$table}` WHERE Key_name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'history_id_log_type'
		) );

		if ( ! $exists ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD KEY history_id_log_type (history_id, history_type_id)" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	/**
	 * Normalize the run_state timestamp payload into a Unix timestamp.
	 *
	 * @param mixed $value Raw run_state timestamp value.
	 * @return int
	 */
	private function normalize_run_state_timestamp( $value ) {
		if ( is_numeric( $value ) ) {
			return max( 0, (int) $value );
		}

		if ( ! is_string( $value ) || '' === $value ) {
			return 0;
		}

		try {
			$run_at = new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
		} catch ( Exception $e ) {
			return 0;
		}

		return (int) $run_at->getTimestamp();
	}

	/**
	 * Migration for version 3.7.18.
	 *
	 * Consolidates Author Topic Auto-Approval onto one option family:
	 *  - Authors in `similarity` mode stored their relevance % in
	 *    `topic_auto_approval_min_score`; copy it into the new dedicated
	 *    `topic_auto_approval_min_relevance` column. Explicit modes and every
	 *    other column are left unchanged.
	 *  - Authors with mode `manual` (the old column default) are set to `inherit`.
	 *  - The global fallback value `reject` becomes `rejected`.
	 *  - The hidden, UI-less option family that nothing could configure is deleted.
	 *
	 * @return void
	 */
	private function migrate_to_3_7_18() {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_authors';

		$column = $wpdb->get_var( $wpdb->prepare(
			"SHOW COLUMNS FROM `{$table}` LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'topic_auto_approval_min_relevance'
		) );
		if ( $column ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"UPDATE `{$table}` SET topic_auto_approval_min_relevance = topic_auto_approval_min_score
				WHERE topic_auto_approval_mode IN ('similarity', 'embeddings')
				AND topic_auto_approval_min_score BETWEEN 1 AND 100"
			);
		}

		// Existing authors on the old `manual` column default are switched to
		// `inherit` so they follow the global Settings → Authors policy. Authors
		// with an explicit non-manual mode are left alone.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"UPDATE `{$table}` SET topic_auto_approval_mode = 'inherit'
			WHERE topic_auto_approval_mode IS NULL
			OR topic_auto_approval_mode IN ('', 'manual')"
		);

		if ( 'reject' === get_option( 'aips_author_topic_auto_approval_fallback' ) ) {
			update_option( 'aips_author_topic_auto_approval_fallback', 'rejected' );
		}

		foreach ( array(
			'aips_author_topic_auto_approval_enabled',
			'aips_author_topic_approval_mode',
			'aips_author_topic_min_relevance',
			'aips_author_topic_max_duplicate',
			'aips_author_topic_fallback_action',
		) as $option_name ) {
			delete_option( $option_name );
		}

		$this->logger->log( 'Migration 3.7.18: Consolidated author topic auto-approval options and backfilled min_relevance.', 'info' );
	}

	/**
	 * Adds slug-generation settings as part of the 3.7.23 schema upgrade.
	 *
	 * Adds generate_slug and slug_prompt to aips_templates and aips_authors.
	 * Numbered after 3.7.22 because 3.7.20 is the history_type_ts index migration.
	 *
	 * @return bool
	 */
	private function migrate_to_3_7_23() {
		global $wpdb;

		$table_templates = $wpdb->prefix . 'aips_templates';
		$table_authors   = $wpdb->prefix . 'aips_authors';

		// 1. Templates table: generate_slug and slug_prompt
		$templates_table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_templates ) );
		if ( $templates_table_exists !== $table_templates ) {
			return false;
		}

		$has_gen_slug = $wpdb->get_row( $wpdb->prepare(
				"SHOW COLUMNS FROM `{$table_templates}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'generate_slug'
			) );
		if ( ! $has_gen_slug && false === $wpdb->query( "ALTER TABLE `{$table_templates}` ADD COLUMN generate_slug tinyint(1) DEFAULT 0 AFTER generate_featured_image" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			return false;
		}

		$has_slug_prompt = $wpdb->get_row( $wpdb->prepare(
				"SHOW COLUMNS FROM `{$table_templates}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'slug_prompt'
			) );
		if ( ! $has_slug_prompt && false === $wpdb->query( "ALTER TABLE `{$table_templates}` ADD COLUMN slug_prompt text DEFAULT NULL AFTER title_prompt" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			return false;
		}

		// 2. Authors table: generate_slug and slug_prompt
		$authors_table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_authors ) );
		if ( $authors_table_exists !== $table_authors ) {
			return false;
		}

		$has_author_gen_slug = $wpdb->get_row( $wpdb->prepare(
				"SHOW COLUMNS FROM `{$table_authors}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'generate_slug'
			) );
		if ( ! $has_author_gen_slug && false === $wpdb->query( "ALTER TABLE `{$table_authors}` ADD COLUMN generate_slug tinyint(1) DEFAULT 0 AFTER generate_featured_image" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			return false;
		}

		$has_author_slug_prompt = $wpdb->get_row( $wpdb->prepare(
				"SHOW COLUMNS FROM `{$table_authors}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'slug_prompt'
			) );
		if ( ! $has_author_slug_prompt && false === $wpdb->query( "ALTER TABLE `{$table_authors}` ADD COLUMN slug_prompt text DEFAULT NULL AFTER generate_slug" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			return false;
		}

		$this->logger->log( 'Migration 3.7.23: Added generate_slug and slug_prompt to templates and authors.', 'info' );

		return true;
	}

	/**
	 * Migration for version 3.7.8.
	 *
	 * Drops the `history_id` and `history_id_type` indexes on aips_history_log.
	 * Both are left-prefixes of the `history_type_timestamp`
	 * (history_id, history_type_id, timestamp) index added in 3.7.8, so
	 * they only add write overhead to the plugin's most write-heavy table.
	 * dbDelta never drops indexes, so the removal must happen here.
	 *
	 * @return void
	 */
	private function migrate_to_3_7_8() {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_history_log';

		$covering = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SHOW INDEX FROM `{$table}` WHERE Key_name = 'history_type_timestamp'" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
		if ( empty( $covering ) ) {
			// Never remove the prefixes unless the covering index is present.
			return;
		}

		foreach ( array( 'history_id', 'history_id_type' ) as $index_name ) {
			$exists = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SHOW INDEX FROM `{$table}` WHERE Key_name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$index_name
				)
			);
			if ( ! empty( $exists ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `{$index_name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			}
		}

		$this->logger->log( 'Migration 3.7.8: Dropped redundant aips_history_log indexes covered by history_type_timestamp.', 'info' );
	}

	/**
	 * Migration for version 3.7.12.
	 *
	 * Review-queue actions, topic-generation wrappers and notifications created a
	 * History container (always opened as 'processing') and never closed it, so
	 * they showed as in progress forever. Close them from their logged outcome,
	 * then close any other row that has had no activity for a day. Persistent
	 * lifecycle containers are never touched.
	 *
	 * @return bool True when every statement succeeded; false leaves the version unstamped.
	 */
	private function migrate_to_3_7_12() {
		$repository = AIPS_History_Maintenance_Repository::instance();

		$orphans = $repository->close_orphaned_event_rows(
			array( 'post_review_action', 'topic_post_generation', 'notification_sent' )
		);

		// 'post_review_action' is a lifecycle method but was handled above; the other
		// lifecycle containers are intentionally long-lived.
		$stale = $repository->close_stale_processing_rows(
			DAY_IN_SECONDS,
			array_diff( AIPS_History_Event_Recorder::lifecycle_creation_methods(), array( 'post_review_action' ) )
		);

		if ( false === $orphans || false === $stale ) {
			$this->logger->log( 'Migration 3.7.12: a History close statement failed; will retry on the next request.', 'error' );

			return false;
		}

		$this->logger->log(
			sprintf( 'Migration 3.7.12: Closed %d orphaned event rows and %d abandoned in-progress rows in History.', $orphans, $stale ),
			'info'
		);

		return true;
	}

	/**
	 * Migration for version 3.7.13.
	 *
	 * Generations that finished with missing components used to be stored as
	 * 'completed'. They are now 'partial', so mark each post's newest generation row
	 * as partial when the post is flagged incomplete.
	 *
	 * @return void
	 */
	private function migrate_to_3_7_13() {
		$changed = AIPS_History_Maintenance_Repository::instance()->backfill_partial_generation_status();

		$this->logger->log(
			sprintf( 'Migration 3.7.13: Marked %d incomplete generations as partial in History.', $changed ),
			'info'
		);
	}

	/**
	 * Migration for version 3.7.14.
	 *
	 * Adds `post_generation_lock` to `aips_authors` and `claimed_at` to `aips_author_topics`
	 * for claim-first atomic locking and mutual exclusion during post generation.
	 *
	 * Both statements are guarded with SHOW COLUMNS checks so they are
	 * safe no-ops on fresh installs where dbDelta already created the schema.
	 *
	 * @return void
	 */
	private function migrate_to_3_7_14() {
		global $wpdb;

		$table_authors = $wpdb->prefix . 'aips_authors';
		$table_topics  = $wpdb->prefix . 'aips_author_topics';

		// 1. Author table: post_generation_lock
		$authors_table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_authors ) );
		if ( $authors_table_exists === $table_authors ) {
			$has_lock_col = $wpdb->get_row( $wpdb->prepare(
				"SHOW COLUMNS FROM `{$table_authors}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'post_generation_lock'
			) );

			if ( ! $has_lock_col ) {
				$wpdb->query( "ALTER TABLE `{$table_authors}` ADD COLUMN post_generation_lock bigint(20) unsigned NOT NULL DEFAULT 0 AFTER post_generation_is_active, ADD KEY post_generation_lock (post_generation_lock)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			}
		}

		// 2. Author topics table: claimed_at
		$topics_table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_topics ) );
		if ( $topics_table_exists === $table_topics ) {
			$has_claimed_col = $wpdb->get_row( $wpdb->prepare(
				"SHOW COLUMNS FROM `{$table_topics}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'claimed_at'
			) );

			if ( ! $has_claimed_col ) {
				$wpdb->query( "ALTER TABLE `{$table_topics}` ADD COLUMN claimed_at bigint(20) unsigned NOT NULL DEFAULT 0 AFTER metadata, ADD KEY claimed_at (claimed_at)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			}
		}

		$this->logger->log( 'Migration 3.7.14: Added post_generation_lock to authors and claimed_at to author_topics.', 'info' );
	}

	/**
	 * Migration for version 3.7.15.
	 *
	 * Backfills the NULL post_type on generation-run History rows created after the
	 * column was introduced (3.4.0) but before the write path set it. Event rows and
	 * rows whose post no longer exists are left alone; existing values are never
	 * overwritten.
	 *
	 * @return void
	 */
	private function migrate_to_3_7_15() {
		$changed = AIPS_History_Maintenance_Repository::instance()->backfill_post_type();

		$this->logger->log(
			sprintf( 'Migration 3.7.15: Backfilled post_type on %d History rows.', $changed ),
			'info'
		);
	}

	/**
	 * Migration for version 3.7.16.
	 *
	 * The status sync and the 3.7.13 backfill updated each post's newest non-event row,
	 * which for an indexed post is its content_indexing row. Reset those rows and put
	 * the status back on the generation run. Idempotent, so a failed attempt can simply
	 * run again.
	 *
	 * @return bool True when every statement succeeded; false leaves the version unstamped.
	 */
	private function migrate_to_3_7_16() {
		$repaired = AIPS_History_Maintenance_Repository::instance()->repair_generation_statuses();

		if ( $repaired['errors'] > 0 ) {
			$this->logger->log(
				sprintf( 'Migration 3.7.16: %d History repair statement(s) failed; will retry on the next request.', $repaired['errors'] ),
				'error'
			);

			return false;
		}

		$this->logger->log(
			sprintf(
				'Migration 3.7.16: Reset %d content-indexing rows from partial, marked %d runs partial and %d runs completed in History.',
				$repaired['jobs_reset'],
				$repaired['marked_partial'],
				$repaired['marked_completed']
			),
			'info'
		);

		return true;
	}

	/**
	 * Migration for version 3.7.17.
	 *
	 * Adds the record_kind column (via the schema apply) and classifies existing rows as
	 * generation runs or background jobs; everything else stays an event. The 3.7.15
	 * post_type backfill and the 3.7.16 status repair select rows by record_kind, so on a
	 * site upgrading from an older version they ran before any row was classified and
	 * did nothing; run both again here. All three steps are idempotent, so a failed
	 * attempt can simply run again.
	 *
	 * @return bool True when every statement succeeded; false leaves the version unstamped.
	 */
	private function migrate_to_3_7_17() {
		$history = AIPS_History_Maintenance_Repository::instance();

		$classified = $history->backfill_record_kind();
		$post_types = $history->backfill_post_type();
		$repaired   = $history->repair_generation_statuses();

		$errors = (int) $classified['errors'] + (int) $repaired['errors'] + ( false === $post_types ? 1 : 0 );
		if ( $errors > 0 ) {
			$this->logger->log(
				sprintf( 'Migration 3.7.17: %d History statement(s) failed; will retry on the next request.', $errors ),
				'error'
			);

			return false;
		}

		$this->logger->log(
			sprintf(
				'Migration 3.7.17: Classified %d History rows as generation runs and %d as background jobs, backfilled post_type on %d rows, repaired %d run statuses.',
				$classified['generation'],
				$classified['job'],
				$post_types,
				$repaired['jobs_reset'] + $repaired['marked_partial'] + $repaired['marked_completed']
			),
			'info'
		);

		if ( ! empty( $classified['unclassified'] ) ) {
			$listed = array();
			foreach ( $classified['unclassified'] as $method => $count ) {
				$listed[] = sprintf( '%s (%d)', $method, $count );
			}

			$this->logger->log(
				sprintf(
					'Migration 3.7.17: History rows that carry a post were left as events because their creation_method is not a known run, job or event type: %s. If any are generation runs, add them with the aips_generation_run_creation_methods filter and run AIPS_History_Maintenance_Repository::backfill_record_kind().',
					implode( ', ', $listed )
				),
				'warning'
			);
		}

		return true;
	}

	/**
	 * Migration for version 3.6.5.
	 *
	 * Consolidates the legacy single-purpose `aips_post_embeddings` table into
	 * the unified polymorphic `aips_embeddings` table. Backfills existing post
	 * embeddings with post_type resolution and dimension tracking, then drops
	 * the legacy `aips_post_embeddings` table.
	 *
	 * @return void
	 */
	private function migrate_to_3_6_5() {
		global $wpdb;

		$old_table = $wpdb->prefix . 'aips_post_embeddings';
		$new_table = $wpdb->prefix . 'aips_embeddings';

		// Guard: Check if old table exists
		$old_table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_table ) );
		if ( $old_table_exists !== $old_table ) {
			return;
		}

		// Guard: Check if new table exists
		$new_table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new_table ) );
		if ( $new_table_exists !== $new_table ) {
			return;
		}

		// Backfill existing rows from old table into new unified table
		$rows = $wpdb->get_results( "SELECT post_id, embedding, updated_at, created_at FROM `{$old_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! empty( $rows ) ) {
			$now = AIPS_DateTime::now()->timestamp();

			foreach ( $rows as $row ) {
				$post_id = absint( $row->post_id );
				if ( ! $post_id ) {
					continue;
				}

				// Check if already in new table
				$existing = $wpdb->get_var( $wpdb->prepare(
					"SELECT id FROM `{$new_table}` WHERE object_type = 'post' AND object_id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$post_id
				) );

				if ( ! $existing ) {
					// Resolve post_type from posts table
					$post_type = $wpdb->get_var( $wpdb->prepare(
						"SELECT post_type FROM {$wpdb->posts} WHERE ID = %d LIMIT 1",
						$post_id
					) );
					$post_type = $post_type ? sanitize_key( $post_type ) : 'post';

					// Decode embedding to inspect dimensions
					$vector = json_decode( $row->embedding, true );
					$dims   = ( is_array( $vector ) && ! empty( $vector ) ) ? count( $vector ) : 1536;

					$indexed_at = ! empty( $row->updated_at ) ? (int) $row->updated_at : ( ! empty( $row->created_at ) ? (int) $row->created_at : $now );

					$wpdb->insert(
						$new_table,
						array(
							'object_type'      => 'post',
							'object_post_type' => $post_type,
							'object_id'        => $post_id,
							'content_hash'     => '',
							'embedding'        => $row->embedding,
							'dimensions'       => $dims,
							'model'            => 'text-embedding-3-small',
							'indexed_at'       => $indexed_at,
						),
						array( '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%d' )
					);
				}
			}
		}

		// Drop the legacy table
		$wpdb->query( "DROP TABLE IF EXISTS `{$old_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->logger->log( 'Migration 3.6.5: Consolidated aips_post_embeddings into aips_embeddings and dropped legacy table.', 'info' );
	}

	/**
	 * Migration for version 3.6.7.
	 *
	 * Alters the `embedding` column in `aips_embeddings` to MEDIUMBLOB for
	 * IEEE 754 float32 binary packing (~82% storage reduction) and converts
	 * existing JSON-encoded embeddings to binary blobs using chunked cursor
	 * pagination and server pacing.
	 *
	 * @return void
	 */
	private function migrate_to_3_6_7() {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_embeddings';

		// Guard: Check if table exists
		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table_exists !== $table ) {
			return;
		}

		// 1. Alter column type to MEDIUMBLOB if not already MEDIUMBLOB
		$col_info = $wpdb->get_row( $wpdb->prepare(
			"SHOW COLUMNS FROM `{$table}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'embedding'
		) );

		if ( $col_info && false === stripos( (string) $col_info->Type, 'blob' ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` MODIFY COLUMN `embedding` MEDIUMBLOB NOT NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// 2. Convert existing JSON-encoded embedding rows to binary packed format
		// Processed in paced chunks using indexed cursor pagination (id > $last_id) to prevent memory spikes, timeouts, and table locks
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		$chunk_size         = (int) apply_filters( 'aips_migration_3_6_7_chunk_size', 250 );
		$chunk_size         = max( 10, min( 1000, $chunk_size ) );
		$sleep_microseconds = (int) apply_filters( 'aips_migration_3_6_7_chunk_sleep_us', 250000 ); // 250ms default pacing between chunks
		$last_id            = 0;
		$total_converted    = 0;
		$chunk_count        = 0;

		while ( true ) {
			// Extend PHP execution timer per chunk
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 120 );
			}

			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, embedding FROM `{$table}` WHERE id > %d ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$last_id,
				$chunk_size
			) );

			if ( empty( $rows ) ) {
				break;
			}

			$chunk_count++;
			$chunk_converted = 0;

			foreach ( $rows as $row ) {
				$last_id = (int) $row->id;
				$raw     = (string) $row->embedding;
				$trimmed = ltrim( $raw );

				if ( '' !== $trimmed && ( '[' === $trimmed[0] || '{' === $trimmed[0] ) ) {
					$decoded = json_decode( $trimmed, true );
					if ( is_array( $decoded ) && ! empty( $decoded ) ) {
						$packed = pack( 'f*', ...array_map( 'floatval', array_values( $decoded ) ) );
						$wpdb->update(
							$table,
							array( 'embedding' => $packed ),
							array( 'id' => (int) $row->id ),
							array( '%s' ),
							array( '%d' )
						);
						$chunk_converted++;
						$total_converted++;
					}
				}
			}

			// Host server breathing pause between chunks
			if ( $sleep_microseconds > 0 && count( $rows ) === $chunk_size ) {
				usleep( $sleep_microseconds );
			}
		}

		$this->logger->log(
			sprintf(
				'Migration 3.6.7: Converted %d legacy JSON embeddings to binary float32 across %d chunks (MEDIUMBLOB).',
				$total_converted,
				$chunk_count
			),
			'info'
		);
	}
	/** Guarded attempt-state addition; legacy attempt status remains unknown. @return bool */
	private function migrate_to_3_7_19() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_sources';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return false;
		}
		$schedule_column = $wpdb->get_row( "SHOW COLUMNS FROM `$table` LIKE 'next_fetch_at'" );
		if ( ! $schedule_column ) {
			return false;
		}
		if ( 'YES' !== $schedule_column->Null ) {
			if ( false === $wpdb->query( "ALTER TABLE `$table` MODIFY COLUMN `next_fetch_at` bigint(20) unsigned DEFAULT NULL" ) ) {
				return false;
			}
		}
		$columns = array(
			'last_fetch_attempt_at' => 'bigint(20) unsigned DEFAULT NULL',
			'last_fetch_status' => 'varchar(20) DEFAULT NULL',
			'last_fetch_error' => 'text DEFAULT NULL',
		);
		foreach ( $columns as $column => $definition ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `$table` LIKE %s", $column ) ) ) {
				if ( false === $wpdb->query( "ALTER TABLE `$table` ADD COLUMN `$column` $definition" ) ) {
					return false;
				}
			}
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `$table` LIKE %s", $column ) ) ) {
				return false;
			}
		}
		$schedule_column = $wpdb->get_row( "SHOW COLUMNS FROM `$table` LIKE 'next_fetch_at'" );
		return $schedule_column && 'YES' === $schedule_column->Null;
	}

	/**
	 * Migration to 3.7.20:
	 * Adds composite index `history_type_ts` (history_type_id, timestamp) to `aips_history_log`.
	 *
	 * @return bool
	 */
	private function migrate_to_3_7_20() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_history_log';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			$has_index = $wpdb->get_row(
				"SHOW INDEX FROM `{$table}` WHERE Key_name = 'history_type_ts'"
			);
			if ( ! $has_index ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD KEY history_type_ts (history_type_id, timestamp)" );
			}
		}

		return true;
	}

	/**
	 * Migration to 3.8.3:
	 * Ensures multi-factor columns and index exist on `aips_affiliate_links`,
	 * and `affiliate_link_override_id` exists on `aips_templates` and `aips_authors`.
	 *
	 * @return bool
	 */
	private function migrate_to_3_8_3(): bool {
		global $wpdb;

		$aff_table = $wpdb->prefix . 'aips_affiliate_links';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $aff_table ) ) === $aff_table ) {
			$columns = array(
				'keywords'           => 'text DEFAULT NULL',
				'category_ids'       => 'text DEFAULT NULL',
				'prompt_guidance'    => 'text DEFAULT NULL',
				'is_global_fallback' => 'tinyint(1) NOT NULL DEFAULT 0',
			);
			foreach ( $columns as $column => $def ) {
				$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$aff_table}` LIKE %s", $column ) );
				if ( ! $exists ) {
					$wpdb->query( "ALTER TABLE `{$aff_table}` ADD COLUMN `{$column}` {$def}" );
				}
			}
			$has_fallback_idx = $wpdb->get_row(
				"SHOW INDEX FROM `{$aff_table}` WHERE Key_name = 'is_global_fallback'"
			);
			if ( ! $has_fallback_idx ) {
				$wpdb->query( "ALTER TABLE `{$aff_table}` ADD KEY is_global_fallback (is_global_fallback)" );
			}
		}

		$tpl_table = $wpdb->prefix . 'aips_templates';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tpl_table ) ) === $tpl_table ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$tpl_table}` LIKE %s", 'affiliate_link_override_id' ) ) ) {
				$wpdb->query( "ALTER TABLE `{$tpl_table}` ADD COLUMN `affiliate_link_override_id` bigint(20) DEFAULT 0" );
			}
		}

		$author_table = $wpdb->prefix . 'aips_authors';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $author_table ) ) === $author_table ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$author_table}` LIKE %s", 'affiliate_link_override_id' ) ) ) {
				$wpdb->query( "ALTER TABLE `{$author_table}` ADD COLUMN `affiliate_link_override_id` bigint(20) DEFAULT 0" );
			}
		}

		return true;
	}

	/**
	 * Migration for version 3.8.4.
	 *
	 * Adds `last_success_run` to `aips_schedule` so successful generations are
	 * tracked separately from attempted runs.
	 *
	 * @return bool
	 */
	private function migrate_to_3_8_4(): bool {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_schedule';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return false;
		}

		$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'last_success_run' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $exists ) {
			if ( false === $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `last_success_run` bigint(20) unsigned NOT NULL DEFAULT 0 AFTER `last_run`" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
				return false;
			}
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'last_success_run' ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return false;
			}
		}

		return true;
	}

	/**
	 * Migration for version 3.8.5.
	 *
	 * Adds `attempts`, `last_error`, and `status_attempts_id` index to `aips_author_topics`
	 * so deterministically failing topics sink and stop retrying after max attempts.
	 *
	 * @return bool
	 */
	private function migrate_to_3_8_5(): bool {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_author_topics';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return false;
		}

		$columns = array(
			'attempts'   => 'ADD COLUMN `attempts` int unsigned NOT NULL DEFAULT 0 AFTER `metadata`',
			'last_error' => 'ADD COLUMN `last_error` text DEFAULT NULL AFTER `attempts`',
		);
		foreach ( $columns as $column => $add_clause ) {
			$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( $column ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $exists && false === $wpdb->query( "ALTER TABLE `{$table}` {$add_clause}" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
				return false;
			}
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( $column ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return false;
			}
		}

		$has_idx = $wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'status_attempts_id'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $has_idx ) {
			if ( false === $wpdb->query( "ALTER TABLE `{$table}` ADD KEY status_attempts_id (status, attempts, id)" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
				return false;
			}
			if ( ! $wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'status_attempts_id'" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return false;
			}
		}

		return true;
	}

	/**
	 * Migration for version 3.8.6.
	 *
	 * Installs the `aips_schedule_missed_runs` ledger table and syncs recurring
	 * WP-Cron schedules so `aips_missed_runs_sweep` is registered on upgrades.
	 *
	 * @return bool
	 */
	private function migrate_to_3_8_6(): bool {
		$install_result = AIPS_DB_Manager::install_tables(false);
		if ( is_wp_error( $install_result ) ) {
			return false;
		}

		if ( class_exists( 'AIPS_Cron_Manager' ) ) {
			( new AIPS_Cron_Manager() )->sync_recurring_schedules();
		}

		return true;
	}

	/**
	 * Upgrade to 3.9.0: Affiliate Links v2 columns, Ad Configuration System,
	 * Unified Monetization Blocks, and Attribution tables.
	 *
	 * @return bool
	 */
	private function migrate_to_3_9_0(): bool {
		global $wpdb;

		$aff_table = $wpdb->prefix . 'aips_affiliate_links';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $aff_table ) ) === $aff_table ) {
			$columns = array(
				'promo_code'        => 'varchar(100) DEFAULT NULL',
				'preferred_anchors' => 'text DEFAULT NULL',
				'injection_mode'    => "varchar(32) NOT NULL DEFAULT 'hybrid'",
				'cloak_slug'        => 'varchar(191) DEFAULT NULL',
			);
			foreach ( $columns as $column => $def ) {
				if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$aff_table}` LIKE %s", $column ) ) ) {
					$wpdb->query( "ALTER TABLE `{$aff_table}` ADD COLUMN `{$column}` {$def}" );
				}
			}
		}

		foreach ( array( 'aips_templates', 'aips_schedule' ) as $table_slug ) {
			$table = $wpdb->prefix . $table_slug;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
				if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'ad_slot_profile_id' ) ) ) {
					$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `ad_slot_profile_id` bigint(20) unsigned NOT NULL DEFAULT 0" );
				}
			}
		}

		return true;
	}


	/**
	 * Migration for version 3.10.0 (issue #2480).
	 *
	 * Adds offer-level expiry to `aips_affiliate_links`: nullable `expires_at`
	 * (DATETIME, stored in UTC), nullable `fallback_offer_id`, nullable
	 * `expiry_swept_sig` (the offer_expiration job's record of a finished
	 * sweep) and an index on `expires_at`, removes the pre-release
	 * `aips_offer_expiration_cursor` / `aips_offer_expiry_state` options, then
	 * syncs recurring cron schedules so existing installs
	 * register the hourly `aips_process_offer_expirations` hook (activation,
	 * which normally schedules it, is skipped by in-place updates).
	 *
	 * Idempotent: every ALTER is guarded by SHOW COLUMNS / SHOW INDEX and
	 * verified afterwards. Existing rows keep NULL in the new columns, so no offer
	 * expires because of the upgrade.
	 *
	 * @return bool False when a structural change could not be applied, so the
	 *              caller restores the previous version gate and retries.
	 */
	private function migrate_to_3_10_0(): bool {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_affiliate_links';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return false;
		}

		$columns = array(
			'expires_at'        => 'ADD COLUMN `expires_at` datetime NULL DEFAULT NULL AFTER `cloak_slug`',
			'fallback_offer_id' => 'ADD COLUMN `fallback_offer_id` bigint(20) unsigned NULL DEFAULT NULL AFTER `expires_at`',
			'expiry_swept_sig'  => 'ADD COLUMN `expiry_swept_sig` varchar(32) NULL DEFAULT NULL AFTER `fallback_offer_id`',
		);
		foreach ( $columns as $column => $add_clause ) {
			$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( $column ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $exists && false === $wpdb->query( "ALTER TABLE `{$table}` {$add_clause}" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
				return false;
			}
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( $column ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return false;
			}
		}

		$has_idx = $wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'expires_at'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $has_idx ) {
			if ( false === $wpdb->query( "ALTER TABLE `{$table}` ADD KEY expires_at (expires_at)" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
				return false;
			}
			if ( ! $wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'expires_at'" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return false;
			}
		}

		// Pre-release builds kept the expiry sweep's progress in options; the
		// offer_expiration job and the expiry_swept_sig column replace them.
		delete_option( 'aips_offer_expiration_cursor' );
		delete_option( 'aips_offer_expiry_state' );

		if ( class_exists( 'AIPS_Cron_Manager' ) ) {
			( new AIPS_Cron_Manager() )->sync_recurring_schedules();
		}

		return true;
	}


	/**
	 * Migration for version 3.7.24.
	 *
	 * Adds the author featured-image columns (image_prompt,
	 * featured_image_unsplash_keywords, featured_image_media_ids) and confirms
	 * the post-image tables created by install_tables(). Numbered after 3.7.23
	 * because that gate belongs to slug settings. Idempotent: each column and
	 * table is checked with SHOW COLUMNS / SHOW TABLES before any ALTER.
	 *
	 * @return bool
	 */
	private function migrate_to_3_7_24() {
		global $wpdb;

		$authors_table = $wpdb->prefix . 'aips_authors';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $authors_table ) ) !== $authors_table ) {
			return false;
		}

		$author_columns = array(
			'image_prompt'                     => 'text DEFAULT NULL',
			'featured_image_unsplash_keywords' => 'text DEFAULT NULL',
			'featured_image_media_ids'         => 'text DEFAULT NULL',
		);
		foreach ( $author_columns as $column => $definition ) {
			$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$authors_table}` LIKE %s", $wpdb->esc_like( $column ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $exists && false === $wpdb->query( "ALTER TABLE `{$authors_table}` ADD COLUMN `{$column}` {$definition}" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
				return false;
			}
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$authors_table}` LIKE %s", $wpdb->esc_like( $column ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return false;
			}
		}

		$required_tables = array(
			$wpdb->prefix . 'aips_post_images',
			$wpdb->prefix . 'aips_post_images_generated',
		);
		foreach ( $required_tables as $table ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				return false;
			}
		}

		$post_images = $wpdb->prefix . 'aips_post_images';
		$generated   = $wpdb->prefix . 'aips_post_images_generated';
		$required_columns = array(
			$post_images => array( 'entity_type', 'entity_id', 'image_order', 'source', 'placement' ),
			$generated   => array( 'post_id', 'history_id', 'config_image_id', 'image_index', 'attachment_id', 'status' ),
		);
		foreach ( $required_columns as $table => $columns ) {
			foreach ( $columns as $column ) {
				if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( $column ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					return false;
				}
			}
		}

		$this->logger->log( 'Migration 3.7.24: Added author featured-image columns and confirmed post-image tables.', 'info' );

		return true;
	}

	/**
	 * Migration for version 3.7.26.
	 *
	 * Removes the Telemetry and Cache Monitor subsystems:
	 *   1. Drops the subsystem tables (aips_telemetry, aips_cache_index,
	 *      aips_cache_events). They are also removed from get_schema() so the
	 *      Layer-1 dbDelta apply no longer recreates them.
	 *   2. Renames aips_telemetry_prune_interval to aips_db_prune_interval. That
	 *      option drives the recurrence for aips_database_prune_cleanup (history
	 *      logs, orphans — not telemetry alone), so its value is preserved to keep
	 *      the remaining retention cron on the operator's chosen schedule, then the
	 *      prune schedule is resynced so the running event picks up the new option.
	 *   3. Deletes the orphaned Telemetry / Cache Monitor settings.
	 *   4. Clears the aips_cache_monitor_maintenance cron hook.
	 *
	 * Every step is an idempotent IF EXISTS / delete_option / wp_clear_scheduled_hook
	 * no-op once applied and on fresh installs. Returns false if a DROP TABLE
	 * fails so run_upgrade() can leave the stored version unchanged and retry.
	 *
	 * @return bool True when every retired table is gone.
	 */
	private function migrate_to_3_7_26() {
		global $wpdb;

		// 1. Drop the subsystem tables.
		foreach ( array( 'aips_telemetry', 'aips_cache_index', 'aips_cache_events' ) as $table ) {
			$full_table = $wpdb->prefix . $table;
			// Table name cannot be parameterised; it is built from the trusted
			// prefix and a hard-coded literal, so interpolation is safe here.
			$result = $wpdb->query( "DROP TABLE IF EXISTS `{$full_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			if ( false === $result ) {
				$this->logger->log( 'Migration 3.7.26: Failed to drop ' . $full_table . ': ' . $wpdb->last_error, 'error' );
				return false;
			}

			$like          = $wpdb->esc_like( $full_table );
			$still_present = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
			if ( $full_table === $still_present ) {
				$this->logger->log( 'Migration 3.7.26: ' . $full_table . ' still exists after DROP TABLE.', 'error' );
				return false;
			}
		}

		// 2. Preserve the prune-interval value under its new option name. The old
		// option only needs copying when it was explicitly stored; a missing option
		// leaves aips_db_prune_interval on its 'daily' default.
		$sentinel          = '__aips_missing__';
		$legacy_interval   = get_option( 'aips_telemetry_prune_interval', $sentinel );
		$interval_migrated = false;
		if ( $sentinel !== $legacy_interval ) {
			if ( false === get_option( 'aips_db_prune_interval', false ) ) {
				$copied = sanitize_key( (string) $legacy_interval );
				if ( ! in_array( $copied, array( 'daily', 'twicedaily', 'weekly' ), true ) ) {
					$copied = 'daily';
				}
				update_option( 'aips_db_prune_interval', $copied );
				$interval_migrated = true;
			}
			delete_option( 'aips_telemetry_prune_interval' );
		}

		// 3. Delete the orphaned Telemetry / Cache Monitor settings.
		$removed_options = array(
			'aips_enable_telemetry',
			'aips_telemetry_retention_value',
			'aips_telemetry_retention_unit',
			'aips_cache_monitor_enabled',
			'aips_cache_monitor_index_enabled',
			'aips_cache_monitor_metrics_enabled',
			'aips_cache_monitor_event_retention_days',
			'aips_cache_monitor_max_index_entries',
			'aips_cache_monitor_preview_length',
			'aips_cache_monitor_full_value_debug_only',
			'aips_cache_monitor_live_refresh_enabled',
			'aips_cache_monitor_live_refresh_interval',
		);
		foreach ( $removed_options as $option ) {
			delete_option( $option );
		}

		// 4. Clear the Cache Monitor maintenance cron hook.
		wp_clear_scheduled_hook( 'aips_cache_monitor_maintenance' );

		// Resync the remaining database-prune cron so a running event adopts the
		// renamed option. Guarded in case Settings is not loaded in this context.
		if ( $interval_migrated && class_exists( 'AIPS_Settings' ) ) {
			AIPS_Settings::sync_prune_cron_schedule();
		}

		$this->logger->log( 'Migration 3.7.26: Removed Telemetry and Cache Monitor subsystems (tables, options, cron) and renamed the prune-interval option.', 'info' );

		return true;
	}

	/**
	 * Migration for version 3.8.0 (Issue #2390).
	 *
	 * Copies uncompleted rows from wp_aips_bulk_batch_jobs and wp_aips_background_processes
	 * into wp_aips_jobs while retaining the legacy source tables.
	 *
	 * @return bool
	 */
	private function migrate_to_3_8_0(): bool {
		global $wpdb;

		$legacy_table = $wpdb->prefix . 'aips_bulk_batch_jobs';
		$jobs_table   = $wpdb->prefix . 'aips_jobs';

		// Ensure target jobs table exists before migrating either legacy source table.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $jobs_table ) ) !== $jobs_table ) {
			return false;
		}

		$has_bulk_table = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $legacy_table ) ) === $legacy_table );
		$active_rows    = $has_bulk_table
			? $wpdb->get_results( "SELECT * FROM `{$legacy_table}` WHERE `status` IN ('pending', 'processing', 'paused')" )
			: array();

		if ( ! empty( $active_rows ) ) {
			foreach ( $active_rows as $row ) {
				// Auto-link runs shared the legacy bulk table but are driven by
				// AIPS_Autolink_Run_Service on its own tick hook, keyed by job_id.
				// They must keep their type and ID, never become bulk generation.
				if ( AIPS_Autolink_Run_Service::JOB_TYPE === $row->job_type ) {
					if ( ! $this->copy_legacy_autolink_run( $jobs_table, $row ) ) {
						return false;
					}
					continue;
				}

				$job_type = ( 'review_publish' === $row->job_type )
					? 'bulk_post_publish'
					: 'bulk_post_generation';

				$items   = json_decode( $row->items_json, true );
				$options = json_decode( $row->options_json, true );

				$job_id = (string) $row->job_id;
				if ( strlen( $job_id ) > 36 ) {
					$payload_legacy_id = $job_id;
					$job_id            = wp_generate_uuid4();
				} else {
					$payload_legacy_id = '';
				}

				$payload = array_merge(
					is_array( $options ) ? $options : array(),
					array(
						'items'          => is_array( $items ) ? $items : array(),
						'strategy'       => $row->job_type,
						'queue_job_type' => $row->job_type,
					)
				);
				if ( '' !== $payload_legacy_id ) {
					$payload['legacy_job_id'] = $payload_legacy_id;
				}

				$status = ( 'processing' === $row->status || 'running' === $row->status ) ? 'pending' : $row->status;

				$replaced = $wpdb->replace(
					$jobs_table,
					array(
						'job_id'       => $job_id,
						'job_type'     => $job_type,
						'group_name'   => 'aips-bulk-batch',
						'status'       => $status,
						'total'        => (int) $row->total,
						'processed'    => (int) $row->processed,
						'failed'       => 0,
						'cursor_id'    => (int) $row->processed,
						'payload_json' => wp_json_encode( $payload ),
						'max_retries'  => 3,
						'created_at'   => (int) $row->created_at,
						'updated_at'   => (int) $row->updated_at,
					)
				);

				if ( false === $replaced ) {
					$this->logger->log(
						sprintf( 'migrate_to_3_8_0: failed to copy bulk job %s', (string) $row->job_id ),
						'error'
					);
					return false;
				}

				if ( 'pending' === $status ) {
					$this->schedule_migrated_job( $job_id );
				}
			}

			$this->logger->log(
				sprintf( 'migrate_to_3_8_0: migrated %d active rows from %s to %s', count( $active_rows ), $legacy_table, $jobs_table ),
				'info'
			);
		}

		if ( ! $this->migrate_background_processes_to_jobs( $jobs_table ) ) {
			return false;
		}

		// NOTE: The legacy tables (`aips_bulk_batch_jobs`, `aips_background_processes`)
		// are intentionally retained in 3.8.0. Data is copied forward into `aips_jobs`
		// above, but the source tables are NOT dropped here so that the new unified job
		// path can be proven in production before the historical data is discarded.
		// A dedicated follow-up migration will drop them once the new path is validated.
		// See the deferred-table-drop decision for #2391.

		return true;
	}

	/**
	 * Copy in-flight background-process rows onto wp_aips_jobs and schedule a tick.
	 *
	 * @param string $jobs_table Prefixed jobs table.
	 * @return bool
	 */
	private function migrate_background_processes_to_jobs( string $jobs_table ): bool {
		global $wpdb;

		$bg_table = $wpdb->prefix . 'aips_background_processes';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $bg_table ) ) !== $bg_table ) {
			return true;
		}

		$known_groups = array(
			'author_topic_embeddings' => AIPS_Job_Registry::GROUP_EMBEDDINGS,
			'internal_links_indexing' => AIPS_Job_Registry::GROUP_EMBEDDINGS,
			'relationships_recompute' => AIPS_Job_Registry::GROUP_INDEXER,
			'link_index_scan'         => AIPS_Job_Registry::GROUP_INDEXER,
		);

		$rows = $wpdb->get_results(
			"SELECT * FROM `{$bg_table}` WHERE `status` IN ('pending', 'running', 'processing', 'paused', 'cooldown', 'waiting_quota')"
		);

		if ( empty( $rows ) ) {
			return true;
		}

		foreach ( $rows as $row ) {
			$key = isset( $row->process_key ) ? (string) $row->process_key : '';
			if ( ! isset( $known_groups[ $key ] ) ) {
				$this->logger->log( sprintf( 'migrate_to_3_8_0: skipping background process %s', $key ), 'info' );
				continue;
			}

			// Idempotency guard: skip if an open job of this type already exists in wp_aips_jobs.
			$existing_open = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT job_id FROM `{$jobs_table}` WHERE job_type = %s AND status IN ('pending', 'running', 'paused') LIMIT 1",
					$key
				)
			);
			if ( ! empty( $existing_open ) ) {
				continue;
			}

			$options = array();
			if ( ! empty( $row->options_json ) ) {
				$decoded = json_decode( $row->options_json, true );
				$options = is_array( $decoded ) ? $decoded : array();
			}

			$status = ( 'paused' === $row->status ) ? 'paused' : 'pending';
			$job_id = wp_generate_uuid4();
			$now    = time();

			$replaced = $wpdb->replace(
				$jobs_table,
				array(
					'job_id'       => $job_id,
					'job_type'     => $key,
					'group_name'   => $known_groups[ $key ],
					'status'       => $status,
					'total'        => isset( $row->total ) ? (int) $row->total : 0,
					'processed'    => isset( $row->processed ) ? (int) $row->processed : 0,
					'failed'       => isset( $row->failed ) ? (int) $row->failed : 0,
					'cursor_id'    => isset( $row->cursor_id ) ? (int) $row->cursor_id : 0,
					'payload_json' => wp_json_encode( $options ),
					'max_retries'  => 3,
					'created_at'   => $now,
					'updated_at'   => $now,
				)
			);

			if ( false === $replaced ) {
				$this->logger->log( sprintf( 'migrate_to_3_8_0: failed to copy background process %s', $key ), 'error' );
				return false;
			}

			if ( 'pending' === $status ) {
				$this->schedule_migrated_job( $job_id );
			}
		}

		return true;
	}

	/**
	 * Queue a migrated job on the unified tick hook.
	 *
	 * @param string $job_id
	 * @return void
	 */
	/**
	 * Copy one in-flight legacy auto-link run onto wp_aips_jobs as an autolink_run job.
	 *
	 * The run's current-state option references the job by ID, so the ID is
	 * kept. No aips_job_tick is scheduled: the run advances on
	 * AIPS_Autolink_Run_Service::TICK_HOOK, which the service re-queues itself.
	 *
	 * @param string $jobs_table Prefixed jobs table.
	 * @param object $row        Legacy aips_bulk_batch_jobs row.
	 * @return bool
	 */
	private function copy_legacy_autolink_run( string $jobs_table, $row ): bool {
		global $wpdb;

		$job_id = (string) $row->job_id;
		if ( strlen( $job_id ) > 36 ) {
			// Cannot keep the ID the run state points at; the service retires the run.
			$this->logger->log( sprintf( 'migrate_to_3_8_0: skipping auto-link run %s (ID too long)', $job_id ), 'info' );
			return true;
		}

		$items   = json_decode( (string) $row->items_json, true );
		$options = json_decode( (string) $row->options_json, true );
		$items   = is_array( $items ) ? array_values( $items ) : array();
		$status  = ( 'paused' === $row->status ) ? AIPS_Job_Record::STATUS_PAUSED : AIPS_Job_Record::STATUS_RUNNING;

		$replaced = $wpdb->replace(
			$jobs_table,
			array(
				'job_id'       => $job_id,
				'job_type'     => AIPS_Autolink_Run_Service::JOB_TYPE,
				'group_name'   => AIPS_Job_Registry::GROUP_INDEXER,
				'status'       => $status,
				'total'        => count( $items ),
				'processed'    => (int) $row->processed,
				'failed'       => 0,
				'cursor_id'    => (int) $row->processed,
				'payload_json' => wp_json_encode(
					array(
						'items' => $items,
						'scope' => ( is_array( $options ) && isset( $options['scope'] ) ) ? (string) $options['scope'] : AIPS_Autolink_Run_Service::SCOPE_ORPHANS,
					)
				),
				'max_retries'  => 0,
				'created_at'   => (int) $row->created_at,
				'updated_at'   => (int) $row->updated_at,
			)
		);

		if ( false === $replaced ) {
			$this->logger->log( sprintf( 'migrate_to_3_8_0: failed to copy auto-link run %s', $job_id ), 'error' );
			return false;
		}

		return true;
	}

	/**
	 * Migration for version 3.8.2.
	 *
	 * Repairs auto-link runs that migrate_to_3_8_0() copied as
	 * bulk_post_generation jobs before it knew about them. Those rows were
	 * ticked by AIPS_Bulk_Generator_Service (failing every item as an unknown
	 * strategy) while the auto-link run state still said "running", so the Link
	 * Report showed a run that could not be paused, cancelled or replaced.
	 *
	 * Each hijacked row gets its autolink_run type and indexer group back, and
	 * its stray aips_job_tick is cleared. The run the Link Report still tracks
	 * is restored as paused at the progress the run itself recorded, so the
	 * admin can resume or cancel it; any other copy is cancelled.
	 *
	 * @return bool
	 */
	private function migrate_to_3_8_2(): bool {
		global $wpdb;

		$jobs_table = $wpdb->prefix . 'aips_jobs';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $jobs_table ) ) !== $jobs_table ) {
			return true;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT job_id, payload_json FROM `{$jobs_table}` WHERE job_type = %s AND payload_json LIKE %s",
				AIPS_Job_Registry::TYPE_BULK_POST_GENERATION,
				'%' . $wpdb->esc_like( AIPS_Autolink_Run_Service::JOB_TYPE ) . '%'
			)
		);

		if ( empty( $rows ) ) {
			return true;
		}

		$current = get_option( AIPS_Autolink_Run_Service::CURRENT_OPTION, array() );
		$current = is_array( $current ) ? $current : array();
		$now     = time();

		foreach ( $rows as $row ) {
			$payload  = json_decode( (string) $row->payload_json, true );
			$payload  = is_array( $payload ) ? $payload : array();
			$strategy = isset( $payload['strategy'] ) ? (string) $payload['strategy'] : ( isset( $payload['queue_job_type'] ) ? (string) $payload['queue_job_type'] : '' );
			if ( AIPS_Autolink_Run_Service::JOB_TYPE !== $strategy ) {
				continue;
			}

			$job_id = (string) $row->job_id;
			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );

			$items      = isset( $payload['items'] ) && is_array( $payload['items'] ) ? array_values( $payload['items'] ) : array();
			$is_current = isset( $current['job_id'], $current['status'] )
				&& $current['job_id'] === $job_id
				&& in_array( $current['status'], array( 'pending', 'running', 'processing', 'paused' ), true );
			$processed  = $is_current ? min( count( $items ), max( 0, (int) ( $current['processed'] ?? 0 ) ) ) : 0;

			$fields = array(
				'job_type'      => AIPS_Autolink_Run_Service::JOB_TYPE,
				'group_name'    => AIPS_Job_Registry::GROUP_INDEXER,
				'status'        => $is_current ? AIPS_Job_Record::STATUS_PAUSED : AIPS_Job_Record::STATUS_CANCELLED,
				'total'         => count( $items ),
				'processed'     => $processed,
				'failed'        => 0,
				'cursor_id'     => $processed,
				'payload_json'  => wp_json_encode(
					array(
						'items' => $items,
						'scope' => isset( $payload['scope'] ) ? (string) $payload['scope'] : AIPS_Autolink_Run_Service::SCOPE_ORPHANS,
					)
				),
				'error_message' => null,
				'attempts'      => 0,
				'max_retries'   => 0,
				'finished_at'   => $is_current ? 0 : $now,
				'updated_at'    => $now,
			);

			if ( false === $wpdb->update( $jobs_table, $fields, array( 'job_id' => $job_id ) ) ) {
				$this->logger->log( sprintf( 'migrate_to_3_8_2: failed to repair auto-link run %s', $job_id ), 'error' );
				return false;
			}
		}

		return true;
	}

	private function schedule_migrated_job( string $job_id ): void {
		if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}

		if ( ! wp_next_scheduled( 'aips_job_tick', array( $job_id ) ) ) {
			wp_schedule_single_event( time(), 'aips_job_tick', array( $job_id ) );
		}
	}

	/**
	 * Migration for version 3.7.22.
	 *
	 * Index consolidation that already shipped on main. Author featured-image
	 * columns and the post-image tables are 3.7.24, above the 3.7.23 slug
	 * migration, so a site stamped 3.7.22 or 3.7.23 still receives them. A
	 * site already stamped 3.7.21 still runs this gate.
	 *
	 * Three storage/efficiency fixes surfaced by a production DB audit:
	 *   1. Consolidates redundant single-column indexes that are left-prefixes of
	 *      existing composites on aips_history and aips_author_topics, and adds
	 *      author_id_status_score so the per-author topic claim no longer
	 *      filesorts on score.
	 *   2. Strips the cached candidate embedding vector out of every
	 *      aips_author_topics.metadata payload — a ~50 KB-per-row float array that
	 *      the duplicate/auto-approval pipeline no longer persists (the vector is
	 *      transient and also lives canonically in aips_embeddings).
	 *   3. Deletes aips_history_log rows whose parent aips_history row is gone.
	 *   4. Clears the aips_embeddings cache group out of aips_cache (~42 MB of
	 *      decoded float arrays that duplicate the compact binary vectors in
	 *      aips_embeddings; the plugin no longer persists them).
	 *
	 * Every step is guarded (covering-index presence / SHOW INDEX / SHOW TABLES)
	 * so it is a safe, idempotent no-op once applied and on fresh installs.
	 *
	 * The latin1 -> utf8mb4 table conversion the audit also surfaced is handled
	 * separately: this site sets DB_CHARSET=latin1, so the latin1 AIPS columns
	 * hold raw UTF-8 bytes and a plain CONVERT TO would double-encode them. That
	 * conversion needs byte-level verification and a DB_CHARSET change, so it is
	 * deliberately out of scope here.
	 *
	 * @return bool
	 */
	private function migrate_to_3_7_22() {
		$this->consolidate_history_indexes();
		$this->consolidate_author_topic_indexes();
		$this->strip_author_topic_metadata_embeddings();
		$this->cleanup_orphaned_history_log();
		$this->cleanup_embeddings_cache();

		return true;
	}

	/**
	 * Drop the decoded-embedding rows from the aips_cache 'aips_embeddings' group.
	 *
	 * These cached ~30 KB float arrays duplicate the compact float32 blobs in
	 * aips_embeddings (~5x larger) and are no longer written by the repository.
	 * Deleting them reclaims the space immediately; anything still needed is
	 * regenerated in-memory on demand. Guarded and safe to re-run.
	 *
	 * @return void
	 */
	private function cleanup_embeddings_cache() {
		global $wpdb;
		$cache = $wpdb->prefix . 'aips_cache';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $cache ) ) !== $cache ) {
			return;
		}

		$deleted = $wpdb->query( $wpdb->prepare(
			"DELETE FROM `{$cache}` WHERE cache_group = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'aips_embeddings'
		) );

		if ( $deleted ) {
			$this->logger->log( sprintf( 'Migration 3.7.22: Cleared %d decoded-embedding rows from the aips_cache embeddings group.', (int) $deleted ), 'info' );
		}
	}

	/**
	 * Drop the redundant single-/multi-column indexes on aips_history that are
	 * left-prefixes of an existing composite.
	 *
	 * @return void
	 */
	private function consolidate_history_indexes() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_history';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		// Redundant index => the composite that makes it a left-prefix. Each is
		// dropped only when its covering composite is present.
		$redundant = array(
			'status'      => 'status_created',
			'template_id' => 'template_created',
			'post_id'     => 'post_status',
		);

		foreach ( $redundant as $index_name => $covering_index ) {
			$this->drop_redundant_index( $table, $index_name, $covering_index );
		}
	}

	/**
	 * Add the (author_id, status, score) covering index on aips_author_topics and
	 * drop the now-redundant author_id / author_id_status / status indexes.
	 *
	 * The covering index lets the per-author topic claim filter and sort from one
	 * index instead of filesorting on score. install_tables() also adds it from
	 * the schema, but it is added here so the drops never depend on dbDelta.
	 *
	 * @return void
	 */
	private function consolidate_author_topic_indexes() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_author_topics';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		$has_new = $wpdb->get_row(
			"SHOW INDEX FROM `{$table}` WHERE Key_name = 'author_id_status_score'" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		);
		if ( ! $has_new ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD KEY author_id_status_score (author_id, status, score)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		}

		$this->drop_redundant_index( $table, 'author_id', 'author_id_status_score' );
		$this->drop_redundant_index( $table, 'author_id_status', 'author_id_status_score' );
		$this->drop_redundant_index( $table, 'status', 'status_score_reviewed' );
	}

	/**
	 * Drop an index, but only once the covering index that replaces it exists.
	 *
	 * @param string $table          Full table name.
	 * @param string $index_name     Index to drop.
	 * @param string $covering_index Index that must be present first.
	 * @return void
	 */
	private function drop_redundant_index( $table, $index_name, $covering_index ) {
		global $wpdb;

		$covering = $wpdb->get_row( $wpdb->prepare(
			"SHOW INDEX FROM `{$table}` WHERE Key_name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$covering_index
		) );
		if ( ! $covering ) {
			return;
		}

		$exists = $wpdb->get_row( $wpdb->prepare(
			"SHOW INDEX FROM `{$table}` WHERE Key_name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$index_name
		) );
		if ( $exists ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `{$index_name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Remove the cached `embedding` vector from existing aips_author_topics
	 * metadata payloads.
	 *
	 * The duplicate/auto-approval pipeline used to persist the full candidate
	 * embedding (a ~1,536-float array, ~50 KB of JSON) in each topic's metadata.
	 * It is transient — only reused within the generating request — and the
	 * canonical vector lives in aips_embeddings, so it is stripped here to reclaim
	 * the space. Only the `embedding` key is removed; every other metadata field
	 * (scores, duplicate flags, approval notes) is preserved. Processed in indexed
	 * id batches and safe to re-run (rows without the key are skipped).
	 *
	 * @return void
	 */
	private function strip_author_topic_metadata_embeddings() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_author_topics';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		$batch_size = 200;
		$last_id    = 0;
		$updated    = 0;

		do {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, metadata FROM `{$table}`
				WHERE id > %d AND metadata LIKE %s
				ORDER BY id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$last_id,
				'%"embedding"%',
				$batch_size
			) );

			foreach ( $rows as $row ) {
				$last_id = (int) $row->id;

				$meta = json_decode( (string) $row->metadata, true );
				if ( ! is_array( $meta ) || ! array_key_exists( 'embedding', $meta ) ) {
					continue;
				}

				unset( $meta['embedding'] );

				$wpdb->update(
					$table,
					array( 'metadata' => wp_json_encode( $meta ) ),
					array( 'id' => (int) $row->id ),
					array( '%s' ),
					array( '%d' )
				);
				++$updated;
			}
		} while ( ! empty( $rows ) );

		if ( $updated ) {
			$this->logger->log( sprintf( 'Migration 3.7.22: Stripped cached embeddings from %d aips_author_topics metadata rows.', $updated ), 'info' );
		}
	}

	/**
	 * Delete aips_history_log rows whose parent aips_history row no longer exists.
	 *
	 * @return void
	 */
	private function cleanup_orphaned_history_log() {
		global $wpdb;
		$log  = $wpdb->prefix . 'aips_history_log';
		$hist = $wpdb->prefix . 'aips_history';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log ) ) !== $log ) {
			return;
		}
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hist ) ) !== $hist ) {
			return;
		}

		$deleted = $wpdb->query(
			"DELETE l FROM `{$log}` l
			LEFT JOIN `{$hist}` h ON h.id = l.history_id
			WHERE h.id IS NULL" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		);

		if ( $deleted ) {
			$this->logger->log( sprintf( 'Migration 3.7.22: Deleted %d orphaned aips_history_log rows.', (int) $deleted ), 'info' );
		}
	}

	/**
	 * Migrate to 3.11.0: campaign container (PR #2308).
	 *
	 * Runs the pivot migration and then the topic-silo column migration. Both
	 * steps are idempotent, so a partial failure retries on the next request.
	 *
	 * @return bool
	 */
	private function migrate_to_3_11_0(): bool {
		return $this->migrate_campaign_templates_pivot()
			&& $this->migrate_campaign_silo_columns()
			&& $this->migrate_schedule_campaign_cursor();
	}

	/**
	 * Campaign container schema (part of 3.11.0):
	 * 1. Ensure aips_campaign_templates exists.
	 * 2. Add directives and default columns to aips_campaigns.
	 * 3. Backfill template-campaign relationships into aips_campaign_templates.
	 * 4. Drop campaign_id from aips_templates.
	 *
	 * @return bool
	 */
	private function migrate_campaign_templates_pivot(): bool {
		global $wpdb;

		$campaigns_table          = $wpdb->prefix . 'aips_campaigns';
		$campaign_templates_table = $wpdb->prefix . 'aips_campaign_templates';
		$templates_table          = $wpdb->prefix . 'aips_templates';

		// Ensure install_tables has created aips_campaign_templates.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $campaign_templates_table ) ) !== $campaign_templates_table ) {
			AIPS_DB_Manager::install_tables(false);
		}

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $campaign_templates_table ) ) !== $campaign_templates_table ) {
			return false;
		}

		// Ensure campaign columns exist.
		$campaign_cols = array(
			'prompt_directives'            => 'text DEFAULT NULL',
			'default_article_structure_id' => 'bigint(20) DEFAULT NULL',
			'default_post_status'          => 'varchar(50) DEFAULT NULL',
			'default_voice_id'             => 'bigint(20) DEFAULT NULL',
			'default_author_id'            => 'bigint(20) DEFAULT NULL',
			'default_categories'           => 'text DEFAULT NULL',
			'default_tags'                 => 'text DEFAULT NULL',
		);

		foreach ( $campaign_cols as $col => $definition ) {
			$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$campaigns_table}` LIKE %s", $col ) );
			if ( ! $exists && false === $wpdb->query( "ALTER TABLE `{$campaigns_table}` ADD COLUMN `{$col}` {$definition}" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return false;
			}
		}

		// Backfill existing template links and drop campaign_id from templates table.
		$has_template_campaign_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$templates_table}` LIKE %s", 'campaign_id' ) );
		if ( $has_template_campaign_col ) {
			// Only backfill templates that point to existing, valid campaigns.
			$backfilled = $wpdb->query( "
				INSERT IGNORE INTO `{$campaign_templates_table}` (campaign_id, template_id, created_at)
				SELECT t.campaign_id, t.id, t.created_at
				FROM `{$templates_table}` t
				INNER JOIN `{$campaigns_table}` c ON c.id = t.campaign_id
				WHERE t.campaign_id IS NOT NULL AND t.campaign_id > 0
			" );
			if ( false === $backfilled ) {
				return false;
			}

			// Verify that every template referencing an existing campaign was successfully migrated.
			$unmigrated_count = (int) $wpdb->get_var( "
				SELECT COUNT(*)
				FROM `{$templates_table}` t
				INNER JOIN `{$campaigns_table}` c ON c.id = t.campaign_id
				LEFT JOIN `{$campaign_templates_table}` ct ON ct.campaign_id = t.campaign_id AND ct.template_id = t.id
				WHERE t.campaign_id IS NOT NULL AND t.campaign_id > 0 AND ct.template_id IS NULL
			" );

			if ( $unmigrated_count > 0 ) {
				$this->logger->log( sprintf( 'migrate_to_3_11_0: backfill verification failed. %d templates not migrated to pivot table', $unmigrated_count ), 'error' );
				return false;
			}

			// Drop index if exists.
			$index_exists = $wpdb->get_row( "SHOW INDEX FROM `{$templates_table}` WHERE Key_name = 'campaign_id'" );
			if ( $index_exists ) {
				if ( false === $wpdb->query( "ALTER TABLE `{$templates_table}` DROP INDEX `campaign_id`" ) ) {
					return false;
				}
			}

			// Drop column.
			if ( false === $wpdb->query( "ALTER TABLE `{$templates_table}` DROP COLUMN `campaign_id`" ) ) {
				return false;
			}
		}

		$this->logger->log( 'migrate_to_3_11_0: campaign container schema migration complete', 'info' );
		return true;
	}

	/**
	 * Campaign topic-silo columns (part of 3.11.0):
	 * Adds silo_enabled, pillar_post_id, pillar_template_id, and pillar_anchor_keywords to aips_campaigns.
	 *
	 * @return bool
	 */
	private function migrate_campaign_silo_columns(): bool {
		global $wpdb;
		$campaigns_table = $wpdb->prefix . 'aips_campaigns';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $campaigns_table ) ) !== $campaigns_table ) {
			return true;
		}

		$cols = array(
			'silo_enabled'           => 'tinyint(1) NOT NULL DEFAULT 0',
			'pillar_post_id'         => 'bigint(20) DEFAULT NULL',
			'pillar_template_id'     => 'bigint(20) DEFAULT NULL',
			'pillar_anchor_keywords' => 'text DEFAULT NULL',
		);

		foreach ( $cols as $col => $definition ) {
			$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$campaigns_table}` LIKE %s", $col ) );
			if ( ! $exists && false === $wpdb->query( "ALTER TABLE `{$campaigns_table}` ADD COLUMN `{$col}` {$definition}" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return false;
			}
		}

		foreach ( array( 'silo_enabled', 'pillar_post_id' ) as $index ) {
			$has_index = $wpdb->get_row( $wpdb->prepare( "SHOW INDEX FROM `{$campaigns_table}` WHERE Key_name = %s", $index ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $has_index && false === $wpdb->query( "ALTER TABLE `{$campaigns_table}` ADD KEY `{$index}` (`{$index}`)" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return false;
			}
		}

		$this->logger->log( 'migrate_to_3_11_0: campaign topic silo columns migration complete', 'info' );
		return true;
	}

	/**
	 * Campaign template rotation (part of 3.11.0): add aips_schedule.campaign_template_cursor,
	 * the index of the campaign template a campaign_rotate schedule uses on its next run.
	 *
	 * @return bool
	 */
	private function migrate_schedule_campaign_cursor(): bool {
		global $wpdb;
		$schedule_table = $wpdb->prefix . 'aips_schedule';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $schedule_table ) ) !== $schedule_table ) {
			return true;
		}

		$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$schedule_table}` LIKE %s", 'campaign_template_cursor' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $exists && false === $wpdb->query( "ALTER TABLE `{$schedule_table}` ADD COLUMN `campaign_template_cursor` int(10) unsigned NOT NULL DEFAULT 0 AFTER `campaign_id`" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return false;
		}

		$this->logger->log( 'migrate_to_3_11_0: schedule campaign template cursor column ready', 'info' );
		return true;
	}

	/**
	 * Drop redundant leftmost-prefix indexes and ensure redirect index option is autoloaded.
	 *
	 * @return bool
	 */
	private function migrate_to_3_11_1() {
		global $wpdb;

		$redundant_indexes = array(
			'aips_history_log'           => array(
				'history_type_id' => 'history_type_ts',
			),
			'aips_campaigns'             => array(
				'is_active' => 'active_archived',
			),
			'aips_campaign_templates'    => array(
				'campaign_id' => 'campaign_template',
			),
			'aips_post_images_generated' => array(
				'post_id' => 'post_status',
			),
		);

		foreach ( $redundant_indexes as $table_slug => $indexes ) {
			$table = $wpdb->prefix . $table_slug;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				continue;
			}
			foreach ( $indexes as $index_name => $covering_index ) {
				$has_index    = $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", $index_name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$has_covering = $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", $covering_index ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $has_index && $has_covering ) {
					$dropped = $wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `{$index_name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					if ( false === $dropped ) {
						$this->logger->log( sprintf( 'migrate_to_3_11_1: failed to drop index %s on %s', $index_name, $table ), 'error' );
						return false;
					}
				}
			}
		}

		// Clean up any orphan option created by the earlier typo and ensure
		// AIPS_Redirects_Service::NATIVE_INDEX_OPTION is autoloaded.
		delete_option( 'aips_redirects_index' );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET autoload = 'yes' WHERE option_name = %s",
				'aips_redirects_native_index'
			)
		);

		$this->logger->log( 'migrate_to_3_11_1: dropped redundant indexes and ensured autoloaded redirect index', 'info' );
		return true;
	}

	/**
	 * Batch the performance-audit index changes on aips_history into a single
	 * ALTER TABLE before dbDelta() runs, avoiding up to 9 separate table scans on
	 * large sites: add the missing indexes, widen post_status with record_kind (the
	 * draft count reads only the index then) and drop campaign_id, a prefix of
	 * campaign_cover.
	 *
	 * When aips_history lacks a target column (older upgrades), dbDelta() adds the
	 * columns and indexes instead. The narrow post_status is dropped first in that
	 * case, because dbDelta() cannot change an existing index.
	 *
	 * The upgrade goes on when this fails, so a failure is logged and retried from
	 * cron, HISTORY_INDEX_MAX_ATTEMPTS times in all.
	 *
	 * @return bool True when indexes are ready or skipped cleanly.
	 */
	public function migrate_performance_audit_indexes(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_history';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return true;
		}

		$existing = array_flip( (array) $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$post_status_columns = (array) $wpdb->get_col( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'post_status'", 4 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$widen_post_status   = $post_status_columns && ! in_array( 'record_kind', $post_status_columns, true );

		$columns = array_flip( (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( array( 'record_kind', 'created_at', 'status', 'creation_method', 'template_id', 'campaign_id', 'author_id', 'post_id' ) as $required_col ) {
			if ( ! isset( $columns[ $required_col ] ) ) {
				$ok = ! $widen_post_status || false !== $wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `post_status`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->record_history_index_result( $ok, $ok ? '' : $wpdb->last_error );
				return $ok;
			}
		}

		$wanted   = array(
			'kind_created_status'  => 'ADD KEY `kind_created_status` (`record_kind`, `created_at`, `status`)',
			'kind_status_template' => 'ADD KEY `kind_status_template` (`record_kind`, `status`, `template_id`)',
			'method_created'       => 'ADD KEY `method_created` (`creation_method`, `created_at`)',
			'campaign_cover'       => 'ADD KEY `campaign_cover` (`campaign_id`, `record_kind`, `status`, `post_id`)',
			'status_method'        => 'ADD KEY `status_method` (`status`, `creation_method`)',
			'kind_status_author'   => 'ADD KEY `kind_status_author` (`record_kind`, `status`, `author_id`, `post_id`)',
			'kind_method_created'  => 'ADD KEY `kind_method_created` (`record_kind`, `creation_method`, `created_at`)',
		);

		$clauses = array();
		foreach ( $wanted as $key_name => $clause ) {
			if ( ! isset( $existing[ $key_name ] ) ) {
				$clauses[] = $clause;
			}
		}

		if ( $widen_post_status ) {
			$clauses[] = 'DROP INDEX `post_status`';
		}
		if ( $widen_post_status || ! $post_status_columns ) {
			$clauses[] = 'ADD KEY `post_status` (`post_id`, `status`, `record_kind`)';
		}
		if ( isset( $existing['campaign_id'] ) ) {
			$clauses[] = 'DROP INDEX `campaign_id`';
		}

		if ( empty( $clauses ) ) {
			$this->record_history_index_result( true );
			return true;
		}

		$alter_body = implode( ', ', $clauses );
		$suppress   = $wpdb->suppress_errors( true );
		$ok         = false !== $wpdb->query( "ALTER TABLE `{$table}` {$alter_body}, ALGORITHM=INPLACE, LOCK=NONE" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $ok ) {
			$ok = false !== $wpdb->query( "ALTER TABLE `{$table}` {$alter_body}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$error = $ok ? '' : $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		$this->record_history_index_result( $ok, $error );

		if ( $ok ) {
			$this->logger->log( sprintf( 'migrate_performance_audit_indexes: applied %d history index change(s) in one ALTER TABLE', count( $clauses ) ), 'info' );
		}

		return $ok;
	}

	/**
	 * Log a failed history index change and schedule another attempt, or clear the record.
	 *
	 * @param bool   $ok    Whether the indexes are in place.
	 * @param string $error Database error of the failed statement.
	 * @return void
	 */
	private function record_history_index_result( bool $ok, string $error = '' ): void {
		if ( $ok ) {
			delete_option( self::HISTORY_INDEX_ATTEMPTS_OPTION );
			return;
		}

		$attempts = (int) get_option( self::HISTORY_INDEX_ATTEMPTS_OPTION, 0 ) + 1;
		update_option( self::HISTORY_INDEX_ATTEMPTS_OPTION, $attempts, false );

		$retry = $attempts < self::HISTORY_INDEX_MAX_ATTEMPTS;
		if ( $retry && ! wp_next_scheduled( self::HISTORY_INDEX_RETRY_HOOK ) ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::HISTORY_INDEX_RETRY_HOOK );
		}

		$this->logger->log(
			sprintf(
				'migrate_performance_audit_indexes: attempt %1$d of %2$d failed: %3$s. %4$s',
				$attempts,
				self::HISTORY_INDEX_MAX_ATTEMPTS,
				'' !== $error ? $error : 'unknown database error',
				$retry ? 'It will be retried in about an hour.' : 'It will not be retried; History queries may be slower.'
			),
			'error'
		);
	}

	/**
	 * Option recording whether aips_history.has_context exists and is usable.
	 */
	const HISTORY_CONTEXT_OPTION = 'aips_history_has_context';

	/**
	 * Drop the "column is ready" record when the history table no longer has the column.
	 *
	 * Call after anything that may have recreated the table (install, reinstall,
	 * SQL import). While the record is wrong, every default History query names a
	 * missing column. Clearing it restores the plain expression at once, and the
	 * scheduled migration adds the column again.
	 *
	 * @return void
	 */
	public static function sync_history_context_state(): void {
		global $wpdb;

		if ( '1' !== (string) get_option( self::HISTORY_CONTEXT_OPTION, '0' ) ) {
			return;
		}

		$table    = $wpdb->prefix . 'aips_history';
		$suppress = $wpdb->suppress_errors( true ); // A missing table counts as a missing column.
		$column   = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'has_context' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( $suppress );
		if ( $column ) {
			return;
		}

		delete_option( self::HISTORY_CONTEXT_OPTION );
		delete_option( self::HAS_CONTEXT_LOCK_OPTION );
		delete_option( self::HAS_CONTEXT_ATTEMPTS_OPTION );

		if ( ! wp_next_scheduled( 'aips_migrate_history_has_context' ) ) {
			wp_schedule_single_event( time() + 5, 'aips_migrate_history_has_context' );
		}
	}

	/**
	 * History "has context" flag (3.12.3).
	 *
	 * The default History list hides rows with no linkage by testing five nullable
	 * columns, which no index can serve. A STORED generated column computes the
	 * same test, and an index over (record_kind, has_context, created_at) lets the
	 * list filter and sort from the index. STORED (rather than VIRTUAL) is used
	 * because MariaDB 10.6 InnoDB has a bug where range + filesort + LEFT JOIN over
	 * an indexed VIRTUAL column can silently return zero rows. Not part of
	 * get_schema(): dbDelta cannot parse generated columns, and older databases
	 * that lack support keep the plain expression (see AIPS_History_Sql::has_context_condition()).
	 *
	 * Runs from the aips_migrate_history_has_context cron event. One lock covers both
	 * ALTERs, and every started run counts as an attempt until one succeeds, so a
	 * failed or timed-out rebuild is tried at most HAS_CONTEXT_MAX_ATTEMPTS times.
	 *
	 * @return bool True when the column and index are ready.
	 */
	public function migrate_to_3_11_3(): bool {
		$attempts = (int) get_option( self::HAS_CONTEXT_ATTEMPTS_OPTION, 0 );
		if ( $attempts >= self::HAS_CONTEXT_MAX_ATTEMPTS ) {
			return false;
		}

		$now = time();
		if ( ! add_option( self::HAS_CONTEXT_LOCK_OPTION, (string) ( $now + HOUR_IN_SECONDS ), '', false ) ) {
			$expires = (int) get_option( self::HAS_CONTEXT_LOCK_OPTION, 0 );
			if ( $expires > $now ) {
				return false;
			}
			update_option( self::HAS_CONTEXT_LOCK_OPTION, (string) ( $now + HOUR_IN_SECONDS ), false );
		}

		try {
			update_option( self::HAS_CONTEXT_ATTEMPTS_OPTION, $attempts + 1, false );
			$ready = $this->build_history_context_column();
			if ( $ready ) {
				delete_option( self::HAS_CONTEXT_ATTEMPTS_OPTION );
			}
			return $ready;
		} finally {
			delete_option( self::HAS_CONTEXT_LOCK_OPTION );
		}
	}

	/**
	 * Add the has_context column and its index. The caller holds the lock.
	 *
	 * @return bool True when both are ready, or when there is no history table.
	 */
	private function build_history_context_column(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_history';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return true;
		}

		$col_info = $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'has_context' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $col_info && false !== stripos( (string) ( $col_info->Extra ?? '' ), 'VIRTUAL' ) ) {
			$suppress = $wpdb->suppress_errors( true );
			if ( $wpdb->get_row( $wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", 'kind_context_created' ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `kind_context_created`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `has_context`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->suppress_errors( $suppress );
			$col_info = $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'has_context' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		if ( ! $col_info ) {
			$suppress = $wpdb->suppress_errors( true );
			$added    = $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `has_context` TINYINT(1) GENERATED ALWAYS AS (creation_method IS NOT NULL OR template_id IS NOT NULL OR topic_id IS NOT NULL OR post_id IS NOT NULL OR author_id IS NOT NULL) STORED" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$error    = $wpdb->last_error; // The checks below reset it.
			$wpdb->suppress_errors( $suppress );

			// A concurrent request may have added it first; only a column that still
			// does not exist means the change failed.
			if ( false === $added && ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'has_context' ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->logger->log( 'migrate_to_3_11_3: could not add has_context (' . $error . '); History list keeps the expression fallback.', 'warning' );
				return false;
			}
		}

		$has_index = $wpdb->get_row( $wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", 'kind_context_created' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $has_index ) {
			$suppress = $wpdb->suppress_errors( true );
			$indexed  = $wpdb->query( "ALTER TABLE `{$table}` ADD KEY `kind_context_created` (`record_kind`, `has_context`, `created_at`)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$error    = $wpdb->last_error; // The check below resets it.
			$wpdb->suppress_errors( $suppress );

			if ( false === $indexed && ! $wpdb->get_row( $wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", 'kind_context_created' ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->logger->log( 'migrate_to_3_11_3: could not index has_context (' . $error . '); History list keeps the expression fallback.', 'warning' );
				return false;
			}
		}

		update_option( self::HISTORY_CONTEXT_OPTION, '1', true );
		$this->logger->log( 'migrate_to_3_11_3: history has_context column ready', 'info' );

		return true;
	}

	/**
	 * Turn the schedules of paused and archived campaigns back on.
	 *
	 * Pausing a campaign used to turn its schedules off and resuming turned them all
	 * on. The campaign itself now holds them back, so without this nothing would run
	 * after resuming a campaign that was paused before the upgrade. Failed and
	 * completed schedules stay off.
	 *
	 * @return bool
	 */
	private function migrate_to_3_12_1(): bool {
		global $wpdb;

		$schedule_table  = $wpdb->prefix . 'aips_schedule';
		$campaigns_table = $wpdb->prefix . 'aips_campaigns';

		foreach ( array( $schedule_table, $campaigns_table ) as $table ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				return true;
			}
		}

		$updated = $wpdb->query(
			"UPDATE `{$schedule_table}` s
			INNER JOIN `{$campaigns_table}` c ON c.id = s.campaign_id
			SET s.is_active = 1
			WHERE s.is_active = 0 AND s.status = 'active' AND (c.is_active = 0 OR c.is_archived = 1)"
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $updated ) {
			return false;
		}

		AIPS_Schedule_Repository::instance()->flush_cache();
		$this->logger->log( sprintf( 'migrate_to_3_12_1: %d schedule(s) are now held back by their paused campaign', $updated ), 'info' );
		return true;
	}

	/**
	 * Migration for version 3.12.2.
	 *
	 * Adds aips_history.job_id with its index, and origin_json and slice_until on
	 * aips_jobs. Existing history rows keep NULL: their job is not known.
	 *
	 * install_tables() has already run dbDelta, so this normally changes nothing;
	 * it covers columns and the index that dbDelta failed to add. A missing table
	 * is skipped.
	 *
	 * Idempotent: every change is made only when SHOW COLUMNS / SHOW INDEX does
	 * not find it.
	 *
	 * @return bool False when a change could not be applied, so the upgrade retries.
	 */
	private function migrate_to_3_12_2(): bool {
		global $wpdb;

		$columns = array(
			array( 'aips_history', 'job_id', 'ADD COLUMN `job_id` varchar(36) DEFAULT NULL AFTER `correlation_id`' ),
			array( 'aips_jobs', 'origin_json', 'ADD COLUMN `origin_json` text DEFAULT NULL AFTER `result_json`' ),
			array( 'aips_jobs', 'slice_until', 'ADD COLUMN `slice_until` bigint(20) unsigned NOT NULL DEFAULT 0 AFTER `last_tick_at`' ),
		);
		foreach ( $columns as list( $name, $column, $add_clause ) ) {
			$table = $wpdb->prefix . $name;
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( $this->job_link_step_failed( "find table {$table}" ) ) {
				return false;
			}
			if ( $found !== $table ) {
				continue;
			}

			$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( $column ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $this->job_link_step_failed( "look for column {$table}.{$column}" ) ) {
				return false;
			}
			if ( ! $exists ) {
				$altered = $wpdb->query( "ALTER TABLE `{$table}` {$add_clause}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
				if ( $this->job_link_step_failed( "add column {$table}.{$column}", $altered ) ) {
					return false;
				}
			}

			if ( 'job_id' !== $column ) {
				continue;
			}
			$index = $wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'job_id'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $this->job_link_step_failed( "look for index {$table}.job_id" ) ) {
				return false;
			}
			if ( ! $index ) {
				$altered = $wpdb->query( "ALTER TABLE `{$table}` ADD KEY job_id (job_id)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
				if ( $this->job_link_step_failed( "add index {$table}.job_id", $altered ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Whether the last query of the 3.12.2 migration failed; logs which one.
	 *
	 * A failed SHOW returns nothing, like a missing table or column, so only
	 * the database error tells the two apart.
	 *
	 * @param string          $step   What the query was for.
	 * @param int|bool|string $result Result of $wpdb->query(), when it was one.
	 * @return bool
	 */
	private function job_link_step_failed( string $step, $result = true ): bool {
		global $wpdb;

		if ( false !== $result && '' === (string) $wpdb->last_error ) {
			return false;
		}

		$this->logger->log( sprintf( 'Migration 3.12.2: could not %s: %s', $step, $wpdb->last_error ), 'error' );
		return true;
	}

	/**
	 * Migration for version 3.12.4.
	 *
	 * Adds aips_templates.excerpt_prompt when dbDelta has not already done so.
	 * Existing templates keep NULL, which means the standard excerpt prompt.
	 *
	 * @return bool False when the column could not be added, so the upgrade retries.
	 */
	private function migrate_to_3_12_4(): bool {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_templates';
		$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'excerpt_prompt' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( '' !== (string) $wpdb->last_error ) {
			// A failed lookup returns nothing, like a missing column.
			$this->logger->log( sprintf( 'Migration 3.12.4: could not look for %s.excerpt_prompt: %s', $table, $wpdb->last_error ), 'error' );
			return false;
		}
		if ( $exists ) {
			return true;
		}

		if ( false === $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN excerpt_prompt text DEFAULT NULL AFTER subject_policy" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->logger->log( sprintf( 'Migration 3.12.4: could not add %s.excerpt_prompt: %s', $table, $wpdb->last_error ), 'error' );
			return false;
		}

		return true;
	}
}
