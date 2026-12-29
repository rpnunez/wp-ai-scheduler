<?php
/**
 * Admin Page Context & Route Metadata Model
 *
 * Provides a canonical registry of all 8 admin hubs, tabs, and child views.
 * Resolves current route state to generate contextual headers, breadcrumbs,
 * summary chips, and actions across the WordPress admin.
 *
 * @package AI_Post_Scheduler
 * @since   3.7.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Admin_Page_Context
 */
class AIPS_Admin_Page_Context {

	/**
	 * Canonical Hub Identifiers.
	 */
	public const HUB_DASHBOARD   = 'dashboard';
	public const HUB_AUTOMATIONS = 'automations';
	public const HUB_STUDIO      = 'studio';
	public const HUB_RESEARCH    = 'research';
	public const HUB_CONTENT     = 'content';
	public const HUB_HISTORY     = 'history';
	public const HUB_SETTINGS    = 'settings';
	public const HUB_DIAGNOSTICS = 'diagnostics';

	/**
	 * @var string
	 */
	public $hub_key = '';

	/**
	 * @var string
	 */
	public $hub_label = '';

	/**
	 * @var string
	 */
	public $hub_url = '';

	/**
	 * @var string
	 */
	public $hub_icon = '';

	/**
	 * @var string
	 */
	public $section_key = '';

	/**
	 * @var string
	 */
	public $section_label = '';

	/**
	 * @var string
	 */
	public $section_url = '';

	/**
	 * @var string
	 */
	public $section_icon = '';

	/**
	 * @var string
	 */
	public $view_key = '';

	/**
	 * @var string
	 */
	public $view_label = '';

	/**
	 * @var string
	 */
	public $page_title = '';

	/**
	 * @var string
	 */
	public $context_title = '';

	/**
	 * @var string
	 */
	public $subtitle = '';

	/**
	 * @var array<int, array{label:string, url?:string, icon?:string}>
	 */
	public $breadcrumbs = array();

	/**
	 * @var array<int, array{label:string, value?:string|int, type?:string, icon?:string}>
	 */
	public $summary_items = array();

	/**
	 * @var array<int, array<string, mixed>>
	 */
	public $actions = array();

