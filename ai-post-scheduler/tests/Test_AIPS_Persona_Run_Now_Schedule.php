<?php
/**
 * Persona Run Now: which next run a manual run leaves behind.
 *
 * A manual run that uses the next scheduled slot must move a future slot
 * forward one interval, while cron and failed runs leave a future slot alone.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Persona_Run_Now_Schedule extends WP_UnitTestCase {

	/**
	 * @var AIPS_Authors_Repository
	 */
	private $authors;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		$this->authors = new AIPS_Authors_Repository();
	}

	/**
	 * Set a private or protected property, including inherited ones.
	 *
	 * @param object $object Object instance.
	 * @param string $name   Property name.
	 * @param mixed  $value  Value.
	 */
	private function set_prop($object, $name, $value) {
		$reflection = new ReflectionClass($object);
		while (!$reflection->hasProperty($name)) {
			$reflection = $reflection->getParentClass();
		}
		$property = $reflection->getProperty($name);
		$property->setAccessible(true);
		$property->setValue($object, $value);
	}

	/**
	 * Insert a Persona with one approved topic.
	 *
	 * @param int $topic_slot Topic stage next run.
	 * @param int $post_slot  Post stage next run.
	 * @return int Author ID.
	 */
	private function create_author($topic_slot, $post_slot) {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'aips_authors',
			array(
				'name'                       => 'Run Now Persona',
				'field_niche'                => 'Technology',
				'topic_generation_frequency' => 'daily',
				'topic_generation_next_run'  => $topic_slot,
				'post_generation_frequency'  => 'weekly',
				'post_generation_next_run'   => $post_slot,
				'is_active'                  => 1,
			)
		);
		$author_id = (int) $wpdb->insert_id;
		$wpdb->insert(
			$wpdb->prefix . 'aips_author_topics',
			array(
				'author_id'    => $author_id,
				'topic_title'  => 'Approved topic',
				'status'       => 'approved',
				'generated_at' => time(),
			)
		);

		return $author_id;
	}

	/**
	 * Unified service whose stages use the real schedulers with stubbed AI output.
	 *
	 * @param mixed $topics_result Topics generator result.
	 * @param mixed $post_result   Post generation result.
	 * @return object
	 */
	private function make_service($topics_result = array(), $post_result = 123) {
		$scheduler = new AIPS_Author_Topics_Scheduler();
		$this->set_prop($scheduler, 'topics_generator', new class($topics_result) {
			private $result;
			public function __construct($result) { $this->result = $result; }
			public function generate_topics($author, $apply_auto_approval = true) { return $this->result; }
		});

		$generator = new AIPS_Author_Post_Generator();
		$this->set_prop($generator, 'generator', new class($post_result) {
			private $result;
			public function __construct($result) { $this->result = $result; }
			public function generate_post($context) { return $this->result; }
		});

		// Blueprints go through the real run_now(), which calls back in for each stage.
		return new class($scheduler, $generator) extends AIPS_Unified_Schedule_Service {
			public $scheduler;
			public $generator;
			public function __construct($scheduler, $generator) {
				parent::__construct();
				$this->scheduler = $scheduler;
				$this->generator = $generator;
			}
			public function run_now($id, $type, $quantity = null, $advance_schedule = true) {
				if (self::TYPE_AUTHOR_TOPIC === $type) {
					return $this->scheduler->generate_now($id, $advance_schedule);
				}
				if (self::TYPE_AUTHOR_POST === $type) {
					$author = (new AIPS_Authors_Repository())->get_by_id($id);
					return $this->generator->generate_posts_for_author($author, $quantity, 'manual', $advance_schedule);
				}
				return parent::run_now($id, $type, $quantity, $advance_schedule);
			}
		};
	}

	/**
	 * Assert both stages' stored next runs.
	 *
	 * @param int $author_id Author ID.
	 * @param int $topic_run Expected topic next run.
	 * @param int $post_run  Expected post next run.
	 */
	private function assert_next_runs($author_id, $topic_run, $post_run) {
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare(
			"SELECT topic_generation_next_run, post_generation_next_run FROM {$wpdb->prefix}aips_authors WHERE id = %d",
			$author_id
		));
		$this->assertSame($topic_run, (int) $row->topic_generation_next_run, 'Topic stage next run');
		$this->assertSame($post_run, (int) $row->post_generation_next_run, 'Post stage next run');
	}

	/**
	 * Types with whether each one runs the topic and post stage.
	 *
	 * @return array
	 */
	public function persona_types() {
		return array(
			'topics'    => array(AIPS_Unified_Schedule_Service::TYPE_AUTHOR_TOPIC, true, false),
			'posts'     => array(AIPS_Unified_Schedule_Service::TYPE_AUTHOR_POST, false, true),
			'blueprint' => array(AIPS_Unified_Schedule_Service::TYPE_BLUEPRINT, true, true),
		);
	}

	/**
	 * @dataProvider persona_types
	 */
	public function test_advancing_run_moves_future_slot_one_interval($type, $runs_topics, $runs_posts) {
		$slot      = time() + 6 * HOUR_IN_SECONDS;
		$author_id = $this->create_author($slot, $slot);

		$this->assertNotWPError($this->make_service()->run_now($author_id, $type));

		$this->assert_next_runs(
			$author_id,
			$slot + ($runs_topics ? DAY_IN_SECONDS : 0),
			$slot + ($runs_posts ? WEEK_IN_SECONDS : 0)
		);
	}

	/**
	 * @dataProvider persona_types
	 */
	public function test_advancing_run_moves_overdue_slot_to_next_future_slot($type, $runs_topics, $runs_posts) {
		// Topics missed two daily slots, posts missed one weekly slot.
		$slot      = time() - DAY_IN_SECONDS - HOUR_IN_SECONDS;
		$author_id = $this->create_author($slot, $slot);

		$this->assertNotWPError($this->make_service()->run_now($author_id, $type));

		$this->assert_next_runs(
			$author_id,
			$slot + ($runs_topics ? 2 * DAY_IN_SECONDS : 0),
			$slot + ($runs_posts ? WEEK_IN_SECONDS : 0)
		);
	}

	/**
	 * @dataProvider persona_types
	 */
	public function test_extra_run_leaves_schedule_unchanged($type) {
		$slot      = time() + 6 * HOUR_IN_SECONDS;
		$author_id = $this->create_author($slot, $slot);

		$this->assertNotWPError($this->make_service()->run_now($author_id, $type, null, false));

		$this->assert_next_runs($author_id, $slot, $slot);
	}

	/**
	 * @dataProvider persona_types
	 */
	public function test_failed_run_keeps_future_slot($type) {
		$slot      = time() + 6 * HOUR_IN_SECONDS;
		$author_id = $this->create_author($slot, $slot);
		$error     = new WP_Error('topic_generation_failed', 'Bad prompt.');

		$this->assertWPError($this->make_service($error, $error)->run_now($author_id, $type));

		$this->assert_next_runs($author_id, $slot, $slot);
	}

	public function test_blueprint_with_failed_posts_only_moves_topics() {
		$slot      = time() + 6 * HOUR_IN_SECONDS;
		$author_id = $this->create_author($slot, $slot);
		$service   = $this->make_service(array(), new WP_Error('generation_failed', 'Bad prompt.'));

		$this->assertWPError($service->run_now($author_id, AIPS_Unified_Schedule_Service::TYPE_BLUEPRINT));

		$this->assert_next_runs($author_id, $slot + DAY_IN_SECONDS, $slot);
	}

	/**
	 * A late duplicate cron slice finds the slot already advanced and must not skip it.
	 */
	public function test_cron_slices_leave_future_slots_unchanged() {
		$slot      = time() + 6 * HOUR_IN_SECONDS;
		$author_id = $this->create_author($slot, $slot);
		$service   = $this->make_service();

		$service->scheduler->process_author_slice($author_id);
		$service->generator->process_author_slice($author_id);

		$this->assert_next_runs($author_id, $slot, $slot);
	}

	/**
	 * The Personas page "Generate Topics" button is not a scheduled run.
	 */
	public function test_generate_topics_button_mode_keeps_future_slot() {
		$slot      = time() + 6 * HOUR_IN_SECONDS;
		$author_id = $this->create_author($slot, $slot);

		$this->make_service()->scheduler->generate_now($author_id, true, true, false);

		$this->assert_next_runs($author_id, $slot, $slot);
	}
}
