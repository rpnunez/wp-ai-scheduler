<?php
/**
 * Tests for the shared admin UI components (cards, filters, scrollable tables).
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Shared_UI_Components extends WP_UnitTestCase {

	/**
	 * @var AIPS_Admin_Assets
	 */
	private $assets;

	public function setUp(): void {
		parent::setUp();

		$admin_id = $this->factory->user->create(array('role' => 'administrator'));
		wp_set_current_user($admin_id);

		$this->assets = new AIPS_Admin_Assets();
	}

	public function tearDown(): void {
		wp_dequeue_style('aips-components-style');
		wp_dequeue_script('aips-filters-script');
		wp_set_current_user(0);
		parent::tearDown();
	}

	/**
	 * Invoke a private enqueue method on the assets class.
	 *
	 * @param string $method Method name.
	 * @return void
	 */
	private function call_private($method) {
		$reflection = new ReflectionMethod('AIPS_Admin_Assets', $method);
		$reflection->setAccessible(true);
		$reflection->invoke($this->assets);
	}

	public function test_global_assets_enqueue_shared_component_stylesheet_after_admin_css() {
		$this->call_private('enqueue_global_assets');

		$this->assertTrue(wp_style_is('aips-components-style', 'enqueued'));

		$style = wp_styles()->registered['aips-components-style'];
		$this->assertContains('aips-admin-style', $style->deps);
		$this->assertContains('aips-design-tokens', $style->deps);
		$this->assertStringContainsString('assets/css/components.css', $style->src);
	}

	public function test_global_assets_enqueue_filters_script_with_localized_label() {
		$this->call_private('enqueue_global_assets');

		$this->assertTrue(wp_script_is('aips-filters-script', 'enqueued'));

		$script = wp_scripts()->registered['aips-filters-script'];
		$this->assertContains('jquery', $script->deps);
		$this->assertStringContainsString('assets/js/filters.js', $script->src);

		$data = $script->extra['data'] ?? '';
		$this->assertStringContainsString('aipsFiltersL10n', $data);
		$this->assertStringContainsString('Filters', $data);
	}

	public function test_history_modal_opener_assets_include_shared_component_stylesheet() {
		$this->call_private('enqueue_history_modal_opener_assets');

		$this->assertTrue(wp_style_is('aips-components-style', 'enqueued'));
	}

	public function test_shared_component_files_exist() {
		$this->assertFileExists(AIPS_PLUGIN_DIR . 'assets/css/components.css');
		$this->assertFileExists(AIPS_PLUGIN_DIR . 'assets/js/filters.js');
	}

	public function test_admin_css_defines_the_base_card_only_once() {
		$css = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/admin.css');

		$this->assertSame(
			1,
			preg_match_all('/^\.aips-card\s*\{/m', $css),
			'.aips-card must be defined once; a second block re-adds margin-bottom and overrides the shared surface.'
		);
	}

	public function test_card_tokens_are_defined_in_design_tokens() {
		$tokens = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/design-tokens.css');

		foreach (array('--aips-card-bg', '--aips-card-radius', '--aips-card-shadow', '--aips-card-pad', '--aips-card-gap', '--aips-card-icon-size', '--aips-touch-target') as $token) {
			$this->assertStringContainsString($token . ':', $tokens, $token . ' must be defined.');
		}
	}

	public function test_components_css_restricts_hover_effects_to_interactive_cards() {
		$css = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/components.css');

		$this->assertStringContainsString('.aips-card--interactive', $css);
		$this->assertDoesNotMatchRegularExpression(
			'/\.aips-stat-card[^{]*:hover[^{]*\{[^}]*translateY/',
			$css,
			'Static stat cards must not lift on hover.'
		);
	}

	public function test_bulk_bar_sticks_on_small_screens_and_status_panels_get_icons() {
		$css = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/components.css');
		$js  = file_get_contents(AIPS_PLUGIN_DIR . 'assets/js/filters.js');

		$this->assertStringContainsString('.is-sticky:is(.aips-panel-toolbar', $css);
		$this->assertStringContainsString('position: fixed;', $css);
		$this->assertStringContainsString('AIPS.BulkBar', $js);
		$this->assertStringContainsString('.aips-status-card .aips-panel-header h2::before', $css);
		$this->assertStringContainsString('.aips-table-scroll > table:not(:has(> thead > tr > .check-column)) :is(th, td):first-child', $css);
	}

	public function test_card_variant_and_state_borders_are_restated_after_the_shared_surface() {
		$css = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/components.css');

		foreach (array('.aips-summary-card.highlight', '.aips-gap-card.priority-medium', '.aips-il-card.is-selected', '.aips-post-card.is-selected') as $selector) {
			$this->assertStringContainsString('.wp-admin ' . $selector, $css, $selector . ' must keep its state border.');
		}
	}

	public function test_bulk_bar_only_counts_row_checkboxes() {
		$js = file_get_contents(AIPS_PLUGIN_DIR . 'assets/js/filters.js');

		$this->assertStringContainsString('rowCheckbox:', $js);
		$this->assertStringNotContainsString("find('input[type=\"checkbox\"]:checked')", $js);
	}

	public function test_ai_errors_table_uses_scroll_container_and_wrapping_log_text() {
		$template = file_get_contents(AIPS_PLUGIN_DIR . 'templates/admin/tab-ai-errors.php');

		$this->assertStringContainsString('aips-table-scroll', $template);
		$this->assertStringNotContainsString('widefat striped fixed', $template);
		$this->assertStringContainsString('aips-log-text--clamp', $template);

		$css = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/admin.css');
		$this->assertDoesNotMatchRegularExpression(
			'/\.aips-ai-error-cell-msg\s*\{[^}]*white-space:\s*nowrap/',
			$css,
			'Error messages must wrap instead of being truncated.'
		);
	}

	/**
	 * Data tables on every page are wrapped in a scroller by JS, and the three page
	 * stylesheets that had no narrow-screen rules now have them.
	 */
	public function test_tables_auto_wrap_and_page_stylesheets_have_mobile_rules() {
		$js = file_get_contents(AIPS_PLUGIN_DIR . 'assets/js/filters.js');
		$this->assertStringContainsString('AIPS.TableScroll', $js);
		$this->assertStringContainsString('AIPS.TableScroll.init()', $js);
		$this->assertStringContainsString("column-primary", $js, 'Core list tables with a primary column keep their own responsive layout.');

		$css = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/components.css');
		$this->assertStringContainsString('.aips-table-scroll--auto', $css);
		$this->assertStringContainsString('.aips-table-scroll--compact', $css, 'Tables with three columns or fewer must not force a minimum width.');
		$this->assertStringContainsString('record.addedNodes', $js, 'The observer must only look at added nodes, not rescan the whole document.');
		$this->assertMatchesRegularExpression('/\.aips-schedules-views\s*\{[^}]*flex-wrap:\s*wrap/', $css, 'The Schedules view switcher must wrap inside its card on phones.');

		$review_css = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/admin-post-review.css');
		$this->assertMatchesRegularExpression('/@media \(max-width: 1080px\)\s*\{[^@]*repeat\(2, minmax\(0, 1fr\)\)[^@]*\.aips-post-card\s*\{\s*min-width: 0;/', $review_css, 'Two-column Pending Review cards must be able to shrink below their content width.');
		$this->assertStringContainsString('.aips-empty-state-actions', $css);

		foreach (array('research.css', 'planner.css', 'campaigns.css') as $file) {
			$content = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/' . $file);
			$this->assertMatchesRegularExpression('/@media \(max-width: 782px\)/', $content, $file . ' needs narrow-screen rules.');
		}
	}

	/**
	 * Tier 2: hub navigation is a single scrollable row on phones and system status
	 * rows stack their value under the label.
	 */
	public function test_hub_nav_is_a_scroll_row_and_status_rows_stack_on_phones() {
		$nav = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/admin-flyout-navigation.css');
		$this->assertMatchesRegularExpression('/\.aips-admin-hub-nav\s*\{[^}]*position:\s*relative;[^}]*overflow-x:\s*auto/s', $nav);
		$this->assertStringNotContainsString('flex-direction: column;', substr($nav, strpos($nav, '@media screen and (max-width: 782px)')), 'Hub nav items must not stack vertically on phones.');

		$css = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/components.css');
		$this->assertStringContainsString('.aips-status-kv-row', $css);

		$js = file_get_contents(AIPS_PLUGIN_DIR . 'assets/js/filters.js');
		$this->assertStringContainsString('AIPS.HubNav.init()', $js);
		$this->assertStringContainsString('getBoundingClientRect().left - nav.getBoundingClientRect().left', $js, 'Active pill position must not rely on offsetLeft.');
		$this->assertStringContainsString('data-aips-scroll-hint', $js, 'Enhancing a nav twice must not double-bind listeners.');
	}

	/**
	 * Tier 3a: Settings tabs scroll as a row and long settings tabs collapse into groups on phones.
	 */
	public function test_settings_rail_scrolls_and_sections_collapse_on_phones() {
		$css = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/components.css');
		$this->assertStringContainsString('.aips-rail-nav {', $css);
		$this->assertStringContainsString('flex-direction: row !important', $css, 'The base rail rules use !important, so the override must too.');
		$this->assertStringContainsString('.aips-settings-section-card.is-collapsed > table.form-table', $css);

		$js = file_get_contents(AIPS_PLUGIN_DIR . 'assets/js/admin-settings.js');
		$this->assertStringContainsString('AIPS.SettingsSections', $js);
		$this->assertStringContainsString('AIPS.SettingsSections.init()', $js);
		$this->assertStringContainsString("aria-expanded", $js);
		$this->assertStringContainsString("addEventListener('invalid'", $js, 'An invalid field in a collapsed section must open it.');
		$this->assertStringContainsString("hasClass('is-collapsible')", $js, 'Re-applying the phone layout must keep sections the user opened.');
	}

	/**
	 * Tier 3b: the Monetization view switcher is one scrollable row on phones.
	 */
	public function test_monetization_view_switcher_scrolls_on_phones() {
		$css = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/components.css');
		$this->assertStringContainsString('.aips-afl-subnav-bar > .aips-btn-group', $css);
		$this->assertStringContainsString('#aips-afl-suggestions-top-actions', $css);

		$js = file_get_contents(AIPS_PLUGIN_DIR . 'assets/js/filters.js');
		$this->assertStringContainsString('.aips-afl-subnav-bar > .aips-btn-group', $js);
	}

	/**
	 * The hub section nav is visible on desktop as well as phones.
	 */
	public function test_hub_nav_is_visible_on_desktop() {
		$css = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/admin-flyout-navigation.css');
		$base = substr($css, strpos($css, '.aips-admin-hub-nav {'), 400);
		$this->assertStringNotContainsString('display: none', $base, 'The hub nav must not be hidden by default.');
		$this->assertStringContainsString('@media screen and (min-width: 783px) and (hover: hover)', $css);
		$desktop = substr($css, strpos($css, '@media screen and (min-width: 783px) and (hover: hover)'), 900);
		$this->assertStringContainsString('border-left: 0', $desktop, 'Wrapped desktop groups must not show a stray divider.');
	}

	/**
	 * Schedules list rows are trimmed a little on phones.
	 */
	public function test_schedules_rows_are_trimmed_on_phones() {
		$css = file_get_contents(AIPS_PLUGIN_DIR . 'assets/css/components.css');
		$this->assertStringContainsString('.aips-schedules-table tbody tr > :is(th, td).column-primary', $css);
	}
}