	/**
	 * Get the canonical hubs registry with localized labels, icons, default tabs, and sections.
	 *
	 * @return array<string, array{slug:string, label:string, icon:string, description:string, default_tab:string, sections:array<string, array{label:string, icon?:string, description?:string}>, child_pages?:array<string, string>}>
	 */
	public static function get_canonical_hubs() {
		return array(
			self::HUB_DASHBOARD => array(
				'slug'        => 'ai-post-scheduler',
				'label'       => __('Dashboard', 'ai-post-scheduler'),
				'icon'        => 'dashicons-chart-pie',
				'description' => __('Observe your AI content generation pipelines, success rates, and upcoming schedules.', 'ai-post-scheduler'),
				'default_tab' => '',
				'sections'    => array(),
				'child_pages' => array(),
			),
			self::HUB_AUTOMATIONS => array(
				'slug'        => 'aips-automations',
				'label'       => __('Automations', 'ai-post-scheduler'),
				'icon'        => 'dashicons-rest-api',
				'description' => __('Orchestrate generation schedules, goal-based campaigns, authors, data sources, monetization, and SEO linking.', 'ai-post-scheduler'),
				'default_tab' => 'schedules',
				'flyout_groups' => array(
					'pipelines' => array('label' => __('Pipelines', 'ai-post-scheduler'), 'column' => 1, 'sections' => array('schedules', 'campaigns')),
					'inputs' => array('label' => __('Inputs', 'ai-post-scheduler'), 'column' => 1, 'sections' => array('authors', 'sources')),
					'optimization' => array('label' => __('Optimization', 'ai-post-scheduler'), 'column' => 2, 'sections' => array('monetization', 'internal-links', 'taxonomy')),
				),
				'sections'    => array(
					'schedules' => array(
						'label'       => __('Schedules', 'ai-post-scheduler'),
						'icon'        => 'dashicons-clock',
						'description' => __('Recurring generation pipelines and blueprint workflows.', 'ai-post-scheduler'),
						'short_description' => __('Recurring generation schedules', 'ai-post-scheduler'),
					),
					'campaigns' => array(
						'label'       => __('Campaigns', 'ai-post-scheduler'),
						'icon'        => 'dashicons-calendar-alt',
						'description' => __('Goal-oriented post campaigns and targeted publishing batches.', 'ai-post-scheduler'),
						'short_description' => __('Goal-oriented post campaigns', 'ai-post-scheduler'),
					),
					'authors' => array(
						'label'       => __('Authors', 'ai-post-scheduler'),
						'icon'        => 'dashicons-admin-users',
						'description' => __('Content author personas and writing style profiles.', 'ai-post-scheduler'),
						'short_description' => __('Content author personas', 'ai-post-scheduler'),
					),
					'author-topics' => array(
						'label'       => __("Author's Topics", 'ai-post-scheduler'),
						'icon'        => 'dashicons-list-view',
						'description' => __('AI-generated topic suggestions and approval queues.', 'ai-post-scheduler'),
					),
					'sources' => array(
						'label'       => __('Sources', 'ai-post-scheduler'),
						'icon'        => 'dashicons-rss',
						'description' => __('External RSS feeds and curated data ingestion sources.', 'ai-post-scheduler'),
						'short_description' => __('External RSS & curated data feeds', 'ai-post-scheduler'),
					),
					'source-data' => array(
						'label'       => __('Source Data', 'ai-post-scheduler'),
						'icon'        => 'dashicons-database',
						'description' => __('Ingested content items and feed payload browser.', 'ai-post-scheduler'),
					),
					'monetization' => array(
						'label'       => __('Monetization', 'ai-post-scheduler'),
						'icon'        => 'dashicons-money-alt',
						'description' => __('Affiliate links, disclosure rules, and call-to-action injections.', 'ai-post-scheduler'),
						'short_description' => __('Affiliate links & CTA injection', 'ai-post-scheduler'),
					),
					'internal-links' => array(
						'label'       => __('Internal Links', 'ai-post-scheduler'),
						'icon'        => 'dashicons-admin-links',
						'description' => __('Automated internal cross-linking rules and anchor targets.', 'ai-post-scheduler'),
						'short_description' => __('Automated internal cross-linking', 'ai-post-scheduler'),
					),
					'taxonomy' => array(
						'label'       => __('Taxonomy', 'ai-post-scheduler'),
						'icon'        => 'dashicons-tag',
						'description' => __('Automated category and tag assignment rules.', 'ai-post-scheduler'),
						'short_description' => __('Category and tag rules', 'ai-post-scheduler'),
					),
				),
				'child_pages' => array(
					'aips-schedule'             => 'schedules',
					'aips-campaigns'            => 'campaigns',
					'aips-campaign-wizard'      => 'campaigns',
					'aips-campaign-detail'      => 'campaigns',
					'aips-authors'              => 'authors',
					'aips-author-topics'        => 'author-topics',
					'aips-sources'              => 'sources',
					'aips-source-data'          => 'source-data',
					'aips-affiliate-links'      => 'monetization',
					'aips-internal-links'       => 'internal-links',
					'aips-taxonomy'             => 'taxonomy',
				),
			),
			self::HUB_STUDIO => array(
				'slug'        => 'aips-studio',
				'label'       => __('Studio', 'ai-post-scheduler'),
				'icon'        => 'dashicons-art',
				'description' => __('Craft templates, define brand voices, build article structures, and configure modular post slices.', 'ai-post-scheduler'),
				'default_tab' => 'templates',
				'flyout_groups' => array(
					'generation' => array('label' => __('Generation', 'ai-post-scheduler'), 'column' => 1, 'sections' => array('templates', 'voices')),
					'building-blocks' => array('label' => __('Building Blocks', 'ai-post-scheduler'), 'column' => 2, 'sections' => array('structures', 'structure-sections', 'post-slices')),
				),
				'sections'    => array(
					'templates' => array(
						'label'       => __('Templates', 'ai-post-scheduler'),
						'icon'        => 'dashicons-media-document',
						'description' => __('Create and configure AI post generation templates and prompt strategies.', 'ai-post-scheduler'),
						'short_description' => __('Prompt strategies & generation setup', 'ai-post-scheduler'),
					),
					'voices' => array(
						'label'       => __('Voices', 'ai-post-scheduler'),
						'icon'        => 'dashicons-megaphone',
						'description' => __('Define brand personality, tone of voice, stylistic rules, and custom excerpt guidelines.', 'ai-post-scheduler'),
						'short_description' => __('Brand tone & style rules', 'ai-post-scheduler'),
					),
					'structures' => array(
						'label'       => __('Article Structures', 'ai-post-scheduler'),
						'icon'        => 'dashicons-editor-ol',
						'description' => __('Build reusable article frameworks, required section outlines, and heading constraints.', 'ai-post-scheduler'),
						'short_description' => __('Reusable article frameworks', 'ai-post-scheduler'),
					),
					'structure-sections' => array(
						'label'       => __('Structure Sections', 'ai-post-scheduler'),
						'icon'        => 'dashicons-editor-ul',
						'description' => __('Reusable sections used inside article structures.', 'ai-post-scheduler'),
						'short_description' => __('Sections used inside structures', 'ai-post-scheduler'),
					),
					'post-slices' => array(
						'label'       => __('Post Slices', 'ai-post-scheduler'),
						'icon'        => 'dashicons-grid-view',
						'description' => __('Manage modular content blocks, dynamic CTAs, and automated slice insertions.', 'ai-post-scheduler'),
						'short_description' => __('Modular blocks & dynamic CTAs', 'ai-post-scheduler'),
					),
				),
				'child_pages' => array(
					'aips-templates'   => 'templates',
					'aips-voices'      => 'voices',
					'aips-structures'  => 'structures',
					'aips-post-slices' => 'post-slices',
				),
			),
			self::HUB_RESEARCH => array(
				'slug'        => 'aips-research',
				'label'       => __('Research', 'ai-post-scheduler'),
				'icon'        => 'dashicons-search',
				'description' => __('Discover trending topics in your niche using AI-powered research, perform content gap audits, and plan keyword strategy.', 'ai-post-scheduler'),
				'default_tab' => 'trending',
				'flyout_groups' => array(
					'discovery' => array('label' => __('Discovery', 'ai-post-scheduler'), 'column' => 1, 'sections' => array('trending', 'gap-analysis')),
					'planning' => array('label' => __('Planning', 'ai-post-scheduler'), 'column' => 2, 'sections' => array('planner')),
				),
				'sections'    => array(
					'trending' => array(
						'label'       => __('Trending Topics', 'ai-post-scheduler'),
						'icon'        => 'dashicons-chart-line',
						'description' => __('AI niche trends and real-time topic discovery.', 'ai-post-scheduler'),
						'short_description' => __('Niche trends & topic discovery', 'ai-post-scheduler'),
					),
					'gap-analysis' => array(
						'label'       => __('Content Auditor', 'ai-post-scheduler'),
						'icon'        => 'dashicons-analytics',
						'description' => __('Content gap discovery and search engine optimization audit.', 'ai-post-scheduler'),
						'short_description' => __('Content gaps & SEO audit', 'ai-post-scheduler'),
					),
					'planner' => array(
						'label'       => __('Keyword Planner', 'ai-post-scheduler'),
						'icon'        => 'dashicons-calendar-alt',
						'description' => __('Topic calendar, keyword research, and cluster grouping.', 'ai-post-scheduler'),
						'short_description' => __('Keyword research & topic calendar', 'ai-post-scheduler'),
					),
				),
				'child_pages' => array(),
			),
			self::HUB_CONTENT => array(
				'slug'        => 'aips-generated-posts',
				'label'       => __('Content', 'ai-post-scheduler'),
				'icon'        => 'dashicons-admin-post',
				'description' => __('Browse generated posts, review human-in-the-loop drafts, resume partial generations, and manage semantic embeddings.', 'ai-post-scheduler'),
				'default_tab' => 'aips-generated-posts',
				'flyout_groups' => array(
					'articles' => array('label' => __('Articles', 'ai-post-scheduler'), 'column' => 1, 'sections' => array('aips-generated-posts', 'aips-partial-generations', 'aips-pending-review')),
					'structure' => array('label' => __('Structure', 'ai-post-scheduler'), 'column' => 1, 'sections' => array('aips-silos', 'aips-content-clusters', 'aips-content-cannibalization')),
					'index-links' => array('label' => __('Index & Links', 'ai-post-scheduler'), 'column' => 2, 'sections' => array('aips-content-indexer', 'aips-link-report', 'aips-broken-links', 'aips-link-rules', 'aips-redirects')),
				),
				'sections'    => array(
					'aips-generated-posts' => array(
						'label'       => __('Generated Posts', 'ai-post-scheduler'),
						'icon'        => 'dashicons-admin-post',
						'description' => __('Published, scheduled, and drafted AI articles.', 'ai-post-scheduler'),
						'short_description' => __('Published & drafted articles', 'ai-post-scheduler'),
					),
					'aips-partial-generations' => array(
						'label'       => __('Partial Generations', 'ai-post-scheduler'),
						'icon'        => 'dashicons-warning',
						'description' => __('Incomplete generation runs and recovery workspace.', 'ai-post-scheduler'),
						'short_description' => __('Incomplete runs & recovery', 'ai-post-scheduler'),
					),
					'aips-pending-review' => array(
						'label'       => __('Pending Review', 'ai-post-scheduler'),
						'icon'        => 'dashicons-visibility',
						'description' => __('Draft articles awaiting human approval before publishing.', 'ai-post-scheduler'),
						'short_description' => __('Drafts awaiting human review', 'ai-post-scheduler'),
					),
					'aips-content-indexer' => array(
						'label'       => __('Content Indexer', 'ai-post-scheduler'),
						'icon'        => 'dashicons-database',
						'description' => __('Vector embeddings index and semantic post search.', 'ai-post-scheduler'),
						'short_description' => __('Vectors & semantic embeddings', 'ai-post-scheduler'),
					),
					'aips-link-report' => array(
						'label'       => __('Link Report', 'ai-post-scheduler'),
						'icon'        => 'dashicons-admin-links',
						'description' => __('Inbound, outbound and broken links for every published post, with orphan detection.', 'ai-post-scheduler'),
						'short_description' => __('Internal links, orphans & broken links', 'ai-post-scheduler'),
					),
					'aips-broken-links' => array(
						'label'       => __('Broken Links', 'ai-post-scheduler'),
						'icon'        => 'dashicons-editor-unlink',
						'description' => __('Internal links to pages that no longer exist.', 'ai-post-scheduler'),
					),
					'aips-redirects' => array(
						'label'       => __('Redirects', 'ai-post-scheduler'),
						'icon'        => 'dashicons-randomize',
						'description' => __('Redirects created by AI Post Scheduler, served by your redirect plugin or built in.', 'ai-post-scheduler'),
						'short_description' => __('Redirects created by AI Post Scheduler', 'ai-post-scheduler'),
					),
					'aips-link-rules' => array(
						'label'       => __('Link Rules', 'ai-post-scheduler'),
						'icon'        => 'dashicons-tag',
						'description' => __('Keyword rules that link a phrase to a chosen post everywhere it appears.', 'ai-post-scheduler'),
						'short_description' => __('Always link a keyword to a post', 'ai-post-scheduler'),
					),
					'aips-monetized-posts' => array(
						'label'       => __('Monetized Posts', 'ai-post-scheduler'),
						'icon'        => 'dashicons-money-alt',
						'description' => __('Published and scheduled posts containing mapped affiliate links.', 'ai-post-scheduler'),
					),
					'aips-silos' => array(
						'label'       => __('Silos', 'ai-post-scheduler'),
						'icon'        => 'dashicons-index-card',
						'description' => __('Topic clusters with a confirmed pillar: articles link up to the pillar, and the pillar lists its articles.', 'ai-post-scheduler'),
						'short_description' => __('Pillars & their articles', 'ai-post-scheduler'),
					),
					'aips-content-clusters' => array(
						'label'       => __('Topic Clusters', 'ai-post-scheduler'),
						'icon'        => 'dashicons-networking',
						'description' => __('2D semantic similarity cluster visualizer and graph.', 'ai-post-scheduler'),
						'short_description' => __('Topic clusters & gap ideas', 'ai-post-scheduler'),
					),
					'aips-content-cannibalization' => array(
						'label'       => __('Cannibalization Shield', 'ai-post-scheduler'),
						'icon'        => 'dashicons-shield',
						'description' => __('Semantic duplicate detection and cannibalization risk audit.', 'ai-post-scheduler'),
						'short_description' => __('Semantic duplicate & overlap audit', 'ai-post-scheduler'),
					),
				),
				'child_pages' => array(
					'aips-content-indexer'         => 'aips-content-indexer',
					'aips-content-intelligence'    => 'aips-content-indexer',
					'aips-post-clusters'           => 'aips-content-clusters',
					'aips-cannibalization'         => 'aips-content-cannibalization',
				),
			),
			self::HUB_HISTORY => array(
				'slug'        => 'aips-history',
				'label'       => __('History', 'ai-post-scheduler'),
				'icon'        => 'dashicons-backup',
				'description' => __('View generation history containers and inspect every logged step, AI call, and error for each run.', 'ai-post-scheduler'),
				'default_tab' => '',
				'sections'    => array(),
				'child_pages' => array(),
			),
			self::HUB_SETTINGS => array(
				'slug'        => 'aips-settings',
				'label'       => __('Settings', 'ai-post-scheduler'),
				'icon'        => 'dashicons-admin-generic',
				'description' => __('Configure global defaults, AI provider connection, retry limits, notifications, and performance caching.', 'ai-post-scheduler'),
				'default_tab' => 'settings-general',
				'sections'    => array(
					'settings-general' => array(
						'label'       => __('General', 'ai-post-scheduler'),
						'icon'        => 'dashicons-admin-generic',
						'description' => __('Defaults, images & sources', 'ai-post-scheduler'),
					),
					'settings-ai' => array(
						'label'       => __('AI Engine', 'ai-post-scheduler'),
						'icon'        => 'dashicons-rest-api',
						'description' => __('Providers, models & token budgets', 'ai-post-scheduler'),
					),
					'settings-ai-models' => array(
						'label'       => __('Models & Routing', 'ai-post-scheduler'),
						'icon'        => 'dashicons-randomize',
						'description' => __('Connector-specific model choices and routing fallbacks', 'ai-post-scheduler'),
					),
					'settings-embeddings' => array(
						'label'       => __('Embeddings & Indexing', 'ai-post-scheduler'),
						'icon'        => 'dashicons-networking',
						'description' => __('Vector search, sync & related posts', 'ai-post-scheduler'),
					),
					'settings-ai-assistance' => array(
						'label'       => __('AI Assistance', 'ai-post-scheduler'),
						'icon'        => 'dashicons-superhero-alt',
						'description' => __('Suggestion behavior & privacy', 'ai-post-scheduler'),
					),
					'settings-content-strategy' => array(
						'label'       => __('Content Strategy', 'ai-post-scheduler'),
						'icon'        => 'dashicons-art',
						'description' => __('Brand voice & persona defaults', 'ai-post-scheduler'),
					),
					'settings-linking' => array(
						'label'       => __('Internal Linking', 'ai-post-scheduler'),
						'icon'        => 'dashicons-admin-links',
						'description' => __('Link index, rules & auto-linking', 'ai-post-scheduler'),
					),
					'settings-monetization' => array(
						'label'       => __('Monetization', 'ai-post-scheduler'),
						'icon'        => 'dashicons-money-alt',
						'description' => __('Affiliate links & disclosures', 'ai-post-scheduler'),
					),
					'settings-feedback' => array(
						'label'       => __('Topics & Deduplication', 'ai-post-scheduler'),
						'icon'        => 'dashicons-thumbs-up',
						'description' => __('Topic approval & duplicate guards', 'ai-post-scheduler'),
					),
					'settings-notifications' => array(
						'label'       => __('Notifications', 'ai-post-scheduler'),
						'icon'        => 'dashicons-email-alt',
						'description' => __('Email & alert channels', 'ai-post-scheduler'),
					),
					'settings-resilience' => array(
						'label'       => __('Resilience & Limits', 'ai-post-scheduler'),
						'icon'        => 'dashicons-shield',
						'description' => __('Retries, rate limits & circuit breaker', 'ai-post-scheduler'),
					),
					'settings-cache' => array(
						'label'       => __('Performance & Data', 'ai-post-scheduler'),
						'icon'        => 'dashicons-performance',
						'description' => __('Caching, pruning & backup', 'ai-post-scheduler'),
					),
					'settings-api-keys' => array(
						'label'       => __('Integrations & API Keys', 'ai-post-scheduler'),
						'icon'        => 'dashicons-admin-network',
						'description' => __('Unsplash & Search Console', 'ai-post-scheduler'),
					),
					'settings-developers' => array(
						'label'       => __('Developers', 'ai-post-scheduler'),
						'icon'        => 'dashicons-editor-code',
						'description' => __('Logging, debug & telemetry', 'ai-post-scheduler'),
					),
				),
				'child_pages' => array(),
			),
			self::HUB_DIAGNOSTICS => array(
				'slug'        => 'aips-diagnostics',
				'label'       => __('Diagnostics', 'ai-post-scheduler'),
				'icon'        => 'dashicons-admin-tools',
				'description' => __('Review system health, generation operations, seeding utilities, and developer tools from one place.', 'ai-post-scheduler'),
				'default_tab' => 'system-info',
				'flyout_groups' => array(
					'system' => array('label' => __('System', 'ai-post-scheduler'), 'column' => 1, 'sections' => array('system-info', 'health', 'operations', 'ai-errors', 'insights', 'logs')),
					'tools-performance' => array('label' => __('Tools & Performance', 'ai-post-scheduler'), 'column' => 2, 'sections' => array('background-processes', 'stress-test', 'dev-tools')),
				),
				'sections'    => array(
					'system-info' => array(
						'label'       => __('System Info', 'ai-post-scheduler'),
						'icon'        => 'dashicons-info',
						'description' => __('Environment & server specifications', 'ai-post-scheduler'),
					),
					'health' => array(
						'label'       => __('System Health & Tools', 'ai-post-scheduler'),
						'icon'        => 'dashicons-admin-tools',
						'description' => __('Maintenance, recovery & cache rebuild', 'ai-post-scheduler'),
					),
					'operations' => array(
						'label'       => __('Operational Status', 'ai-post-scheduler'),
						'icon'        => 'dashicons-dashboard',
						'description' => __('Scheduler, queue & pipeline metrics', 'ai-post-scheduler'),
					),
					'ai-errors' => array(
						'label'       => __('AI Errors', 'ai-post-scheduler'),
						'icon'        => 'dashicons-warning',
						'description' => __('AI call failures & generation error log', 'ai-post-scheduler'),
					),
					'insights' => array(
						'label'       => __('Insights', 'ai-post-scheduler'),
						'icon'        => 'dashicons-lightbulb',
						'description' => __('Generation analytics & trends', 'ai-post-scheduler'),
					),
					'logs' => array(
						'label'       => __('Logs', 'ai-post-scheduler'),
						'icon'        => 'dashicons-media-text',
						'description' => __('View, search, tail, and manage plugin log files', 'ai-post-scheduler'),
					),
					'dev-tools' => array(
						'label'       => __('Dev Tools', 'ai-post-scheduler'),
						'icon'        => 'dashicons-hammer',
						'description' => __('Seeder, test generation & cache debuggers', 'ai-post-scheduler'),
					),
					'background-processes' => array(
						'label'       => __('Background Processes', 'ai-post-scheduler'),
						'icon'        => 'dashicons-update',
						'description' => __('Indexing & other long-running jobs', 'ai-post-scheduler'),
					),
					'stress-test' => array(
						'label'       => __('Stress Test', 'ai-post-scheduler'),
						'icon'        => 'dashicons-superhero',
						'description' => __('High-volume batch load testing', 'ai-post-scheduler'),
					),
				),
				'child_pages' => array(
					'aips-operations-insights' => 'insights',
					'aips-status'              => 'system-info',
					'aips-dev-tools'           => 'dev-tools',
					'aips-stress-test'         => 'stress-test',
					'aips-logs'                => 'logs',
				),
			),
		);
	}

