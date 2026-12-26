<?php
/**
 * AIPS Job Origin — what started a background job, and how.
 *
 * Stored with the job as small JSON (wp_aips_jobs.origin_json) and described
 * for people on Diagnostics → Background Processes ("Initiated by: …").
 * Only IDs are stored; names are looked up when the job is shown.
 *
 * Jobs created before 3.12.1 have no stored origin. For those, resolve() reads
 * what it can from the payload and leaves the rest out rather than guessing.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Job_Origin {

	const SOURCE_AUTHOR_TOPICS    = 'author_topics';
	const SOURCE_PLANNER          = 'planner';
	const SOURCE_RESEARCH         = 'research';
	const SOURCE_POST_REVIEW      = 'post_review';
	const SOURCE_PROCESSES        = 'background_processes';
	const SOURCE_SIMILARITY_CHECK = 'similarity_check';
	const SOURCE_SCHEDULE         = 'schedule';
	const SOURCE_LINK_REPORT      = 'link_report';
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
			$clean['source'] = sanitize_key( (string) $origin['source'] );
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

		return array_merge( $inferred, $job->get_origin() );
	}

	/**
	 * Describe a job's origin for display.
	 *
	 * @param AIPS_Job_Record $job Job.
	 * @return array{short:string,full:string} `short` for table rows; `full` also
	 *         names the screen and the user. Both are '' when nothing is known.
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
	 * The author, template or schedule a job works for.
	 *
	 * @param array  $origin   Resolved origin.
	 * @param string $job_type Job type slug.
	 * @return string
	 */
	private function describe_entity( array $origin, string $job_type ): string {
		if ( ! empty( $origin['schedule_id'] ) ) {
			/* translators: %s: schedule title. */
			return sprintf( __( 'Schedule: %s', 'ai-post-scheduler' ), $this->get_name( 'schedule', (int) $origin['schedule_id'] ) );
		}

		if ( ! empty( $origin['template_id'] ) ) {
			/* translators: %s: template name. */
			return sprintf( __( 'Template: %s', 'ai-post-scheduler' ), $this->get_name( 'template', (int) $origin['template_id'] ) );
		}

		if ( ! empty( $origin['author_id'] ) ) {
			/* translators: %s: author name. */
			return sprintf( __( 'Author: %s', 'ai-post-scheduler' ), $this->get_name( 'author', (int) $origin['author_id'] ) );
		}

		if ( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS === $job_type ) {
			return __( 'All authors', 'ai-post-scheduler' );
		}

		return '';
	}

	/**
	 * Name of an author, template or schedule, or "#ID" once it is deleted.
	 *
	 * @param string $type author, template or schedule.
	 * @param int    $id   Entity ID.
	 * @return string
	 */
	private function get_name( string $type, int $id ): string {
		$key = $type . ':' . $id;
		if ( isset( $this->names[ $key ] ) ) {
			return $this->names[ $key ];
		}

		$name = '';
		if ( 'author' === $type ) {
			$row  = ( new AIPS_Authors_Repository() )->get_by_id( $id );
			$name = $row && ! empty( $row->name ) ? (string) $row->name : '';
		} elseif ( 'template' === $type ) {
			$row  = ( new AIPS_Template_Repository() )->get_by_id( $id );
			$name = $row && ! empty( $row->name ) ? (string) $row->name : '';
		} else {
			$row  = ( new AIPS_Schedule_Repository() )->get_by_id( $id );
			$name = $row && ! empty( $row->title ) ? (string) $row->title : '';
		}

		$this->names[ $key ] = '' !== $name ? $name : '#' . $id;

		return $this->names[ $key ];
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
			self::SOURCE_AFFILIATE_LINKS  => __( 'Affiliate Links', 'ai-post-scheduler' ),
			self::SOURCE_OFFER_CHECK      => __( 'Hourly offer check', 'ai-post-scheduler' ),
		);

		return isset( $labels[ $source ] ) ? $labels[ $source ] : '';
	}
}
