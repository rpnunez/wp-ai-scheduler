<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Admin_Assets
 *
 * Handles the enqueueing of admin styles and scripts.
 *
 * @package AI_Post_Scheduler
 */
class AIPS_Admin_Assets {

	/**
	 * Plugin page slug prefix.
	 */
	private const PAGE_PREFIX = 'aips-';

	/**
	 * Main dashboard page slug.
	 */
	private const PAGE_DASHBOARD = 'ai-post-scheduler';

	/**
	 * Dashboard hook suffix.
	 */
	private const HOOK_DASHBOARD = 'toplevel_page_ai-post-scheduler';

	/**
	 * Admin page slugs.
	 */
	private const PAGE_AUTHORS = 'aips-authors';
	private const PAGE_AUTHOR_TOPICS = 'aips-author-topics';
	private const PAGE_POST_SLICES = 'aips-post-slices';
	private const PAGE_TEMPLATES = 'aips-templates';
	private const PAGE_VOICES = 'aips-voices';
	private const PAGE_STRUCTURES = 'aips-structures';
	private const PAGE_SCHEDULE = 'aips-schedule';
	private const PAGE_CAMPAIGNS = 'aips-campaigns';
	private const PAGE_CAMPAIGN_WIZARD = 'aips-campaign-wizard';
	private const PAGE_STUDIO = 'aips-studio';
	private const PAGE_RESEARCH = 'aips-research';
	private const PAGE_GENERATED_POSTS = 'aips-generated-posts';
	private const PAGE_HISTORY = 'aips-history';
	private const PAGE_ONBOARDING = 'aips-onboarding';
	private const PAGE_DIAGNOSTICS = 'aips-diagnostics';
	private const PAGE_AUTOMATIONS = 'aips-automations';
	private const PAGE_DEV_TOOLS = 'aips-dev-tools';
	private const PAGE_STATUS = 'aips-status';
	private const PAGE_TAXONOMY = 'aips-taxonomy';
	private const PAGE_SOURCES = 'aips-sources';
	private const PAGE_SOURCE_DATA = 'aips-source-data';
	private const PAGE_SETTINGS = 'aips-settings';
	private const PAGE_INTERNAL_LINKS = 'aips-internal-links';
	private const PAGE_CONTENT_INTELLIGENCE = 'aips-content-intelligence';
	private const PAGE_POST_CLUSTERS = 'aips-post-clusters';
	private const PAGE_CANNIBALIZATION = 'aips-cannibalization';
	private const PAGE_CONTENT_INDEXER = 'aips-content-indexer';
	private const PAGE_STRESS_TEST    = 'aips-stress-test';

    /**
     * Initialize the class.
     */
    public function __construct() {
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
		add_action('admin_footer', array($this, 'render_admin_flyout_templates'));
        add_filter('style_loader_src', array($this, 'filter_asset_version_for_dev'), 999, 2);
        add_filter('script_loader_src', array($this, 'filter_asset_version_for_dev'), 999, 2);
    }

	/**
	 * Get asset version string.
	 *
	 * Uses file modification timestamp in development mode (WP_DEBUG or SCRIPT_DEBUG)
	 * for instant automatic cache-busting, otherwise falls back to AIPS_VERSION.
	 *
	 * @param string $relative_path Path relative to plugin root (e.g. 'assets/css/admin.css').
	 * @return string|int
	 */
	public static function get_asset_version($relative_path = '') {
		$is_debug = (defined('WP_DEBUG') && WP_DEBUG) || (defined('SCRIPT_DEBUG') && SCRIPT_DEBUG);
		if ($is_debug && !empty($relative_path)) {
			$file = AIPS_PLUGIN_DIR . ltrim($relative_path, '/');
			if (file_exists($file)) {
				return filemtime($file);
			}
			return time();
		}

		return AIPS_VERSION;
	}

	/**
	 * Register the shared AIPS.Templates script (assets/js/templates.js).
	 *
	 * templates.js is a thin shim over WordPress core's `wp.template`, so it
	 * must load with the `wp-util` dependency (which brings Underscore). Every
	 * screen that uses AIPS.Templates (admin pages, the editor, the internal
	 * links panel) registers it through this one method, so the handle,
	 * dependencies and version cannot drift apart. Safe to call repeatedly.
	 *
	 * @return void
	 */
	public static function register_templates_script() {
		$handle = 'aips-templates-script';

		if (wp_script_is($handle, 'registered')) {
			$script = wp_scripts()->query($handle, 'registered');
			if ($script && !in_array('wp-util', (array) $script->deps, true)) {
				$script->deps[] = 'wp-util';
			}
			return;
		}

		wp_register_script(
			$handle,
			AIPS_PLUGIN_URL . 'assets/js/templates.js',
			array('jquery', 'wp-util'),
			self::get_asset_version('assets/js/templates.js'),
			true
		);
	}

	/**
	 * Filter script and style loader URLs to auto-cache-bust in development (WP_DEBUG/SCRIPT_DEBUG).
	 *
	 * @param string $src    The source URL of the enqueued style or script.
	 * @param string $handle The style or script handle.
	 * @return string
	 */
	public function filter_asset_version_for_dev($src, $handle) {
		$is_debug = (defined('WP_DEBUG') && WP_DEBUG) || (defined('SCRIPT_DEBUG') && SCRIPT_DEBUG);
		if (!$is_debug || empty($src)) {
			return $src;
		}

		if (strpos($handle, 'aips-') === 0 || strpos($src, 'ai-post-scheduler/assets/') !== false) {
			$parsed = wp_parse_url($src);
			if (!empty($parsed['path']) && preg_match('#ai-post-scheduler/(assets/.+)$#', $parsed['path'], $matches)) {
				$rel_file = $matches[1];
				$full_file = AIPS_PLUGIN_DIR . $rel_file;
				if (file_exists($full_file)) {
					return add_query_arg('ver', (string) filemtime($full_file), remove_query_arg('ver', $src));
				}
			}
			return add_query_arg('ver', (string) time(), remove_query_arg('ver', $src));
		}

		return $src;
	}

    /**
     * Enqueue admin styles and scripts.
     *
     * Loads CSS and JS assets only on plugin-specific pages.
     *
     * @param string $hook The current admin page hook.
	 * @return void
	 */
	public function enqueue_admin_assets($hook) {
        $page = $this->get_current_page_slug();
		$this->enqueue_admin_flyout_assets($hook, $page);

        if (!$this->is_plugin_admin_page($hook, $page)) {
            if ($this->is_native_post_admin_page($hook)) {
                $this->enqueue_history_modal_opener_assets();
                if ('edit.php' === $hook) {
                    $this->enqueue_ai_edit_assets();
                }
            }
			return;
		}

		$this->enqueue_global_assets();

        if ($this->hook_contains($hook, self::HOOK_DASHBOARD) || self::PAGE_DASHBOARD === $page) {
			$this->enqueue_dashboard_assets();
		}

        if (self::PAGE_AUTHORS === $page || self::PAGE_AUTHOR_TOPICS === $page || $this->hook_contains($hook, self::PAGE_AUTHORS) || $this->hook_contains($hook, self::PAGE_AUTHOR_TOPICS) || $this->is_automations_tab($page, 'authors') || $this->is_automations_tab($page, AIPS_Automations_Controller::TAB_AUTHOR_TOPICS)) {
			wp_enqueue_media();
			$this->enqueue_authors_assets($hook);
		}

        if (
            self::PAGE_STUDIO === $page
            || $this->hook_contains($hook, self::PAGE_STUDIO)
            || in_array($page, array(self::PAGE_TEMPLATES, self::PAGE_VOICES, self::PAGE_STRUCTURES, self::PAGE_POST_SLICES), true)
        ) {
			wp_enqueue_media();
			$this->enqueue_templates_assets();
			$this->enqueue_voices_assets();
			$this->enqueue_structures_assets();
			$this->enqueue_post_slices_assets();
		}

        if (self::PAGE_SCHEDULE === $page || $this->hook_contains($hook, self::PAGE_SCHEDULE) || $this->is_automations_tab($page, 'schedules')) {
			$this->enqueue_schedule_assets($hook);
		}

        if (
            self::PAGE_CAMPAIGNS === $page
            || AIPS_Campaigns_Controller::DETAIL_PAGE_SLUG === $page
            || $this->hook_contains($hook, self::PAGE_CAMPAIGNS)
            || $this->hook_contains($hook, AIPS_Campaigns_Controller::DETAIL_PAGE_SLUG)
            || $this->is_automations_tab($page, 'campaigns')
        ) {
			$this->enqueue_campaigns_assets();
		}

        if (self::PAGE_CAMPAIGN_WIZARD === $page || $this->hook_contains($hook, self::PAGE_CAMPAIGN_WIZARD)) {
			$this->enqueue_campaign_wizard_assets();
		}
        if (self::PAGE_RESEARCH === $page || $this->hook_contains($hook, self::PAGE_RESEARCH)) {
			$this->enqueue_research_assets();
		}

        if (self::PAGE_GENERATED_POSTS === $page || $this->hook_contains($hook, self::PAGE_GENERATED_POSTS)) {
			$this->enqueue_generated_posts_assets();
			$this->enqueue_content_indexer_assets();
			$this->enqueue_link_report_assets();
			$this->enqueue_broken_links_assets();
			$this->enqueue_link_rules_assets();
			$this->enqueue_redirects_assets();
			$this->enqueue_consolidation_assets();
			$this->enqueue_silos_assets();
		}

        if (
            self::PAGE_HISTORY === $page
            || $this->hook_contains($hook, self::PAGE_HISTORY)
            || AIPS_Campaigns_Controller::DETAIL_PAGE_SLUG === $page
            || $this->hook_contains($hook, AIPS_Campaigns_Controller::DETAIL_PAGE_SLUG)
        ) {
			$this->enqueue_history_assets();
			$this->enqueue_silos_assets();
		}

        if (self::PAGE_ONBOARDING === $page || $this->hook_contains($hook, self::PAGE_ONBOARDING)) {
			$this->enqueue_onboarding_assets();
		}

		if ((self::PAGE_DEV_TOOLS === $page || $this->hook_contains($hook, self::PAGE_DEV_TOOLS) || $this->is_diagnostics_tab($page, 'dev-tools')) && AIPS_Config::get_instance()->get_option('aips_developer_mode')) {
			$this->enqueue_dev_tools_assets();
		}

		if ($this->is_diagnostics_tab($page, 'background-processes')) {
			AIPS_Background_Process_Assets::enqueue_jobs();
		}

		if (self::PAGE_STATUS === $page || $this->hook_contains($hook, self::PAGE_STATUS) || $this->is_diagnostics_tab($page, 'status') || $this->is_diagnostics_tab($page, 'system-info') || $this->is_diagnostics_tab($page, 'health') || $this->is_diagnostics_tab($page, 'operations')) {
			$this->enqueue_status_1_assets();
			$this->enqueue_status_2_assets();
		}

        if (self::PAGE_TAXONOMY === $page || $this->hook_contains($hook, self::PAGE_TAXONOMY) || $this->is_automations_tab($page, 'taxonomy')) {
			$this->enqueue_taxonomy_assets();
		}

        if (self::PAGE_SOURCES === $page || self::PAGE_SOURCE_DATA === $page || $this->hook_contains($hook, self::PAGE_SOURCES) || $this->hook_contains($hook, self::PAGE_SOURCE_DATA) || $this->is_automations_tab($page, 'sources')) {
			$this->enqueue_sources_assets();
		}

		if ($this->is_automations_tab($page, 'monetization')) {
			$this->enqueue_monetization_blocks_assets();
		}

        if (self::PAGE_SETTINGS === $page || $this->hook_contains($hook, self::PAGE_SETTINGS)) {
			$this->enqueue_settings_assets();
		}

        if ($this->is_automations_tab($page, 'monetization')) {
			wp_enqueue_media();
			$this->enqueue_ad_config_assets();
			$this->enqueue_monetization_analytics_assets();
		}

        if (self::PAGE_INTERNAL_LINKS === $page || $this->hook_contains($hook, self::PAGE_INTERNAL_LINKS) || $this->is_automations_tab($page, 'internal-links')) {
			AIPS_Background_Process_Assets::enqueue();
			$this->enqueue_internal_links_assets();
		}

		if (
			self::PAGE_CONTENT_INTELLIGENCE === $page
			|| self::PAGE_POST_CLUSTERS === $page
			|| self::PAGE_CANNIBALIZATION === $page
			|| self::PAGE_CONTENT_INDEXER === $page
			|| $this->hook_contains($hook, self::PAGE_CONTENT_INTELLIGENCE)
			|| $this->hook_contains($hook, self::PAGE_POST_CLUSTERS)
			|| $this->hook_contains($hook, self::PAGE_CANNIBALIZATION)
			|| $this->hook_contains($hook, self::PAGE_CONTENT_INDEXER)
			|| $this->is_automations_tab($page, 'content-indexer')
		) {
			$this->enqueue_content_indexer_assets();
			$this->enqueue_consolidation_assets();
		}

		if (self::PAGE_STRESS_TEST === $page || $this->hook_contains($hook, self::PAGE_STRESS_TEST) || $this->is_diagnostics_tab($page, 'stress-test')) {
			$this->enqueue_stress_test_assets();
		}

		if ($this->is_diagnostics_tab($page, 'ai-errors')) {
			$this->enqueue_ai_errors_tab_assets();
		}

		if ($this->is_diagnostics_tab($page, 'logs')) {
			$this->enqueue_logs_tab_assets();
		}

	}

	/**
	 * Enqueue the Monetization tab's "Ads" view (Ad-Slot Profiles and Ad Sets).
	 *
	 * Markup: templates/admin/partials/monetization-ad-config.php.
	 *
	 * @return void
	 */
	private function enqueue_ad_config_assets() {
		wp_enqueue_style(
			'aips-admin-ad-config',
			AIPS_PLUGIN_URL . 'assets/css/admin-ad-config.css',
			array('aips-admin-style'),
			AIPS_VERSION
		);

		wp_enqueue_script(
			'aips-admin-ad-config',
			AIPS_PLUGIN_URL . 'assets/js/admin-ad-config.js',
			array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
			AIPS_VERSION,
			true
		);

		wp_localize_script('aips-admin-ad-config', 'aipsAdConfigL10n', array(
			'ajaxUrl'                   => admin_url('admin-ajax.php'),
			'nonce'                     => wp_create_nonce('aips_ajax_nonce'),
			'placements'                => array(
				'after_paragraphs' => __('Every few paragraphs', 'ai-post-scheduler'),
				'mid_post'         => __('Middle of the post', 'ai-post-scheduler'),
				'end_of_post'      => __('End of the post', 'ai-post-scheduler'),
			),
			'active'                    => __('Active', 'ai-post-scheduler'),
			'inactive'                  => __('Inactive', 'ai-post-scheduler'),
			'adSets'                    => __('Ad Sets', 'ai-post-scheduler'),
			'stats'                     => __('Stats', 'ai-post-scheduler'),
			'cancel'                    => __('Cancel', 'ai-post-scheduler'),
			'saving'                    => __('Saving...', 'ai-post-scheduler'),
			'requestFailed'             => __('The request failed. Please try again.', 'ai-post-scheduler'),
			'saveFailed'                => __('Could not save. Please try again.', 'ai-post-scheduler'),
			'deleteFailed'              => __('Could not delete. Please try again.', 'ai-post-scheduler'),
			'loadProfilesFailed'        => __('Ad-slot profiles could not be loaded.', 'ai-post-scheduler'),
			'loadSetsFailed'            => __('Ad sets could not be loaded.', 'ai-post-scheduler'),
			/* translators: 1: paragraph interval, 2: maximum number of ads per post */
			'ruleInterval'              => __('Every %1$d paragraphs, up to %2$d ads', 'ai-post-scheduler'),
			/* translators: %d: minimum number of characters */
			'ruleMinChars'              => __('Posts of %d+ characters', 'ai-post-scheduler'),
			/* translators: %s: comma-separated days of the month */
			'ruleDays'                  => __('Days %s', 'ai-post-scheduler'),
			'ruleAnyDay'                => __('Any day', 'ai-post-scheduler'),
			/* translators: 1: max uses of one ad set per post (a number or "no limit"), 2: other ads required between repeats */
			'ruleRotation'              => __('Same ad set: %1$s per post, %2$d apart', 'ai-post-scheduler'),
			'unlimited'                 => __('no limit', 'ai-post-scheduler'),
			'addProfile'                => __('Add Ad-Slot Profile', 'ai-post-scheduler'),
			'editProfile'               => __('Edit Ad-Slot Profile', 'ai-post-scheduler'),
			/* translators: %s: profile name */
			'editProfileLabel'          => __('Edit profile %s', 'ai-post-scheduler'),
			/* translators: %s: profile name */
			'deleteProfileLabel'        => __('Delete profile %s', 'ai-post-scheduler'),
			'profileNameRequired'       => __('Profile name is required.', 'ai-post-scheduler'),
			/* translators: 1: field label, 2: minimum, 3: maximum */
			'numberOutOfRange'          => __('%1$s must be a whole number from %2$s to %3$s.', 'ai-post-scheduler'),
			'profileSaved'              => __('Ad-slot profile saved.', 'ai-post-scheduler'),
			'profileDeleted'            => __('Ad-slot profile deleted.', 'ai-post-scheduler'),
			'confirmDeleteProfileTitle' => __('Delete ad-slot profile', 'ai-post-scheduler'),
			/* translators: %s: profile name */
			'confirmDeleteProfile'      => __('Delete the profile "%s"? All of its ad sets are deleted too, and the tracked /go/ad-… links of its image ads stop working. Templates and schedules that use this profile will place no ads. This cannot be undone.', 'ai-post-scheduler'),
			'deleteProfile'             => __('Delete profile', 'ai-post-scheduler'),
			'addSet'                    => __('Add Ad Set', 'ai-post-scheduler'),
			'editSet'                   => __('Edit Ad Set', 'ai-post-scheduler'),
			/* translators: %s: ad set name */
			'editSetLabel'              => __('Edit ad set %s', 'ai-post-scheduler'),
			/* translators: %s: ad set name */
			'deleteSetLabel'            => __('Delete ad set %s', 'ai-post-scheduler'),
			'typeHtml'                  => __('HTML', 'ai-post-scheduler'),
			'typeImage'                 => __('Image', 'ai-post-scheduler'),
			/* translators: %d: number of characters of ad HTML */
			'htmlChars'                 => __('%d characters of HTML', 'ai-post-scheduler'),
			'noDestination'             => __('No destination URL', 'ai-post-scheduler'),
			'trackedNotApplicable'      => __('Not used for HTML ads', 'ai-post-scheduler'),
			'trackedNoDestination'      => __('None: add a destination URL', 'ai-post-scheduler'),
			'trackedInactive'           => __('Off while the ad set is inactive', 'ai-post-scheduler'),
			'trackedMissing'            => __('Missing: save the ad set again', 'ai-post-scheduler'),
			'copyLink'                  => __('Copy tracked link', 'ai-post-scheduler'),
			'copied'                    => __('Link copied.', 'ai-post-scheduler'),
			'copyFailed'                => __('Could not copy the link.', 'ai-post-scheduler'),
			'setNameRequired'           => __('Ad set name is required.', 'ai-post-scheduler'),
			'htmlRequired'              => __('Enter the ad HTML.', 'ai-post-scheduler'),
			'imageRequired'             => __('Choose a banner image.', 'ai-post-scheduler'),
			'targetUrlInvalid'          => __('The destination URL must start with http:// or https://.', 'ai-post-scheduler'),
			'setSaved'                  => __('Ad set saved.', 'ai-post-scheduler'),
			'setDeleted'                => __('Ad set deleted.', 'ai-post-scheduler'),
			/* translators: %s: error message from the redirect service */
			'redirectWarning'           => __('The ad set was saved, but its tracked link could not be updated: %s', 'ai-post-scheduler'),
			'confirmDeleteSetTitle'     => __('Delete ad set', 'ai-post-scheduler'),
			/* translators: %s: ad set name */
			'confirmDeleteSet'          => __('Delete the ad set "%s"? Its click and impression stats are deleted too. Posts that already contain it keep their copy. This cannot be undone.', 'ai-post-scheduler'),
			/* translators: 1: ad set name, 2: ad set ID */
			'confirmDeleteImageSet'     => __('Delete the ad set "%1$s"? Its tracked link /go/ad-%2$d stops redirecting, so the banner in posts that already contain it will lead nowhere, and its click and impression stats are deleted. This cannot be undone.', 'ai-post-scheduler'),
			'deleteSet'                 => __('Delete ad set', 'ai-post-scheduler'),
			'mediaUnavailable'          => __('The Media Library is not available on this page.', 'ai-post-scheduler'),
			'chooseImage'               => __('Choose banner image', 'ai-post-scheduler'),
			'useImage'                  => __('Use this image', 'ai-post-scheduler'),
			'adsTxtLoadFailed'          => __('ads.txt could not be loaded.', 'ai-post-scheduler'),
			'adsTxtSaved'               => __('ads.txt saved.', 'ai-post-scheduler'),
			'adsTxtServing'             => __('Served', 'ai-post-scheduler'),
			'adsTxtNotServing'          => __('On, not served', 'ai-post-scheduler'),
			'adsTxtOff'                 => __('Off', 'ai-post-scheduler'),
			'adsTxtError'               => __('Error', 'ai-post-scheduler'),
			'adsTxtWarning'             => __('Warning', 'ai-post-scheduler'),
			/* translators: %d: line number */
			'adsTxtLine'                => __('Line %d', 'ai-post-scheduler'),
			'adsTxtWholeFile'           => __('Whole file', 'ai-post-scheduler'),
			/* translators: %d: number of seller records */
			'adsTxtSummaryValid'        => __('No problems found. %d seller records.', 'ai-post-scheduler'),
			/* translators: 1: number of seller records, 2: number of warnings */
			'adsTxtSummaryWarnings'     => __('%1$d seller records, %2$d warnings. It can be saved; check the warnings below.', 'ai-post-scheduler'),
			/* translators: 1: number of errors, 2: number of warnings */
			'adsTxtSummaryErrors'       => __('%1$d errors, %2$d warnings. Fix the errors before saving.', 'ai-post-scheduler'),
		));
	}