	/**
	 * Get a hub's navigable sections as tab metadata, in navigation order.
	 *
	 * Hubs with flyout groups use the flyout order and omit contextual child
	 * views (e.g. Author's Topics); other hubs list every section.
	 *
	 * @param string $hub_key Hub key (e.g. self::HUB_DIAGNOSTICS).
	 * @return array<string, array{label:string, icon:string, description:string}>
	 */
	public static function get_hub_tabs($hub_key) {
		$hubs = self::get_canonical_hubs();
		if (empty($hubs[$hub_key]['sections'])) {
			return array();
		}

		$hub  = $hubs[$hub_key];
		$keys = array();
		if (!empty($hub['flyout_groups'])) {
			foreach ($hub['flyout_groups'] as $group) {
				$keys = array_merge($keys, isset($group['sections']) ? (array) $group['sections'] : array());
			}
		} else {
			$keys = array_keys($hub['sections']);
		}

		$tabs = array();
		foreach ($keys as $key) {
			if (empty($hub['sections'][$key])) {
				continue;
			}
			$section    = $hub['sections'][$key];
			$tabs[$key] = array(
				'label'       => $section['label'],
				'icon'        => isset($section['icon']) ? $section['icon'] : 'dashicons-admin-generic',
				'description' => isset($section['short_description']) ? $section['short_description'] : (isset($section['description']) ? $section['description'] : ''),
			);
		}

		return $tabs;
	}

