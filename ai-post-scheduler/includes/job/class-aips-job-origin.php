<?php
/**
 * AIPS Job Origin — what started a background job, and how.
 *
 * Stored with the job as small JSON (wp_aips_jobs.origin_json) and described
 * for people on Diagnostics → Background Processes ("Initiated by: …").
 * Only IDs are stored; names are looked up when the job is shown.
 *
 * Jobs created before 3.12.2 have no stored origin. For those, resolve() reads
 * what it can from the payload and leaves the rest out rather than guessing.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.2
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Job_Origin {

	const SOURCE_AUTHOR_TOPICS    = 'author_topics';
	const SOURCE_PLANNER          = 'planner';
	const SOURCE_RESEARCH         = 'research';
	const SOURCE_POST_REVIEW      = 'post_review';
	const SOURCE_PROCESSES        = 'background_processes';
	const SOURCE_SIMILARITY_CHECK = 'similarity_check';
	const SOURCE_SCHEDULE         = 'schedule';
	const SOURCE_LINK_REPORT      = 'link_report';
	const SOURCE_POST_CLUSTERS    = 'post_clusters';
	const SOURCE_AFFILIATE_LINKS  = 'affiliate_links';
	const SOURCE_OFFER_CHECK      = 'offer_check';

	/** Integer fields an origin may carry. */
	const ID_FIELDS = array( 'user_id', 'author_id', 'template_id', 'schedule_id' );

	/** Bulk strategy => the screen that starts it. */
	const STRATEGY_SOURCES = array(
		'author_topic_post'   => self::SOURCE_AUTHOR_TOPICS,
		'planner_post'        => self::SOURCE_PLANNER,
		'trending_topic_post' => self::SOURCE_RESEARCH,
		'review_publish'      => self::SOURCE_POST_REVIEW,
	);

	/** @var array<string,string> Entity names already looked up, keyed "type:id". */
	private $names = array();

	/**
	 * Clean an origin and fill in how the job was started and by whom.
	 * AIPS_Job_Repository::insert() does this for every job.
	 *
	 * An unknown source is logged and left out: a wrong label must not stop a job.
	 *
	 * @param array $origin Raw origin: `source`, `method` and any of ID_FIELDS.
	 * @return array{method:string,source?:string,user_id?:int,author_id?:int,template_id?:int,schedule_id?:int}
	 */
	public static function normalize( array $origin ): array {
		$method = isset( $origin['method'] ) ? (string) $origin['method'] : '';
		if ( ! in_array( $method, array( AIPS_Generation_Trigger::METHOD_MANUAL, AIPS_Generation_Trigger::METHOD_AUTOMATIC ), true ) ) {
			$method = AIPS_Generation_Trigger::detect_creation_method();
		}

		$clean = array( 'method' => $method );

		if ( ! empty( $origin['source'] ) ) {
			$source = sanitize_key( (string) $origin['source'] );
			if ( '' !== self::get_source_label( $source ) ) {
				$clean['source'] = $source;
			} else {
				( new AIPS_Logger() )->log( sprintf( 'Unknown job source "%s" was not saved. Add it to AIPS_Job_Origin.', $source ), 'warning' );
			}
		}

		if ( empty( $origin['user_id'] ) && AIPS_Generation_Trigger::METHOD_MANUAL === $method ) {
			$origin['user_id'] = get_current_user_id();
		}

		foreach ( self::ID_FIELDS as $field ) {
			if ( ! empty( $origin[ $field ] ) ) {
				$clean[ $field ] = absint( $origin[ $field ] );
			}
		}

		return $clean;
	}

	/**
	 * A job's origin: the stored one, completed from its payload.
	 *
	 * @param AIPS_Job_Record $job Job.
	 * @return array Same shape as normalize(); `method` may be 'unknown'.
	 */
	public static function resolve( AIPS_Job_Record $job ): array {
		$payload  = $job->get_payload();
		$inferred = array( 'method' => AIPS_Generation_Trigger::METHOD_UNKNOWN );

		foreach ( self::ID_FIELDS as $field ) {
			if ( ! empty( $payload[ $field ] ) && is_scalar( $payload[ $field ] ) ) {
				$inferred[ $field ] = absint( $payload[ $field ] );
			}
		}

		$strategy = isset( $payload['strategy'] ) && is_scalar( $payload['strategy'] ) ? (string) $payload['strategy'] : '';
		if ( isset( self::STRATEGY_SOURCES[ $strategy ] ) ) {
			// Bulk runs are only ever started from an admin screen.
			$inferred['source'] = self::STRATEGY_SOURCES[ $strategy ];
			$inferred['method'] = AIPS_Generation_Trigger::METHOD_MANUAL;
			if ( ! empty( $payload['history_meta']['template_id'] ) ) {
				$inferred['template_id'] = absint( $payload['history_meta']['template_id'] );
			}
		} elseif ( ! empty( $inferred['schedule_id'] ) ) {
			$inferred['source'] = self::SOURCE_SCHEDULE;
		} elseif ( AIPS_Autolink_Run_Service::JOB_TYPE === $job->get_job_type() ) {
			$inferred['source'] = self::SOURCE_LINK_REPORT;
		}

		$stored = $job->get_origin();
		if ( isset( $stored['method'] ) && AIPS_Generation_Trigger::METHOD_UNKNOWN === $stored['method'] ) {
			// Stored for jobs started without a user or cron, such as from WP-CLI.
			unset( $stored['method'] );
		}

		return array_merge( $inferred, $stored );
	}

	/**
	 * Load the names that describe() needs for a list of jobs, with one query
	 * per kind of entity instead of one per job.
	 *
	 * @param AIPS_Job_Record[] $jobs Jobs.
	 * @return void
	 */
	public function preload_names( array $jobs ): void {
		$ids = array();
		foreach ( $jobs as $job ) {
			list( $type, $id ) = self::get_entity( self::resolve( $job ) );
			if ( $id > 0 ) {
				$ids[ $type ][] = $id;
			}
		}

		foreach ( $ids as $type => $type_ids ) {
			$this->load_names( $type, $type_ids );
		}
	}

	/**
	 * Describe a job's origin for display.
	 *
	 * @param AIPS_Job_Record $job Job.
	 * @return array{short:string,full:string} `short` for table rows: it leaves out
	 *         the user, and the screen when an author or schedule is named. `full`
	 *         has everything known. Both are '' when nothing is known.
	 */
	public function describe( AIPS_Job_Record $job ): array {
		$origin = self::resolve( $job );
		$entity = $this->describe_entity( $origin, $job->get_job_type() );
		$source = self::get_source_label( isset( $origin['source'] ) ? (string) $origin['source'] : '' );
		$method = '';
		$actor  = '';

		if ( AIPS_Generation_Trigger::METHOD_MANUAL === $origin['method'] ) {
			$method = __( 'Manual', 'ai-post-scheduler' );
			$user   = ! empty( $origin['user_id'] ) ? get_userdata( (int) $origin['user_id'] ) : false;
			$actor  = $user
				/* translators: %s: user display name. */
				? sprintf( __( 'Manual, by %s', 'ai-post-scheduler' ), $user->display_name )
				: $method;
		} elseif ( AIPS_Generation_Trigger::METHOD_AUTOMATIC === $origin['method'] ) {
			$method = __( 'Automatic', 'ai-post-scheduler' );
			$actor  = $method;
		}

		// The author or schedule says enough in a table row; a template does not
		// say which screen the run came from.
		$short_source = ( '' !== $entity && empty( $origin['template_id'] ) ) ? '' : $source;

		return array(
			'short' => implode( ' · ', array_filter( array( $short_source, $entity, $method ), 'strlen' ) ),
			'full'  => implode( ' · ', array_filter( array( $source, $entity, $actor ), 'strlen' ) ),
		);
	}

	/**
	 * The schedule, template or author a job works for; 'All authors' for an
	 * embeddings job without one, '' when there is none.
	 *
	 * @param array  $origin   Resolved origin.
	 * @param string $job_type Job type slug.
	 * @return string
	 */
	private function describe_entity( array $origin, string $job_type ): string {
		list( $type, $id ) = self::get_entity( $origin );

		switch ( $type ) {
			case 'schedule':
				/* translators: %s: schedule title. */
				return sprintf( __( 'Schedule: %s', 'ai-post-scheduler' ), $this->get_name( $type, $id ) );
			case 'template':
				/* translators: %s: template name. */
				return sprintf( __( 'Template: %s', 'ai-post-scheduler' ), $this->get_name( $type, $id ) );
			case 'author':
				/* translators: %s: author name. */
				return sprintf( __( 'Author: %s', 'ai-post-scheduler' ), $this->get_name( $type, $id ) );
		}

		if ( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS === $job_type ) {
			return __( 'All authors', 'ai-post-scheduler' );
		}

		return '';
	}

	/**
	 * The one entity that is shown for an origin.
	 *
	 * @param array $origin Resolved origin.
	 * @return array{0:string,1:int} Type (schedule, template or author) and ID; '' and 0 when there is none.
	 */
	private static function get_entity( array $origin ): array {
		foreach ( array( 'schedule', 'template', 'author' ) as $type ) {
			if ( ! empty( $origin[ $type . '_id' ] ) ) {
				return array( $type, (int) $origin[ $type . '_id' ] );
			}
		}

		return array( '', 0 );
	}

	/**
	 * Name of an author, template or schedule, or "#ID" when it is deleted or has no name.
	 *
	 * @param string $type author, template or schedule.
	 * @param int    $id   Entity ID.
	 * @return string
	 */
	private function get_name( string $type, int $id ): string {
		$key = $type . ':' . $id;
		if ( ! isset( $this->names[ $key ] ) ) {
			$this->load_names( $type, array( $id ) );
		}

		return $this->names[ $key ];
	}

	/**
	 * Look up names and keep them for this request.
	 *
	 * @param string $type author, template or schedule.
	 * @param int[]  $ids  Entity IDs.
	 * @return void
	 */
	private function load_names( string $type, array $ids ): void {
		if ( 'author' === $type ) {
			$found = AIPS_Authors_Repository::instance()->get_names( $ids );
		} elseif ( 'template' === $type ) {
			$found = AIPS_Template_Repository::instance()->get_names( $ids );
		} else {
			$found = AIPS_Schedule_Repository::instance()->get_names( $ids );
		}

		foreach ( $ids as $id ) {
			$this->names[ $type . ':' . $id ] = ! empty( $found[ $id ] ) ? $found[ $id ] : '#' . $id;
		}
	}

	/**
	 * Label for the screen or check that created a job.
	 *
	 * @param string $source One of the SOURCE_* constants.
	 * @return string '' for an unknown source.
	 */
	private static function get_source_label( string $source ): string {
		$labels = array(
			self::SOURCE_AUTHOR_TOPICS    => __( 'Author Topics', 'ai-post-scheduler' ),
			self::SOURCE_PLANNER          => __( 'Planner', 'ai-post-scheduler' ),
			self::SOURCE_RESEARCH         => __( 'Research', 'ai-post-scheduler' ),
			self::SOURCE_POST_REVIEW      => __( 'Pending Review', 'ai-post-scheduler' ),
			self::SOURCE_PROCESSES        => __( 'Background Processes', 'ai-post-scheduler' ),
			self::SOURCE_SIMILARITY_CHECK => __( 'Topic similarity check', 'ai-post-scheduler' ),
			self::SOURCE_SCHEDULE         => __( 'Scheduled run', 'ai-post-scheduler' ),
			self::SOURCE_LINK_REPORT      => __( 'Link Report', 'ai-post-scheduler' ),
			self::SOURCE_POST_CLUSTERS    => __( 'Post Clusters', 'ai-post-scheduler' ),
			self::SOURCE_AFFILIATE_LINKS  => __( 'Affiliate Links', 'ai-post-scheduler' ),
			self::SOURCE_OFFER_CHECK      => __( 'Hourly offer check', 'ai-post-scheduler' ),
		);

		return isset( $labels[ $source ] ) ? $labels[ $source ] : '';
	}
}
