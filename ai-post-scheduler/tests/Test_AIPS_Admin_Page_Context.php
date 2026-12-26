<?php
/**
 * Tests for AIPS_Admin_Page_Context
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Admin_Page_Context extends WP_UnitTestCase {

	/**
	 * Test canonical hubs list contains all 8 hubs.
	 */
	public function test_get_canonical_hubs() {
		$hubs = AIPS_Admin_Page_Context::get_canonical_hubs();
		$this->assertIsArray($hubs);
		$this->assertCount(8, $hubs);

		$expected_keys = array(
			AIPS_Admin_Page_Context::HUB_DASHBOARD,
			AIPS_Admin_Page_Context::HUB_AUTOMATIONS,
			AIPS_Admin_Page_Context::HUB_STUDIO,
			AIPS_Admin_Page_Context::HUB_RESEARCH,
			AIPS_Admin_Page_Context::HUB_CONTENT,
			AIPS_Admin_Page_Context::HUB_HISTORY,
			AIPS_Admin_Page_Context::HUB_SETTINGS,
			AIPS_Admin_Page_Context::HUB_DIAGNOSTICS,
		);

		foreach ($expected_keys as $key) {
			$this->assertArrayHasKey($key, $hubs);
			$this->assertNotEmpty($hubs[$key]['label']);
			$this->assertNotEmpty($hubs[$key]['slug']);
		}

		$this->assertSame('templates', $hubs[AIPS_Admin_Page_Context::HUB_STUDIO]['default_tab']);
		$this->assertArrayHasKey('structure-sections', $hubs[AIPS_Admin_Page_Context::HUB_STUDIO]['sections']);
		$this->assertArrayHasKey('aips-broken-links', $hubs[AIPS_Admin_Page_Context::HUB_CONTENT]['sections']);
		$this->assertArrayHasKey('ai-errors', $hubs[AIPS_Admin_Page_Context::HUB_DIAGNOSTICS]['sections']);
	}

	/**
	 * Test resolving root dashboard context.
	 */
	public function test_resolve_root_dashboard_context() {
		$ctx = AIPS_Admin_Page_Context::resolve('ai-post-scheduler');

		$this->assertEquals(AIPS_Admin_Page_Context::HUB_DASHBOARD, $ctx->hub_key);
		$this->assertEquals('Dashboard', $ctx->hub_label);
		$this->assertNotEmpty($ctx->hub_url);
		$this->assertCount(1, $ctx->breadcrumbs);
		$this->assertEquals('Dashboard', $ctx->breadcrumbs[0]['label']);
	}

	/**
	 * Test resolving Automations tab context with breadcrumbs.
	 */
	public function test_resolve_automations_tabs() {
		$ctx = AIPS_Admin_Page_Context::resolve('aips-automations', 'schedules');

		$this->assertEquals(AIPS_Admin_Page_Context::HUB_AUTOMATIONS, $ctx->hub_key);
		$this->assertEquals('schedules', $ctx->section_key);
		$this->assertEquals('Schedules', $ctx->section_label);
		$this->assertCount(2, $ctx->breadcrumbs);
		$this->assertEquals('Automations', $ctx->breadcrumbs[0]['label']);
		$this->assertNotEmpty($ctx->breadcrumbs[0]['url']);
		$this->assertEquals('Schedules', $ctx->breadcrumbs[1]['label']);
		$this->assertEmpty($ctx->breadcrumbs[1]['url']); // Current page unlinked
	}

	/**
	 * Test resolving nested leaf view (e.g. Campaign Wizard).
	 */
	public function test_resolve_leaf_view_wizard() {
		$ctx = AIPS_Admin_Page_Context::resolve('aips-campaign-wizard');

		$this->assertEquals(AIPS_Admin_Page_Context::HUB_AUTOMATIONS, $ctx->hub_key);
		$this->assertEquals('campaigns', $ctx->section_key);
		$this->assertEquals('wizard', $ctx->view_key);
		$this->assertEquals('Campaign Wizard', $ctx->view_label);
		$this->assertCount(3, $ctx->breadcrumbs);
		$this->assertEquals('Automations', $ctx->breadcrumbs[0]['label']);
		$this->assertEquals('Campaigns', $ctx->breadcrumbs[1]['label']);
		$this->assertEquals('Campaign Wizard', $ctx->breadcrumbs[2]['label']);
		$this->assertEmpty($ctx->breadcrumbs[2]['url']);
	}

	/**
	 * Test resolving Studio section context.
	 */
	public function test_resolve_studio_section() {
		$ctx = AIPS_Admin_Page_Context::resolve('aips-studio', 'templates');

		$this->assertEquals(AIPS_Admin_Page_Context::HUB_STUDIO, $ctx->hub_key);
		$this->assertEquals('templates', $ctx->section_key);
		$this->assertEquals('Templates', $ctx->section_label);
		$this->assertSame('', $ctx->context_title, 'Default Studio section should not duplicate the hub title.');
		$this->assertCount(2, $ctx->breadcrumbs);

		$voices = AIPS_Admin_Page_Context::resolve('aips-studio', 'voices');
		$this->assertEquals('Voices', $voices->context_title);
	}

	public function test_settings_sections_include_assistance_and_developers() {
		$hubs = AIPS_Admin_Page_Context::get_canonical_hubs();
		$this->assertArrayHasKey('settings-ai-assistance', $hubs[AIPS_Admin_Page_Context::HUB_SETTINGS]['sections']);
		$this->assertArrayHasKey('settings-developers', $hubs[AIPS_Admin_Page_Context::HUB_SETTINGS]['sections']);

		$engine = AIPS_Admin_Page_Context::resolve('aips-settings', 'settings-ai');
		$this->assertEquals('AI Engine', $engine->section_label);
		$this->assertEquals('AI Engine', $engine->context_title);

		$assist = AIPS_Admin_Page_Context::resolve('aips-settings', 'settings-ai-assistance');
		$this->assertEquals('AI Assistance', $assist->section_label);
		$this->assertEquals('AI Assistance', $assist->context_title);
	}

	/**
	 * Test is_child_page mapping.
	 */
	public function test_is_child_page() {
		$this->assertTrue(AIPS_Admin_Page_Context::is_child_page('aips-schedule', AIPS_Admin_Page_Context::HUB_AUTOMATIONS));
		$this->assertTrue(AIPS_Admin_Page_Context::is_child_page('aips-campaign-wizard', AIPS_Admin_Page_Context::HUB_AUTOMATIONS));
		$this->assertTrue(AIPS_Admin_Page_Context::is_child_page('aips-templates', AIPS_Admin_Page_Context::HUB_STUDIO));
		$this->assertTrue(AIPS_Admin_Page_Context::is_child_page('aips-voices', AIPS_Admin_Page_Context::HUB_STUDIO));
		$this->assertTrue(AIPS_Admin_Page_Context::is_child_page('aips-status', AIPS_Admin_Page_Context::HUB_DIAGNOSTICS));
		$this->assertTrue(AIPS_Admin_Page_Context::is_child_page('aips-logs', AIPS_Admin_Page_Context::HUB_DIAGNOSTICS));
		$this->assertTrue(AIPS_Admin_Page_Context::is_child_page('aips-content-intelligence', AIPS_Admin_Page_Context::HUB_CONTENT));
		$this->assertTrue(AIPS_Admin_Page_Context::is_child_page('aips-post-clusters', AIPS_Admin_Page_Context::HUB_CONTENT));
		$this->assertFalse(AIPS_Admin_Page_Context::is_child_page('aips-templates', AIPS_Admin_Page_Context::HUB_AUTOMATIONS));
		$this->assertFalse(AIPS_Admin_Page_Context::is_child_page('unknown-page', AIPS_Admin_Page_Context::HUB_DIAGNOSTICS));
	}

	public function test_hidden_author_topics_resolves_as_automations_leaf() {
		$ctx = AIPS_Admin_Page_Context::resolve('aips-author-topics');

		$this->assertEquals(AIPS_Admin_Page_Context::HUB_AUTOMATIONS, $ctx->hub_key);
		$this->assertEquals('author-topics', $ctx->section_key);
		$this->assertEquals('author-topics', $ctx->view_key);
		$this->assertEquals("Author's Topic Queue", $ctx->context_title);
	}

	public function test_legacy_status_page_maps_to_system_info() {
		$hubs = AIPS_Admin_Page_Context::get_canonical_hubs();
		$this->assertSame('system-info', $hubs[AIPS_Admin_Page_Context::HUB_DIAGNOSTICS]['child_pages']['aips-status']);

		$ctx = AIPS_Admin_Page_Context::resolve('aips-status');
		$this->assertEquals(AIPS_Admin_Page_Context::HUB_DIAGNOSTICS, $ctx->hub_key);
		$this->assertEquals('system-info', $ctx->section_key);

		$logs = AIPS_Admin_Page_Context::resolve('aips-diagnostics', 'logs');
		$this->assertEquals(AIPS_Admin_Page_Context::HUB_DIAGNOSTICS, $logs->hub_key);
		$this->assertEquals('logs', $logs->section_key);
		$this->assertEquals('Logs', $logs->context_title);
	}

	/**
	 * Test to_header_args export.
	 */
	public function test_to_header_args() {
		$ctx = AIPS_Admin_Page_Context::resolve('aips-automations', 'authors', null, array(
			'summary_items' => array(
				array('label' => 'Total Authors', 'value' => 5, 'type' => 'neutral'),
			),
		));

		$args = $ctx->to_header_args();

		$this->assertIsArray($args);
		$this->assertEquals('Automations', $args['title']);
		$this->assertEquals('Authors', $args['context_title']);
		$this->assertCount(2, $args['breadcrumbs']);
		$this->assertCount(1, $args['summary_items']);
		$this->assertEquals(5, $args['summary_items'][0]['value']);
	}

	/**
	 * Test Automations controller page context resolution across tabs.
	 */
	public function test_automations_controller_get_page_context() {
		$controller = new AIPS_Automations_Controller();

		$tabs = array('schedules', 'campaigns', 'authors', 'sources', 'monetization', 'internal-links', 'taxonomy');

		foreach ($tabs as $tab) {
			$ctx = $controller->get_page_context($tab);
			$this->assertInstanceOf(AIPS_Admin_Page_Context::class, $ctx);
			$this->assertEquals(AIPS_Admin_Page_Context::HUB_AUTOMATIONS, $ctx->hub_key);
			$this->assertEquals($tab, $ctx->section_key);
			$this->assertIsArray($ctx->summary_items);
			$this->assertIsArray($ctx->actions);
		}
	}

	/**
	 * Test Studio controller page context resolution across tabs.
	 */
	public function test_studio_controller_get_page_context() {
		$controller = new AIPS_Studio_Controller();

		$sections = array('', 'launchpad', 'templates', 'voices', 'structures', 'structure-sections', 'post-slices');

		foreach ($sections as $sec) {
			$ctx = $controller->get_page_context($sec);
			$this->assertInstanceOf(AIPS_Admin_Page_Context::class, $ctx);
			$this->assertEquals(AIPS_Admin_Page_Context::HUB_STUDIO, $ctx->hub_key);
			$this->assertIsArray($ctx->summary_items);
			$this->assertIsArray($ctx->actions);
		}
	}

	/**
	 * Hub tab lists derive from the canonical registry in flyout order.
	 */
	public function test_get_hub_tabs_follows_flyout_order() {
		$tabs = AIPS_Admin_Page_Context::get_hub_tabs(AIPS_Admin_Page_Context::HUB_AUTOMATIONS);

		$this->assertSame(
			array('schedules', 'campaigns', 'authors', 'sources', 'monetization', 'internal-links', 'taxonomy'),
			array_keys($tabs)
		);
		$this->assertSame('Recurring generation schedules', $tabs['schedules']['description']);
		$this->assertSame(array(), AIPS_Admin_Page_Context::get_hub_tabs('missing-hub'));
	}

	/**
	 * Controller tab lists come from the registry, not a second copy of labels.
	 */
	public function test_controller_tabs_derive_from_registry() {
		$automations = new AIPS_Automations_Controller();
		$this->assertArrayNotHasKey('author-topics', $automations->get_tabs('schedules'));
		$with_child = $automations->get_tabs('author-topics');
		$this->assertSame(array('schedules', 'campaigns', 'authors', 'author-topics'), array_slice(array_keys($with_child), 0, 4));

		$diagnostics = new AIPS_Diagnostics_Controller();
		$tabs        = $diagnostics->get_tabs();
		$this->assertSame('Logs', $tabs['logs']['label']);
		foreach (array_keys($tabs) as $tab_key) {
			$this->assertTrue(AIPS_Diagnostics_Controller::is_tab_available($tab_key), $tab_key);
		}
	}

	/**
	 * Studio stats are computed only for the requested sections.
	 */
	public function test_studio_stats_are_scoped_to_requested_sections() {
		$controller = new AIPS_Studio_Controller();

		$this->assertSame(array('voices'), array_keys($controller->get_studio_stats(array('voices'))));
		$this->assertSame(array(), $controller->get_studio_stats(array('launchpad')));
		$this->assertSame(
			array('templates', 'voices', 'structures', 'structure-sections', 'post-slices'),
			array_keys($controller->get_studio_stats())
		);
	}

	/**
	 * Studio root and legacy Launchpad requests resolve to Templates.
	 */
	public function test_studio_defaults_to_templates_without_launchpad() {
		$this->assertSame('templates', AIPS_Studio_Controller::get_active_section_key());

		$_GET['tab'] = 'launchpad';
		$this->assertSame('templates', AIPS_Studio_Controller::get_active_section_key());
		unset($_GET['tab']);
	}

	/**
	 * Test is_aips_page identifies canonical hubs, child pages, and standalone pages.
	 */
	public function test_is_aips_page() {
		$this->assertTrue(AIPS_Admin_Page_Context::is_aips_page('ai-post-scheduler'));
		$this->assertTrue(AIPS_Admin_Page_Context::is_aips_page('aips-diagnostics'));
		$this->assertTrue(AIPS_Admin_Page_Context::is_aips_page('aips-settings'));
		$this->assertTrue(AIPS_Admin_Page_Context::is_aips_page('aips-campaign-wizard'));
		$this->assertTrue(AIPS_Admin_Page_Context::is_aips_page('aips-stress-test'));
		$this->assertTrue(AIPS_Admin_Page_Context::is_aips_page('aips-onboarding'));

		$this->assertFalse(AIPS_Admin_Page_Context::is_aips_page(''));
		$this->assertFalse(AIPS_Admin_Page_Context::is_aips_page('edit.php'));
		$this->assertFalse(AIPS_Admin_Page_Context::is_aips_page('other-plugin-page'));
	}

	/**
	 * Test resolve_admin_title builds specific-to-general hierarchies for AIPS routes.
	 */
	public function test_resolve_admin_title_formats_hierarchy() {
		// Hub root pages and hubs on their default tab
		$this->assertSame(
			'Dashboard &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('ai-post-scheduler')
		);
		$this->assertSame(
			'History &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-history')
		);
		$this->assertSame(
			'Settings &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-settings')
		);
		$this->assertSame(
			'Settings &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-settings', 'settings-general')
		);
		$this->assertSame(
			'Diagnostics &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-diagnostics')
		);

		// Non-default hub tabs
		$this->assertSame(
			'Stress Test &lsaquo; Diagnostics &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-diagnostics', 'stress-test')
		);
		$this->assertSame(
			'AI Engine &lsaquo; Settings &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-settings', 'settings-ai')
		);
		$this->assertSame(
			'Logs &lsaquo; Diagnostics &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-diagnostics', 'logs')
		);
		$this->assertSame(
			'Voices &lsaquo; Studio &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-studio', 'voices')
		);
		$this->assertSame(
			'Pending Review &lsaquo; Content &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-generated-posts', 'aips-pending-review')
		);

		// Alias normalization
		$this->assertSame(
			'AI Engine &lsaquo; Settings &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-settings', 'engine')
		);
		$this->assertSame(
			'Monetization &lsaquo; Automations &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-automations', 'affiliate-links')
		);
		$this->assertSame(
			'Insights &lsaquo; Diagnostics &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-diagnostics', 'operations-insights')
		);
		$this->assertSame(
			'Broken Links &lsaquo; Content &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-generated-posts', 'broken-links')
		);

		// Leaf views and standalone pages
		$this->assertSame(
			'Campaign Wizard &lsaquo; Campaigns &lsaquo; Automations &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-campaign-wizard')
		);
		$this->assertSame(
			'Source Data &lsaquo; Automations &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-source-data')
		);
		$this->assertSame(
			'Onboarding Wizard &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-onboarding')
		);

		// Non-AIPS pages return empty string
		$this->assertSame('', AIPS_Admin_Page_Context::resolve_admin_title('other-plugin'));
	}

	/**
	 * Test format_admin_title preserves WordPress's site name suffix and leaves non-AIPS pages untouched.
	 */
	public function test_format_admin_title_preserves_wp_suffix() {
		$formatted = AIPS_Admin_Page_Context::format_admin_title(
			'Diagnostics &lsaquo; DevStackTips &#8212; WordPress',
			'Diagnostics',
			'aips-diagnostics',
			'stress-test'
		);
		$this->assertSame(
			'Stress Test &lsaquo; Diagnostics &lsaquo; AI Post Scheduler &lsaquo; DevStackTips &#8212; WordPress',
			$formatted
		);

		$settings_default = AIPS_Admin_Page_Context::format_admin_title(
			'Settings &lsaquo; DevStackTips &#8212; WordPress',
			'Settings',
			'aips-settings'
		);
		$this->assertSame(
			'Settings &lsaquo; AI Post Scheduler &lsaquo; DevStackTips &#8212; WordPress',
			$settings_default
		);

		$settings_engine = AIPS_Admin_Page_Context::format_admin_title(
			'Settings &lsaquo; DevStackTips &#8212; WordPress',
			'Settings',
			'aips-settings',
			'settings-ai'
		);
		$this->assertSame(
			'AI Engine &lsaquo; Settings &lsaquo; AI Post Scheduler &lsaquo; DevStackTips &#8212; WordPress',
			$settings_engine
		);

		// Hidden null-parent page where WP passes empty $title
		$hidden_page = AIPS_Admin_Page_Context::format_admin_title(
			' &lsaquo; DevStackTips &#8212; WordPress',
			'',
			'aips-campaign-wizard'
		);
		$this->assertSame(
			'Campaign Wizard &lsaquo; Campaigns &lsaquo; Automations &lsaquo; AI Post Scheduler &lsaquo; DevStackTips &#8212; WordPress',
			$hidden_page
		);

		// Non-AIPS page is returned unchanged
		$untouched = AIPS_Admin_Page_Context::format_admin_title(
			'Posts &lsaquo; DevStackTips &#8212; WordPress',
			'Posts',
			'other-plugin'
		);
		$this->assertSame('Posts &lsaquo; DevStackTips &#8212; WordPress', $untouched);
	}

	/**
	 * Test legacy tab aliases rendered by the hub templates also resolve the title.
	 */
	public function test_resolve_admin_title_handles_template_legacy_aliases() {
		$this->assertSame(
			'Content Indexer &lsaquo; Content &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-generated-posts', 'content-intelligence')
		);
		$this->assertSame(
			'Monetization &lsaquo; Settings &lsaquo; AI Post Scheduler',
			AIPS_Admin_Page_Context::resolve_admin_title('aips-settings', 'affiliate')
		);
	}

	/**
	 * Test format_admin_title keeps the localized suffix for RTL locales that use `&rsaquo;`.
	 */
	public function test_format_admin_title_preserves_rtl_suffix() {
		$this->assertSame(
			'AI Engine &lsaquo; Settings &lsaquo; AI Post Scheduler &rsaquo; DevStackTips &#8212; WordPress',
			AIPS_Admin_Page_Context::format_admin_title(
				'Settings &rsaquo; DevStackTips &#8212; WordPress',
				'Settings',
				'aips-settings',
				'settings-ai'
			)
		);
		$this->assertSame(
			'Campaign Wizard &lsaquo; Campaigns &lsaquo; Automations &lsaquo; AI Post Scheduler &rsaquo; DevStackTips &#8212; WordPress',
			AIPS_Admin_Page_Context::format_admin_title(
				' &rsaquo; DevStackTips &#8212; WordPress',
				'',
				'aips-campaign-wizard'
			)
		);
	}

	/**
	 * Localize admin assets for a page and return the decoded aipsAdminL10n object.
	 *
	 * @param string $page Admin page slug.
	 * @return array
	 */
	private function localized_admin_l10n_for_page($page) {
		$previous_scripts = isset($GLOBALS['wp_scripts']) ? $GLOBALS['wp_scripts'] : null;
		$GLOBALS['wp_scripts'] = new WP_Scripts();
		$_GET['page'] = $page;
		try {
			$assets = new AIPS_Admin_Assets();
			$assets->enqueue_admin_assets('admin_page_' . $page);
			$data = (string) wp_scripts()->get_data('aips-admin-script', 'data');
		} finally {
			unset($_GET['page']);
			$GLOBALS['wp_scripts'] = $previous_scripts;
		}

		$this->assertMatchesRegularExpression('/var aipsAdminL10n = (\{.*?\});/s', $data);
		preg_match('/var aipsAdminL10n = (\{.*?\});\n/s', $data . "\n", $matches);
		$decoded = json_decode($matches[1], true);
		$this->assertIsArray($decoded);
		return $decoded;
	}

	/**
	 * Test standalone pages localize their own title instead of falling back to the Dashboard hub.
	 */
	public function test_standalone_onboarding_localizes_own_hub_title() {
		$l10n = $this->localized_admin_l10n_for_page('aips-onboarding');
		$this->assertSame('Onboarding Wizard', $l10n['hubTitle']);
		$this->assertSame(array(), (array) $l10n['sectionLabels']);
	}

	/**
	 * Test hub pages localize section labels so client-side route tabs can retitle the page.
	 */
	public function test_hub_pages_localize_section_labels() {
		$l10n = $this->localized_admin_l10n_for_page('aips-studio');
		$this->assertSame('Studio', $l10n['hubTitle']);
		$this->assertSame('Article Structures', $l10n['sectionLabels']['structures']);
		$this->assertSame('Structure Sections', $l10n['sectionLabels']['structure-sections']);
	}

	/**
	 * Test settings hub covers models, embeddings, monetization, and aliases.
	 */
	public function test_settings_hub_sections_and_aliases() {
		$hubs     = AIPS_Admin_Page_Context::get_canonical_hubs();
		$sections = $hubs[AIPS_Admin_Page_Context::HUB_SETTINGS]['sections'];

		$this->assertArrayHasKey('settings-ai-models', $sections);
		$this->assertSame('Models & Routing', $sections['settings-ai-models']['label']);
		$this->assertSame('dashicons-randomize', $sections['settings-ai-models']['icon']);

		$this->assertArrayHasKey('settings-embeddings', $sections);
		$this->assertSame('Embeddings & Indexing', $sections['settings-embeddings']['label']);
		$this->assertSame('dashicons-networking', $sections['settings-embeddings']['icon']);

		$this->assertArrayHasKey('settings-monetization', $sections);
		$this->assertSame('Monetization', $sections['settings-monetization']['label']);

		$this->assertSame('settings-ai-models', AIPS_Admin_Page_Context::normalize_tab_key(AIPS_Admin_Page_Context::HUB_SETTINGS, 'ai-models'));
		$this->assertSame('settings-ai-models', AIPS_Admin_Page_Context::normalize_tab_key(AIPS_Admin_Page_Context::HUB_SETTINGS, 'models'));
		$this->assertSame('settings-embeddings', AIPS_Admin_Page_Context::normalize_tab_key(AIPS_Admin_Page_Context::HUB_SETTINGS, 'embeddings'));
		$this->assertSame('settings-embeddings', AIPS_Admin_Page_Context::normalize_tab_key(AIPS_Admin_Page_Context::HUB_SETTINGS, 'indexing'));
		$this->assertSame('settings-monetization', AIPS_Admin_Page_Context::normalize_tab_key(AIPS_Admin_Page_Context::HUB_SETTINGS, 'monetization'));
		$this->assertSame('settings-monetization', AIPS_Admin_Page_Context::normalize_tab_key(AIPS_Admin_Page_Context::HUB_SETTINGS, 'affiliate'));

		$models_ctx = AIPS_Admin_Page_Context::resolve('aips-settings', 'ai-models');
		$this->assertSame('settings-ai-models', $models_ctx->section_key);
		$this->assertSame('Models & Routing', $models_ctx->section_label);

		$settings_tabs = AIPS_Admin_Page_Context::get_hub_tabs(AIPS_Admin_Page_Context::HUB_SETTINGS);
		$this->assertArrayHasKey('settings-ai-models', $settings_tabs);
		$this->assertArrayHasKey('settings-embeddings', $settings_tabs);
		$this->assertArrayHasKey('settings-monetization', $settings_tabs);

		$header_args = $models_ctx->to_header_args();
		$this->assertSame(AIPS_Admin_Page_Context::HUB_SETTINGS, $header_args['hub_key']);
		$this->assertSame('settings-ai-models', $header_args['section_key']);
	}

	/**
	 * Test canonical flyout hubs define flyout_groups and short_description values used by get_hub_tabs().
	 */
	public function test_flyout_groups_and_short_descriptions_drive_hub_tabs() {
		$hubs = AIPS_Admin_Page_Context::get_canonical_hubs();
		$flyout_hubs = array(
			AIPS_Admin_Page_Context::HUB_AUTOMATIONS,
			AIPS_Admin_Page_Context::HUB_STUDIO,
			AIPS_Admin_Page_Context::HUB_RESEARCH,
			AIPS_Admin_Page_Context::HUB_CONTENT,
			AIPS_Admin_Page_Context::HUB_DIAGNOSTICS,
		);

		foreach ($flyout_hubs as $hub_key) {
			$this->assertNotEmpty($hubs[$hub_key]['flyout_groups'], "Hub {$hub_key} should define flyout_groups.");
			$tabs = AIPS_Admin_Page_Context::get_hub_tabs($hub_key);
			$this->assertNotEmpty($tabs, "get_hub_tabs({$hub_key}) should return tabs.");
		}

		$studio = $hubs[AIPS_Admin_Page_Context::HUB_STUDIO];
		$this->assertSame('Prompt strategies & generation setup', $studio['sections']['templates']['short_description']);
		$studio_tabs = AIPS_Admin_Page_Context::get_hub_tabs(AIPS_Admin_Page_Context::HUB_STUDIO);
		$this->assertSame('Prompt strategies & generation setup', $studio_tabs['templates']['description']);
		$this->assertSame(
			array('templates', 'voices', 'structures', 'structure-sections', 'post-slices'),
			array_keys($studio_tabs)
		);

		$diag_tabs = AIPS_Admin_Page_Context::get_hub_tabs(AIPS_Admin_Page_Context::HUB_DIAGNOSTICS);
		$this->assertArrayHasKey('ai-errors', $diag_tabs);
		$this->assertArrayHasKey('logs', $diag_tabs);
		$this->assertArrayNotHasKey('telemetry', $diag_tabs);
	}
}