	/**
	 * Check if a page slug is registered as a child page of a given hub.
	 *
	 * @param string $page    Page slug to test.
	 * @param string $hub_key Target hub key (e.g. self::HUB_AUTOMATIONS).
	 * @return bool
	 */
	public static function is_child_page($page, $hub_key) {
		if (empty($page)) {
			return false;
		}

		$hubs = self::get_canonical_hubs();
		if (!isset($hubs[$hub_key])) {
			return false;
		}

		$child_pages = isset($hubs[$hub_key]['child_pages']) ? $hubs[$hub_key]['child_pages'] : array();
		return array_key_exists($page, $child_pages);
	}

	/**
	 * Get standalone AIPS admin pages that live outside the 8 canonical hubs.
	 *
	 * @return array<string, string> Map of page slug to localized label.
	 */
	public static function get_standalone_pages() {
		return array(
			'aips-onboarding' => __('Onboarding Wizard', 'ai-post-scheduler'),
		);
	}

	/**
	 * Determine whether a WordPress admin page slug belongs to AI Post Scheduler.
	 *
	 * @param string $page Admin page slug (from `$_GET['page']`).
	 * @return bool
	 */
	public static function is_aips_page($page) {
		$page = sanitize_key((string) $page);
		if ('' === $page) {
			return false;
		}

		$standalone = self::get_standalone_pages();
		if (array_key_exists($page, $standalone)) {
			return true;
		}

		foreach (self::get_canonical_hubs() as $hub_def) {
			if (!empty($hub_def['slug']) && $hub_def['slug'] === $page) {
				return true;
			}
			if (!empty($hub_def['child_pages']) && array_key_exists($page, $hub_def['child_pages'])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Normalize legacy or short tab aliases into canonical section keys for a hub.
	 *
	 * @param string $hub_key Hub identifier (e.g. self::HUB_SETTINGS).
	 * @param string $tab_key Raw sanitized tab key.
	 * @return string Canonical section key.
	 */
	public static function normalize_tab_key($hub_key, $tab_key) {
		$tab_key = sanitize_key((string) $tab_key);
		if ('' === $tab_key) {
			return '';
		}

		$aliases = array(
			self::HUB_DIAGNOSTICS => array(
				'operations-insights' => 'insights',
				'status'              => 'system-info',
			),
			self::HUB_AUTOMATIONS => array(
				'affiliate-links' => 'monetization',
			),
			self::HUB_CONTENT => array(
				'content-indexer'       => 'aips-content-indexer',
				'content-intelligence'  => 'aips-content-indexer',
				'indexer'               => 'aips-content-indexer',
				'embeddings'            => 'aips-content-indexer',
				'link-report'           => 'aips-link-report',
				'links'                 => 'aips-link-report',
				'broken-links'          => 'aips-broken-links',
				'broken'                => 'aips-broken-links',
				'link-rules'            => 'aips-link-rules',
				'rules'                 => 'aips-link-rules',
				'redirects'             => 'aips-redirects',
				'monetized-posts'       => 'aips-monetized-posts',
				'monetized'             => 'aips-monetized-posts',
				'silos'                 => 'aips-silos',
				'silo'                  => 'aips-silos',
				'partial-generations'   => 'aips-partial-generations',
				'partial'               => 'aips-partial-generations',
				'pending-review'        => 'aips-pending-review',
				'pending'               => 'aips-pending-review',
				'clusters'              => 'aips-content-clusters',
				'post-clusters'         => 'aips-content-clusters',
				'content-clusters'      => 'aips-content-clusters',
				'cannibalization'       => 'aips-content-cannibalization',
				'content-cannibalization' => 'aips-content-cannibalization',
			),
			self::HUB_SETTINGS => array(
				'general'               => 'settings-general',
				'engine'                => 'settings-ai',
				'settings-engine'       => 'settings-ai',
				'ai'                    => 'settings-ai',
				'ai-models'             => 'settings-ai-models',
				'models'                => 'settings-ai-models',
				'embeddings'            => 'settings-embeddings',
				'indexing'              => 'settings-embeddings',
				'ai-assistance'         => 'settings-ai-assistance',
				'assistance'            => 'settings-ai-assistance',
				'linking'               => 'settings-linking',
				'internal-linking'      => 'settings-linking',
				'monetization'          => 'settings-monetization',
				'affiliate'             => 'settings-monetization',
				'feedback'              => 'settings-feedback',
				'topics'                => 'settings-feedback',
				'deduplication'         => 'settings-feedback',
				'notifications'         => 'settings-notifications',
				'resilience'            => 'settings-resilience',
				'limits'                => 'settings-resilience',
				'content-strategy'      => 'settings-content-strategy',
				'strategy'              => 'settings-content-strategy',
				'cache'                 => 'settings-cache',
				'performance'           => 'settings-cache',
				'api-keys'              => 'settings-api-keys',
				'api'                   => 'settings-api-keys',
				'keys'                  => 'settings-api-keys',
				'integrations'          => 'settings-api-keys',
				'aips_api_keys_section' => 'settings-api-keys',
				'developers'            => 'settings-developers',
				'dev'                   => 'settings-developers',
				'debug'                 => 'settings-developers',
			),
		);

		if (isset($aliases[$hub_key][$tab_key])) {
			return $aliases[$hub_key][$tab_key];
		}

		return $tab_key;
	}

	/**
	 * Resolve current route context into an AIPS_Admin_Page_Context instance.
	 *
	 * @param string|null $page_slug  Optional page slug override.
	 * @param string|null $tab_key    Optional tab/section override.
	 * @param string|null $view_key   Optional leaf view override (e.g. 'wizard', 'detail').
	 * @param array       $overrides  Optional property overrides (actions, summary_items, etc.).
	 * @return AIPS_Admin_Page_Context
	 */
	public static function resolve($page_slug = null, $tab_key = null, $view_key = null, $overrides = array()) {
		$context = new self();

		$current_page = null !== $page_slug ? sanitize_key($page_slug) : (isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : 'ai-post-scheduler');
		$current_tab  = null !== $tab_key ? sanitize_key($tab_key) : (isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : (isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : ''));
		$current_view = null !== $view_key ? sanitize_key($view_key) : (isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : '');

		// Handle specific leaf view query params
		if (empty($current_view)) {
			if ('aips-campaign-wizard' === $current_page || (isset($_GET['action']) && 'wizard' === $_GET['action'])) {
				$current_view = 'wizard';
			} elseif ('aips-campaign-detail' === $current_page || (isset($_GET['campaign_id']) && absint($_GET['campaign_id']) > 0)) {
				$current_view = 'detail';
			} elseif ('aips-author-topics' === $current_page || (isset($_GET['author_id']) && absint($_GET['author_id']) > 0)) {
				$current_view = 'author-topics';
			} elseif ('aips-source-data' === $current_page || (isset($_GET['source_id']) && absint($_GET['source_id']) > 0)) {
				$current_view = 'source-data';
			}
		}

		$hubs = self::get_canonical_hubs();
		$matched_hub_key = self::HUB_DASHBOARD;
		$matched_hub_def = $hubs[self::HUB_DASHBOARD];

		// Find matching hub by slug or child_pages mapping
		foreach ($hubs as $h_key => $h_def) {
			if ($h_def['slug'] === $current_page) {
				$matched_hub_key = $h_key;
				$matched_hub_def = $h_def;
				break;
			}
			if (isset($h_def['child_pages']) && array_key_exists($current_page, $h_def['child_pages'])) {
				$matched_hub_key = $h_key;
				$matched_hub_def = $h_def;
				if (empty($current_tab)) {
					$current_tab = $h_def['child_pages'][$current_page];
				}
				break;
			}
		}

		$context->hub_key   = $matched_hub_key;
		$context->hub_label = $matched_hub_def['label'];
		$context->hub_url   = admin_url('admin.php?page=' . $matched_hub_def['slug']);
		$context->hub_icon  = $matched_hub_def['icon'];
		$context->subtitle  = $matched_hub_def['description'];

		// Resolve active section
		$current_tab = self::normalize_tab_key($matched_hub_key, $current_tab);
		$sections    = isset($matched_hub_def['sections']) ? $matched_hub_def['sections'] : array();
		if (!empty($current_tab) && isset($sections[$current_tab])) {
			$context->section_key   = $current_tab;
			$context->section_label = $sections[$current_tab]['label'];
			$context->section_url   = add_query_arg(array('page' => $matched_hub_def['slug'], 'tab' => $current_tab), admin_url('admin.php'));
			$context->section_icon  = isset($sections[$current_tab]['icon']) ? $sections[$current_tab]['icon'] : '';
			if (!empty($sections[$current_tab]['description'])) {
				$context->subtitle = $sections[$current_tab]['description'];
			}
		} elseif (!empty($matched_hub_def['default_tab']) && isset($sections[$matched_hub_def['default_tab']])) {
			$def_key                = $matched_hub_def['default_tab'];
			$context->section_key   = $def_key;
			$context->section_label = $sections[$def_key]['label'];
			$context->section_url   = add_query_arg(array('page' => $matched_hub_def['slug'], 'tab' => $def_key), admin_url('admin.php'));
			$context->section_icon  = isset($sections[$def_key]['icon']) ? $sections[$def_key]['icon'] : '';
		}

		// Resolve leaf view
		if (!empty($current_view)) {
			$context->view_key = $current_view;
			switch ($current_view) {
				case 'wizard':
					$context->view_label = __('Campaign Wizard', 'ai-post-scheduler');
					$context->subtitle   = __('Step-by-step guided campaign creation and publishing setup.', 'ai-post-scheduler');
					break;
				case 'detail':
					$context->view_label = __('Campaign Details', 'ai-post-scheduler');
					$context->subtitle   = __('Monitor campaign progress, generated posts, and generation targets.', 'ai-post-scheduler');
					break;
				case 'author-topics':
					$context->view_label = __("Author's Topic Queue", 'ai-post-scheduler');
					$context->subtitle   = __('Manage AI-suggested topics, approval statuses, and scheduled runs.', 'ai-post-scheduler');
					break;
				case 'source-data':
					$context->view_label = __('Source Feed Data', 'ai-post-scheduler');
					$context->subtitle   = __('Inspect ingested articles, raw payloads, and scraping statuses.', 'ai-post-scheduler');
					break;
				default:
					$context->view_label = ucwords(str_replace(array('-', '_'), ' ', $current_view));
					break;
			}
		}

		// Construct Page Title & Context Title
		$context->page_title = $context->hub_label;
		if (!empty($context->view_label)) {
			$context->context_title = $context->view_label;
		} elseif (!empty($context->section_label) && $context->section_key !== $matched_hub_def['default_tab']) {
			$context->context_title = $context->section_label;
		}

		// Build Breadcrumbs Trail
		$context->breadcrumbs = self::build_breadcrumbs($context);

		// Apply overrides
		if (!empty($overrides) && is_array($overrides)) {
			foreach ($overrides as $k => $v) {
				if (property_exists($context, $k)) {
					$context->$k = $v;
				}
			}
		}

		return $context;
	}

	/**
	 * Build breadcrumbs array for the resolved context.
	 *
	 * @param AIPS_Admin_Page_Context $ctx Resolved context.
	 * @return array<int, array{label:string, url?:string, icon?:string}>
	 */
	public static function build_breadcrumbs($ctx) {
		$crumbs = array();

		// Root hub crumb
		$has_deeper = !empty($ctx->section_key) || !empty($ctx->view_key);
		$crumbs[] = array(
			'label' => $ctx->hub_label,
			'url'   => $has_deeper ? $ctx->hub_url : '',
			'icon'  => $ctx->hub_icon,
		);

		// Section crumb
		if (!empty($ctx->section_label)) {
			$has_view = !empty($ctx->view_key);
			$crumbs[] = array(
				'label' => $ctx->section_label,
				'url'   => $has_view ? $ctx->section_url : '',
				'icon'  => $ctx->section_icon,
			);
		}

		// Leaf view crumb
		if (!empty($ctx->view_label)) {
			$crumbs[] = array(
				'label' => $ctx->view_label,
				'url'   => '',
			);
		}

		return $crumbs;
	}

	/**
	 * Export normalized arguments array for AIPS_Admin_UI_Primitives::render_page_header().
	 *
	 * @return array<string, mixed>
	 */
	public function to_header_args() {
		return array(
			'title'         => $this->page_title,
			'context_title' => $this->context_title,
			'icon'          => $this->hub_icon,
			'description'   => $this->subtitle,
			'breadcrumbs'   => $this->breadcrumbs,
			'summary_items' => $this->summary_items,
			'actions'       => $this->actions,
			'hub_key'       => $this->hub_key,
			'section_key'   => $this->section_key,
		);
	}

	/**
	 * Build the ordered HTML document title segments from most specific to general.
	 *
	 * Examples:
	 * - Diagnostics -> Stress Test: ['Stress Test', 'Diagnostics', 'AI Post Scheduler']
	 * - Settings (default tab):     ['Settings', 'AI Post Scheduler']
	 * - Settings -> Engine:         ['Engine', 'Settings', 'AI Post Scheduler']
	 * - Campaign Wizard:            ['Campaign Wizard', 'Campaigns', 'Automations', 'AI Post Scheduler']
	 *
	 * @return array<int, string>
	 */
	public function get_document_title_segments() {
		$hubs        = self::get_canonical_hubs();
		$default_tab = isset($hubs[$this->hub_key]['default_tab']) ? $hubs[$this->hub_key]['default_tab'] : '';
		$segments    = array();

		$has_distinct_view = !empty($this->view_label) && $this->view_key !== $this->section_key;
		if ($has_distinct_view) {
			$segments[] = $this->view_label;
		}

		if (!empty($this->section_label) && ($has_distinct_view || $this->section_key !== $default_tab)) {
			$segments[] = $this->section_label;
		}

		if (!empty($this->hub_label)) {
			$segments[] = $this->hub_label;
		}

		$segments[] = __('AI Post Scheduler', 'ai-post-scheduler');

		$normalized = array();
		foreach ($segments as $segment) {
			$clean = trim(wp_strip_all_tags((string) $segment));
			if ('' === $clean) {
				continue;
			}
			if (empty($normalized) || end($normalized) !== $clean) {
				$normalized[] = $clean;
			}
		}

		return $normalized;
	}

	/**
	 * Resolve the escaped AIPS-specific portion of the HTML `<title>` for a route.
	 *
	 * Returns an empty string if the page does not belong to AI Post Scheduler.
	 *
	 * @param string|null $page_slug Optional page slug override.
	 * @param string|null $tab_key   Optional tab/section override.
	 * @param string|null $view_key  Optional leaf view override.
	 * @return string Escaped title prefix joined with `&lsaquo;`, or empty string.
	 */
	public static function resolve_admin_title($page_slug = null, $tab_key = null, $view_key = null) {
		$current_page = null !== $page_slug
			? sanitize_key($page_slug)
			: (isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '');

		if (!self::is_aips_page($current_page)) {
			return '';
		}

		$standalone = self::get_standalone_pages();
		$context    = null;

		if (array_key_exists($current_page, $standalone)) {
			$segments = array(
				$standalone[$current_page],
				__('AI Post Scheduler', 'ai-post-scheduler'),
			);
		} else {
			$context  = self::resolve($current_page, $tab_key, $view_key);
			$segments = $context->get_document_title_segments();
		}

		$escaped_segments = array();
		foreach ($segments as $segment) {
			$clean = trim(wp_strip_all_tags((string) $segment));
			if ('' !== $clean) {
				$escaped_segments[] = esc_html($clean);
			}
		}

		if (empty($escaped_segments)) {
			return '';
		}

		$document_title = implode(' &lsaquo; ', $escaped_segments);

		/**
		 * Filter the AIPS admin document title prefix (before WordPress's site name suffix).
		 *
		 * @param string                       $document_title Escaped title segments joined with `&lsaquo;`.
		 * @param string                       $current_page   Sanitized current admin page slug.
		 * @param AIPS_Admin_Page_Context|null $context        Resolved page context, or null for standalone pages.
		 */
		return (string) apply_filters('aips_admin_document_title', $document_title, $current_page, $context);
	}

	/**
	 * Format the full WordPress `admin_title` value by replacing the screen title prefix
	 * with the resolved AIPS hierarchy while preserving WordPress's `‹ Site Name — WordPress` suffix.
	 *
	 * @param string      $admin_title The full admin title produced by WordPress.
	 * @param string      $title       The screen title before WordPress appended the site name.
	 * @param string|null $page_slug   Optional page slug override.
	 * @param string|null $tab_key     Optional tab/section override.
	 * @param string|null $view_key    Optional leaf view override.
	 * @return string
	 */
	public static function format_admin_title($admin_title, $title = '', $page_slug = null, $tab_key = null, $view_key = null) {
		$aips_title = self::resolve_admin_title($page_slug, $tab_key, $view_key);
		if ('' === $aips_title) {
			return $admin_title;
		}

		$admin_title = (string) $admin_title;
		$title       = (string) $title;

		// Preserve WordPress's localized suffix (e.g. ` &lsaquo; Site Name &#8212; WordPress`;
		// RTL locales translate the separator to `&rsaquo;`).
		if ('' !== $title && 0 === strpos($admin_title, $title)) {
			$suffix = substr($admin_title, strlen($title));
			if ('' !== $suffix && (false !== strpos($suffix, '&lsaquo;') || false !== strpos($suffix, '&rsaquo;'))) {
				return $aips_title . $suffix;
			}
		}

		// Handle hidden null-parent pages where WordPress may pass an empty `$title`.
		$trimmed = ltrim($admin_title);
		if (0 === strpos($trimmed, '&lsaquo;') || 0 === strpos($trimmed, '&rsaquo;')) {
			return $aips_title . ' ' . $trimmed;
		}

		$site_name = trim(wp_strip_all_tags((string) get_bloginfo('name')));
		if ('' !== $site_name) {
			return sprintf(
				/* translators: 1: AIPS page hierarchy title, 2: Site name. */
				__('%1$s &lsaquo; %2$s &#8212; WordPress', 'ai-post-scheduler'),
				$aips_title,
				esc_html($site_name)
			);
		}

		return sprintf(
			/* translators: %s: AIPS page hierarchy title. */
			__('%s &#8212; WordPress', 'ai-post-scheduler'),
			$aips_title
		);
	}
}
