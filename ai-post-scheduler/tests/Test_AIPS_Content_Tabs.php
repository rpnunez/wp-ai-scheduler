<?php
/**
 * The Content screen queries, renders and loads scripts for the active tab only.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Content_Tabs extends WP_UnitTestCase {

	/** Every script that belongs to some Content tab. */
	const TAB_SCRIPTS = array(
		'aips-admin-generated-posts',
		'aips-admin-post-review',
		'aips-content-indexer-script',
		'aips-consolidation-script',
		'aips-duplicate-review-script',
		'aips-link-report-script',
		'aips-broken-links-script',
		'aips-link-rules-script',
		'aips-redirects-script',
		'aips-silos-script',
	);

	/** @var array */
	private $original_get;

	/** @var string[] */
	private $queries = array();

	public function setUp(): void {
		parent::setUp();
		$this->original_get = $_GET;
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));
		set_current_screen('toplevel_page_aips-generated-posts');
	}

	public function tearDown(): void {
		$_GET = $this->original_get;
		unset($GLOBALS['wp_scripts'], $GLOBALS['wp_styles']);
		set_current_screen('front');
		parent::tearDown();
	}

	/**
	 * Tab key => a string only that tab's markup has, and the scripts it needs.
	 */
	public function tab_provider() {
		$article = array('aips-admin-generated-posts', 'aips-admin-post-review');

		return array(
			'generated posts'     => array('aips-generated-posts', 'name="tab" value="aips-generated-posts"', $article),
			'partial generations' => array('aips-partial-generations', 'id="aips-tmpl-partial-badge"', $article),
			'pending review'      => array('aips-pending-review', 'id="aips-pending-filter-form"', $article),
			'content indexer'     => array('aips-content-indexer', 'id="aips-tmpl-indexer-meter-count"', array('aips-content-indexer-script')),
			'link report'         => array('aips-link-report', 'id="aips-link-report"', array('aips-link-report-script')),
			'broken links'        => array('aips-broken-links', 'id="aips-broken-links"', array('aips-broken-links-script')),
			'link rules'          => array('aips-link-rules', 'id="aips-link-rules"', array('aips-link-rules-script')),
			'redirects'           => array('aips-redirects', 'id="aips-redirects"', array('aips-redirects-script')),
			'silos'               => array('aips-silos', 'id="aips-silos"', array('aips-silos-script')),
			'topic clusters'      => array('aips-content-clusters', 'id="aips-clusters-accordion"', array('aips-content-indexer-script')),
			'cannibalization'     => array('aips-content-cannibalization', 'id="aips-consolidate-modal"', array('aips-content-indexer-script', 'aips-consolidation-script', 'aips-duplicate-review-script')),
			'monetized posts'     => array('aips-monetized-posts', 'aips-monetized-panel-header', array()),
		);
	}

	private function render($tab, array $args = array()) {
		$_GET = array_merge(array('page' => 'aips-generated-posts'), null === $tab ? array() : array('tab' => $tab), $args);

		$this->queries = array();
		$capture       = function($sql) {
			$this->queries[] = $sql;
			return $sql;
		};

		add_filter('query', $capture);
		ob_start();
		try {
			(new AIPS_Generated_Posts_Controller())->render_page();
		} finally {
			$html = ob_get_clean();
			remove_filter('query', $capture);
		}

		return $html;
	}

	private function count_queries($needle) {
		return count(array_filter($this->queries, static function($sql) use ($needle) {
			return false !== strpos($sql, $needle);
		}));
	}

	public function test_provider_covers_every_section_of_the_hub() {
		$hubs = AIPS_Admin_Page_Context::get_canonical_hubs();

		$this->assertEqualsCanonicalizing(
			array_keys($hubs[AIPS_Admin_Page_Context::HUB_CONTENT]['sections']),
			array_column($this->tab_provider(), 0)
		);
	}

	/**
	 * @dataProvider tab_provider
	 */
	public function test_only_the_active_tab_is_rendered($tab, $marker) {
		$html = $this->render($tab);

		// The shared modals after </main> have tab panels of their own.
		$main = substr($html, 0, strpos($html, '</main>'));
		$this->assertSame(1, substr_count($main, 'role="tabpanel"'));
		$this->assertStringContainsString('id="' . $tab . '-tab"', $html);
		$this->assertStringNotContainsString('module is currently unavailable', $html);

		foreach ($this->tab_provider() as $other) {
			if ($other[0] === $tab) {
				$this->assertStringContainsString($marker, $html);
			} else {
				$this->assertStringNotContainsString($other[1], $html);
			}
		}
	}

	/**
	 * @dataProvider tab_provider
	 */
	public function test_only_the_active_tab_scripts_are_enqueued($tab, $marker, $expected) {
		$_GET = array('page' => 'aips-generated-posts', 'tab' => $tab);
		unset($GLOBALS['wp_scripts'], $GLOBALS['wp_styles']);

		(new AIPS_Admin_Assets())->enqueue_admin_assets('ai-post-scheduler_page_aips-generated-posts');

		$enqueued = array_values(array_filter(self::TAB_SCRIPTS, static function($handle) {
			return wp_script_is($handle, 'enqueued');
		}));
		$this->assertEqualsCanonicalizing($expected, $enqueued);

		foreach (array('aips-admin-post-review', 'aips-content-indexer-style', 'aips-link-report-style') as $style) {
			$this->assertTrue(wp_style_is($style, 'enqueued'), $style);
		}
	}

	public function test_aliases_and_unknown_tabs_resolve() {
		$cases = array(
			'content-indexer'         => 'aips-content-indexer',
			'content-intelligence'    => 'aips-content-indexer',
			'indexer'                 => 'aips-content-indexer',
			'embeddings'              => 'aips-content-indexer',
			'link-report'             => 'aips-link-report',
			'links'                   => 'aips-link-report',
			'broken-links'            => 'aips-broken-links',
			'broken'                  => 'aips-broken-links',
			'link-rules'              => 'aips-link-rules',
			'rules'                   => 'aips-link-rules',
			'redirects'               => 'aips-redirects',
			'silos'                   => 'aips-silos',
			'silo'                    => 'aips-silos',
			'partial-generations'     => 'aips-partial-generations',
			'partial'                 => 'aips-partial-generations',
			'pending-review'          => 'aips-pending-review',
			'pending'                 => 'aips-pending-review',
			'clusters'                => 'aips-content-clusters',
			'post-clusters'           => 'aips-content-clusters',
			'content-clusters'        => 'aips-content-clusters',
			'cannibalization'         => 'aips-content-cannibalization',
			'content-cannibalization' => 'aips-content-cannibalization',
			'monetized-posts'         => 'aips-monetized-posts',
			'monetized'               => 'aips-monetized-posts',
			'no-such-tab'             => 'aips-generated-posts',
			''                        => 'aips-generated-posts',
		);
		foreach ($cases as $requested => $expected) {
			$_GET['tab'] = $requested;
			$this->assertSame($expected, AIPS_Generated_Posts_Controller::get_active_tab_key(), $requested);
		}

		$_GET['tab'] = array('aips-silos');
		$this->assertSame('aips-generated-posts', AIPS_Generated_Posts_Controller::get_active_tab_key());

		unset($_GET['tab']);
		$this->assertSame('aips-generated-posts', AIPS_Generated_Posts_Controller::get_active_tab_key());
	}

	public function test_an_error_in_a_tab_shows_a_message_and_closes_the_panel() {
		$render_tab = new ReflectionMethod('AIPS_Generated_Posts_Controller', 'render_tab');
		$render_tab->setAccessible(true);

		ob_start();
		$render_tab->invoke(new AIPS_Generated_Posts_Controller(), 'Silos', 'silos.php', static function() {
			throw new RuntimeException('secret detail');
		}, true);
		$html = ob_get_clean();

		$this->assertStringContainsString('The Silos module is currently unavailable', $html);
		$this->assertStringNotContainsString('secret detail', $html);
		$this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
	}

	public function test_generated_posts_search_does_not_scan_post_content_for_offers() {
		$offers = new AIPS_Affiliate_Links_Repository();
		$offers->insert(array('tag' => 'acme', 'label' => 'Acme', 'affiliate_url' => 'https://example.test/acme'));

		// The Monetized Posts scan is the only query that pages through posts by ID.
		$scan = 'p.post_content FROM';

		$this->render('aips-monetized-posts', array('s' => 'needle'));
		$this->assertGreaterThan(0, $this->count_queries($scan), 'The Monetized Posts tab scans.');

		$this->render('aips-generated-posts', array('s' => 'other needle'));
		$this->assertSame(0, $this->count_queries($scan));
	}

	public function test_other_tabs_do_not_query_generation_history_lists() {
		$spy = new class extends AIPS_History_Repository {
			public $calls = array();

			public function get_history($args = array()) {
				$this->calls[] = 'history';
				return parent::get_history($args);
			}

			public function get_partial_generations($args = array()) {
				$this->calls[] = 'partial';
				return parent::get_partial_generations($args);
			}
		};

		$expected = array(
			'aips-generated-posts'     => array('history'),
			'aips-partial-generations' => array('partial'),
			'aips-pending-review'      => array(),
			'aips-redirects'           => array(),
		);
		foreach ($expected as $tab => $calls) {
			$_GET       = array('page' => 'aips-generated-posts', 'tab' => $tab);
			$spy->calls = array();
			$controller = new AIPS_Generated_Posts_Controller();
			$property   = new ReflectionProperty($controller, 'history_repository');
			$property->setAccessible(true);
			$property->setValue($controller, $spy);

			ob_start();
			$controller->render_page();
			ob_end_clean();

			$this->assertSame($calls, $spy->calls, $tab);
		}
	}

	public function test_screen_options_follow_tab_aliases() {
		$_GET = array('page' => 'aips-generated-posts', 'tab' => 'pending-review');

		(new ReflectionClass('AIPS_Admin_Menu'))->newInstanceWithoutConstructor()->setup_content_screen_options();

		$this->assertSame(
			AIPS_Pending_Review_List_Table::PER_PAGE_OPTION,
			get_current_screen()->get_option('per_page', 'option')
		);
	}
}