	/**
	 * Enqueue the lightweight flyout navigation on WordPress admin screens.
	 *
	 * Loads on every wp-admin screen (not only plugin pages) on purpose: the
	 * plugin's submenu is visible everywhere, so its hub links must open the
	 * flyout everywhere. Off plugin pages the payload skips live badge queries,
	 * leaving only static stylesheets, two small scripts, and a localized array.
	 *
	 * @param string $hook Current admin page hook.
	 * @param string $page Current sanitized page slug.
	 * @return void
	 */
	private function enqueue_admin_flyout_assets($hook, $page) {
		if (!current_user_can('manage_options')) {
			return;
		}

		wp_enqueue_style(
			'aips-design-tokens',
			AIPS_PLUGIN_URL . 'assets/css/design-tokens.css',
			array(),
			self::get_asset_version('assets/css/design-tokens.css')
		);

		wp_enqueue_style(
			'aips-admin-flyout-navigation',
			AIPS_PLUGIN_URL . 'assets/css/admin-flyout-navigation.css',
			array('aips-design-tokens'),
			self::get_asset_version('assets/css/admin-flyout-navigation.css')
		);

		self::register_templates_script();
		wp_enqueue_script('aips-templates-script');

		wp_enqueue_script(
			'aips-admin-flyout-navigation',
			AIPS_PLUGIN_URL . 'assets/js/admin-flyout-navigation.js',
			array('jquery', 'aips-templates-script'),
			self::get_asset_version('assets/js/admin-flyout-navigation.js'),
			true
		);

		$context     = AIPS_Admin_Page_Context::resolve();
		$current_hub = AIPS_Admin_Flyout_Navigation::is_flyout_hub($context->hub_key) ? $context->hub_key : '';

		wp_localize_script('aips-admin-flyout-navigation', 'aipsAdminFlyouts', array(
			'hubs'                       => AIPS_Admin_Flyout_Navigation::get_payload(null, null, $this->is_plugin_admin_page($hook, $page)),
			'currentHub'                 => $current_hub,
			'openDelay'                  => 120,
			'closeDelay'                 => 200,
			'breakpoint'                 => 782,
			'navigationLabel'            => __('navigation', 'ai-post-scheduler'),
			'sectionsLabel'              => __('sections', 'ai-post-scheduler'),
			'pendingReviewLabel'         => __('pending reviews', 'ai-post-scheduler'),
			'pendingReviewSingularLabel' => __('pending review', 'ai-post-scheduler'),
		));
	}

	/**
	 * Print shared client templates only when the flyout script is enqueued.
	 *
	 * @return void
	 */
	public function render_admin_flyout_templates() {
		if (!current_user_can('manage_options') || !wp_script_is('aips-admin-flyout-navigation', 'enqueued')) {
			return;
		}

		include AIPS_PLUGIN_DIR . 'templates/admin/partials/admin-flyout-templates.php';
	}

	/**
	 * Enqueue assets for the Stress Test page.
	 *
	 * @return void
	 */
	private function enqueue_stress_test_assets() {
		wp_enqueue_style(
			'aips-stress-test-style',
			AIPS_PLUGIN_URL . 'assets/css/stress-test.css',
			array('aips-admin-style'),
			AIPS_VERSION
		);

		wp_enqueue_script(
			'aips-admin-stress-test',
			AIPS_PLUGIN_URL . 'assets/js/admin-stress-test.js',
			array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
			AIPS_VERSION,
			true
		);

		wp_localize_script('aips-admin-stress-test', 'aipsStressTest', array(
			'nonce'                    => wp_create_nonce(AIPS_Stress_Test_Controller::NONCE_ACTION),
			'nonceCleanStressTestData' => wp_create_nonce('aips_status_clean_stress_test_data'),
			'i18n'  => array(
				'running'               => __('Running…', 'ai-post-scheduler'),
				'notRun'                => __('Not run', 'ai-post-scheduler'),
				'notRunYet'             => __('Run this case to see the request and response.', 'ai-post-scheduler'),
				'requestFailed'         => __('Request failed. Check the browser console and the plugin log.', 'ai-post-scheduler'),
				'timedOut'              => __('The request timed out before the provider responded.', 'ai-post-scheduler'),
				'aiValue'               => __('AI response value', 'ai-post-scheduler'),
				'aiValueHint'           => __('Exactly what the provider returned.', 'ai-post-scheduler'),
				'pluginValue'           => __('Plugin final value', 'ai-post-scheduler'),
				'pluginValueHint'       => __('After the plugin parsed and normalized it.', 'ai-post-scheduler'),
				'noValue'               => __('No value returned.', 'ai-post-scheduler'),
				'aiCalls'               => __('AI calls', 'ai-post-scheduler'),
				'noCalls'               => __('No AI calls were recorded for this case.', 'ai-post-scheduler'),
				'request'               => __('Request', 'ai-post-scheduler'),
				'response'              => __('Response', 'ai-post-scheduler'),
				'prompt'                => __('Prompt', 'ai-post-scheduler'),
				'options'               => __('Options', 'ai-post-scheduler'),
				'content'               => __('Content', 'ai-post-scheduler'),
				'error'                 => __('Error', 'ai-post-scheduler'),
				'showContext'           => __('Show system instruction', 'ai-post-scheduler'),
				'allPassed'             => __('All tests passed', 'ai-post-scheduler'),
				'someFailed'            => __('Some tests failed', 'ai-post-scheduler'),
				'passedIn'              => __('passed in', 'ai-post-scheduler'),
				'cancel'                => __('Cancel', 'ai-post-scheduler'),
				'confirmCleanup'        => __('This permanently deletes every post and image created by the Stress Test page. Continue?', 'ai-post-scheduler'),
				'confirmCleanupHeading' => __('Delete test data', 'ai-post-scheduler'),
				'confirmCleanupAction'  => __('Yes, delete', 'ai-post-scheduler'),
				'nothingToExport'       => __('Run at least one test case before exporting.', 'ai-post-scheduler'),
				'stopped'               => __('Stopped', 'ai-post-scheduler'),
				'runSelected'           => __('Run Selected', 'ai-post-scheduler'),
				/* translators: %d: number of selected test cases */
				'runSelectedCount'      => __('Run Selected (%d)', 'ai-post-scheduler'),
				'selectAtLeastOne'      => __('Please select at least one test case to run.', 'ai-post-scheduler'),
				'runDetails'            => __('Stress Test Run Details', 'ai-post-scheduler'),
				'comparisonDiff'        => __('Stress Test Comparison & Diff', 'ai-post-scheduler'),
				'selectTwoRunsToCompare'=> __('Please select exactly 2 runs to compare.', 'ai-post-scheduler'),
			),
		));
	}

	/**
	 * Enqueue assets for the AI Errors diagnostics tab.
	 *
	 * @return void
	 */
	private function enqueue_ai_errors_tab_assets() {
		$this->enqueue_history_modal_opener_script();

		wp_enqueue_script(
			'aips-admin-ai-errors',
			AIPS_PLUGIN_URL . 'assets/js/admin-ai-errors.js',
			array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script', 'aips-admin-history'),
			AIPS_VERSION,
			true
		);

		wp_localize_script('aips-admin-ai-errors', 'aipsAiErrorsL10n', array(
			'loading'             => __('Loading error logs…', 'ai-post-scheduler'),
			'loadingDetails'      => __('Loading error details…', 'ai-post-scheduler'),
			'noErrorsFound'       => __('No errors found matching the current filters.', 'ai-post-scheduler'),
			'errorLoading'        => __('Failed to load error logs.', 'ai-post-scheduler'),
			'errorLoadingDetails' => __('Failed to load error details.', 'ai-post-scheduler'),
			'copied'              => __('Copied!', 'ai-post-scheduler'),
			'copyDiagnostic'      => __('Copy Diagnostic Info', 'ai-post-scheduler'),
			'copyPrompt'          => __('Copy Prompt', 'ai-post-scheduler'),
			'runLabel'            => __('Run #%d', 'ai-post-scheduler'),
			'viewDetails'         => __('View Details', 'ai-post-scheduler'),
			'colDateTime'         => __('Date / Time', 'ai-post-scheduler'),
			'colComponent'        => __('Component', 'ai-post-scheduler'),
			'colError'            => __('Error Message', 'ai-post-scheduler'),
			'colRun'              => __('Associated Run / Post', 'ai-post-scheduler'),
			'colActions'          => __('Actions', 'ai-post-scheduler'),
			'promptEmpty'         => __('No prompt recorded for this error.', 'ai-post-scheduler'),
			'optionsEmpty'        => __('No request parameters recorded.', 'ai-post-scheduler'),
			'copySupportReport'   => __('Copy Support Report', 'ai-post-scheduler'),
			'pinging'             => __('Testing Connection…', 'ai-post-scheduler'),
			'pingSuccess'         => __('Connection OK: %dms', 'ai-post-scheduler'),
			'pingFailed'          => __('Connection Failed', 'ai-post-scheduler'),
			'exportFailed'        => __('Failed to export error logs.', 'ai-post-scheduler'),
			'nonce'               => wp_create_nonce('aips_ajax_nonce'),
		));
	}

	/**
	 * Enqueue assets for the Logs diagnostics tab.
	 *
	 * @return void
	 */
	private function enqueue_logs_tab_assets() {
		wp_enqueue_script(
			'aips-admin-logs',
			AIPS_PLUGIN_URL . 'assets/js/admin-logs.js',
			array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
			AIPS_VERSION,
			true
		);

		wp_localize_script('aips-admin-logs', 'aipsLogsL10n', array(
			'ajaxUrl'             => admin_url('admin-ajax.php'),
			'nonce'               => wp_create_nonce('aips_ajax_nonce'),
			'loadingLogs'         => __('Loading log entries…', 'ai-post-scheduler'),
			'noLogsFound'         => __('No log entries found.', 'ai-post-scheduler'),
			'errorLoading'        => __('Failed to load log entries.', 'ai-post-scheduler'),
			'confirmEmpty'        => __('Are you sure you want to empty this log file? All contents will be cleared.', 'ai-post-scheduler'),
			'confirmDelete'       => __('Are you sure you want to permanently delete this log file? This cannot be undone.', 'ai-post-scheduler'),
			'copiedToClipboard'   => __('Log copied to clipboard!', 'ai-post-scheduler'),
			'copyFailed'          => __('Failed to copy to clipboard.', 'ai-post-scheduler'),
			'activeFileIndicator' => __('(Active)', 'ai-post-scheduler'),
		));
	}

	/**
	 * Determine whether the Diagnostics page is displaying a specific tab.
	 *
	 * @param string $page Current sanitized page slug.
	 * @param string $tab Tab key to test.
	 * @return bool
	 */
	private function is_diagnostics_tab($page, $tab) {
		if (self::PAGE_DIAGNOSTICS !== $page) {
			return false;
		}

		return $tab === AIPS_Diagnostics_Controller::get_active_tab_key();
	}

	/**
	 * Determine whether the Automations page is displaying a specific tab.
	 *
	 * @param string $page Current sanitized page slug.
	 * @param string $tab Tab key to test.
	 * @return bool
	 */
	private function is_automations_tab($page, $tab) {
		if (self::PAGE_AUTOMATIONS !== $page) {
			return false;
		}

		return $tab === AIPS_Automations_Controller::get_active_tab_key();
	}

    /**
     * Determine whether current admin hook is a native WP post screen where
     * the plugin injects History links.
     *
     * @param string $hook Current admin page hook.
     * @return bool
     */
    private function is_native_post_admin_page($hook) {
        $allowed_hooks = array('edit.php', 'post.php', 'post-new.php');

        if (!in_array($hook, $allowed_hooks, true)) {
            return false;
        }

        if (!current_user_can('manage_options')) {
            return false;
        }

        $screen = get_current_screen();
        if (!$screen) {
            return false;
        }

        return 'post' === $screen->post_type;
    }

    /**
     * Determine whether the current request is one of this plugin's admin pages.
     *
     * @param string $hook Current admin page hook.
     * @param string $page Current sanitized page slug.
     * @return bool
     */
    private function is_plugin_admin_page($hook, $page) {
        if (self::PAGE_DASHBOARD === $page || 0 === strpos($page, self::PAGE_PREFIX)) {
            return true;
        }

        return $this->hook_contains($hook, self::PAGE_DASHBOARD) || $this->hook_contains($hook, self::PAGE_PREFIX);
    }

    /**
     * Get the current sanitized admin page slug from the request.
     *
     * @return string
     */
    private function get_current_page_slug() {
        $page = filter_input(INPUT_GET, 'page', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if (!is_string($page) || '' === $page) {
            return '';
        }

        return sanitize_key(wp_unslash($page));
    }

	/**
	 * Get the current sanitized tab key from the request.
	 *
	 * @return string
	 */
	private function get_current_tab_key() {
		$tab = filter_input(INPUT_GET, 'tab', FILTER_SANITIZE_SPECIAL_CHARS);

		if (!is_string($tab) || '' === $tab) {
			return '';
		}

		return sanitize_key(wp_unslash($tab));
	}

	/**
	 * Check whether the current admin hook includes a page slug.
	 *
	 * @param string $hook   Current admin page hook.
	 * @param string $needle Page slug or hook fragment.
	 * @return bool
	 */
	private function hook_contains($hook, $needle) {
		return strpos($hook, $needle) !== false;
	}

    /**
     * Enqueue global plugin assets.
     */
    private function enqueue_global_assets() {

        // Global Admin Styles and Scripts

        wp_enqueue_style(
            'aips-design-tokens',
            AIPS_PLUGIN_URL . 'assets/css/design-tokens.css',
            array(),
            AIPS_VERSION
        );

        wp_enqueue_style(
            'aips-admin-style',
            AIPS_PLUGIN_URL . 'assets/css/admin.css',
            array('aips-design-tokens'),
            AIPS_VERSION
        );

        wp_enqueue_script(
			'aips-datetime-script',
			AIPS_PLUGIN_URL . 'assets/js/datetime.js',
			array('jquery'),
			AIPS_VERSION,
			true
		);

		self::register_templates_script();
		wp_enqueue_script('aips-templates-script');

		wp_enqueue_script(
			'aips-utilities-script',
			AIPS_PLUGIN_URL . 'assets/js/utilities.js',
			array('jquery', 'aips-datetime-script', 'aips-templates-script'),
			AIPS_VERSION,
			true
		);

        wp_localize_script('aips-utilities-script', 'aipsUtilitiesL10n', array(
            'closeLabel'               => __('Close notification', 'ai-post-scheduler'),
            'fieldRequired'            => __('%s is required.', 'ai-post-scheduler'),
            // Processing state strings
            'processing'               => __('Processing…', 'ai-post-scheduler'),
            'publishing'               => __('Publishing…', 'ai-post-scheduler'),
            'deleting'                 => __('Deleting…', 'ai-post-scheduler'),
            'regenerating'             => __('Regenerating…', 'ai-post-scheduler'),
            'done'                     => __('Done!', 'ai-post-scheduler'),
            // Progress-bar modal strings (used by AIPS.Utilities.showProgressBar on every admin page)
            'estimatedTimeRemaining'   => __('Estimated time remaining: %s', 'ai-post-scheduler'),
            'generationComplete'       => __('Generation complete!', 'ai-post-scheduler'),
            'takingLonger'             => __('Taking a little bit longer than expected…', 'ai-post-scheduler'),
            'seconds'                  => __('seconds', 'ai-post-scheduler'),
            'minute'                   => __('1 minute', 'ai-post-scheduler'),
            'minutes'                  => __('%d minutes', 'ai-post-scheduler'),
            'minutesSeconds'           => __('%dm %ds', 'ai-post-scheduler'),
        ));

        wp_enqueue_script(
            'aips-admin-script',
            AIPS_PLUGIN_URL . 'assets/js/admin.js',
            array('jquery', 'aips-utilities-script'),
            AIPS_VERSION,
            true
        );

        wp_localize_script('aips-admin-script', 'aipsAjax', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('aips_ajax_nonce'),
            'schedulePageUrl' => AIPS_Admin_Menu_Helper::get_page_url('schedule'),
        ));

        $this->enqueue_history_modal_opener_script();

        $page_title_context = array(
            'pluginTitle' => __('AI Post Scheduler', 'ai-post-scheduler'),
            'hubTitle'    => '',
            'defaultTab'  => '',
            'sectionLabels' => array(),
        );
        if (class_exists('AIPS_Admin_Page_Context')) {
            $current_page_slug = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
            $standalone_pages  = AIPS_Admin_Page_Context::get_standalone_pages();
            if (isset($standalone_pages[$current_page_slug])) {
                // Standalone pages (e.g. onboarding) belong to no hub; label them by their own title.
                $page_title_context['hubTitle'] = (string) $standalone_pages[$current_page_slug];
            } elseif (AIPS_Admin_Page_Context::is_aips_page($current_page_slug)) {
                $resolved_ctx = AIPS_Admin_Page_Context::resolve($current_page_slug);
                $hubs         = AIPS_Admin_Page_Context::get_canonical_hubs();
                $page_title_context['hubTitle']   = $resolved_ctx->hub_label;
                if (!empty($hubs[$resolved_ctx->hub_key]['sections']) && is_array($hubs[$resolved_ctx->hub_key]['sections'])) {
                    foreach ($hubs[$resolved_ctx->hub_key]['sections'] as $section_key => $section_def) {
                        if (!empty($section_def['label'])) {
                            $page_title_context['sectionLabels'][(string) $section_key] = (string) $section_def['label'];
                        }
                    }
                }
                $page_title_context['defaultTab'] = isset($hubs[$resolved_ctx->hub_key]['default_tab'])
                    ? (string) $hubs[$resolved_ctx->hub_key]['default_tab']
                    : '';
            }
        }

        // Shared strings needed on every plugin admin page.
        wp_localize_script('aips-admin-script', 'aipsAdminL10n', array(
            // Generic error/status strings used across multiple pages
            'errorOccurred'       => __('An error occurred.', 'ai-post-scheduler'),
            'errorTryAgain'       => __('An error occurred. Please try again.', 'ai-post-scheduler'),
            'listRefreshFailed'   => __('The list could not be refreshed. Reload the page to see your changes.', 'ai-post-scheduler'),
            // Confirm dialog button labels (used by voices, schedules, structures, sections)
            'confirmCancelButton' => __('No, cancel', 'ai-post-scheduler'),
            'confirmDeleteButton' => __('Yes, delete', 'ai-post-scheduler'),
            // Common button loading states
            'saving'              => __('Saving...', 'ai-post-scheduler'),
            'generating'          => __('Generating...', 'ai-post-scheduler'),
            'generationFailed'    => __('Generation failed.', 'ai-post-scheduler'),
            // Status/badge labels used on multiple list pages
            'activeLabel'         => __('Active', 'ai-post-scheduler'),
            'inactiveLabel'       => __('Inactive', 'ai-post-scheduler'),
            'defaultLabel'        => __('Default', 'ai-post-scheduler'),
            // Voice dropdown placeholder — referenced on both Voices and Templates pages
            /* translators: %s: name of a saved choice, such as an author or a template */
            'savedChoiceUnavailable' => __('%s (unavailable)', 'ai-post-scheduler'),
            'noVoiceDefault'      => __('No Voice (Use Default)', 'ai-post-scheduler'),
            // "None" placeholder for the *template* wizard summary (schedule wizard uses
            // aipsScheduleL10n.noneOption to keep schedule-page strings self-contained)
            'noneOption'          => __('None', 'ai-post-scheduler'),
            // Table filter persistence
            'persistTableFilters'   => (bool) AIPS_Config::get_instance()->get_option('aips_persist_table_filters'),
            'restoreTableFilters'   => __('Restore saved filters', 'ai-post-scheduler'),
            'hasUnsplashAccessKey'  => !empty(trim((string) AIPS_Config::get_instance()->get_option('aips_unsplash_access_key'))),
            // Campaign batch execution strings
            'processing'            => __('Processing...', 'ai-post-scheduler'),
            'networkError'          => __('Network error. Please try again.', 'ai-post-scheduler'),
            // Document title metadata for client-side rail tab switches
            'pluginTitle'           => $page_title_context['pluginTitle'],
            'hubTitle'              => $page_title_context['hubTitle'],
            'defaultTab'            => $page_title_context['defaultTab'],
            // Section key => label for the current hub, so client-side tab switches can retitle the page.
            'sectionLabels'         => (object) $page_title_context['sectionLabels'],
        ));
    }

    /**
     * Enqueue only the assets required for the History modal opener on native
     * WordPress post/admin screens.
     *
     * @return void
     */
    private function enqueue_history_modal_opener_assets() {
        wp_enqueue_style(
            'aips-design-tokens',
            AIPS_PLUGIN_URL . 'assets/css/design-tokens.css',
            array(),
            AIPS_VERSION
        );

        wp_enqueue_style(
            'aips-admin-style',
            AIPS_PLUGIN_URL . 'assets/css/admin.css',
            array('aips-design-tokens'),
            AIPS_VERSION
        );

        wp_enqueue_script(
            'aips-datetime-script',
            AIPS_PLUGIN_URL . 'assets/js/datetime.js',
            array('jquery'),
            AIPS_VERSION,
            true
        );

        self::register_templates_script();
        wp_enqueue_script('aips-templates-script');

        wp_enqueue_script(
            'aips-utilities-script',
            AIPS_PLUGIN_URL . 'assets/js/utilities.js',
            array('jquery', 'aips-datetime-script', 'aips-templates-script'),
            AIPS_VERSION,
            true
        );

        wp_localize_script('aips-utilities-script', 'aipsUtilitiesL10n', array(
            'closeLabel'               => __('Close notification', 'ai-post-scheduler'),
            'fieldRequired'            => __('%s is required.', 'ai-post-scheduler'),
            // Processing state strings
            'processing'               => __('Processing…', 'ai-post-scheduler'),
            'publishing'               => __('Publishing…', 'ai-post-scheduler'),
            'deleting'                 => __('Deleting…', 'ai-post-scheduler'),
            'regenerating'             => __('Regenerating…', 'ai-post-scheduler'),
            'done'                     => __('Done!', 'ai-post-scheduler'),
            'estimatedTimeRemaining'   => __('Estimated time remaining: %s', 'ai-post-scheduler'),
            'generationComplete'       => __('Generation complete!', 'ai-post-scheduler'),
            'takingLonger'             => __('Taking a little bit longer than expected…', 'ai-post-scheduler'),
            'seconds'                  => __('seconds', 'ai-post-scheduler'),
            'minute'                   => __('1 minute', 'ai-post-scheduler'),
            'minutes'                  => __('%d minutes', 'ai-post-scheduler'),
            'minutesSeconds'           => __('%dm %ds', 'ai-post-scheduler'),
        ));

        $this->enqueue_history_modal_opener_script();
    }

    /**
     * Enqueue/localize the History modal opener script.
     *
     * @return void
     */
    private function enqueue_history_modal_opener_script() {
        wp_enqueue_script(
            'aips-admin-history',
            AIPS_PLUGIN_URL . 'assets/js/admin-history.js',
            array('jquery', 'aips-utilities-script', 'heartbeat'),
            self::get_asset_version('assets/js/admin-history.js') . '-groups-1',
            true
        );

        wp_localize_script('aips-admin-history', 'aipsHistoryModalAjax', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('aips_ajax_nonce'),
        ));

        wp_localize_script('aips-admin-history', 'aipsHistoryModalL10n', array(
            'historyDetailsTitle' => __('History Details', 'ai-post-scheduler'),
            'closeModal'          => __('Close modal', 'ai-post-scheduler'),
            'loading'             => __('Loading…', 'ai-post-scheduler'),
            'loadingLogs'         => __('Loading logs…', 'ai-post-scheduler'),
            'showDetails'         => __('Show details', 'ai-post-scheduler'),
            'hideDetails'         => __('Hide details', 'ai-post-scheduler'),
            'copyDetails'         => __('Copy', 'ai-post-scheduler'),
            'copiedDetails'       => __('Copied!', 'ai-post-scheduler'),
            'invalidHistoryId'    => __('Invalid history ID.', 'ai-post-scheduler'),
            'loadingFailed'       => __('Failed to load history modal.', 'ai-post-scheduler'),
            'loadingError'        => __('Error loading history modal.', 'ai-post-scheduler'),
        ));

        static $scaffold_registered = false;
        if (!$scaffold_registered) {
            add_action('admin_footer', array($this, 'render_history_modal_scaffold'));
            $scaffold_registered = true;
        }
    }

    /**
     * Output the History modal scaffold HTML in the admin footer.
     *
     * The scaffold is an empty shell; AJAX populates #aips-history-modal-content
     * when a user triggers a modal open. Rendering server-side keeps the structure
     * consistent with the plugin's other modal partials and avoids JS string
     * concatenation.
     *
     * @return void
     */
    public function render_history_modal_scaffold() {
        ?>
        <div id="aips-history-modal" class="aips-modal" style="display: none;" aria-hidden="true">
            <div class="aips-modal-content aips-modal-large">
                <div class="aips-modal-header">
                    <div class="aips-history-modal-header-main">
                        <h3 id="aips-history-modal-title"><?php esc_html_e('History Details', 'ai-post-scheduler'); ?></h3>
                        <div id="aips-history-modal-actions" class="aips-history-modal-header-links"></div>
                    </div>
                    <div class="aips-history-modal-header-side">
                        <div class="aips-history-modal-header-tools">
                            <div id="aips-history-modal-status"></div>
                            <button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>">&times;</button>
                        </div>
                    </div>
                </div>
                <div class="aips-modal-body" id="aips-history-modal-content" style="white-space: normal;"></div>
            </div>
        </div>
        <?php
    }

    /**
     * Enqueue AI Edit modal assets and register footer scaffold.
     *
     * @return void
     */
    public function enqueue_ai_edit_assets() {
        wp_register_style('aips-design-tokens', AIPS_PLUGIN_URL . 'assets/css/design-tokens.css', array(), AIPS_VERSION);

        wp_enqueue_style(
            'aips-admin-ai-edit',
            AIPS_PLUGIN_URL . 'assets/css/admin-ai-edit.css',
            array('dashicons', 'aips-design-tokens'),
            AIPS_VERSION
        );

        if (!wp_script_is('aips-utilities-script', 'registered')) {
            $this->enqueue_history_modal_opener_assets();
        }

        if (!wp_script_is('aips-admin-script', 'registered')) {
            wp_register_script(
                'aips-admin-script',
                AIPS_PLUGIN_URL . 'assets/js/admin.js',
                array('jquery', 'aips-utilities-script'),
                AIPS_VERSION,
                true
            );
            wp_localize_script('aips-admin-script', 'aipsAjax', array(
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce'   => wp_create_nonce('aips_ajax_nonce'),
            ));
        }

        wp_enqueue_script(
            'aips-admin-ai-edit',
            AIPS_PLUGIN_URL . 'assets/js/admin-ai-edit.js',
            array('jquery', 'aips-utilities-script', 'aips-admin-script'),
            AIPS_VERSION,
            true
        );

        wp_localize_script('aips-admin-ai-edit', 'aipsAIEditL10n', array(
            'ajaxUrl'              => admin_url('admin-ajax.php'),
            'nonce'                => wp_create_nonce('aips_ajax_nonce'),
            'regenerate'           => __('Re-generate', 'ai-post-scheduler'),
            'regenerating'         => __('Regenerating...', 'ai-post-scheduler'),
            'regenerateAll'        => __('Regenerate All', 'ai-post-scheduler'),
            'regeneratingAll'      => __('Regenerating all components...', 'ai-post-scheduler'),
            'regenerateAllSuccess' => __('Components regenerated successfully.', 'ai-post-scheduler'),
            'regenerateAllError'   => __('Failed to regenerate all components.', 'ai-post-scheduler'),
            'regenerateSuccess'    => __('Component regenerated successfully!', 'ai-post-scheduler'),
            'regenerateError'      => __('Failed to regenerate component.', 'ai-post-scheduler'),
            'save'                 => __('Save Changes', 'ai-post-scheduler'),
            'saving'               => __('Saving...', 'ai-post-scheduler'),
            'saveSuccess'          => __('Post updated successfully!', 'ai-post-scheduler'),
            'saveError'            => __('Failed to update post.', 'ai-post-scheduler'),
            'loadError'            => __('Failed to load post components.', 'ai-post-scheduler'),
            'confirmClose'         => __('You have unsaved changes. Are you sure you want to close?', 'ai-post-scheduler'),
            'noChanges'            => __('No changes to save.', 'ai-post-scheduler'),
            'acceptAndReplace'     => __('Accept & Replace', 'ai-post-scheduler'),
            'discard'              => __('Discard', 'ai-post-scheduler'),
            'acceptAll'            => __('Accept All Regenerations', 'ai-post-scheduler'),
            'currentVersion'       => __('Current Version', 'ai-post-scheduler'),
            'regeneratedVersion'   => __('Regenerated Draft', 'ai-post-scheduler'),
            'stagedForSave'        => __('Staged for Save', 'ai-post-scheduler'),
            'regenerated'          => __('Regenerated', 'ai-post-scheduler'),
            'modified'             => __('Modified', 'ai-post-scheduler'),
            'revisionAiGenerated'  => __('AI Generated', 'ai-post-scheduler'),
            'revisionManualEdit'   => __('Manual Edit', 'ai-post-scheduler'),
            'revisionRestored'     => __('Restored Version', 'ai-post-scheduler'),
            'revisionOriginal'     => __('Original Version', 'ai-post-scheduler'),
            'revisionUnknown'      => __('Revision', 'ai-post-scheduler'),
            'imageStatusCompleted' => __('Completed', 'ai-post-scheduler'),
            'imageStatusFailed'    => __('Failed', 'ai-post-scheduler'),
            'imageStatusPending'   => __('Pending', 'ai-post-scheduler'),
            'noImage'              => __('No image', 'ai-post-scheduler'),
        ));

        static $scaffold_registered = false;
        if (!$scaffold_registered) {
            add_action('admin_footer', array($this, 'render_ai_edit_modal_scaffold'));
            $scaffold_registered = true;
        }
    }

    /**
     * Render the AI Edit modal scaffold HTML in the admin footer.
     *
     * @return void
     */
    public function render_ai_edit_modal_scaffold() {
        static $rendered = false;
        if ($rendered) {
            return;
        }
        $rendered = true;
        include AIPS_PLUGIN_DIR . 'templates/partials/ai-edit-modal.php';
    }

    /**
     * Enqueue assets for the authors page.
     * @param string $hook The current admin page hook.
     */
    private function enqueue_authors_assets($hook) {
		  $current_page = $this->get_current_page_slug();
		  $current_tab  = $this->get_current_tab_key();
		  $is_author_topics_context = self::PAGE_AUTHOR_TOPICS === $current_page
			  || (self::PAGE_AUTOMATIONS === $current_page && AIPS_Automations_Controller::TAB_AUTHOR_TOPICS === $current_tab);
		  $is_authors_listing_context = self::PAGE_AUTHORS === $current_page
			  || (self::PAGE_AUTOMATIONS === $current_page && 'authors' === $current_tab);

          wp_enqueue_style(
            'aips-authors-style',
            AIPS_PLUGIN_URL . 'assets/css/authors.css',
            array('aips-admin-style'),
            AIPS_VERSION
          );

                    wp_enqueue_style(
                        'aips-admin-post-review-style',
                        AIPS_PLUGIN_URL . 'assets/css/admin-post-review.css',
                        array('aips-authors-style'),
                        AIPS_VERSION
                    );

          wp_enqueue_script(
            'aips-authors-script',
            AIPS_PLUGIN_URL . 'assets/js/authors.js',
            array('jquery', 'aips-utilities-script', 'aips-templates-script'),
            AIPS_VERSION,
            true
          );

          // Localize script with translations and nonce
          $page_author_id = $is_author_topics_context ? absint( filter_input( INPUT_GET, 'author_id', FILTER_VALIDATE_INT ) ) : 0;

          wp_localize_script('aips-authors-script', 'aipsAuthorsL10n', array(
            'nonce' => wp_create_nonce('aips_ajax_nonce'),
            'addNewAuthor' => __('Add New Author', 'ai-post-scheduler'),
            'editAuthor' => __('Edit Author', 'ai-post-scheduler'),
            'saveAuthor' => __('Save Author', 'ai-post-scheduler'),
            'loading' => __('Loading...', 'ai-post-scheduler'),
            'saving' => __('Saving...', 'ai-post-scheduler'),
            'generating' => __('Generating...', 'ai-post-scheduler'),
            'confirmDelete' => __('Are you sure you want to delete this author? This will also delete all associated topics and logs.', 'ai-post-scheduler'),
            'confirmDeleteTopic' => __('Are you sure you want to delete this topic?', 'ai-post-scheduler'),
            'confirmGenerateTopics' => __('Generate topics for this author now?', 'ai-post-scheduler'),
            'confirmGeneratePosts' => __('Generate posts for this author now?', 'ai-post-scheduler'),
            'confirmGeneratePost' => __('Generate a post from this topic now?', 'ai-post-scheduler'),
            'generatePostsModalTitle' => __('Generate Posts', 'ai-post-scheduler'),
            'generatePostsModalMessage' => __('How many posts would you like to generate for this author?', 'ai-post-scheduler'),
            'numberOfPostsLabel' => __('Number of Posts to Generate', 'ai-post-scheduler'),
            'generateButtonLabel' => __('Generate', 'ai-post-scheduler'),
            'invalidQuantityError' => __('Please enter a valid quantity between 1 and 10.', 'ai-post-scheduler'),
            'authorSaved' => __('Author saved successfully.', 'ai-post-scheduler'),
            'authorDeleted' => __('Author deleted successfully.', 'ai-post-scheduler'),
            'topicsGenerated' => __('Topics generated successfully.', 'ai-post-scheduler'),
            'postGenerated' => __('Post generated successfully.', 'ai-post-scheduler'),
            'generateTopicsNow' => __('Generate Topics Now', 'ai-post-scheduler'),
            'generatePostNow' => __('Generate Post Now', 'ai-post-scheduler'),
            'errorLoading' => __('Error loading author data.', 'ai-post-scheduler'),
            'errorSaving' => __('Error saving author.', 'ai-post-scheduler'),
            'errorDeleting' => __('Error deleting author.', 'ai-post-scheduler'),
            'errorGenerating' => __('Error generating topics.', 'ai-post-scheduler'),
            'errorGeneratingPosts' => __('Error generating posts.', 'ai-post-scheduler'),
            'errorLoadingTopics' => __('Error loading topics.', 'ai-post-scheduler'),
            'errorApproving' => __('Error approving topic.', 'ai-post-scheduler'),
            'errorRejecting' => __('Error rejecting topic.', 'ai-post-scheduler'),
            'errorDeletingTopic' => __('Error deleting topic.', 'ai-post-scheduler'),
            'errorSavingTopic' => __('Error saving topic.', 'ai-post-scheduler'),
            'errorGeneratingPost' => __('Error generating post.', 'ai-post-scheduler'),
            'loadingTopics' => __('Loading topics...', 'ai-post-scheduler'),
            'noTopicsFound' => __('No topics found.', 'ai-post-scheduler'),
            'topicTitle' => __('Topic Title', 'ai-post-scheduler'),
            'topicDetails' => __('Topic Details', 'ai-post-scheduler'),
            'generatedAt' => __('Date Topic Generated', 'ai-post-scheduler'),
            'dateApproved' => __('Date Approved', 'ai-post-scheduler'),
            'dateRejected' => __('Date Rejected', 'ai-post-scheduler'),
            'datePostGenerated' => __('Date Post Generated', 'ai-post-scheduler'),
            'moreActions' => __('More actions', 'ai-post-scheduler'),
            'actions' => __('Actions', 'ai-post-scheduler'),
            'approve' => __('Approve', 'ai-post-scheduler'),
            'reject' => __('Reject', 'ai-post-scheduler'),
            'edit' => __('Edit', 'ai-post-scheduler'),
            'delete' => __('Delete', 'ai-post-scheduler'),
            'save' => __('Save', 'ai-post-scheduler'),
            'cancel' => __('Cancel', 'ai-post-scheduler'),
            'topicTitleRequired' => __('Topic title is required.', 'ai-post-scheduler'),
            'viewPosts' => __('Click to view posts generated from this topic', 'ai-post-scheduler'),
            'loadingPosts' => __('Loading posts...', 'ai-post-scheduler'),
            'errorLoadingPosts' => __('Error loading posts.', 'ai-post-scheduler'),
            'noPostsFound' => __('No posts have been generated from this topic yet.', 'ai-post-scheduler'),
            'postsGeneratedFrom' => __('Posts Generated from Topic', 'ai-post-scheduler'),
            'postId' => __('Post ID', 'ai-post-scheduler'),
            'postTitle' => __('Post Title', 'ai-post-scheduler'),
            'dateGenerated' => __('Date Generated', 'ai-post-scheduler'),
            'datePublished' => __('Date Published', 'ai-post-scheduler'),
            'notPublished' => __('Not published', 'ai-post-scheduler'),
            'editPost' => __('Edit Post', 'ai-post-scheduler'),
            'viewPost' => __('View Post', 'ai-post-scheduler'),
            'publishPost' => __('Publish', 'ai-post-scheduler'),
            'publishing' => __('Publishing...', 'ai-post-scheduler'),
            'postPublished' => __('Post published successfully.', 'ai-post-scheduler'),
            'errorPublishingPost' => __('Error publishing post.', 'ai-post-scheduler'),
            'confirmPublishPost' => __('Are you sure you want to publish this post?', 'ai-post-scheduler'),
            'noFeaturedImage' => __('No featured image', 'ai-post-scheduler'),
            'topic' => __('Topic', 'ai-post-scheduler'),
            'action' => __('Action', 'ai-post-scheduler'),
            'reason' => __('Reason', 'ai-post-scheduler'),
            'user' => __('User', 'ai-post-scheduler'),
            'date' => __('Date', 'ai-post-scheduler'),
            'approveTopicTitle' => __('Approve Topic', 'ai-post-scheduler'),
            'rejectTopicTitle' => __('Reject Topic', 'ai-post-scheduler'),
            'approveReasonPlaceholder' => __('Why are you approving this topic? (optional)', 'ai-post-scheduler'),
            'rejectReasonPlaceholder' => __('Why are you rejecting this topic? (optional)', 'ai-post-scheduler'),
            'approvalCategoryLabel' => __('Approval Reason', 'ai-post-scheduler'),
            'rejectionCategoryLabel' => __('Rejection Reason', 'ai-post-scheduler'),
            'approvalCategoryDescription' => __('Select a positive reason to help train future topic generation.', 'ai-post-scheduler'),
            'rejectionCategoryDescription' => __('Select a structured reason to improve future topic quality.', 'ai-post-scheduler'),
            'approvalCategories' => array(
                array( 'value' => 'other',           'label' => __('Other', 'ai-post-scheduler') ),
                array( 'value' => 'timely',          'label' => __('Timely / On-trend', 'ai-post-scheduler') ),
                array( 'value' => 'relevant',        'label' => __('Relevant to niche', 'ai-post-scheduler') ),
                array( 'value' => 'well_researched', 'label' => __('Well-researched angle', 'ai-post-scheduler') ),
                array( 'value' => 'engaging',        'label' => __('Engaging hook', 'ai-post-scheduler') ),
                array( 'value' => 'original',        'label' => __('Original perspective', 'ai-post-scheduler') ),
            ),
            'rejectionCategories' => array(
                array( 'value' => 'other',      'label' => __('Other', 'ai-post-scheduler') ),
                array( 'value' => 'duplicate',  'label' => __('Duplicate', 'ai-post-scheduler') ),
                array( 'value' => 'tone',       'label' => __('Tone', 'ai-post-scheduler') ),
                array( 'value' => 'irrelevant', 'label' => __('Irrelevant', 'ai-post-scheduler') ),
                array( 'value' => 'policy',     'label' => __('Policy', 'ai-post-scheduler') ),
            ),
            // Generation Queue strings
            'loadingQueue' => __('Loading queue...', 'ai-post-scheduler'),
            'errorLoadingQueue' => __('Error loading queue.', 'ai-post-scheduler'),
            'noQueueTopics' => __('No approved topics in the queue yet.', 'ai-post-scheduler'),
            'author' => __('Author', 'ai-post-scheduler'),
            'fieldNiche' => __('Field/Niche', 'ai-post-scheduler'),
            'approvedDate' => __('Approved Date', 'ai-post-scheduler'),
            'notAvailable' => __('N/A', 'ai-post-scheduler'),
            'selectBulkAction' => __('Please select a bulk action.', 'ai-post-scheduler'),
            'noTopicsSelected' => __('Please select at least one topic.', 'ai-post-scheduler'),
            'comingSoon' => __('This feature is coming soon.', 'ai-post-scheduler'),
            'invalidAction' => __('Invalid action.', 'ai-post-scheduler'),
            'confirmGenerateFromQueue' => __('Generate posts now for %d selected topic(s)?', 'ai-post-scheduler'),
            'postsGenerated' => __('Posts generated successfully.', 'ai-post-scheduler'),
            'execute' => __('Execute', 'ai-post-scheduler'),
            // Log Viewer strings
            'logViewerTitle' => __('Topic History Log', 'ai-post-scheduler'),
            'logViewerLoading' => __('Loading logs...', 'ai-post-scheduler'),
            'logViewerError' => __('Error loading logs.', 'ai-post-scheduler'),
            'noLogsFound' => __('No history found for this topic.', 'ai-post-scheduler'),
            'logAction' => __('Action', 'ai-post-scheduler'),
            'logUser' => __('User', 'ai-post-scheduler'),
            'logDate' => __('Date', 'ai-post-scheduler'),
            'logDetails' => __('Details', 'ai-post-scheduler'),
            // Action strings
            'processing' => __('Processing...', 'ai-post-scheduler'),
            'publishing' => __('Publishing...', 'ai-post-scheduler'),
            'deleting' => __('Deleting...', 'ai-post-scheduler'),
            'generating' => __('Generating...', 'ai-post-scheduler'),
            'done' => __('Done!', 'ai-post-scheduler'),
            'approveWithFeedback' => __('Approve with Feedback', 'ai-post-scheduler'),
            'rejectWithFeedback' => __('Reject with Feedback', 'ai-post-scheduler'),
            'approveTopicsWithFeedbackTitle' => __('Approve %d Topics with Feedback', 'ai-post-scheduler'),
            'rejectTopicsWithFeedbackTitle' => __('Reject %d Topics with Feedback', 'ai-post-scheduler'),
            'approveTopicsReasonPlaceholder' => __('Why are you approving these topics? (optional)', 'ai-post-scheduler'),
            'rejectTopicsReasonPlaceholder' => __('Why are you rejecting these topics? (optional)', 'ai-post-scheduler'),
            // Bulk generate
            'generateNow' => __('Generate Now', 'ai-post-scheduler'),
            'confirmBulkGenerate' => __('Are you sure you want to generate posts for %d topics?', 'ai-post-scheduler'),
            'noFeedbackSelected' => __('Please select at least one feedback item.', 'ai-post-scheduler'),
            'errorBulkAction' => __('Error executing bulk action.', 'ai-post-scheduler'),
            // Progress bar modal strings (page-specific content; time-display strings are in aipsUtilitiesL10n)
            'generatingPostsTitle' => __('Generating Posts', 'ai-post-scheduler'),
            'generatingPostsMessage' => __('Please wait while your posts are being generated. This may take a few minutes.', 'ai-post-scheduler'),
            'generationCompletePartial' => __('%d post(s) generated, %d failed.', 'ai-post-scheduler'),
            // Feedback history and duplicate detection
            'similarSuggestions' => __('Similar Suggestions', 'ai-post-scheduler'),
            'similarityLabel' => __('Similarity', 'ai-post-scheduler'),
            'lastFeedback' => __('Last Feedback', 'ai-post-scheduler'),
            'previouslyApproved' => __('Previously Approved', 'ai-post-scheduler'),
            'previouslyRejected' => __('Previously Rejected', 'ai-post-scheduler'),
            'potentialDuplicate' => __('Potential Duplicate', 'ai-post-scheduler'),
            'failedAttempts' => __('Failed Attempts', 'ai-post-scheduler'),
            'lastError' => __('Last Error', 'ai-post-scheduler'),
            // Topic count display strings for the filter bar result count
            'topicCountSingular' => __('topic', 'ai-post-scheduler'),
            'topicCountPlural' => __('topics', 'ai-post-scheduler'),
            // Author Suggestions
            'suggestAuthors' => __('Suggest Authors', 'ai-post-scheduler'),
            'suggestAuthorsTitle' => __('Suggest Authors with AI', 'ai-post-scheduler'),
            'siteNicheRequired' => __('Site niche is required.', 'ai-post-scheduler'),
            'generateSuggestions' => __('Generate Suggestions', 'ai-post-scheduler'),
            'generatingSuggestions' => __('Generating suggestions...', 'ai-post-scheduler'),
            'errorGeneratingSuggestions' => __('Error generating author suggestions.', 'ai-post-scheduler'),
            'importAuthor' => __('Import Author', 'ai-post-scheduler'),
            'importedAuthor' => __('Imported Author', 'ai-post-scheduler'),
            'importingAuthor' => __('Importing...', 'ai-post-scheduler'),
            'authorImported' => __('Author imported successfully.', 'ai-post-scheduler'),
            'errorImportingAuthor' => __('Error importing author.', 'ai-post-scheduler'),
            'voiceToneLabel' => __('Voice/Tone', 'ai-post-scheduler'),
            'writingStyleLabel' => __('Writing Style', 'ai-post-scheduler'),
            'topicPromptLabel' => __('Topic Generation Prompt', 'ai-post-scheduler'),
            'viewDetails' => __('View Details', 'ai-post-scheduler'),
            'noFeedbackYet' => __('No feedback yet.', 'ai-post-scheduler'),
            // Date formatting strings used by formatTopicDate()
            'dateToday'     => __('Today', 'ai-post-scheduler'),
            'dateYesterday' => __('Yesterday', 'ai-post-scheduler'),
            'dateAM'        => _x('am', 'time of day', 'ai-post-scheduler'),
            'datePM'        => _x('pm', 'time of day', 'ai-post-scheduler'),
            'dateMonthNames' => array(
                __('January', 'ai-post-scheduler'),
                __('February', 'ai-post-scheduler'),
                __('March', 'ai-post-scheduler'),
                __('April', 'ai-post-scheduler'),
                __('May', 'ai-post-scheduler'),
                __('June', 'ai-post-scheduler'),
                __('July', 'ai-post-scheduler'),
                __('August', 'ai-post-scheduler'),
                __('September', 'ai-post-scheduler'),
                __('October', 'ai-post-scheduler'),
                __('November', 'ai-post-scheduler'),
                __('December', 'ai-post-scheduler'),
            ),
          ));

          // Pass page-context data (not i18n) in a separate object so it stays
          // semantically distinct from the translation strings above.
          $deep_link_author_id = $is_authors_listing_context ? absint( filter_input( INPUT_GET, 'author_id', FILTER_VALIDATE_INT ) ) : 0;
          wp_localize_script('aips-authors-script', 'aipsAuthorContext', array(
              'authorId'        => $page_author_id,
              'deepLinkAuthorId' => $deep_link_author_id,
            ));

          // Embeddings script — only relevant on Authors and Author Topics pages.
          wp_enqueue_script(
              'aips-admin-embeddings',
              AIPS_PLUGIN_URL . 'assets/js/admin-embeddings.js',
              array('jquery', 'aips-admin-script'),
              AIPS_VERSION,
              true
          );

          $this->enqueue_ai_assistance_assets( array( 'aips-authors-script' ), 'authors' );
    }

    /**
     * Enqueue the shared AI Assistance (per-field ✨ suggest / 🕐 history)
     * CSS/JS, gated to users who can actually call its AJAX endpoints.
     * Shared by every admin page that wires a form into AI Assistance, so
     * the manage_options gate and dependency list live in exactly one place.
     *
     * wp_enqueue_style()/wp_enqueue_script() are idempotent (re-registering
     * the same handle is a no-op), so this is safe to call from more than
     * one enqueue_*_assets() method without double-enqueuing.
     *
     * @param array $extra_script_deps Extra script handles ai-assistance.js
     *                                 should depend on for this page (e.g.
     *                                 the page's own form script), in
     *                                 addition to jquery/utilities/templates.
     */
    private function enqueue_ai_assistance_assets( array $extra_script_deps = array(), $context = 'authors' ) {
        if ( ! current_user_can( 'manage_options' ) || ! AIPS_Settings::is_ai_assistance_enabled_for( $context ) ) {
            return;
        }

        wp_enqueue_style(
            'aips-ai-assistance-style',
            AIPS_PLUGIN_URL . 'assets/css/ai-assistance.css',
            array('aips-admin-style'),
            AIPS_VERSION
        );

        wp_enqueue_script(
            'aips-ai-assistance-script',
            AIPS_PLUGIN_URL . 'assets/js/ai-assistance.js',
            array_merge( array('jquery', 'aips-utilities-script', 'aips-templates-script'), $extra_script_deps ),
            AIPS_VERSION,
            true
        );

        wp_localize_script('aips-ai-assistance-script', 'aipsAIAssistanceL10n', array(
            'nonce'           => wp_create_nonce('aips_ajax_nonce'),
            'loading'         => __('Loading...', 'ai-post-scheduler'),
            'suggesting'      => __('Suggesting...', 'ai-post-scheduler'),
            'suggested'       => __('AI suggestion applied.', 'ai-post-scheduler'),
            'errorSuggesting' => __('Could not get AI suggestion. Please try again.', 'ai-post-scheduler'),
            'valueApplied'    => __('Value applied from history.', 'ai-post-scheduler'),
            'noHistory'       => __('No AI suggestions found for this field yet.', 'ai-post-scheduler'),
            'aiUnavailable'   => __('AI Engine is not available.', 'ai-post-scheduler'),
            'thisSession'     => __('This Session', 'ai-post-scheduler'),
            'allTime'         => __('All Time', 'ai-post-scheduler'),
			'policy'          => AIPS_Settings::get_ai_assistance_policy(),
			'previewTitle'    => __('Review AI suggestion', 'ai-post-scheduler'),
			'apply'           => __('Apply suggestion', 'ai-post-scheduler'),
			'keepCurrent'     => __('Keep current value', 'ai-post-scheduler'),
			'regenerate'      => __('Regenerate', 'ai-post-scheduler'),
		));
    }

    /**
     * Enqueue assets for the Post Slices page.
     */
    private function enqueue_post_slices_assets() {
            wp_enqueue_style(
                'aips-post-slices-style',
                AIPS_PLUGIN_URL . 'assets/css/post-slices.css',
                array('aips-admin-style'),
                AIPS_VERSION
            );

            wp_enqueue_script(
                'aips-admin-post-slices',
                AIPS_PLUGIN_URL . 'assets/js/admin-post-slices.js',
                array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
                AIPS_VERSION,
                true
            );

            wp_localize_script('aips-admin-post-slices', 'aipsPostSlicesL10n', array(
                'addNewSlice'   => __('Add New Post Slice', 'ai-post-scheduler'),
                'editSlice'     => __('Edit Post Slice', 'ai-post-scheduler'),
                'saveSlice'     => __('Save Post Slice', 'ai-post-scheduler'),
                'saving'        => __('Saving...', 'ai-post-scheduler'),
                'deleteConfirm' => __('Are you sure you want to delete this post slice?', 'ai-post-scheduler'),
                'deleteFailed'  => __('Failed to delete post slice.', 'ai-post-scheduler'),
                'saveFailed'    => __('Failed to save post slice.', 'ai-post-scheduler'),
                'toggleFailed'  => __('Failed to update post slice status.', 'ai-post-scheduler'),
                'nameRequired'  => __('A post slice name is required.', 'ai-post-scheduler'),
                'noSlicesFound' => __('No post slices match your search criteria.', 'ai-post-scheduler'),
                'clearSearch'   => __('Clear Search', 'ai-post-scheduler'),
                'activate'      => __('Activate', 'ai-post-scheduler'),
                'deactivate'    => __('Deactivate', 'ai-post-scheduler'),
                'active'        => __('Active', 'ai-post-scheduler'),
                'inactive'      => __('Inactive', 'ai-post-scheduler'),
            ));
    }

    /**
     * Enqueue assets for the templates page.
     */
    private function enqueue_templates_assets() {
            $this->enqueue_ai_assistance_assets( array( 'aips-admin-script' ), 'templates' );

            wp_enqueue_script(
                'aips-admin-integrations',
                AIPS_PLUGIN_URL . 'assets/js/admin-integrations.js',
                array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
                AIPS_VERSION,
                true
            );

            wp_localize_script('aips-admin-integrations', 'aipsIntegrationsL10n', array(
                'selectIntegration'       => __('Select an integration…', 'ai-post-scheduler'),
                'selectIntegrationFirst'  => __('Select an integration first', 'ai-post-scheduler'),
                'selectFieldGroup'        => __('Select a field group…', 'ai-post-scheduler'),
                'selectGroupFirst'        => __('Select an integration and field group first.', 'ai-post-scheduler'),
                'noneAvailable'           => __('No supported plugins detected on this site.', 'ai-post-scheduler'),
                'noGroupsFound'           => __('No field groups found for this post type.', 'ai-post-scheduler'),
                'promptPlaceholder'       => __('Optional: custom instructions for this field. Leave blank to use the field\'s own help text.', 'ai-post-scheduler'),
                'unsupportedFieldType'    => __('This field type is not yet supported for AI generation.', 'ai-post-scheduler'),
                'selectFieldPlaceholder'  => __('Select a field…', 'ai-post-scheduler'),
                'customFieldKeyOption'    => __('Custom meta key…', 'ai-post-scheduler'),
                'customKeyPlaceholder'    => __('e.g. contact_phone_number', 'ai-post-scheduler'),
                'invalidCustomKey'        => __('Meta key may only contain letters, numbers, and underscores.', 'ai-post-scheduler'),
                'shapeShortText'          => __('Short Text', 'ai-post-scheduler'),
                'shapeLongText'           => __('Long Text', 'ai-post-scheduler'),
                'shapeHtml'               => __('HTML', 'ai-post-scheduler'),
                'removeField'             => __('Remove', 'ai-post-scheduler'),
            ));

            wp_localize_script('aips-admin-script', 'aipsTemplatesL10n', array(
                // Template wizard modal titles
                'addNewTemplate'          => __('Add New Template', 'ai-post-scheduler'),
                'editTemplate'            => __('Edit Template', 'ai-post-scheduler'),
                // Template wizard validation
                'templateNameRequired'    => __('Template Name is required.', 'ai-post-scheduler'),
                'contentPromptRequired'   => __('Content Prompt is required.', 'ai-post-scheduler'),
                'unsplashKeywordsRequired' => __('Enter Unsplash keywords for the featured image, or choose another image source.', 'ai-post-scheduler'),
                'mediaImagesRequired'     => __('Select at least one Media Library image for the featured image, or choose another image source.', 'ai-post-scheduler'),
                // Draft save action
                'draftSaved'              => __('Draft saved successfully.', 'ai-post-scheduler'),
                'saveDraft'               => __('Save Draft', 'ai-post-scheduler'),
                // Template wizard summary panel
                'autoGenerateFromContent' => __('Auto-generate from the subject', 'ai-post-scheduler'),
                /* translators: No is displayed when featured image generation is disabled */
                'featuredImageNo'         => __('No', 'ai-post-scheduler'),
                /* translators: %s: featured image source name */
                'featuredImageYes'        => __('Yes (%s)', 'ai-post-scheduler'),
                'slugNo'                  => __('No', 'ai-post-scheduler'),
                'slugYesStandard'         => __('Yes (SEO Standard)', 'ai-post-scheduler'),
                'slugYesCustom'           => __('Yes (Custom Prompt)', 'ai-post-scheduler'),
                // AI variable tag tooltip
                'clickToCopy'             => __('Click to copy', 'ai-post-scheduler'),
                // Template content preview
                'exampleTopic'            => __('Example Topic', 'ai-post-scheduler'),
                'failedToGeneratePreview' => __('Failed to generate preview. Please check that all required fields are filled.', 'ai-post-scheduler'),
                'previewNetworkError'     => __('An error occurred while generating the preview. Please check your network connection and try again.', 'ai-post-scheduler'),
                // Per-post-type category/tag taxonomy support, used to hide the
                // Categories/Tags fields for post types that don't support them.
                'postTypeTaxonomySupport' => AIPS_Utilities::get_selectable_post_types(),
                'hasUnsplashAccessKey'    => !empty(trim((string) AIPS_Config::get_instance()->get_option('aips_unsplash_access_key'))),
            ));
    }

    /**
     * Enqueue assets for the voices page.
     */
    private function enqueue_voices_assets() {
            wp_localize_script('aips-admin-script', 'aipsVoicesL10n', array(
                'addNewVoice'        => __('Add New Voice', 'ai-post-scheduler'),
                'editVoice'          => __('Edit Voice', 'ai-post-scheduler'),
                'saveVoice'          => __('Save Voice', 'ai-post-scheduler'),
                'deleteVoiceConfirm' => __('Are you sure you want to delete this voice?', 'ai-post-scheduler'),
            ));
    }

    /**
     * Enqueue assets for the structures page.
     */
    private function enqueue_structures_assets() {
            wp_localize_script('aips-admin-script', 'aipsStructuresL10n', array(
                // Article structure CRUD
                'deleteStructureConfirm' => __('Are you sure you want to delete this structure?', 'ai-post-scheduler'),
                'saveStructureFailed'    => __('Failed to save structure.', 'ai-post-scheduler'),
                'loadStructureFailed'    => __('Failed to load structure.', 'ai-post-scheduler'),
                'deleteStructureFailed'  => __('Failed to delete structure.', 'ai-post-scheduler'),
                // Prompt section CRUD
                'deleteSectionConfirm'   => __('Are you sure you want to delete this prompt section?', 'ai-post-scheduler'),
                'saveSectionFailed'      => __('Failed to save prompt section.', 'ai-post-scheduler'),
                'loadSectionFailed'      => __('Failed to load prompt section.', 'ai-post-scheduler'),
                'deleteSectionFailed'    => __('Failed to delete prompt section.', 'ai-post-scheduler'),
            ));
    }

    /**
     * Enqueue assets for the schedule page.
     * @param string $hook The current admin page hook.
     */
    private function enqueue_schedule_assets($hook) {
            wp_localize_script('aips-admin-script', 'aipsScheduleL10n', array(
                // Current WordPress site UTC offset in seconds, used to render/parse the
                // "Start Time" datetime-local field in site-local time regardless of the
                // admin's own browser timezone.
                'gmtOffsetSeconds'                => (int) wp_timezone()->getOffset(new DateTime('now', wp_timezone())),
                'timezoneString'                  => wp_timezone_string(),
                // Run schedule
                'runScheduleConfirm'             => __('Are you sure you want to run this schedule now? This will immediately generate posts.', 'ai-post-scheduler'),
                'scheduleRunning'                => __('Running...', 'ai-post-scheduler'),
                // Schedule wizard
                'scheduleTemplateRequired'       => __('Please select a Template to continue.', 'ai-post-scheduler'),
                'startDateInPast'                => __('That date and time have already passed. Choose a later one.', 'ai-post-scheduler'),
                'addNewSchedule'                 => __('Add New Schedule', 'ai-post-scheduler'),
                'editSchedule'                   => __('Edit Schedule', 'ai-post-scheduler'),
                'cloneSchedule'                  => __('Clone Schedule', 'ai-post-scheduler'),
                'scheduleNotFound'               => __('That schedule is not in this list. Clear the filters and try again.', 'ai-post-scheduler'),
                'saveSchedule'                   => __('Save Schedule', 'ai-post-scheduler'),
                'scheduleSavedSuccess'           => __('Schedule saved successfully.', 'ai-post-scheduler'),
                'scheduleRunStarted'             => __('Schedule run started.', 'ai-post-scheduler'),
                'scheduleRunFailedAfterSave'     => __('Schedule saved, but Run Now failed to start.', 'ai-post-scheduler'),
                // Schedule wizard summary display
                'startNow'                       => __('Now', 'ai-post-scheduler'),
                'useDefault'                     => __('Use Default', 'ai-post-scheduler'),
                'noTitle'                        => __('No title', 'ai-post-scheduler'),
                // "None" placeholder used in schedule wizard summary; intentionally kept
                // here (not inherited from global aipsAdminL10n) so this page's strings
                // are fully self-contained.
                'noneOption'                     => __('None', 'ai-post-scheduler'),
                'yes'                            => __('Yes', 'ai-post-scheduler'),
                'no'                             => __('No', 'ai-post-scheduler'),
                // Buttons/links
                'runNow'                         => __('Run Now', 'ai-post-scheduler'),
                'cancel'                         => __('Cancel', 'ai-post-scheduler'),
                'yesRunNow'                      => __('Yes, run now', 'ai-post-scheduler'),
                // Single schedule delete
                'deleteScheduleConfirm'          => __('Are you sure you want to delete this schedule?', 'ai-post-scheduler'),
                // Bulk schedule selection/delete
                'selectAtLeastOneSchedule'       => __('Please select at least one schedule.', 'ai-post-scheduler'),
                'deleteOneScheduleConfirm'       => __('Are you sure you want to delete 1 schedule?', 'ai-post-scheduler'),
                /* translators: %d: number of schedules to delete */
                'deleteMultipleSchedulesConfirm' => __('Are you sure you want to delete %d schedules?', 'ai-post-scheduler'),
                // Unified schedule bulk-action validation
                'selectBulkAction'               => __('Please select a bulk action.', 'ai-post-scheduler'),
                'selectAtLeastOne'               => __('Please select at least one schedule.', 'ai-post-scheduler'),
                // Schedule error toasts
                'failedToLoadHistory'            => __('Failed to load history.', 'ai-post-scheduler'),
                'failedToDeleteSchedules'        => __('Failed to delete schedules.', 'ai-post-scheduler'),
                // Schedule history modal — generated-posts list
                'recentHistoryTitle'             => __('Recent History', 'ai-post-scheduler'),
                /* translators: %d: number of additional posts beyond the first one shown */
                'andNMorePosts'                  => __('and %d more', 'ai-post-scheduler'),
                'showLess'                       => __('Show less', 'ai-post-scheduler'),
                'bulkRunFailed'                  => __('Bulk run failed.', 'ai-post-scheduler'),
                // Bulk run-now confirm dialog
                'runSchedulesNow'                => __('Run Schedules Now', 'ai-post-scheduler'),
                'runPostsConfirmSingular'        => __('This will generate an estimated 1 post. Are you sure?', 'ai-post-scheduler'),
                /* translators: %d: estimated number of posts to generate */
                'runPostsConfirmPlural'          => __('This will generate an estimated %d posts. Are you sure?', 'ai-post-scheduler'),
                'runOneScheduleConfirm'          => __('This will run 1 schedule. Are you sure?', 'ai-post-scheduler'),
                /* translators: %d: number of schedules to run */
                'runMultipleSchedulesConfirm'    => __('This will run %d schedules. Are you sure?', 'ai-post-scheduler'),
                // Unified schedule bulk delete dialog
                'deleteSchedulesHeading'         => __('Delete Schedules', 'ai-post-scheduler'),
                'noDeletableSchedulesSelected'   => __('None of the selected schedules can be deleted.', 'ai-post-scheduler'),
                'deleteSchedulesListIntro'       => __('The following schedules will be deleted:', 'ai-post-scheduler'),
                'deleteSchedulesFinalConfirm'    => __('This action cannot be undone. Continue?', 'ai-post-scheduler'),
                /* translators: %d: number of selected schedules that are not deletable */
                'deleteSchedulesSkipNotice'      => __('%d selected schedule(s) cannot be deleted and will be skipped.', 'ai-post-scheduler'),
                // Status strip
                'scheduleStatusLoadFailed'       => __('Unable to load schedule status.', 'ai-post-scheduler'),
                'queueDepthLabel'                => __('Queue depth:', 'ai-post-scheduler'),
                'bulkPendingLabel'               => __('Bulk pending:', 'ai-post-scheduler'),
                'bulkFailedLabel'                => __('Bulk failed:', 'ai-post-scheduler'),
                'activeSchedulesLabel'           => __('Active schedules', 'ai-post-scheduler'),
                'upcomingSchedulesLabel'         => __('Upcoming in next 24h', 'ai-post-scheduler'),
                'overdueSchedulesLabel'          => __('Overdue schedules', 'ai-post-scheduler'),
                'noQueueEventsNext24h'           => __('No queue events in next 24h.', 'ai-post-scheduler'),
                'noScheduleRunsNext24h'          => __('No schedule runs in next 24h.', 'ai-post-scheduler'),
                'typeTemplateLabel'              => __('Post Generation', 'ai-post-scheduler'),
                'typeAuthorTopicLabel'           => __('Author Topics', 'ai-post-scheduler'),
                'typeAuthorPostLabel'            => __('Author Posts', 'ai-post-scheduler'),
                'typeBlueprintLabel'             => __('Blueprint', 'ai-post-scheduler'),
                'typeAuthorWorkflowLabel'        => __('Author Workflow', 'ai-post-scheduler'),
                'lastErrorDetected'              => __('Last error detected in bulk jobs.', 'ai-post-scheduler'),
                'retryPending'                   => __('Retry jobs are pending.', 'ai-post-scheduler'),
                /* translators: %d: number of overdue schedules */
                'overdueSchedulesWarning'        => __('%d schedule(s) are overdue.', 'ai-post-scheduler'),
                'viewHistory'                    => __('View history', 'ai-post-scheduler'),
                'systemStatus'                   => __('System status', 'ai-post-scheduler'),
                'notifications'                  => __('Notifications', 'ai-post-scheduler'),
                // Schedules table details row (assets/js/admin-schedules-table.js)
                'detailsLoadFailed'              => __('Could not load schedule details.', 'ai-post-scheduler'),
                /* translators: %d: number of recent items shown */
                'recentOutputTitle'              => __('Last %d generated', 'ai-post-scheduler'),
                'recentKindPost'                 => __('Post', 'ai-post-scheduler'),
                'recentKindTopic'                => __('Topic', 'ai-post-scheduler'),
                'resetCircuit'                   => __('Reset circuit & retry', 'ai-post-scheduler'),
                'resumeBatch'                    => __('Resume batch', 'ai-post-scheduler'),
                // Missed-run catch-up banner (templates/admin/schedule.php & assets/js/admin.js)
                'catchupModeOffNotice'           => __('Catch-Up Mode is currently set to Off (Preview only). Change Catch-Up Mode in Settings to enable running catch-up.', 'ai-post-scheduler'),
                'catchupPreviewLoaded'           => __('Catch-up preview updated.', 'ai-post-scheduler'),
                'catchupPreviewFailed'           => __('Failed to load catch-up preview.', 'ai-post-scheduler'),
                'catchupNoPending'               => __('No missed catch-up slots pending.', 'ai-post-scheduler'),
                'catchupConfirmRunTitle'         => __('Run Missed Schedule Catch-Up', 'ai-post-scheduler'),
                'catchupConfirmRunMessage'       => __('Run catch-up now for pending missed schedule slots within the configured recovery budget?', 'ai-post-scheduler'),
                'catchupConfirmRunBtn'           => __('Yes, Run Catch-Up', 'ai-post-scheduler'),
                'catchupRunning'                 => __('Running Catch-Up…', 'ai-post-scheduler'),
                /* translators: 1: created posts count, 2: expired slots count */
                'catchupRunCompleted'            => __('Catch-up completed: %1$d post(s) created, %2$d expired.', 'ai-post-scheduler'),
                'catchupRunFailed'               => __('Catch-up run failed.', 'ai-post-scheduler'),
                /* translators: %s: skip reason */
                'catchupSkippedStatus'           => __('Catch-up skipped (%s).', 'ai-post-scheduler'),
                'catchupConfirmSkipTitle'        => __('Skip All Missed Slots', 'ai-post-scheduler'),
                'catchupConfirmSkipMessage'      => __('Mark all pending missed schedule slots as skipped? They will not be generated by catch-up.', 'ai-post-scheduler'),
                'catchupConfirmSkipBtn'          => __('Yes, Skip All', 'ai-post-scheduler'),
                /* translators: %d: skipped slots count */
                'catchupSkipCompleted'           => __('Skipped %d missed slot(s).', 'ai-post-scheduler'),
                'catchupSkipFailed'              => __('Failed to skip catch-up slots.', 'ai-post-scheduler'),
                /* translators: 1: missed slot count, 2: missed post count, 3: estimated AI calls */
                'catchupSummarySingular'         => __('%1$d missed slot (%2$d post, ~%3$d AI calls)', 'ai-post-scheduler'),
                /* translators: 1: missed slot count, 2: missed post count, 3: estimated AI calls */
                'catchupSummaryPlural'           => __('%1$d missed slots (%2$d posts, ~%3$d AI calls)', 'ai-post-scheduler'),
                'catchupBreakerBlocked'          => __('Blocked (circuit breaker open)', 'ai-post-scheduler'),
                'catchupBreakerClear'            => __('Clear', 'ai-post-scheduler'),
            ));

            wp_enqueue_script(
                'aips-admin-schedules-table',
                AIPS_PLUGIN_URL . 'assets/js/admin-schedules-table.js',
                array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
                AIPS_VERSION,
                true
            );

            wp_enqueue_script(
                'aips-admin-schedule-run-now',
                AIPS_PLUGIN_URL . 'assets/js/admin-schedule-run-now.js',
                array('jquery', 'aips-admin-script', 'aips-templates-script'),
                AIPS_VERSION,
                true
            );
    }

    /**
     * Enqueue assets for the research page.
     */
    private function enqueue_research_assets() {
          wp_enqueue_style(
            'aips-research-style',
            AIPS_PLUGIN_URL . 'assets/css/research.css',
            array('aips-admin-style'),
            AIPS_VERSION
          );

          wp_enqueue_style(
            'aips-planner-style',
            AIPS_PLUGIN_URL . 'assets/css/planner.css',
            array('aips-admin-style'),
            AIPS_VERSION
          );

          wp_enqueue_style(
            'aips-content-auditor-style',
            AIPS_PLUGIN_URL . 'assets/css/admin-content-auditor.css',
            array('aips-admin-style'),
            AIPS_VERSION
          );

          wp_enqueue_script(
              'aips-admin-research',
              AIPS_PLUGIN_URL . 'assets/js/admin-research.js',
              array('aips-admin-script', 'aips-templates-script'),
              AIPS_VERSION,
              true
          );

          wp_enqueue_script(
              'aips-admin-content-auditor',
              AIPS_PLUGIN_URL . 'assets/js/admin-content-auditor.js',
              array('jquery', 'aips-admin-script'),
              AIPS_VERSION,
              true
          );

          wp_localize_script('aips-admin-content-auditor', 'aipsAuditorL10n', array(
              'nonce'                  => wp_create_nonce('aips_ajax_nonce'),
              'selectAtLeastOneModule' => __('Please select at least one audit module.', 'ai-post-scheduler'),
              'step1Text'              => __('Step 1/4: Ingesting and profiling content library...', 'ai-post-scheduler'),
              'step2Text'              => __('Step 2/4: Constructing link graph & entity clusters...', 'ai-post-scheduler'),
              'step3Text'              => __('Step 3/4: Running AI intelligence modules...', 'ai-post-scheduler'),
              'step4Text'              => __('Step 4/4: Synthesizing health scorecard & saving...', 'ai-post-scheduler'),
              'completeText'           => __('Audit complete!', 'ai-post-scheduler'),
              'runningModule'          => __('Analyzing', 'ai-post-scheduler'),
              'auditError'             => __('An error occurred during the audit.', 'ai-post-scheduler'),
              'topicAddedSuccess'      => __('Topic successfully added to Author Persona!', 'ai-post-scheduler'),
              'confirmGeneratePost'    => __('Generate post immediately for this topic?', 'ai-post-scheduler'),
              'badgeGood'              => __('Strong Standing', 'ai-post-scheduler'),
              'badgeWarning'           => __('Moderate Gaps', 'ai-post-scheduler'),
              'badgeDanger'            => __('Action Required', 'ai-post-scheduler'),
              'auditedAt'              => __('Audited:', 'ai-post-scheduler'),
              'noGapsFound'            => __('No major content gaps identified.', 'ai-post-scheduler'),
              'noConflictsFound'       => __('No keyword cannibalization conflicts detected across your published articles.', 'ai-post-scheduler'),
              'noDecayFound'           => __('All evaluated content is fresh and within healthy word count thresholds.', 'ai-post-scheduler'),
              'noLinkGapsFound'        => __('Internal link connectivity is strong with no orphan articles.', 'ai-post-scheduler'),
              'noTrendsFound'          => __('No new external industry trends uncovered from active sources.', 'ai-post-scheduler'),
              'thTopic'                => __('Missing Topic', 'ai-post-scheduler'),
              'thPriority'             => __('Priority', 'ai-post-scheduler'),
              'thType'                 => __('Type', 'ai-post-scheduler'),
              'thIntent'               => __('Intent', 'ai-post-scheduler'),
              'thReason'               => __('Strategic Reason & Angle', 'ai-post-scheduler'),
              'thActions'              => __('Actions', 'ai-post-scheduler'),
              'thPost'                 => __('Post Title', 'ai-post-scheduler'),
              'thUrgency'              => __('Urgency', 'ai-post-scheduler'),
              'thRefreshPlan'          => __('Refresh Checklist & Actions', 'ai-post-scheduler'),
              'thOrphan'               => __('Orphan Article', 'ai-post-scheduler'),
              'thTargetSource'         => __('Suggested Source Article', 'ai-post-scheduler'),
              'thAnchorRationale'      => __('Anchor & Silo Rationale', 'ai-post-scheduler'),
              'thTrend'                => __('Industry Trend', 'ai-post-scheduler'),
              'thSourceSnippet'        => __('Source Evidence', 'ai-post-scheduler'),
              'thAngle'                => __('Recommended Angle', 'ai-post-scheduler'),
          ));

          wp_enqueue_script(
              'aips-admin-planner',
              AIPS_PLUGIN_URL . 'assets/js/admin-planner.js',
              array('aips-admin-script'),
              AIPS_VERSION,
              true
          );

          wp_localize_script('aips-admin-planner', 'aipsPlannerL10n', array(
              'confirmClear' => __('Are you sure you want to clear all topics?', 'ai-post-scheduler')
          ));

          wp_localize_script('aips-admin-research', 'aipsResearchL10n', array(
              'topicsSaved' => __('topics saved for', 'ai-post-scheduler'),
              'topTopics' => __('Top 5 Topics:', 'ai-post-scheduler'),
              'noTopicsFound' => __('No topics match your search criteria.', 'ai-post-scheduler'),
              'noTopicsFoundTitle' => __('No Topics Found', 'ai-post-scheduler'),
              'clearFilters' => __('Clear Filters', 'ai-post-scheduler'),
              'libraryEmpty' => __('Your research library is empty.', 'ai-post-scheduler'),
              'startResearch' => __('Start Research', 'ai-post-scheduler'),
              'clearSearch' => __('Clear Search', 'ai-post-scheduler'),
              'deleteTopicConfirm' => __('Delete this topic?', 'ai-post-scheduler'),
              'selectTopicSchedule' => __('Please select at least one topic to schedule.', 'ai-post-scheduler'),
              'researchError' => __('An error occurred during research.', 'ai-post-scheduler'),
              'schedulingError' => __('An error occurred during scheduling.', 'ai-post-scheduler'),
              'delete' => __('Delete', 'ai-post-scheduler'),
              'generateSelected' => __('Generate', 'ai-post-scheduler'),
              'generateIdeas' => __('Generate Ideas', 'ai-post-scheduler'),
              'generatingIdeas' => __('Generating...', 'ai-post-scheduler'),
              'gapIdeasGenerated' => __('New topic ideas were added to Trending Topics.', 'ai-post-scheduler'),
              'generatingPostsTitle' => __('Generating Posts', 'ai-post-scheduler'),
              'generatingPostsMessage' => __('Please wait while your posts are being generated. This may take a few minutes.', 'ai-post-scheduler'),
              'generateError' => __('Error generating selected topics.', 'ai-post-scheduler'),
              'loadingPosts' => __('Loading posts...', 'ai-post-scheduler'),
              'errorLoadingPosts' => __('Error loading posts.', 'ai-post-scheduler'),
              'noPostsFound' => __('No posts found.', 'ai-post-scheduler'),
              'postsGeneratedFrom' => __('Posts Generated from Topic', 'ai-post-scheduler'),
              'editPost' => __('Edit Post', 'ai-post-scheduler'),
              'viewPost' => __('View Post', 'ai-post-scheduler'),
              'notPublished' => __('Not published', 'ai-post-scheduler'),
              'postId' => __('Post ID', 'ai-post-scheduler'),
              'postTitle' => __('Post Title', 'ai-post-scheduler'),
              'dateGenerated' => __('Date Generated', 'ai-post-scheduler'),
              'datePublished' => __('Date Published', 'ai-post-scheduler'),
              'actions' => __('Actions', 'ai-post-scheduler'),
              'statusNew' => __('New', 'ai-post-scheduler'),
              'statusScheduled' => __('Scheduled', 'ai-post-scheduler'),
              'statusGenerated' => __('Generated', 'ai-post-scheduler'),
              'confirmGenerationTitle' => __('Confirm Generation', 'ai-post-scheduler'),
              'confirmGenerationMessage' => __('Generate %d post(s) immediately from selected topics?', 'ai-post-scheduler'),
              'cancelButton' => __('Cancel', 'ai-post-scheduler'),
              'generateNowButton' => __('Generate Now', 'ai-post-scheduler'),
              'generatingButton' => __('Generating...', 'ai-post-scheduler'),
              'selectTemplateRequired' => __('Please select a template before generating.', 'ai-post-scheduler'),
          ));
    }

    /**
     * Enqueue assets for the generated-posts page.
     */
    private function enqueue_generated_posts_assets() {
            // Enqueue View Session module (shared functionality)
            wp_enqueue_script(
                'aips-admin-view-session',
                AIPS_PLUGIN_URL . 'assets/js/admin-view-session.js',
                array('aips-admin-script'),
                AIPS_VERSION,
                true
            );

            // Enqueue Post Review module (for Pending Review tab)
            wp_enqueue_style(
                'aips-admin-post-review',
                AIPS_PLUGIN_URL . 'assets/css/admin-post-review.css',
                array('aips-admin-style'),
                AIPS_VERSION
            );

            wp_enqueue_script(
                'aips-admin-post-review',
                AIPS_PLUGIN_URL . 'assets/js/admin-post-review.js',
                array('aips-admin-script'),
                AIPS_VERSION,
                true
            );

            wp_enqueue_script(
                'aips-admin-generated-posts',
                AIPS_PLUGIN_URL . 'assets/js/admin-generated-posts.js',
                array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script', 'aips-admin-view-session', 'aips-admin-post-review'),
                AIPS_VERSION,
                true
            );

            // Pass client-side threshold from config to JS
            $config = AIPS_Config::get_instance();
            $client_threshold = (int) $config->get_option('generated_posts_log_threshold_client', 20);
            wp_localize_script('aips-admin-generated-posts', 'aipsGeneratedPostsConfig', array(
                'clientLogThreshold' => $client_threshold,
                'siteUrl' => home_url(),
            ));

            wp_localize_script('aips-admin-generated-posts', 'aipsGeneratedPostsL10n', array(
                'nonce'                   => wp_create_nonce('aips_ajax_nonce'),
                'selectBulkAction'        => __('Please select a bulk action.', 'ai-post-scheduler'),
                'selectAtLeastOnePost'    => __('Please select at least one post.', 'ai-post-scheduler'),
                'unsupportedBulkAction'   => __('This bulk action is not yet supported.', 'ai-post-scheduler'),
                'confirmBulkRepairTitle'  => __('Regenerate Missing Components', 'ai-post-scheduler'),
                /* translators: %d: selected posts count */
                'confirmBulkRepairMessage'=> __('Regenerate missing components for %d selected post(s)?', 'ai-post-scheduler'),
                'confirmBulkRepairBtn'    => __('Yes, Regenerate Missing', 'ai-post-scheduler'),
                'repairing'               => __('Repairing…', 'ai-post-scheduler'),
                'repairSuccess'           => __('Missing components repaired successfully.', 'ai-post-scheduler'),
                /* translators: %s: error summary */
                'repairPartial'           => __('Repair finished with remaining issues: %s', 'ai-post-scheduler'),
                'repairFailed'            => __('Failed to repair partial post.', 'ai-post-scheduler'),
                /* translators: %d: repaired posts count */
                'bulkRepairSuccess'       => __('Repaired %d post(s).', 'ai-post-scheduler'),
                /* translators: 1: repaired count, 2: failed count */
                'bulkRepairPartial'       => __('Repaired %1$d post(s), %2$d still incomplete or failed.', 'ai-post-scheduler'),
                'bulkRepairFailed'        => __('Bulk partial repair failed.', 'ai-post-scheduler'),
                'stateComplete'           => __('Complete', 'ai-post-scheduler'),
                'stateExhausted'          => __('Exhausted', 'ai-post-scheduler'),
                'stateRetryable'          => __('Retryable', 'ai-post-scheduler'),
                'resolvedLabel'           => __('Resolved', 'ai-post-scheduler'),
                'requestFailed'           => __('Request failed. Please try again.', 'ai-post-scheduler'),
            ));

            // Localize Post Review script for Pending Review tab
            wp_localize_script('aips-admin-post-review', 'aipsPostReviewL10n', array(
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('aips_ajax_nonce'),
                'reloading' => __('Reloading...', 'ai-post-scheduler'),
                'confirmPublish' => __('Are you sure you want to publish this post?', 'ai-post-scheduler'),
                'confirmBulkPublish' => __('Are you sure you want to publish %d selected post(s)?', 'ai-post-scheduler'),
                'confirmDelete' => __('Are you sure you want to delete this post? This action cannot be undone.', 'ai-post-scheduler'),
                'confirmBulkDelete' => __('Are you sure you want to delete %d selected post(s)? This action cannot be undone.', 'ai-post-scheduler'),
                'confirmRegenerate' => __('Are you sure you want to regenerate this post? The current post will be deleted.', 'ai-post-scheduler'),
                'confirmBulkRegenerate' => __('Are you sure you want to regenerate %d selected post(s)? The current posts will be deleted.', 'ai-post-scheduler'),
                'publishSuccess' => __('Post published successfully!', 'ai-post-scheduler'),
                'bulkPublishSuccess' => __('%d posts published successfully!', 'ai-post-scheduler'),
                'bulkPublishQueued' => __('Publishing %d posts in the background. They will go live shortly.', 'ai-post-scheduler'),
                'deleteSuccess' => __('Post deleted successfully!', 'ai-post-scheduler'),
                'bulkDeleteSuccess' => __('%d posts deleted successfully!', 'ai-post-scheduler'),
                'regenerateSuccess' => __('Post regeneration started!', 'ai-post-scheduler'),
                'bulkRegenerateSuccess' => __('%d posts regeneration started!', 'ai-post-scheduler'),
                'publishError' => __('Failed to publish post.', 'ai-post-scheduler'),
                'deleteError' => __('Failed to delete post.', 'ai-post-scheduler'),
                'regenerateError' => __('Failed to regenerate post.', 'ai-post-scheduler'),
                'loadingError' => __('Failed to load draft posts.', 'ai-post-scheduler'),
                'loading' => __('Loading...', 'ai-post-scheduler'),
                'processing' => __('Processing...', 'ai-post-scheduler'),
                'publishing' => __('Publishing...', 'ai-post-scheduler'),
                'done' => __('Done!', 'ai-post-scheduler'),
                'publish' => __('Publish', 'ai-post-scheduler'),
                'deleting' => __('Deleting...', 'ai-post-scheduler'),
                'delete' => __('Delete', 'ai-post-scheduler'),
                'regenerating' => __('Regenerating...', 'ai-post-scheduler'),
                'regenerate' => __('Re-generate', 'ai-post-scheduler'),
                'noPostsSelected' => __('Please select at least one post.', 'ai-post-scheduler'),
                'noActionSelected' => __('Please select a bulk action.', 'ai-post-scheduler'),
                'noDraftPosts' => __('No Draft Posts', 'ai-post-scheduler'),
                'noDraftPostsDesc' => __('There are no draft posts waiting for review.', 'ai-post-scheduler'),
                'noPostsFound' => __('No Posts Found', 'ai-post-scheduler'),
                'noPostsFoundDesc' => __('No draft posts match your search criteria. Try a different search term.', 'ai-post-scheduler'),
                'fetchError' => __('Failed to load posts.', 'ai-post-scheduler'),
                'previewTitle' => __('Post Preview', 'ai-post-scheduler'),
                'loadingPreview' => __('Loading preview...', 'ai-post-scheduler'),
                'previewError' => __('Failed to load preview.', 'ai-post-scheduler'),
            ));

            // AI Edit Modal
            $this->enqueue_ai_edit_assets();
    }

    /**
     * Enqueue assets for the history page.
     */
    private function enqueue_history_assets() {
            $this->enqueue_ai_edit_assets();
            wp_enqueue_script(
                'aips-admin-view-session',
                AIPS_PLUGIN_URL . 'assets/js/admin-view-session.js',
                array('aips-admin-script'),
                AIPS_VERSION,
                true
            );

            wp_enqueue_script(
                'aips-admin-history',
                AIPS_PLUGIN_URL . 'assets/js/admin-history.js',
                array('jquery', 'aips-admin-script', 'aips-templates-script'),
                self::get_asset_version('assets/js/admin-history.js') . '-groups-1',
                true
            );

            wp_localize_script('aips-admin-history', 'aipsHistoryL10n', array(
                'loading'              => __('Loading…', 'ai-post-scheduler'),
                'reloading'            => __('Reloading…', 'ai-post-scheduler'),
                'loadingLogs'          => __('Loading logs…', 'ai-post-scheduler'),
                'historyDetailsTitle'  => __('History Details', 'ai-post-scheduler'),
                'historyContainerHeader' => __('History Container for ID: %d', 'ai-post-scheduler'),
                'errorLoading'         => __('Error loading logs.', 'ai-post-scheduler'),
                'errorReloading'       => __('Failed to reload history.', 'ai-post-scheduler'),
                'logsModalTitle'       => __('Logs — %s', 'ai-post-scheduler'),
                'logsHeading'          => __('Log Entries', 'ai-post-scheduler'),
                'noLogsFound'          => __('No log entries found for this container.', 'ai-post-scheduler'),
                'noResultsFound'       => __('No history containers match your current filters.', 'ai-post-scheduler'),
                'labelContainerId'     => __('Container ID', 'ai-post-scheduler'),
                'labelTitle'           => __('Title', 'ai-post-scheduler'),
                'labelTemplate'        => __('Template', 'ai-post-scheduler'),
                'labelStatus'          => __('Status', 'ai-post-scheduler'),
                'labelCreated'         => __('Created', 'ai-post-scheduler'),
                'labelCompleted'       => __('Completed', 'ai-post-scheduler'),
                'labelError'           => __('Error', 'ai-post-scheduler'),
                'labelPostId'          => __('Post', 'ai-post-scheduler'),
                'labelDuration'        => __('Duration', 'ai-post-scheduler'),
                'labelCreationMethod'  => __('Method', 'ai-post-scheduler'),
                'labelWhatHappened'    => __('What happened', 'ai-post-scheduler'),
                'labelOutcome'         => __('Outcome', 'ai-post-scheduler'),
                'labelRelatedEntities' => __('Related entities', 'ai-post-scheduler'),
                'labelWhatChanged'     => __('What changed', 'ai-post-scheduler'),
                'summaryHeading'       => __('Summary', 'ai-post-scheduler'),
                'labelAdvancedDetails' => __('Advanced details', 'ai-post-scheduler'),
                'summaryActionResearchRun' => __('Research run', 'ai-post-scheduler'),
                'summaryActionEmbeddings' => __('Embeddings processing', 'ai-post-scheduler'),
                'summaryActionAuthorTopics' => __('Author topic generation', 'ai-post-scheduler'),
                'summaryActionScheduledPosts' => __('Scheduled post generation', 'ai-post-scheduler'),
                'summaryActionPostGeneration' => __('Post generation', 'ai-post-scheduler'),
                'summaryActionAutomationTask' => __('Automation task', 'ai-post-scheduler'),
                'summaryOutcomeSuccess' => __('Success', 'ai-post-scheduler'),
                'summaryOutcomeFailed' => __('Failed', 'ai-post-scheduler'),
                'summaryOutcomeInProgress' => __('In progress', 'ai-post-scheduler'),
                'summaryEntityPost'    => __('Post', 'ai-post-scheduler'),
                'summaryEntityTemplate' => __('Template', 'ai-post-scheduler'),
                'summaryEntityPostId'  => __('Post ID', 'ai-post-scheduler'),
                'summaryEntityMethod'  => __('Method', 'ai-post-scheduler'),
                'summaryNoRelatedEntities' => __('No related entities detected', 'ai-post-scheduler'),
                'summaryChangedTitle'  => __('Title updated', 'ai-post-scheduler'),
                'summaryChangedContent' => __('Content updated', 'ai-post-scheduler'),
                'summaryChangedImage'  => __('Image generated/updated', 'ai-post-scheduler'),
                'summaryChangedPublished' => __('Published result', 'ai-post-scheduler'),
                'summaryChangedDraft'  => __('Draft result', 'ai-post-scheduler'),
                'summaryChangedError'  => __('Run ended with an error', 'ai-post-scheduler'),
                'summaryChangedNone'   => __('No major content changes detected', 'ai-post-scheduler'),
                'editPostLabel'        => __('Edit', 'ai-post-scheduler'),
                'clickToExpand'        => __('Click to expand %d items', 'ai-post-scheduler'),
                'clickToCollapse'      => __('Click to collapse', 'ai-post-scheduler'),
                'filterAll'            => __('All', 'ai-post-scheduler'),
                'filterByType'         => __('Filter:', 'ai-post-scheduler'),
                'typeLabels'           => AIPS_History_Type::get_all_types(),
                'colTimestamp'         => __('Timestamp', 'ai-post-scheduler'),
                'colType'              => __('Type', 'ai-post-scheduler'),
                'colLogType'           => __('Log Type', 'ai-post-scheduler'),
                'colDetails'           => __('Details', 'ai-post-scheduler'),
                'showDetails'          => __('Show details', 'ai-post-scheduler'),
                'hideDetails'          => __('Hide details', 'ai-post-scheduler'),
                'copyDetails'          => __('Copy', 'ai-post-scheduler'),
                'copiedDetails'        => __('Copied!', 'ai-post-scheduler'),
                'confirmDelete'        => __('Delete this history container? This cannot be undone.', 'ai-post-scheduler'),
                'confirmBulkDelete'    => __('Delete the selected history containers? This cannot be undone.', 'ai-post-scheduler'),
                'confirmDeleteLabel'   => __('Yes, delete', 'ai-post-scheduler'),
                'cancelLabel'          => __('No, cancel', 'ai-post-scheduler'),
                'deletedSuccess'       => __('Items deleted successfully.', 'ai-post-scheduler'),
                'errorDeleting'        => __('Error deleting items.', 'ai-post-scheduler'),
                'deleting'             => __('Deleting…', 'ai-post-scheduler'),
                'clearing'             => __('Clearing…', 'ai-post-scheduler'),
                'retrying'             => __('Retrying…', 'ai-post-scheduler'),
                'processing'           => __('Processing…', 'ai-post-scheduler'),
                'done'                 => __('Done!', 'ai-post-scheduler'),
                'errorRetrying'        => __('An error occurred. Please try again.', 'ai-post-scheduler'),
                'heartbeatUnavailable' => __('Heartbeat API unavailable.', 'ai-post-scheduler'),
                'processingGroup'      => __('Processing', 'ai-post-scheduler'),
                'expandGroup'          => __('Show runs', 'ai-post-scheduler'),
                'collapseGroup'        => __('Hide runs', 'ai-post-scheduler'),
            ));
    }

    /**
     * Enqueue assets for the onboarding page.
     */
    private function enqueue_onboarding_assets() {
            $this->enqueue_ai_assistance_assets( array( 'aips-admin-onboarding' ), 'content_strategy' );

            wp_enqueue_script(
                'aips-admin-onboarding',
                AIPS_PLUGIN_URL . 'assets/js/onboarding.js',
                array('aips-admin-script', 'aips-templates-script'),
                AIPS_VERSION,
                true
            );

            wp_localize_script('aips-admin-onboarding', 'aipsOnboardingL10n', array(
                'confirmSkipOnboarding' => __('Skip the Onboarding Wizard? You can restart it later from System Status.', 'ai-post-scheduler'),
            ));
    }

    /**
     * Enqueue assets for the campaign wizard page.
     */
    private function enqueue_campaign_wizard_assets() {
            wp_enqueue_style(
                'aips-campaigns-style',
                AIPS_PLUGIN_URL . 'assets/css/campaigns.css',
                array('aips-admin-style'),
                AIPS_VERSION
            );

            wp_enqueue_script(
                'aips-admin-campaign-wizard',
                AIPS_PLUGIN_URL . 'assets/js/campaign-wizard.js',
                array('aips-admin-script'),
                AIPS_VERSION,
                true
            );

            wp_localize_script('aips-admin-campaign-wizard', 'aipsCampaignWizardL10n', array(
                'confirmFinalize'        => __('Create this campaign and schedule it now?', 'ai-post-scheduler'),
                'created'                => __('Campaign created.', 'ai-post-scheduler'),
                'confirmTitle'           => __('Confirm', 'ai-post-scheduler'),
                'createCampaignButton'   => __('Create Campaign', 'ai-post-scheduler'),
                'summaryCampaign'        => __('Campaign', 'ai-post-scheduler'),
                'summaryGoal'            => __('Goal', 'ai-post-scheduler'),
                'summaryPostType'        => __('Post type', 'ai-post-scheduler'),
                'summaryTemplate'        => __('Template', 'ai-post-scheduler'),
                'summaryCadence'         => __('Cadence', 'ai-post-scheduler'),
                'summaryFirstRun'        => __('First run', 'ai-post-scheduler'),
                'summaryReviewPolicy'    => __('Review policy', 'ai-post-scheduler'),
                'summaryPostStatus'      => __('Post status', 'ai-post-scheduler'),
                'campaignWizardAIGenerateNonce' => wp_create_nonce('aips_campaign_wizard_ai_generate'),
                'nonceAiGenerate'              => wp_create_nonce('aips_campaign_wizard_ai_generate'),
                'aiModeTitle'            => __('Choose Campaign Setup Mode', 'ai-post-scheduler'),
                'aiModeMessage'          => __('Would you like Guided AI Setup to prefill your campaign fields, or configure everything manually?', 'ai-post-scheduler'),
                'advancedModeTitle'      => __('Advanced Mode', 'ai-post-scheduler'),
                'aiModeButton'           => __('Guided AI Setup', 'ai-post-scheduler'),
                'aiFormTitle'            => __('Guided AI Setup', 'ai-post-scheduler'),
                'aiGenerateButton'       => __('Generate Campaign', 'ai-post-scheduler'),
                'aiGeneratingMessage'    => __('Generating campaign fields with AI…', 'ai-post-scheduler'),
                'aiSuccessMessage'       => __('Campaign fields filled in by AI — review and adjust as needed.', 'ai-post-scheduler'),
                'cancelButton'           => __('Cancel', 'ai-post-scheduler'),
                'topicNicheLabel'        => __('Topic / Niche', 'ai-post-scheduler'),
                'topicNicheExample'      => __('Example: WordPress SEO for local businesses', 'ai-post-scheduler'),
                'targetAudienceLabel'    => __('Target Audience', 'ai-post-scheduler'),
                'targetAudienceExample'  => __('Example: Small business owners with limited technical knowledge', 'ai-post-scheduler'),
                'contentToneLabel'       => __('Content Tone', 'ai-post-scheduler'),
                'publishingGoalLabel'    => __('Publishing Goal', 'ai-post-scheduler'),
                'publishingGoalExample'  => __('Example: Drive organic traffic and convert readers to consultation bookings', 'ai-post-scheduler'),
                'outputStyleLabel'       => __('Template Output Style', 'ai-post-scheduler'),
                'outputStyleEducational' => __('Educational/tutorial', 'ai-post-scheduler'),
                'outputStyleListicle'    => __('Listicle', 'ai-post-scheduler'),
                'outputStyleComparison'  => __('Comparison', 'ai-post-scheduler'),
                'outputStyleHowTo'       => __('How-to guide', 'ai-post-scheduler'),
                'outputStyleOpinion'     => __('Opinion/editorial', 'ai-post-scheduler'),
                'outputStyleFaq'         => __('FAQ-based', 'ai-post-scheduler'),
                'outputStyleCaseStudy'   => __('Case-study style', 'ai-post-scheduler'),
                'outputStyleNews'        => __('News analysis', 'ai-post-scheduler'),
                'strategyPreviewTitle'   => __('Campaign Strategy Preview', 'ai-post-scheduler'),
                'strategyPreviewMessage' => __('Review the proposed plan before applying it to your wizard fields.', 'ai-post-scheduler'),
                'previewCampaignName'    => __('Campaign Name', 'ai-post-scheduler'),
                'previewAudience'        => __('Who this campaign is for', 'ai-post-scheduler'),
                'postTypeLabel'          => __('Post Type', 'ai-post-scheduler'),
                'promptOverrideLabel'    => __('Prompt Override (Optional)', 'ai-post-scheduler'),
                'promptOverridePlaceholder' => __('Leave empty to use main template', 'ai-post-scheduler'),
                'quantityLabel'          => __('Quantity', 'ai-post-scheduler'),
                'removeRuleTitle'        => __('Remove', 'ai-post-scheduler'),
                'previewContentAngle'    => __('Content angle', 'ai-post-scheduler'),
                'previewCadence'         => __('Posting cadence', 'ai-post-scheduler'),
                'previewTone'            => __('Recommended tone', 'ai-post-scheduler'),
                'previewTemplateStyle'   => __('Template style', 'ai-post-scheduler'),
                'previewIdeas'           => __('Sample article ideas', 'ai-post-scheduler'),
                'previewRisks'           => __('Risks / assumptions', 'ai-post-scheduler'),
                'previewAcceptAll'       => __('Accept all', 'ai-post-scheduler'),
                'previewRegenerate'      => __('Regenerate', 'ai-post-scheduler'),
                'previewEditAnswers'     => __('Edit answers', 'ai-post-scheduler'),
                'previewApplySelected'   => __('Apply selectively', 'ai-post-scheduler'),
                'previewSelectHeading'   => __('Select fields to apply', 'ai-post-scheduler'),
                'previewApplyButton'     => __('Apply selected fields', 'ai-post-scheduler'),
                'previewSelectRequired'  => __('Select at least one field to apply.', 'ai-post-scheduler'),
                'promptTemplateLabel'    => __('Prompt Template', 'ai-post-scheduler'),
                'titlePromptLabel'       => __('Title Prompt', 'ai-post-scheduler'),
                'reviewPolicyLabel'      => __('Review Policy', 'ai-post-scheduler'),
                'campaignModeLabel'      => __('Campaign Mode', 'ai-post-scheduler'),
                'previewNoData'          => __('No preview details were returned by AI.', 'ai-post-scheduler'),
                'regeneratingMessage'    => __('Regenerating campaign strategy…', 'ai-post-scheduler'),
                'preferredFrequencyLabel' => __('Preferred Post Frequency', 'ai-post-scheduler'),
                'postTypeLabel'          => __('Post Type', 'ai-post-scheduler'),
                'toneConversational'     => __('Conversational', 'ai-post-scheduler'),
                'toneProfessional'       => __('Professional', 'ai-post-scheduler'),
                'toneTechnical'          => __('Technical', 'ai-post-scheduler'),
                'toneFriendly'           => __('Friendly', 'ai-post-scheduler'),
            ));
    }

    /**
     * Enqueue assets for the campaigns page.
     */
    private function enqueue_campaigns_assets() {
            wp_enqueue_style(
                'aips-campaigns-style',
                AIPS_PLUGIN_URL . 'assets/css/campaigns.css',
                array('aips-admin-style'),
                AIPS_VERSION
            );

            wp_enqueue_script(
                'aips-admin-campaigns',
                AIPS_PLUGIN_URL . 'assets/js/campaigns.js',
                array('aips-admin-script'),
                AIPS_VERSION,
                true
            );

            wp_localize_script('aips-admin-campaigns', 'aipsCampaignsL10n', array(
                'confirmDuplicate'       => __('Duplicate this campaign? The copy will be created in a paused state.', 'ai-post-scheduler'),
                'confirmArchive'         => __('Archive this campaign? It will be hidden from the active campaigns list.', 'ai-post-scheduler'),
                'confirmDelete'          => __('Delete this campaign? Its schedules are deleted and its templates are unlinked. Campaigns that have generated posts can only be archived.', 'ai-post-scheduler'),
                'errorToggle'            => __('Failed to update campaign.', 'ai-post-scheduler'),
                'errorDuplicate'         => __('Failed to duplicate campaign.', 'ai-post-scheduler'),
                'errorArchive'           => __('Failed to archive campaign.', 'ai-post-scheduler'),
                'errorRestore'           => __('Failed to restore campaign.', 'ai-post-scheduler'),
                'errorDelete'            => __('Failed to delete campaign.', 'ai-post-scheduler'),
                'errorNetwork'           => __('Network error. Please try again.', 'ai-post-scheduler'),
                'selectTemplateRequired' => __('Please select a template to link.', 'ai-post-scheduler'),
                'confirmUnlinkTemplate'  => __('Unlink this template from the campaign? The template itself will not be deleted.', 'ai-post-scheduler'),
                'unlinkTemplateTitle'    => __('Unlink Template', 'ai-post-scheduler'),
                'unlinkAction'           => __('Unlink', 'ai-post-scheduler'),
                'cancelAction'           => __('Cancel', 'ai-post-scheduler'),
                'errorLinkTemplate'      => __('Failed to link template to campaign.', 'ai-post-scheduler'),
                'errorUnlinkTemplate'    => __('Failed to unlink template from campaign.', 'ai-post-scheduler'),
                'errorUpdateOverrides'   => __('Failed to update template overrides.', 'ai-post-scheduler'),
                'confirmRunAll'          => __('Run all active templates linked to this campaign now?', 'ai-post-scheduler'),
                'runAllTitle'            => __('Run All Templates', 'ai-post-scheduler'),
                'runAllSuccess'          => __('Campaign execution complete.', 'ai-post-scheduler'),
                'runAllError'            => __('Failed to execute campaign templates.', 'ai-post-scheduler'),
                'running'                => __('Running...', 'ai-post-scheduler'),
                'archiving'              => __('Archiving...', 'ai-post-scheduler'),
                'restoring'              => __('Restoring...', 'ai-post-scheduler'),
                'deleting'               => __('Deleting...', 'ai-post-scheduler'),
                'processing'             => __('Processing...', 'ai-post-scheduler'),
                'campaignsUrl'           => admin_url('admin.php?page=aips-campaigns'),
                'errorRefresh'           => __('The page could not be refreshed. Please reload it to see the latest changes.', 'ai-post-scheduler'),
                'errorCreate'            => __('Failed to create campaign.', 'ai-post-scheduler'),
                'errorRunNow'            => __('Failed to run campaign schedule.', 'ai-post-scheduler'),
                'nameRequired'           => __('Please enter a campaign name.', 'ai-post-scheduler'),
                'confirmRunNow'          => __('Run this campaign schedule now? This will immediately generate content.', 'ai-post-scheduler'),
                'runNowTitle'            => __('Run Now', 'ai-post-scheduler'),
                'runNowAction'           => __('Run Now', 'ai-post-scheduler'),
                'runNowSuccess'          => __('Campaign schedule completed.', 'ai-post-scheduler'),
                /* translators: {current} and {total} are replaced in JavaScript with numbers. */
                'runAllProgress'         => __('Generating {current} of {total}...', 'ai-post-scheduler'),
                /* translators: {generated} and {total} are replaced in JavaScript with numbers. */
                'runAllSummary'          => __('Generated {generated} of {total} posts.', 'ai-post-scheduler'),
                'duplicateTitle'         => __('Duplicate Campaign', 'ai-post-scheduler'),
                'duplicateAction'        => __('Duplicate', 'ai-post-scheduler'),
                'duplicateSuccess'       => __('Campaign duplicated.', 'ai-post-scheduler'),
                'archiveTitle'           => __('Archive Campaign', 'ai-post-scheduler'),
                'archiveAction'          => __('Archive', 'ai-post-scheduler'),
                'archiveSuccess'         => __('Campaign archived.', 'ai-post-scheduler'),
                'restoreSuccess'         => __('Campaign restored.', 'ai-post-scheduler'),
                'deleteTitle'            => __('Delete Campaign', 'ai-post-scheduler'),
                'deleteAction'           => __('Delete', 'ai-post-scheduler'),
                'deleteSuccess'          => __('Campaign deleted.', 'ai-post-scheduler'),
                'toggleSuccess'          => __('Campaign updated.', 'ai-post-scheduler'),
                'linkTemplateSuccess'    => __('Template linked to campaign.', 'ai-post-scheduler'),
                'unlinkTemplateSuccess'  => __('Template unlinked from campaign.', 'ai-post-scheduler'),
                'overridesSaved'         => __('Template overrides updated.', 'ai-post-scheduler'),
            ));
    }

    /**
     * Enqueue assets for the dev-tools page.
     */
    private function enqueue_dev_tools_assets() {
            wp_enqueue_script(
                'aips-admin-dev-tools',
                AIPS_PLUGIN_URL . 'assets/js/admin-dev-tools.js',
                array('aips-admin-script'),
                AIPS_VERSION,
                true
            );
    }

    /**
     * Enqueue assets for the status_1 page.
     */
    private function enqueue_status_1_assets() {
            wp_enqueue_script(
                'aips-admin-db',
                AIPS_PLUGIN_URL . 'assets/js/admin-db.js',
                array('aips-admin-script'),
                AIPS_VERSION,
                true
            );
    }

    /**
     * Enqueue assets for the taxonomy page.
     */
    private function enqueue_taxonomy_assets() {
            wp_enqueue_style(
                'aips-authors-style',
                AIPS_PLUGIN_URL . 'assets/css/authors.css',
                array('aips-admin-style'),
                AIPS_VERSION
            );

            wp_enqueue_script(
                'aips-admin-taxonomy',
                AIPS_PLUGIN_URL . 'assets/js/taxonomy.js',
                array('jquery', 'aips-utilities-script', 'aips-templates-script'),
                AIPS_VERSION,
                true
            );

            wp_localize_script('aips-admin-taxonomy', 'aipsTaxonomyL10n', array(
                'nonce'                  => wp_create_nonce('aips_ajax_nonce'),
                'selectTaxonomyType'     => __('Please select a taxonomy type.', 'ai-post-scheduler'),
                'selectPost'             => __('Please select at least one post.', 'ai-post-scheduler'),
                'selectAction'           => __('Please select an action.', 'ai-post-scheduler'),
                'selectItem'             => __('Please select at least one item.', 'ai-post-scheduler'),
                'confirmBulkAction'      => __('Are you sure you want to %s %d items?', 'ai-post-scheduler'),
                'confirmDelete'          => __('Are you sure you want to delete this item?', 'ai-post-scheduler'),
                'confirmCreateTerm'      => __('Create this term in WordPress?', 'ai-post-scheduler'),
                'generating'             => __('Generating...', 'ai-post-scheduler'),
                'generate'               => __('Generate', 'ai-post-scheduler'),
                'actionFailed'           => __('Action failed.', 'ai-post-scheduler'),
                'generationFailed'       => __('Generation failed.', 'ai-post-scheduler'),
                'deleteFailed'           => __('Delete failed.', 'ai-post-scheduler'),
                'termCreationFailed'     => __('Term creation failed.', 'ai-post-scheduler'),
                'updateFailed'           => __('Update failed.', 'ai-post-scheduler'),
                'item'                   => __('item', 'ai-post-scheduler'),
                'items'                  => __('items', 'ai-post-scheduler'),
            ));
    }

    /**
     * Enqueue assets for the sources page.
     */
    private function enqueue_sources_assets() {
            $this->enqueue_ai_assistance_assets( array( 'aips-admin-sources' ), 'sources' );

            wp_enqueue_script(
                'aips-admin-sources',
                AIPS_PLUGIN_URL . 'assets/js/admin-sources.js',
                array('jquery', 'aips-utilities-script'),
                AIPS_VERSION,
                true
            );

            wp_localize_script('aips-admin-sources', 'aipsSourcesL10n', array(
                'addNewSource'      => __('Add New Source', 'ai-post-scheduler'),
                'editSource'        => __('Edit Source', 'ai-post-scheduler'),
                'saveSource'        => __('Save Source', 'ai-post-scheduler'),
                'saving'            => __('Saving…', 'ai-post-scheduler'),
                'deleteConfirm'     => __('Are you sure you want to delete this source?', 'ai-post-scheduler'),
                'saveFailed'        => __('Failed to save source.', 'ai-post-scheduler'),
                'deleteFailed'      => __('Failed to delete source.', 'ai-post-scheduler'),
                'toggleFailed'      => __('Failed to update source status.', 'ai-post-scheduler'),
                'urlRequired'       => __('A URL is required.', 'ai-post-scheduler'),
                'groupNameRequired' => __('Please enter a group name.', 'ai-post-scheduler'),
                'deleteGroupConfirm' => __('Delete this Source Group? Sources in this group will not be deleted.', 'ai-post-scheduler'),
                'deleteDataConfirm'  => __('Are you sure you want to delete this source data record?', 'ai-post-scheduler'),
                'viewDataFailed'     => __('Failed to load source data.', 'ai-post-scheduler'),
                'saveDataFailed'     => __('Failed to save source data.', 'ai-post-scheduler'),
                'deleteDataFailed'   => __('Failed to delete source data.', 'ai-post-scheduler'),
                'saveData'           => __('Save Source Data', 'ai-post-scheduler'),
                'sourceDataNonces'   => array(
                    'get'    => wp_create_nonce('aips_source_data_get'),
                    'save'   => wp_create_nonce('aips_source_data_save'),
                    'delete' => wp_create_nonce('aips_source_data_delete'),
                ),
            ));
    }

	/**
	 * Enqueue assets for the settings page.
	 */
	private function enqueue_settings_assets() {
		$this->enqueue_ai_assistance_assets( array( 'aips-admin-settings' ), 'content_strategy' );

		wp_enqueue_script(
			'aips-admin-settings',
			AIPS_PLUGIN_URL . 'assets/js/admin-settings.js',
			array('aips-admin-script'),
			AIPS_VERSION,
			true
		);

		wp_localize_script('aips-admin-settings', 'aipsSettingsL10n', array(
			'saving'                 => __('Saving…', 'ai-post-scheduler'),
			'sending'                => __('Sending…', 'ai-post-scheduler'),
			'saveSuccess'            => __('Settings saved successfully.', 'ai-post-scheduler'),
			'saveError'              => __('Failed to save settings.', 'ai-post-scheduler'),
			'payloadError'           => __('No settings were found to save.', 'ai-post-scheduler'),
			'unsavedChanges'         => __('Unsaved changes in this tab', 'ai-post-scheduler'),
			'allSaved'               => __('All changes saved', 'ai-post-scheduler'),
			'unsavedPrompt'          => __('You have unsaved settings changes. Leave without saving?', 'ai-post-scheduler'),
			'unsavedTabSwitch'       => __('You have unsaved changes in this tab. Switch tabs and discard them?', 'ai-post-scheduler'),
			'copied'                 => __('Copied!', 'ai-post-scheduler'),
			/* translators: %s: shortcode text copied to clipboard */
			'shortcodeCopied'        => __('Shortcode copied to clipboard: %s', 'ai-post-scheduler'),
			'discovering'            => __('Discovering…', 'ai-post-scheduler'),
			/* translators: %d: number of discovered Meow AI Engine environments */
			'envsFound'              => __('— Select a discovered environment (%d found) —', 'ai-post-scheduler'),
			'noMeowEnvs'             => __('No custom embedding environments detected in Meow AI Engine.', 'ai-post-scheduler'),
			'fetchEnvsFail'          => __('Could not fetch Meow environments.', 'ai-post-scheduler'),
			'activeAutoProvider'     => class_exists('AIPS_AI_Provider_Factory') ? (string) key(AIPS_AI_Provider_Factory::available_providers()) : '',
			'modelsRefreshed'        => __('Models refreshed.', 'ai-post-scheduler'),
			'modelsRefreshError'     => __('Failed to refresh models.', 'ai-post-scheduler'),
			'digestSent'             => __('Digest sent successfully.', 'ai-post-scheduler'),
			'flushDigestFail'        => __('Failed to send digest.', 'ai-post-scheduler'),
			/* translators: %s: settings tab label */
			'resetTabConfirm'        => __('Reset all settings in "%s" back to their default values? Secret keys are never reset.', 'ai-post-scheduler'),
			'resetTabDefaultSuccess' => __('Tab settings reset to defaults.', 'ai-post-scheduler'),
			'resetTabFail'           => __('Failed to reset settings.', 'ai-post-scheduler'),
			'resetTabNetworkError'   => __('Network error while resetting settings.', 'ai-post-scheduler'),
			'exportSuccess'          => __('Settings exported successfully (secrets excluded).', 'ai-post-scheduler'),
			'exportFail'             => __('Failed to export settings.', 'ai-post-scheduler'),
			'exportNetworkError'     => __('Network error while exporting settings.', 'ai-post-scheduler'),
			'importInvalidJson'      => __('Invalid JSON file. Please select a valid AIPS settings export.', 'ai-post-scheduler'),
			/* translators: %s: JSON file name */
			'importConfirm'          => __('Import settings from "%s"? Existing non-secret settings will be overwritten.', 'ai-post-scheduler'),
			'importSuccess'          => __('Settings imported successfully.', 'ai-post-scheduler'),
			'importFail'             => __('Failed to import settings.', 'ai-post-scheduler'),
			'importNetworkError'     => __('Network error while importing settings.', 'ai-post-scheduler'),
			'noMatchingSettings'     => __('No matching settings found.', 'ai-post-scheduler'),
		));

		wp_enqueue_script(
			'aips-admin-gsc',
			AIPS_PLUGIN_URL . 'assets/js/admin-gsc.js',
			array('jquery', 'aips-admin-script', 'aips-utilities-script'),
			AIPS_VERSION,
			true
		);

		wp_localize_script('aips-admin-gsc', 'aipsGscL10n', array(
			'nonce'                  => wp_create_nonce('aips_ajax_nonce'),
			'working'                => __('Working…', 'ai-post-scheduler'),
			'error'                  => __('The Search Console request failed. Please try again.', 'ai-post-scheduler'),
			'cancel'                 => __('Cancel', 'ai-post-scheduler'),
			'disconnect'             => __('Disconnect', 'ai-post-scheduler'),
			'disconnected'           => __('Not connected', 'ai-post-scheduler'),
			'confirmDisconnectTitle' => __('Disconnect Search Console', 'ai-post-scheduler'),
			'confirmDisconnect'      => __('Delete the saved service account key? Daily keyword syncs stop until you add a key again.', 'ai-post-scheduler'),
		));
	}

    /**
     * Enqueue assets for the status_2 page.
     */
    private function enqueue_status_2_assets() {
            wp_enqueue_script(
                'aips-admin-system-status',
                AIPS_PLUGIN_URL . 'assets/js/admin-system-status.js',
                array('aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
                AIPS_VERSION,
                true
            );
            wp_localize_script('aips-admin-system-status', 'aipsSystemStatusL10n', array(
                'nonce'                                 => wp_create_nonce('aips_reset_circuit_breaker'),
                'nonceCronReschedule'                   => wp_create_nonce('aips_status_reschedule_missed_cron'),
                'nonceRetrySlices'                      => wp_create_nonce('aips_status_retry_failed_slices'),
                'nonceRepairCampaignData'               => wp_create_nonce('aips_status_repair_campaign_data'),
                'nonceClearPartialGenerations'          => wp_create_nonce('aips_status_clear_partial_generations'),
                'nonceCleanupStaleJobsCache'            => wp_create_nonce('aips_status_cleanup_stale_jobs_cache'),
                'nonceRebuildCaches'                  => wp_create_nonce('aips_rebuild_caches'),
                'nonceRefreshSystem'                    => wp_create_nonce('aips_status_refresh_system'),
                'nonceClearEmbeddingsCache'             => wp_create_nonce('aips_status_clear_embeddings_cache'),
                'nonceCleanupNotifications'             => wp_create_nonce('aips_status_cleanup_notifications'),
                'nonceResetResilience'                  => wp_create_nonce('aips_status_reset_resilience'),
                'nonceRepairDatetime'                   => wp_create_nonce('aips_status_repair_datetime'),
                'noncePruneHistoryLogs'                 => wp_create_nonce('aips_status_prune_history_logs'),
                'nonceCleanEmbeddings'                  => wp_create_nonce('aips_status_clean_orphaned_embeddings'),
                'nonceOptimizeTable'                    => wp_create_nonce('aips_status_optimize_table'),
                'nonceGetTables'                        => wp_create_nonce('aips_status_get_tables'),
                'confirmPruneHistoryLogs'               => __('Prune generation logs older than configured retention period?', 'ai-post-scheduler'),
                'confirmCleanEmbeddings'                => __('Clean orphaned embeddings for posts that no longer exist?', 'ai-post-scheduler'),
                'confirmOptimizeTable'                  => __('Run OPTIMIZE TABLE on this table? This can briefly lock the table on large sites.', 'ai-post-scheduler'),
                'confirmRefreshSystemDestructive'       => __('This includes one or more tasks that permanently delete data (e.g. history-log pruning, orphaned embeddings cleanup). Continue?', 'ai-post-scheduler'),
                'tableOptimized'                        => __('Table optimized successfully.', 'ai-post-scheduler'),
                'tablesRefreshed'                       => __('Table sizes refreshed.', 'ai-post-scheduler'),
                'refreshRunning'                        => __('Refreshing system…', 'ai-post-scheduler'),
                'refreshDone'                           => __('System refresh complete.', 'ai-post-scheduler'),
                'refreshPartial'                        => __('System refresh finished with some failures.', 'ai-post-scheduler'),
                'selectTasksRequired'                   => __('Select at least one maintenance task to run.', 'ai-post-scheduler'),
                'rebuildingCaches'                      => __('Rebuilding caches…', 'ai-post-scheduler'),
                'rebuildDone'                           => __('Caches rebuilt successfully.', 'ai-post-scheduler'),
                'selectCachesRequired'                  => __('Select at least one cache subsystem to rebuild.', 'ai-post-scheduler'),
                'hideDetails'                           => __('Hide Details', 'ai-post-scheduler'),
                'showDetails'                           => __('Show Details', 'ai-post-scheduler'),
                'resetSuccess'                          => __('Circuit reset.', 'ai-post-scheduler'),
                /* translators: 1: pending catch-up slots count, 2: pending catch-up posts count */
                'resetCatchupPending'                   => __('%1$d missed catch-up slot(s) (%2$d post(s)) pending.', 'ai-post-scheduler'),
                'viewSchedules'                         => __('View Schedules', 'ai-post-scheduler'),
                'schedulesUrl'                          => AIPS_Admin_Menu_Helper::get_page_url('schedule'),
                'resetFailed'                           => __('Reset failed.', 'ai-post-scheduler'),
                'requestFailed'                         => __('Request failed. Please try again.', 'ai-post-scheduler'),
            ));
    }

    /**
     * Enqueue assets for the main dashboard page.
     */
	private function enqueue_dashboard_assets() {
		wp_enqueue_script(
			'aips-chartjs',
			apply_filters(
				'aips_chartjs_src',
				AIPS_PLUGIN_URL . 'assets/js/vendor/chart.umd.min.js'
			),
			array(),
			'4.4.2',
			true
		);

		wp_enqueue_script(
			'aips-dashboard-script',
			AIPS_PLUGIN_URL . 'assets/js/admin-dashboard.js',
			array('jquery', 'aips-utilities-script', 'aips-admin-script', 'aips-chartjs', 'aips-templates-script'),
			AIPS_VERSION,
			true
		);

		wp_localize_script('aips-dashboard-script', 'aipsDashboardL10n', array(
			'nonce'                => wp_create_nonce('aips_ajax_nonce'),
			'chartPostsTitle'      => __('Post Generations by Day', 'ai-post-scheduler'),
			'chartTopicsTitle'     => __('Topic Generations by Day', 'ai-post-scheduler'),
			'chartErrorRateTitle'  => __('AI Error Rate (%)', 'ai-post-scheduler'),
			'chartCompletedLabel'  => __('Completed', 'ai-post-scheduler'),
			'chartFailedLabel'     => __('Failed', 'ai-post-scheduler'),
			'chartTopicsLabel'     => __('Topics Generated', 'ai-post-scheduler'),
			'chartErrorRateLabel'  => __('Error Rate (%)', 'ai-post-scheduler'),
			'chartUnavailable'     => __('Chart library failed to load.', 'ai-post-scheduler'),
		));
	}

	/**
	 * Enqueue the Monetization > Analytics view and the reusable statistics
	 * modals (both in AIPS.MonetizationAnalytics) for the Monetization tab.
	 *
	 * @return void
	 */
	private function enqueue_monetization_analytics_assets() {
		wp_enqueue_style(
			'aips-monetization-analytics',
			AIPS_PLUGIN_URL . 'assets/css/admin-monetization-analytics.css',
			array( 'aips-admin-style' ),
			AIPS_VERSION
		);

		wp_enqueue_script(
			'aips-chartjs',
			apply_filters(
				'aips_chartjs_src',
				AIPS_PLUGIN_URL . 'assets/js/vendor/chart.umd.min.js'
			),
			array(),
			'4.4.2',
			true
		);

		wp_enqueue_script(
			'aips-monetization-analytics',
			AIPS_PLUGIN_URL . 'assets/js/admin-monetization-analytics.js',
			array( 'jquery', 'aips-utilities-script', 'aips-templates-script', 'aips-admin-script', 'aips-chartjs' ),
			AIPS_VERSION,
			true
		);

		wp_localize_script( 'aips-monetization-analytics', 'aipsMonetizationAnalyticsL10n', array(
			'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
			'nonce'                => wp_create_nonce( 'aips_ajax_nonce' ),
			'loadFailed'           => __( 'Could not load analytics. Please try again.', 'ai-post-scheduler' ),
			'statsLoadFailed'      => __( 'Could not load statistics. Please try again.', 'ai-post-scheduler' ),
			'exportFailed'         => __( 'The CSV export failed. Please try again.', 'ai-post-scheduler' ),
			'exportStarted'        => __( 'CSV download started.', 'ai-post-scheduler' ),
			'invalidRange'         => __( 'Choose a start and end date, with the start on or before the end.', 'ai-post-scheduler' ),
			'unavailable'          => __( 'Unavailable', 'ai-post-scheduler' ),
			'unavailableCtr'       => __( 'No ad impressions recorded in this range.', 'ai-post-scheduler' ),
			'unavailableRevenue'   => __( 'No conversions with revenue were recorded in this range.', 'ai-post-scheduler' ),
			'unavailableEpc'       => __( 'Needs affiliate clicks and recorded offer conversions.', 'ai-post-scheduler' ),
			'unavailableRpm'       => __( 'Needs ad impressions and recorded ad-set conversions.', 'ai-post-scheduler' ),
			/* translators: 1: ad clicks, 2: affiliate clicks */
			'clicksBreakdown'      => __( '%1$s ad · %2$s affiliate', 'ai-post-scheduler' ),
			/* translators: 1: range start date, 2: range end date */
			'rangeLabel'           => __( '%1$s to %2$s (UTC)', 'ai-post-scheduler' ),
			'chartImpressions'     => __( 'Ad impressions', 'ai-post-scheduler' ),
			'chartAdClicks'        => __( 'Ad clicks', 'ai-post-scheduler' ),
			'chartOfferClicks'     => __( 'Affiliate clicks', 'ai-post-scheduler' ),
			'chartClicks'          => __( 'Clicks', 'ai-post-scheduler' ),
			'chartConversions'     => __( 'Conversions', 'ai-post-scheduler' ),
			'chartUnavailable'     => __( 'Chart library failed to load.', 'ai-post-scheduler' ),
			/* translators: %s: ad set name */
			'adSetStatsTitle'      => __( 'Ad set statistics: %s', 'ai-post-scheduler' ),
			/* translators: %s: affiliate offer name */
			'offerStatsTitle'      => __( 'Offer statistics: %s', 'ai-post-scheduler' ),
			'noAdSets'             => __( 'No ad set impressions or clicks were recorded in this range.', 'ai-post-scheduler' ),
			'noOffers'             => __( 'No affiliate offer clicks or conversions were recorded in this range.', 'ai-post-scheduler' ),
			'noAdSetEvents'        => __( 'No impressions or clicks were recorded for this ad set in this range.', 'ai-post-scheduler' ),
			'noOfferEvents'        => __( 'No clicks or conversions were recorded for this offer in this range.', 'ai-post-scheduler' ),
			'labelImpressions'     => __( 'Impressions', 'ai-post-scheduler' ),
			'labelClicks'          => __( 'Clicks', 'ai-post-scheduler' ),
			'labelCtr'             => __( 'CTR', 'ai-post-scheduler' ),
			'labelConversions'     => __( 'Conversions', 'ai-post-scheduler' ),
			'labelRevenue'         => __( 'Revenue', 'ai-post-scheduler' ),
			'labelEpc'             => __( 'EPC', 'ai-post-scheduler' ),
			/* translators: %d: numeric ID */
			'unnamed'              => __( '(unnamed #%d)', 'ai-post-scheduler' ),
		) );
	}

    /**
     * Enqueue assets for the internal-links page.
     */
    private function enqueue_internal_links_assets() {
            wp_enqueue_script(
                'aips-admin-internal-links',
                AIPS_PLUGIN_URL . 'assets/js/admin-internal-links.js',
                array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script', 'aips-background-processes'),
                AIPS_VERSION,
                true
            );
            wp_localize_script('aips-admin-internal-links', 'aipsInternalLinksL10n', array(
                'nonce'                    => wp_create_nonce('aips_ajax_nonce'),
                'confirmDelete'            => __('Delete this suggestion? This cannot be undone.', 'ai-post-scheduler'),
                'confirmClearIndex'        => __('Clear the entire index and all suggestions? This cannot be undone.', 'ai-post-scheduler'),
                'indexingStarted'          => __('Indexing started. Posts will be processed in the background.', 'ai-post-scheduler'),
                'indexingNotAvailable'     => __('Embeddings are not available. Please configure AI Engine.', 'ai-post-scheduler'),
                'generating'               => __('Generating…', 'ai-post-scheduler'),
                'reindexing'               => __('Re-indexing…', 'ai-post-scheduler'),
                'loading'                  => __('Loading…', 'ai-post-scheduler'),
                'noSuggestions'            => __('No suggestions found. Run indexing and generate suggestions to see results.', 'ai-post-scheduler'),
                'errorLoading'             => __('Error loading suggestions.', 'ai-post-scheduler'),
                'errorDeleting'            => __('Error deleting suggestion.', 'ai-post-scheduler'),
                'statusUpdated'            => __('Status updated.', 'ai-post-scheduler'),
                'anchorUpdated'            => __('Anchor text updated.', 'ai-post-scheduler'),
                'statusUpdateFailed'       => __('Failed to update status.', 'ai-post-scheduler'),
                'anchorUpdateFailed'       => __('Failed to update anchor text.', 'ai-post-scheduler'),
                'invalidPostId'            => __('Please enter a valid post ID.', 'ai-post-scheduler'),
                'requestFailed'            => __('Request failed. Please try again.', 'ai-post-scheduler'),
                'acceptAction'             => __('Accept suggestion', 'ai-post-scheduler'),
                'rejectAction'             => __('Reject suggestion', 'ai-post-scheduler'),
                'accepted'                 => __('Accepted', 'ai-post-scheduler'),
                'rejected'                 => __('Rejected', 'ai-post-scheduler'),
                'pending'                  => __('Pending', 'ai-post-scheduler'),
                'inserted'                 => __('Inserted', 'ai-post-scheduler'),
                'reverted'                 => __('Undone', 'ai-post-scheduler'),
                // Insert Link modal strings
                'insertLink'               => __('Insert Link', 'ai-post-scheduler'),
                'loadingFailed'            => __('Failed to load post data. Please try again.', 'ai-post-scheduler'),
                'noContent'                => __('(No content)', 'ai-post-scheduler'),
                'noInsertSuggestions'      => __('No accepted suggestions found for this post.', 'ai-post-scheduler'),
                'insertBtn'                => __('Get Suggestions', 'ai-post-scheduler'),
                'findingLocations'         => __('Finding insertion locations…', 'ai-post-scheduler'),
                'locationsFailed'          => __('Failed to find insertion locations. Please try again.', 'ai-post-scheduler'),
                'noLocations'              => __('No valid insertion locations could be shown for this suggestion.', 'ai-post-scheduler'),
                'invalidLocationsHint'     => __('The AI responded, but its suggestions rewrote the source text instead of bracketing an existing phrase.', 'ai-post-scheduler'),
                'insertionLocationsLabel'  => __('Insertion Locations', 'ai-post-scheduler'),
                'returnedCountLabel'       => __('Showing %1$d valid of %2$d AI suggestions', 'ai-post-scheduler'),
                'zeroSuggestionsReturned'  => __('0 valid suggestions', 'ai-post-scheduler'),
                'aiSuggestionsReturned'    => __('AI returned %d suggestion(s)', 'ai-post-scheduler'),
                'reasonLabel'              => __('Reason', 'ai-post-scheduler'),
                'originalSnippetLabel'     => __('Original text', 'ai-post-scheduler'),
                'withLinkLabel'            => __('With link inserted', 'ai-post-scheduler'),
                'applyBtn'                 => __('Apply', 'ai-post-scheduler'),
                'applying'                 => __('Applying…', 'ai-post-scheduler'),
                'applied'                  => __('Link inserted successfully.', 'ai-post-scheduler'),
                'applyFailed'              => __('Failed to apply insertion. Please try again.', 'ai-post-scheduler'),
                'editAnchorText'           => __('Edit anchor text', 'ai-post-scheduler'),
                'deleteSuggestion'         => __('Delete suggestion', 'ai-post-scheduler'),
                'tipAccept'                => __('Accept: approve this link so it can be inserted into the source post.', 'ai-post-scheduler'),
                'tipReject'                => __('Reject: dismiss this suggestion and keep a record, so it is not suggested again.', 'ai-post-scheduler'),
                'tipInsert'                => __('Insert the link into the source post.', 'ai-post-scheduler'),
                'tipEdit'                  => __('Edit the anchor text.', 'ai-post-scheduler'),
                'tipDelete'                => __('Delete: remove this suggestion entirely. It may be suggested again the next time suggestions are generated.', 'ai-post-scheduler'),
                'noAnchor'                 => __('No anchor text yet', 'ai-post-scheduler'),
                'chipKeyword'              => __('Keyword match', 'ai-post-scheduler'),
                'chipKeywordTip'           => __('Found by the anchor phrase appearing in the source post. No semantic similarity score was calculated for this pair.', 'ai-post-scheduler'),
                'chipSimilarityTip'        => __('Semantic similarity between the two posts.', 'ai-post-scheduler'),
                'chipInbound'              => __('Inbound', 'ai-post-scheduler'),
                'chipInboundTip'           => __('Suggested to give the target post (often an orphan) inbound links.', 'ai-post-scheduler'),
                'chipOutbound'             => __('Outbound', 'ai-post-scheduler'),
                'chipOutboundTip'          => __('Suggested as a link going out of the source post.', 'ai-post-scheduler'),
                'anchorLabel'              => __('Anchor', 'ai-post-scheduler'),
                'confirmBulkDelete'        => __('Delete the selected suggestions? This cannot be undone.', 'ai-post-scheduler'),
                'bulkDeleteTitle'          => __('Delete Suggestions', 'ai-post-scheduler'),
                'bulkFailed'               => __('The bulk action failed. Please try again.', 'ai-post-scheduler'),
                'bulkAccepted'             => __('Accepted %d suggestion(s).', 'ai-post-scheduler'),
                'bulkRejected'             => __('Rejected %d suggestion(s).', 'ai-post-scheduler'),
                'bulkDeleted'              => __('Deleted %d suggestion(s).', 'ai-post-scheduler'),
                'bulkSkipped'              => __('%d selected suggestion(s) were skipped because the action does not apply to them.', 'ai-post-scheduler'),
                'selectedCount'            => __('%d selected', 'ai-post-scheduler'),
                'selectRow'                => __('Select suggestion', 'ai-post-scheduler'),
                'cancel'                   => __('Cancel', 'ai-post-scheduler'),
                'delete'                   => __('Delete', 'ai-post-scheduler'),
                'optionLabel'             => __('Option', 'ai-post-scheduler'),
                // Preview insertion flow strings
                'updatePostBtn'            => __('Update Post with Inserted Links', 'ai-post-scheduler'),
                'updating'                 => __('Updating…', 'ai-post-scheduler'),
                'updateFailed'             => __('Failed to update post. Please try again.', 'ai-post-scheduler'),
                'editInsertedLink'         => __('Edit anchor', 'ai-post-scheduler'),
                'removeInsertedLink'       => __('Remove link', 'ai-post-scheduler'),
                'alreadyApplied'           => __('This suggestion has already been applied to the preview.', 'ai-post-scheduler'),
                'snippetNotFound'          => __('The selected text was not found in the content preview.', 'ai-post-scheduler'),
                'pendingCountSingle'       => __('%d pending insertion', 'ai-post-scheduler'),
                'pendingCountPlural'       => __('%d pending insertions', 'ai-post-scheduler'),
            ));
    }

    /**
     * Enqueue assets for the Content Indexer page.
     */
    private function enqueue_content_indexer_assets() {
        wp_enqueue_style(
            'aips-content-indexer-style',
            AIPS_PLUGIN_URL . 'assets/css/admin-content-indexer.css',
            array('aips-admin-style'),
            AIPS_VERSION
        );

        wp_enqueue_script(
            'aips-content-indexer-script',
            AIPS_PLUGIN_URL . 'assets/js/admin-content-indexer.js',
            array('jquery', 'heartbeat', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
            AIPS_VERSION,
            true
        );

        wp_localize_script(
            'aips-content-indexer-script',
            'aipsContentIndexerL10n',
            array(
                'nonce'                 => wp_create_nonce('aips_ajax_nonce'),
                'startScan'             => __('Start Scan', 'ai-post-scheduler'),
                'resumeScan'            => __('Resume Scan', 'ai-post-scheduler'),
                'indexingPaused'        => __('Indexing Paused', 'ai-post-scheduler'),
                'indexingInProgress'    => __('Indexing Content in Progress…', 'ai-post-scheduler'),
                'indexingComplete'      => __('Content indexing complete!', 'ai-post-scheduler'),
                'confirmClear'          => __('Are you sure you want to clear all semantic embeddings and relationships? This will reset indexing coverage.', 'ai-post-scheduler'),
                'indexed'               => __('Indexed', 'ai-post-scheduler'),
                'pendingIndex'          => __('Pending Index', 'ai-post-scheduler'),
                'authorTopic'           => __('Author Topic', 'ai-post-scheduler'),
                'post'                  => __('Post', 'ai-post-scheduler'),
                'noAuditDuplicates'     => __('No high-similarity duplicate or cannibalizing clusters found. Great job!', 'ai-post-scheduler'),
                'editSource'            => __('Edit Source', 'ai-post-scheduler'),
                'editTarget'            => __('Edit Target', 'ai-post-scheduler'),
                'cannibalizationRisk'   => __('Cannibalization Risk', 'ai-post-scheduler'),
            )
        );
    }

    /**
     * Enqueue assets for the Link Report tab of the Content hub.
     *
     * @return void
     */
    private function enqueue_link_report_assets() {
        wp_enqueue_style(
            'aips-link-report-style',
            AIPS_PLUGIN_URL . 'assets/css/admin-link-report.css',
            array('aips-admin-style'),
            AIPS_VERSION
        );

        wp_enqueue_script(
            'aips-link-report-script',
            AIPS_PLUGIN_URL . 'assets/js/admin-link-report.js',
            array('jquery', 'heartbeat', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
            AIPS_VERSION,
            true
        );

        wp_localize_script(
            'aips-link-report-script',
            'aipsLinkReportL10n',
            array(
                'nonce'               => wp_create_nonce('aips_ajax_nonce'),
                'loading'             => __('Loading…', 'ai-post-scheduler'),
                'loadError'           => __('Could not load the link report.', 'ai-post-scheduler'),
                /* translators: 1: current page, 2: total pages, 3: total posts */
                'pageInfo'            => __('Page %1$d of %2$d (%3$d posts)', 'ai-post-scheduler'),
                'internal'            => __('Internal', 'ai-post-scheduler'),
                'external'            => __('External', 'ai-post-scheduler'),
                'externalNofollow'    => __('External (nofollow)', 'ai-post-scheduler'),
                'broken'              => __('Broken', 'ai-post-scheduler'),
                'noInbound'           => __('No other post links here yet — this post is an orphan.', 'ai-post-scheduler'),
                'noOutbound'          => __('This post contains no links.', 'ai-post-scheduler'),
                'rebuildError'        => __('The link scan request failed. Please try again.', 'ai-post-scheduler'),
                'rebuildDone'         => __('Link scan complete. The report is up to date.', 'ai-post-scheduler'),
                'scanRunning'         => __('Scanning posts for links…', 'ai-post-scheduler'),
                'scanPaused'          => __('Link scan paused', 'ai-post-scheduler'),
                'confirmCancelTitle'  => __('Cancel link scan', 'ai-post-scheduler'),
                'confirmCancel'       => __('Stop the scan now? Posts scanned so far stay in the index; you can start a new scan later.', 'ai-post-scheduler'),
                'keepScanning'        => __('Keep scanning', 'ai-post-scheduler'),
                'cancelScan'          => __('Cancel scan', 'ai-post-scheduler'),
                'cancel'              => __('Cancel', 'ai-post-scheduler'),
                /* translators: %d: number of pending link suggestions */
                'suggestionsPending'  => __('%d suggested', 'ai-post-scheduler'),
                'suggestError'        => __('Could not load link suggestions.', 'ai-post-scheduler'),
                'noSuggestions'       => __('No suitable posts found. Posts need related content (embeddings) or a phrase from this post\'s title in their text.', 'ai-post-scheduler'),
                'noAnchor'            => __('(no anchor text found — link manually)', 'ai-post-scheduler'),
                'autolinkError'         => __('The auto-link request failed. Please try again.', 'ai-post-scheduler'),
                'runRunning'            => __('Auto-linking…', 'ai-post-scheduler'),
                'runRunningDry'         => __('Finding link suggestions (dry run)…', 'ai-post-scheduler'),
                'runPaused'             => __('Auto-link run paused', 'ai-post-scheduler'),
                /* translators: 1: posts processed, 2: total posts, 3: links inserted, 4: suggestions queued for review */
                'runProgress'           => __('%1$d of %2$d posts processed · %3$d links inserted · %4$d suggestions for review.', 'ai-post-scheduler'),
                /* translators: %d: number of suggestions awaiting review */
                'reviewSuggestions'     => __('Review Suggestions (%d)', 'ai-post-scheduler'),
                'confirmRunCancelTitle' => __('Cancel auto-link run', 'ai-post-scheduler'),
                'confirmRunCancel'      => __('Stop this run now? Links already inserted stay in place; you can undo the whole run from the history below.', 'ai-post-scheduler'),
                'keepRunning'           => __('Keep running', 'ai-post-scheduler'),
                'cancelRun'             => __('Cancel run', 'ai-post-scheduler'),
                'confirmUndoRunTitle'   => __('Undo auto-link run', 'ai-post-scheduler'),
                'confirmUndoRun'        => __('Remove every link this run inserted and restore the original text? Posts edited since the run are skipped and listed.', 'ai-post-scheduler'),
                'undoRun'               => __('Undo run', 'ai-post-scheduler'),
                'noRuns'                => __('No auto-link runs yet.', 'ai-post-scheduler'),
                'scopeOrphans'          => __(' · Orphans', 'ai-post-scheduler'),
                'scopeLow'              => __(' · Fewer than 3 inbound links', 'ai-post-scheduler'),
                /* translators: %s: title of the newly published post */
                'scopePublish'          => __(' · New post: %s', 'ai-post-scheduler'),
                /* translators: %s: title of the silo pillar */
                'scopeSilo'             => __(' · Silo: %s', 'ai-post-scheduler'),
                'dryRun'                => __('Dry run', 'ai-post-scheduler'),
                'statusRunning'         => __('Running', 'ai-post-scheduler'),
                'statusPaused'          => __('Paused', 'ai-post-scheduler'),
                'statusCompleted'       => __('Completed', 'ai-post-scheduler'),
                'statusCancelled'       => __('Cancelled', 'ai-post-scheduler'),
                'statusFailed'          => __('Interrupted', 'ai-post-scheduler'),
                'statusUndone'        => __('Undone', 'ai-post-scheduler'),
                /* translators: 1: processed posts, 2: total posts */
                'progress'            => __('%1$d of %2$d posts processed.', 'ai-post-scheduler'),
            )
        );
    }

    /**
     * Enqueue assets for the Broken Links tab of the Content hub.
     *
     * @return void
     */
    private function enqueue_broken_links_assets() {
        wp_enqueue_style(
            'aips-link-report-style',
            AIPS_PLUGIN_URL . 'assets/css/admin-link-report.css',
            array('aips-admin-style'),
            AIPS_VERSION
        );

        wp_enqueue_script(
            'aips-broken-links-script',
            AIPS_PLUGIN_URL . 'assets/js/admin-broken-links.js',
            array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
            AIPS_VERSION,
            true
        );

        wp_localize_script(
            'aips-broken-links-script',
            'aipsBrokenLinksL10n',
            array(
                'nonce'               => wp_create_nonce('aips_ajax_nonce'),
                /* translators: 1: current page, 2: total pages, 3: total posts */
                'pageInfo'            => __('Page %1$d of %2$d (%3$d posts)', 'ai-post-scheduler'),
                'brokenError'         => __('The broken-link request failed. Please try again.', 'ai-post-scheduler'),
                'noBroken'            => __('No broken internal links. Nice!', 'ai-post-scheduler'),
                'noAnchorText'        => __('(no anchor text)', 'ai-post-scheduler'),
                /* translators: %d: number of links to the same URL in the post */
                'occurrences'         => __('%d links to this URL in the post', 'ai-post-scheduler'),
                /* translators: 1: post title, 2: match score percent */
                'suggestionOption'    => __('%1$s (%2$d%% match)', 'ai-post-scheduler'),
                'choosePost'          => __('Choose another post…', 'ai-post-scheduler'),
                'removeLink'          => __('Remove link, keep text', 'ai-post-scheduler'),
                'chooseFirst'         => __('Choose a post or "Remove link" first.', 'ai-post-scheduler'),
                'fixRepointed'        => __('Re-pointed', 'ai-post-scheduler'),
                'fixUnlinked'         => __('Link removed', 'ai-post-scheduler'),
            )
        );
    }

	/**
	 * Enqueue assets for the Blocks view of the Automations > Monetization tab
	 * (templates/admin/partials/monetization-blocks.php).
	 *
	 * @return void
	 */
	private function enqueue_monetization_blocks_assets() {
		wp_enqueue_style(
			'aips-admin-monetization-blocks',
			AIPS_PLUGIN_URL . 'assets/css/admin-monetization-blocks.css',
			array('aips-admin-style'),
			AIPS_VERSION
		);

		wp_enqueue_script(
			'aips-admin-monetization-blocks',
			AIPS_PLUGIN_URL . 'assets/js/admin-monetization-blocks.js',
			array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
			AIPS_VERSION,
			true
		);

		$categories = array();
		foreach (get_categories(array('hide_empty' => false)) as $category) {
			$categories[(int) $category->term_id] = $category->name;
		}

		wp_localize_script(
			'aips-admin-monetization-blocks',
			'aipsMonetizationBlocksL10n',
			array(
				'ajaxUrl'            => admin_url('admin-ajax.php'),
				'nonce'              => wp_create_nonce('aips_ajax_nonce'),
				'wcActive'           => class_exists('WooCommerce'),
				'categories'         => (object) $categories,
				'types'              => array(
					'comparison_table' => __('Comparison Table', 'ai-post-scheduler'),
					'lead_gen'         => __('Lead Capture / CTA', 'ai-post-scheduler'),
					'woocommerce'      => __('WooCommerce Cross-Sell', 'ai-post-scheduler'),
					'paywall'          => __('Paywall Teaser', 'ai-post-scheduler'),
				),
				'placements'         => array(
					'append'       => __('End of post', 'ai-post-scheduler'),
					'prepend'      => __('Start of post', 'ai-post-scheduler'),
					'after_intro'  => __('After the first paragraph', 'ai-post-scheduler'),
					'mid_post'     => __('Middle of post', 'ai-post-scheduler'),
					'wrap_paywall' => __('After the intro, wrapping the rest (paywall)', 'ai-post-scheduler'),
				),
				'loading'            => __('Loading…', 'ai-post-scheduler'),
				'requestFailed'      => __('The request failed. Please try again.', 'ai-post-scheduler'),
				'active'             => __('Active', 'ai-post-scheduler'),
				'inactive'           => __('Inactive', 'ai-post-scheduler'),
				'edit'               => __('Edit', 'ai-post-scheduler'),
				'enable'             => __('Enable', 'ai-post-scheduler'),
				'disable'            => __('Disable', 'ai-post-scheduler'),
				'deleteLabel'        => __('Delete', 'ai-post-scheduler'),
				'enabled'            => __('Block enabled.', 'ai-post-scheduler'),
				'disabled'           => __('Block disabled.', 'ai-post-scheduler'),
				'categoriesPrefix'   => __('Categories:', 'ai-post-scheduler'),
				'keywordsPrefix'     => __('Keywords:', 'ai-post-scheduler'),
				'anyCategory'        => __('any', 'ai-post-scheduler'),
				'anyKeyword'         => __('none required', 'ai-post-scheduler'),
				'cancel'             => __('Cancel', 'ai-post-scheduler'),
				'deleteBlock'        => __('Delete block', 'ai-post-scheduler'),
				'confirmDeleteTitle' => __('Delete monetization block', 'ai-post-scheduler'),
				/* translators: %s: block name */
				'confirmDelete'      => __('Delete "%s"? Posts generated from now on will no longer get this block. Posts that already have it keep it.', 'ai-post-scheduler'),
				'deleted'            => __('Monetization block deleted.', 'ai-post-scheduler'),
				'addTitle'           => __('Add Monetization Block', 'ai-post-scheduler'),
				'editTitle'          => __('Edit Monetization Block', 'ai-post-scheduler'),
				'nameRequired'       => __('Enter a name for the block.', 'ai-post-scheduler'),
				'rowsRequired'       => __('Add at least one comparison row.', 'ai-post-scheduler'),
				'rowTitleRequired'   => __('Every comparison row needs a product name.', 'ai-post-scheduler'),
				'saving'             => __('Saving…', 'ai-post-scheduler'),
				'saveBlock'          => __('Save Block', 'ai-post-scheduler'),
				'saved'              => __('Monetization block saved.', 'ai-post-scheduler'),
				'rowTitle'           => __('Product', 'ai-post-scheduler'),
				'rowPrice'           => __('Price', 'ai-post-scheduler'),
				'rowCta'             => __('Button label', 'ai-post-scheduler'),
				'rowCtaPlaceholder'  => __('View Offer', 'ai-post-scheduler'),
				'rowUrl'             => __('Button URL', 'ai-post-scheduler'),
				'moveUp'             => __('Move row up', 'ai-post-scheduler'),
				'moveDown'           => __('Move row down', 'ai-post-scheduler'),
				'removeRow'          => __('Remove row', 'ai-post-scheduler'),
				'searching'          => __('Searching…', 'ai-post-scheduler'),
				'noProducts'         => __('No products found.', 'ai-post-scheduler'),
				'wcInactive'         => __('WooCommerce is not active.', 'ai-post-scheduler'),
				/* translators: %s: product name */
				'selectedProduct'    => __('Selected: %s', 'ai-post-scheduler'),
				'productNotFound'    => __('No published product has this ID; the fallback will be shown.', 'ai-post-scheduler'),
				'previewIntro'       => __('Shows the block as the generator renders it, without your theme styles. Nothing is saved.', 'ai-post-scheduler'),
				'previewLoading'     => __('Rendering preview…', 'ai-post-scheduler'),
				'previewEmpty'       => __('This block renders nothing yet (a comparison table needs at least one row), so it would not be inserted.', 'ai-post-scheduler'),
			)
		);
	}

    /**
     * Enqueue assets for the Redirects tab of the Content hub.
     *
     * @return void
     */
    private function enqueue_redirects_assets() {
        wp_enqueue_script(
            'aips-redirects-script',
            AIPS_PLUGIN_URL . 'assets/js/admin-redirects.js',
            array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
            AIPS_VERSION,
            true
        );

        wp_localize_script(
            'aips-redirects-script',
            'aipsRedirectsL10n',
            array(
                'nonce'               => wp_create_nonce('aips_ajax_nonce'),
                'error'               => __('The redirects request failed. Please try again.', 'ai-post-scheduler'),
                'noRedirects'         => __('No redirects yet.', 'ai-post-scheduler'),
                /* translators: 1: current page, 2: total pages, 3: total redirects */
                'pageInfo'            => __('Page %1$d of %2$d (%3$d redirects)', 'ai-post-scheduler'),
                'originConsolidation' => __('(consolidation)', 'ai-post-scheduler'),
                'gone'                => __('410 Gone', 'ai-post-scheduler'),
                'active'              => __('Active', 'ai-post-scheduler'),
                'disabled'            => __('Disabled', 'ai-post-scheduler'),
                'enable'              => __('Enable', 'ai-post-scheduler'),
                'disable'             => __('Disable', 'ai-post-scheduler'),
                'cancel'              => __('Cancel', 'ai-post-scheduler'),
                'deleteRedirect'      => __('Delete redirect', 'ai-post-scheduler'),
                'confirmDeleteTitle'  => __('Delete redirect', 'ai-post-scheduler'),
                'confirmDelete'       => __('Delete this redirect? It is also removed from the plugin serving it, and visitors to the old URL will get a 404.', 'ai-post-scheduler'),
                'confirmMoveTitle'    => __('Move existing redirects', 'ai-post-scheduler'),
                'confirmMove'         => __('Move every AI Post Scheduler redirect to the selected provider? Each one is removed from the plugin that serves it now and re-created in the new one.', 'ai-post-scheduler'),
                'moveRedirects'       => __('Move redirects', 'ai-post-scheduler'),
            )
        );
    }

    /**
     * Enqueue assets for the Silos tab of the Content hub.
     *
     * @return void
     */
    private function enqueue_silos_assets() {
        wp_enqueue_script(
            'aips-silos-script',
            AIPS_PLUGIN_URL . 'assets/js/admin-silos.js',
            array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
            AIPS_VERSION,
            true
        );

        wp_localize_script(
            'aips-silos-script',
            'aipsSilosL10n',
            array(
                'nonce'        => wp_create_nonce('aips_ajax_nonce'),
                'error'        => __('The silos request failed. Please try again.', 'ai-post-scheduler'),
                'noSilos'      => __('No silos yet. Confirm a pillar for a cluster below to create one.', 'ai-post-scheduler'),
                'noClusters'   => __('No topic clusters yet. Clusters are found from post embeddings: index your posts in Content Indexer, then click Re-detect Clusters.', 'ai-post-scheduler'),
                'allConfirmed' => __('Every cluster has a confirmed pillar.', 'ai-post-scheduler'),
                /* translators: %d: silo health percentage */
                'health'       => __('Silo health %d%%', 'ai-post-scheduler'),
                /* translators: 1: articles linking to the pillar, 2: total articles */
                'upLabel'      => __('%1$d of %2$d articles link to the pillar', 'ai-post-scheduler'),
                /* translators: 1: articles the pillar reaches, 2: total articles, 3: via its text, 4: via the guide list */
                'downLabel'    => __('The pillar reaches %1$d of %2$d articles (%3$d in its text, %4$d in the "In this guide" list)', 'ai-post-scheduler'),
                'yes'          => __('Yes', 'ai-post-scheduler'),
                'missing'      => __('Missing', 'ai-post-scheduler'),
                'down'         => array(
                    'text'  => __('In its text', 'ai-post-scheduler'),
                    'guide' => __('In the guide list', 'ai-post-scheduler'),
                    'none'  => __('Not linked', 'ai-post-scheduler'),
                ),
                /* translators: %d: number of articles */
                'articles'     => __('%d articles', 'ai-post-scheduler'),
                /* translators: 1: inbound internal links, 2: word count, 3: topic match percentage */
                'reasons'      => __('%1$d inbound links · %2$d words · %3$d%% topic match', 'ai-post-scheduler'),
                'showArticles' => __('Show articles', 'ai-post-scheduler'),
                'hideArticles' => __('Hide articles', 'ai-post-scheduler'),
            )
        );
    }

    /**
     * Enqueue assets for consolidating overlapping posts (Cannibalization Shield).
     *
     * @return void
     */
    private function enqueue_consolidation_assets() {
        wp_enqueue_script(
            'aips-consolidation-script',
            AIPS_PLUGIN_URL . 'assets/js/admin-consolidation.js',
            array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
            AIPS_VERSION,
            true
        );

        wp_localize_script(
            'aips-consolidation-script',
            'aipsConsolidationL10n',
            array(
                'nonce'            => wp_create_nonce('aips_ajax_nonce'),
                'error'            => __('The consolidation request failed. Please try again.', 'ai-post-scheduler'),
                /* translators: 1: publish date, 2: word count */
                'postMeta'         => __('Published %1$s · %2$d words', 'ai-post-scheduler'),
                'mergeDiscarded'   => __('The merged draft was discarded because it was written for the other post. Generate it again.', 'ai-post-scheduler'),
                'summaryHeading'   => __('Consolidating will:', 'ai-post-scheduler'),
                /* translators: %s: retired post title */
                'summaryDraft'     => __('Move "%s" to draft.', 'ai-post-scheduler'),
                /* translators: 1: old URL, 2: kept post title, 3: redirect provider */
                'summaryRedirect'  => __('Redirect %1$s to "%2$s" (301, served by %3$s).', 'ai-post-scheduler'),
                /* translators: %s: kept post title */
                'summaryLinks'     => __('Re-point internal links to the retired post so they link to "%s".', 'ai-post-scheduler'),
                'summaryNotify'    => __('Send a "Posts Consolidated" notification (set its channels under Settings → Notifications).', 'ai-post-scheduler'),
                'summaryRevision'  => __('Save the merged draft as a revision of the kept post. The live post does not change until you restore that revision.', 'ai-post-scheduler'),
                'summaryRewrite'   => __('Replace the kept post\'s content with the merged draft now.', 'ai-post-scheduler'),
                'confirmRunTitle'  => __('Consolidate posts', 'ai-post-scheduler'),
                'confirmRun'       => __('Consolidate these posts? You can undo this from Recent Consolidations.', 'ai-post-scheduler'),
                'consolidate'      => __('Consolidate', 'ai-post-scheduler'),
                'confirmUndoTitle' => __('Undo consolidation', 'ai-post-scheduler'),
                'confirmUndo'      => __('Republish the retired post, remove its redirect, restore the re-pointed links and undo any merged content?', 'ai-post-scheduler'),
                'undo'             => __('Undo', 'ai-post-scheduler'),
                'cancel'           => __('Cancel', 'ai-post-scheduler'),
                'noConsolidations' => __('No consolidations yet. Use Consolidate on a post pair in the audit above.', 'ai-post-scheduler'),
                'defaultMergeMode' => (string) AIPS_Config::get_instance()->get_option('aips_duplicate_default_merge_mode', 'revision'),
                'contentModes'     => array(
                    'none'     => __('Not merged', 'ai-post-scheduler'),
                    'revision' => __('Saved as revision', 'ai-post-scheduler'),
                    'rewrite'  => __('Rewritten', 'ai-post-scheduler'),
                ),
            )
        );

        wp_enqueue_script(
            'aips-duplicate-review-script',
            AIPS_PLUGIN_URL . 'assets/js/admin-duplicate-review.js',
            array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script', 'aips-consolidation-script'),
            AIPS_VERSION,
            true
        );

        wp_localize_script(
            'aips-duplicate-review-script',
            'aipsDuplicateReviewL10n',
            array(
                'nonce'               => wp_create_nonce('aips_ajax_nonce'),
                'error'               => __('The duplicate review request failed. Please try again.', 'ai-post-scheduler'),
                /* translators: %1$d: number of posts in the group */
                'groupTitle'          => __('%1$d near-duplicate posts', 'ai-post-scheduler'),
                /* translators: 1: group count, 2: post count */
                'summary'             => __('%1$d groups (%2$d posts) to review', 'ai-post-scheduler'),
                /* translators: %1$d: number of pairs */
                'hidden'              => __('%1$d similar pairs hidden because you marked them not duplicates', 'ai-post-scheduler'),
                /* translators: %1$d: number of pairs */
                'excluded'            => __('%1$d pairs skipped by your exclusions', 'ai-post-scheduler'),
                'truncated'           => __('Only the most similar pairs were loaded. Raise "Max similar pairs to review" in Settings → Engine to see more.', 'ai-post-scheduler'),
                'emptyTitle'          => __('No duplicate posts to review', 'ai-post-scheduler'),
                /* translators: %1$d: similarity percentage */
                'emptyMessage'        => __('No group of posts is at least %1$d% similar. Lower the similarity above to look for looser overlaps, or check that your posts are indexed.', 'ai-post-scheduler'),
                'keep'                => __('Keep', 'ai-post-scheduler'),
                'protectedLabel'      => __('Protected', 'ai-post-scheduler'),
                'untitled'            => __('(untitled)', 'ai-post-scheduler'),
                'confirmDismissTitle' => __('Not duplicates', 'ai-post-scheduler'),
                'confirmDismiss'      => __('Mark these posts as not duplicates of each other? The group will stop being listed. You can bring dismissed groups back at any time.', 'ai-post-scheduler'),
                'dismiss'             => __('Mark not duplicates', 'ai-post-scheduler'),
                'confirmResetTitle'   => __('Show dismissed groups', 'ai-post-scheduler'),
                'confirmReset'        => __('List every group you marked as not duplicates again?', 'ai-post-scheduler'),
                'reset'               => __('Show them', 'ai-post-scheduler'),
                'cancel'              => __('Cancel', 'ai-post-scheduler'),
            )
        );
    }

    /**
     * Enqueue assets for the Link Rules tab of the Content hub.
     *
     * @return void
     */
    private function enqueue_link_rules_assets() {
        wp_enqueue_script(
            'aips-link-rules-script',
            AIPS_PLUGIN_URL . 'assets/js/admin-link-rules.js',
            array('jquery', 'aips-admin-script', 'aips-utilities-script', 'aips-templates-script'),
            AIPS_VERSION,
            true
        );

        wp_localize_script(
            'aips-link-rules-script',
            'aipsLinkRulesL10n',
            array(
                'nonce'              => wp_create_nonce('aips_ajax_nonce'),
                'error'              => __('The link rules request failed. Please try again.', 'ai-post-scheduler'),
                'noRules'            => __('No link rules yet. Add a keyword and the post it should link to above.', 'ai-post-scheduler'),
                'chooseTarget'       => __('Search for and choose the post to link to.', 'ai-post-scheduler'),
                'active'             => __('Active', 'ai-post-scheduler'),
                'disabled'           => __('Disabled', 'ai-post-scheduler'),
                'enable'             => __('Enable', 'ai-post-scheduler'),
                'disable'            => __('Disable', 'ai-post-scheduler'),
                'addRule'            => __('Add Rule', 'ai-post-scheduler'),
                'updateRule'         => __('Update Rule', 'ai-post-scheduler'),
                'cancel'             => __('Cancel', 'ai-post-scheduler'),
                'deleteRule'         => __('Delete rule', 'ai-post-scheduler'),
                'confirmDeleteTitle' => __('Delete link rule', 'ai-post-scheduler'),
                'confirmDelete'      => __('Delete this rule? Its links disappear from your posts right away.', 'ai-post-scheduler'),
            )
        );
    }

}
