<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    die;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Admin_Menu
 *
 * Handles the registration of admin menu pages and rendering of admin interfaces
 * for the AI Post Scheduler plugin.
 *
 * @package AI_Post_Scheduler
 */
class AIPS_Admin_Menu {

    /**
     * Initialize the admin menu class.
     *
     * Hooks into admin_menu and menu/page filters.
     */
    public function __construct() {
        AIPS_List_Table::init_screen_options();
        add_action('admin_menu', array($this, 'add_menu_pages'));
        add_filter('parent_file', array($this, 'fix_author_topics_parent_file'));
        add_filter('submenu_file', array($this, 'fix_author_topics_submenu_file'));
        add_filter('admin_title', array($this, 'filter_admin_title'), 10, 2);
    }

    /**
     * Add menu pages to the WordPress admin dashboard.
     *
     * Registers the primary admin submenu structure. Diagnostics-only tools are
     * grouped under the Diagnostics page while retaining hidden direct routes.
     *
     * @return void
     */
    public function add_menu_pages() {
        // Main menu page
        add_menu_page(
            __('AI Post Scheduler', 'ai-post-scheduler'),
            __('AI Post Scheduler', 'ai-post-scheduler'),
            'manage_options',
            'ai-post-scheduler',
            array($this, 'render_dashboard_page'),
            'dashicons-schedule',
            30
        );

        // 1. Dashboard
        add_submenu_page(
            'ai-post-scheduler',
            __('Dashboard', 'ai-post-scheduler'),
            __('Dashboard', 'ai-post-scheduler'),
            'manage_options',
            'ai-post-scheduler',
            array($this, 'render_dashboard_page')
        );

        // 2. Campaigns (Center Stage Container)
        add_submenu_page(
            'ai-post-scheduler',
            __('Campaigns', 'ai-post-scheduler'),
            __('Campaigns', 'ai-post-scheduler'),
            'manage_options',
            'aips-campaigns',
            array($this, 'render_campaigns_page')
        );

        // 3. Automations
        $automations_hook = add_submenu_page(
            'ai-post-scheduler',
            __('Automations', 'ai-post-scheduler'),
            __('Automations', 'ai-post-scheduler'),
            'manage_options',
            'aips-automations',
            array($this, 'render_automations_page')
        );
        if ($automations_hook) {
            add_action("load-{$automations_hook}", array($this, 'setup_automations_screen_options'));
        }

        // 3. Studio
        add_submenu_page(
            'ai-post-scheduler',
            __('Studio', 'ai-post-scheduler'),
            __('Studio', 'ai-post-scheduler'),
            'manage_options',
            'aips-studio',
            array($this, 'render_studio_page')
        );

        // 4. Research
        add_submenu_page(
            'ai-post-scheduler',
            __('Research', 'ai-post-scheduler'),
            __('Research', 'ai-post-scheduler'),
            'manage_options',
            'aips-research',
            array($this, 'render_research_page')
        );

        // 5. Content
        $content_hook = add_submenu_page(
            'ai-post-scheduler',
            __('Content', 'ai-post-scheduler'),
            __('Content', 'ai-post-scheduler'),
            'manage_options',
            'aips-generated-posts',
            array($this, 'render_generated_posts_page')
        );
        if ($content_hook) {
            add_action("load-{$content_hook}", array($this, 'setup_content_screen_options'));
        }

        // 6. History
        $history_hook = add_submenu_page(
            'ai-post-scheduler',
            __('History', 'ai-post-scheduler'),
            __('History', 'ai-post-scheduler'),
            'manage_options',
            'aips-history',
            array($this, 'render_history_page')
        );
        if ($history_hook) {
            add_action("load-{$history_hook}", array($this, 'setup_history_screen_options'));
        }

        // 7. Settings
        add_submenu_page(
            'ai-post-scheduler',
            __('Settings', 'ai-post-scheduler'),
            __('Settings', 'ai-post-scheduler'),
            'manage_options',
            'aips-settings',
            array($this, 'render_settings_page')
        );

        // 8. Diagnostics
        add_submenu_page(
            'ai-post-scheduler',
            __('Diagnostics', 'ai-post-scheduler'),
            __('Diagnostics', 'ai-post-scheduler'),
            'manage_options',
            'aips-diagnostics',
            array($this, 'render_diagnostics_page')
        );

        // Hidden child pages accessible directly via URL / redirects
        add_submenu_page(
            null,
            __('Campaign Wizard', 'ai-post-scheduler'),
            __('Campaign Wizard', 'ai-post-scheduler'),
            'manage_options',
            AIPS_Campaigns_Controller::PAGE_SLUG,
            array($this, 'render_campaign_wizard_page')
        );

        add_submenu_page(
            null,
            __('Campaign Detail', 'ai-post-scheduler'),
            __('Campaign Detail', 'ai-post-scheduler'),
            'manage_options',
            AIPS_Campaigns_Controller::DETAIL_PAGE_SLUG,
            array($this, 'render_campaign_detail_page')
        );

        add_submenu_page(
            null,
            __('Author Topics', 'ai-post-scheduler'),
            __('Author Topics', 'ai-post-scheduler'),
            'manage_options',
            'aips-author-topics',
            array($this, 'render_author_topics_page')
        );

        add_submenu_page(
            null,
            __('Sources', 'ai-post-scheduler'),
            __('Sources', 'ai-post-scheduler'),
            'manage_options',
            'aips-sources',
            array($this, 'render_sources_page')
        );

        $source_data_hook = add_submenu_page(
            null,
            __('Manage Source Data', 'ai-post-scheduler'),
            __('Manage Source Data', 'ai-post-scheduler'),
            'manage_options',
            'aips-source-data',
            array($this, 'render_source_data_page')
        );
        if ($source_data_hook) {
            add_action("load-{$source_data_hook}", array($this, 'setup_source_data_screen_options'));
        }

        add_submenu_page(
            null,
            __('Taxonomy', 'ai-post-scheduler'),
            __('Taxonomy', 'ai-post-scheduler'),
            'manage_options',
            'aips-taxonomy',
            array($this, 'render_taxonomy_page')
        );

        add_submenu_page(
            null,
            __('Internal Links', 'ai-post-scheduler'),
            __('Internal Links', 'ai-post-scheduler'),
            'manage_options',
            'aips-internal-links',
            array($this, 'render_internal_links_page')
        );

        add_submenu_page(
            null,
            __('Content Intelligence', 'ai-post-scheduler'),
            __('Content Intelligence', 'ai-post-scheduler'),
            'manage_options',
            'aips-content-intelligence',
            array($this, 'render_content_intelligence_page')
        );

        add_submenu_page(
            null,
            __('Topic Clusters & Gaps', 'ai-post-scheduler'),
            __('Topic Clusters & Gaps', 'ai-post-scheduler'),
            'manage_options',
            'aips-post-clusters',
            array($this, 'render_post_clusters_page')
        );

        add_submenu_page(
            null,
            __('Cannibalization Audit', 'ai-post-scheduler'),
            __('Cannibalization Audit', 'ai-post-scheduler'),
            'manage_options',
            'aips-cannibalization',
            array($this, 'render_cannibalization_page')
        );

        add_submenu_page(
            null,
            __('Content Indexer', 'ai-post-scheduler'),
            __('Content Indexer', 'ai-post-scheduler'),
            'manage_options',
            'aips-content-indexer',
            array($this, 'render_content_indexer_page')
        );

        add_submenu_page(
            null,
            __('Affiliate Links', 'ai-post-scheduler'),
            __('Affiliate Links', 'ai-post-scheduler'),
            'manage_options',
            'aips-affiliate-links',
            array($this, 'render_affiliate_links_page')
        );

        add_submenu_page(
            null,
            __('System Status', 'ai-post-scheduler'),
            __('System Status', 'ai-post-scheduler'),
            'manage_options',
            'aips-status',
            array($this, 'render_status_page')
        );

        add_submenu_page(
            null,
            __('Operations Insights', 'ai-post-scheduler'),
            __('Operations Insights', 'ai-post-scheduler'),
            'manage_options',
            'aips-operations-insights',
            array($this, 'render_operations_insights_page')
        );

        add_submenu_page(
            null,
            __('Stress Test', 'ai-post-scheduler'),
            __('Stress Test', 'ai-post-scheduler'),
            'manage_options',
            AIPS_Stress_Test_Controller::PAGE_SLUG,
            array($this, 'render_stress_test_page')
        );

        if (AIPS_Config::get_instance()->get_option('aips_developer_mode')) {
            add_submenu_page(
                null,
                __('Dev Tools', 'ai-post-scheduler'),
                __('Dev Tools', 'ai-post-scheduler'),
                'manage_options',
                'aips-dev-tools',
                array($this, 'render_dev_tools_page')
            );
        }

        add_submenu_page(
            null,
            __('Logs', 'ai-post-scheduler'),
            __('Logs', 'ai-post-scheduler'),
            'manage_options',
            'aips-logs',
            array($this, 'render_logs_page')
        );
    }

    /**
     * Format the HTML `<title>` for AI Post Scheduler admin pages.
     *
     * Replaces WordPress's generic top-level menu title with the full AIPS
     * page hierarchy (e.g. `Stress Test ‹ Diagnostics ‹ AI Post Scheduler`)
     * while preserving WordPress's `‹ Site Name — WordPress` suffix.
     * Non-AIPS admin pages are returned untouched.
     *
     * @param string $admin_title The full admin title produced by WordPress.
     * @param string $title       The screen title before WordPress appended the site name.
     * @return string
     */
    public function filter_admin_title($admin_title, $title) {
        if (!class_exists('AIPS_Admin_Page_Context')) {
            return $admin_title;
        }

        return AIPS_Admin_Page_Context::format_admin_title($admin_title, $title);
    }

    /**
     * Expand the "AI Post Scheduler" top-level menu when on the hidden Author Topics page.
     *
     * WordPress collapses the parent menu when a page is registered with null parent_slug.
     * This filter overrides that behaviour so the plugin menu stays open.
     *
     * @param string $parent_file The current parent file slug.
     * @return string
     */
    public function fix_author_topics_parent_file($parent_file) {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page === 'aips-author-topics' || $page === AIPS_Campaigns_Controller::DETAIL_PAGE_SLUG || $this->is_diagnostics_child_page($page) || $this->is_automations_child_page($page) || $this->is_studio_child_page($page) || $this->is_content_child_page($page)) {
            return 'ai-post-scheduler';
        }
        return $parent_file;
    }

    /**
     * Highlight consolidated submenu items for hidden child pages.
     *
     * Hidden pages registered with a null parent do not automatically activate a submenu
     * item in WordPress. This filter maps Diagnostics, Automations, and Studio child pages to
     * their corresponding visible submenu entries.
     *
     * @param string $submenu_file The current submenu file slug.
     * @return string
     */
    public function fix_author_topics_submenu_file($submenu_file) {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page === AIPS_Campaigns_Controller::PAGE_SLUG || $page === AIPS_Campaigns_Controller::DETAIL_PAGE_SLUG || $page === 'aips-campaigns') {
            return 'aips-campaigns';
        }
        if ($this->is_diagnostics_child_page($page)) {
            return 'aips-diagnostics';
        }
        if ($this->is_automations_child_page($page)) {
            return 'aips-automations';
        }
        if ($this->is_studio_child_page($page)) {
            return 'aips-studio';
        }
        if ($this->is_content_child_page($page)) {
            return 'aips-generated-posts';
        }
        return $submenu_file;
    }

    /**
     * Determine whether a hidden page belongs under Diagnostics.
     *
     * @param string $page Current admin page slug.
     * @return bool
     */
    private function is_diagnostics_child_page($page) {
        if (class_exists('AIPS_Admin_Page_Context') && AIPS_Admin_Page_Context::is_child_page($page, AIPS_Admin_Page_Context::HUB_DIAGNOSTICS)) {
            return true;
        }
        return $page === AIPS_Stress_Test_Controller::PAGE_SLUG;
    }

    /**
     * Determine whether a hidden page belongs under Automations.
     *
     * @param string $page Current admin page slug.
     * @return bool
     */
    private function is_automations_child_page($page) {
        if (class_exists('AIPS_Admin_Page_Context') && AIPS_Admin_Page_Context::is_child_page($page, AIPS_Admin_Page_Context::HUB_AUTOMATIONS)) {
            return true;
        }
        return false;
    }

    /**
     * Determine whether a hidden page belongs under Studio.
     *
     * @param string $page Current admin page slug.
     * @return bool
     */
    private function is_studio_child_page($page) {
        if (class_exists('AIPS_Admin_Page_Context') && AIPS_Admin_Page_Context::is_child_page($page, AIPS_Admin_Page_Context::HUB_STUDIO)) {
            return true;
        }
        return false;
    }

    /**
     * Determine whether a hidden page belongs under Content.
     *
     * @param string $page Current admin page slug.
     * @return bool
     */
    private function is_content_child_page($page) {
        return class_exists('AIPS_Admin_Page_Context') && AIPS_Admin_Page_Context::is_child_page($page, AIPS_Admin_Page_Context::HUB_CONTENT);
    }

    /**
     * Setup screen options and column headers for Automations hub tabs.
     *
     * @return void
     */
    public function setup_automations_screen_options() {
        $screen = get_current_screen();
        if (!$screen) {
            return;
        }

        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'schedules';
        if ('authors' === $tab) {
            $table = new AIPS_Authors_List_Table();
            AIPS_List_Table::register_screen_options($screen->id, $table->get_columns(), array(
                'label'   => __('Authors per page', 'ai-post-scheduler'),
                'option'  => 'aips_authors_per_page',
                'default' => 20,
            ));
        } elseif ('author-topics' === $tab) {
            $table = new AIPS_Author_Topics_List_Table();
            AIPS_List_Table::register_screen_options($screen->id, $table->get_all_columns(), array(
                'label'   => __('Topics per page', 'ai-post-scheduler'),
                'option'  => 'aips_author_topics_per_page',
                'default' => 20,
            ));
        } elseif ('internal-links' === $tab) {
            AIPS_List_Table::register_screen_options($screen->id, array(
                'source'     => __('Source Post', 'ai-post-scheduler'),
                'target'     => __('Target Post', 'ai-post-scheduler'),
                'similarity' => __('Similarity', 'ai-post-scheduler'),
                'anchor'     => __('Anchor Text', 'ai-post-scheduler'),
                'status'     => __('Status', 'ai-post-scheduler'),
                'actions'    => __('Actions', 'ai-post-scheduler'),
            ), array(
                'label'   => __('Internal links per page', 'ai-post-scheduler'),
                'option'  => 'aips_internal_links_per_page',
                'default' => 20,
            ));
        } elseif ('sources' === $tab) {
            $table = new AIPS_Sources_List_Table();
            AIPS_List_Table::register_screen_options($screen->id, $table->get_hideable_columns(), array(
                'label'   => __('Sources per page', 'ai-post-scheduler'),
                'option'  => AIPS_Sources_List_Table::PER_PAGE_OPTION,
                'default' => AIPS_Sources_List_Table::PER_PAGE_DEFAULT,
            ));
        } elseif ('campaigns' === $tab) {
            AIPS_List_Table::register_screen_options($screen->id, array(
                'name'            => __('Campaign', 'ai-post-scheduler'),
                'templates'       => __('Templates', 'ai-post-scheduler'),
                'schedules'       => __('Schedules', 'ai-post-scheduler'),
                'generated_posts' => __('Generated Posts', 'ai-post-scheduler'),
                'last_run'        => __('Last Run', 'ai-post-scheduler'),
                'next_run'        => __('Next Run', 'ai-post-scheduler'),
                'status'          => __('State', 'ai-post-scheduler'),
                'actions'         => __('Actions', 'ai-post-scheduler'),
            ), array(
                'label'   => __('Campaigns per page', 'ai-post-scheduler'),
                'option'  => 'aips_campaigns_per_page',
                'default' => 20,
            ));
        } elseif ('taxonomy' === $tab) {
            AIPS_List_Table::register_screen_options($screen->id, array(
                'name'    => __('Term Name', 'ai-post-scheduler'),
                'slug'    => __('Slug', 'ai-post-scheduler'),
                'posts'   => __('Posts', 'ai-post-scheduler'),
                'status'  => __('Status', 'ai-post-scheduler'),
                'actions' => __('Actions', 'ai-post-scheduler'),
            ), array(
                'label'   => __('Terms per page', 'ai-post-scheduler'),
                'option'  => 'aips_taxonomy_per_page',
                'default' => 20,
            ));
        } elseif ('monetization' === $tab) {
            AIPS_List_Table::register_screen_options($screen->id, array(
                'name'        => __('Rule Name', 'ai-post-scheduler'),
                'keyword'     => __('Keyword / Trigger', 'ai-post-scheduler'),
                'destination' => __('Target URL', 'ai-post-scheduler'),
                'status'      => __('Status', 'ai-post-scheduler'),
                'actions'     => __('Actions', 'ai-post-scheduler'),
            ), array(
                'label'   => __('Rules per page', 'ai-post-scheduler'),
                'option'  => 'aips_monetization_per_page',
                'default' => 20,
            ));
        } else {
            $table = new AIPS_Schedules_List_Table();
            AIPS_List_Table::register_screen_options($screen->id, $table->get_columns(), array(
                'label'   => __('Schedules per page', 'ai-post-scheduler'),
                'option'  => 'aips_schedules_per_page',
                'default' => 20,
            ));
        }
    }

    /**
     * Setup screen options for the Manage Source Data page.
     *
     * @return void
     */
    public function setup_source_data_screen_options() {
        $screen = get_current_screen();
        if (!$screen) {
            return;
        }

        $source_id = isset($_GET['source_id']) ? absint(wp_unslash($_GET['source_id'])) : 0;
        $table     = new AIPS_Source_Data_List_Table(array('source_id' => $source_id));
        AIPS_List_Table::register_screen_options($screen->id, $table->get_hideable_columns(), array(
            'label'   => __('Snapshots per page', 'ai-post-scheduler'),
            'option'  => AIPS_Source_Data_List_Table::PER_PAGE_OPTION,
            'default' => AIPS_Source_Data_List_Table::PER_PAGE_DEFAULT,
        ));
    }

    /**
     * Setup screen options for the History page.
     *
     * @return void
     */
    public function setup_history_screen_options() {
        $screen = get_current_screen();
        if (!$screen) {
            return;
        }

        AIPS_List_Table::register_screen_options($screen->id, array(
            'title'   => __('Generated Item / Title', 'ai-post-scheduler'),
            'type'    => __('Type', 'ai-post-scheduler'),
            'date'    => __('Date', 'ai-post-scheduler'),
            'status'  => __('Status', 'ai-post-scheduler'),
            'actions' => __('Actions', 'ai-post-scheduler'),
        ), array(
            'label'   => __('History items per page', 'ai-post-scheduler'),
            'option'  => 'aips_history_per_page',
            'default' => 50,
        ));
    }

    /**
     * Setup screen options for the Content page.
     *
     * Screen Options are per-screen, so they are scoped to the active tab. Only
     * the Pending Review tab (a WP_List_Table) registers them: a free-form
     * drafts-per-page control and show/hide toggles for its non-essential
     * columns. Other Content tabs are custom panels with no Screen Options.
     *
     * @return void
     */
    public function setup_content_screen_options() {
        $screen = get_current_screen();
        if (!$screen) {
            return;
        }

        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'aips-generated-posts';
        if ('aips-pending-review' === $tab) {
            $table = new AIPS_Pending_Review_List_Table();
            AIPS_List_Table::register_screen_options($screen->id, $table->get_hideable_columns(), array(
                'label'   => __('Drafts per page', 'ai-post-scheduler'),
                'option'  => AIPS_Pending_Review_List_Table::PER_PAGE_OPTION,
                'default' => AIPS_Pending_Review_List_Table::PER_PAGE_DEFAULT,
            ));
            return;
        }

        if ('aips-monetized-posts' === $tab || 'monetized-posts' === $tab || 'monetized' === $tab) {
            $table = new AIPS_Monetized_Posts_List_Table();
            AIPS_List_Table::register_screen_options($screen->id, $table->get_columns(), array(
                'label'   => __('Monetized posts per page', 'ai-post-scheduler'),
                'option'  => AIPS_Monetized_Posts_List_Table::PER_PAGE_OPTION,
                'default' => AIPS_Monetized_Posts_List_Table::PER_PAGE_DEFAULT,
            ));
        }
    }

    /**
     * Render the main dashboard page.
     *
     * Fetches statistics and recent activity from the database to display
     * on the dashboard template.
     *
     * @return void
     */
    public function render_dashboard_page() {
        AIPS_Admin_Menu_Helper::safe_render(function() {
            $controller = new AIPS_Dashboard_Controller();
            $controller->render_page();
        }, __('Dashboard', 'ai-post-scheduler'));
    }

    /**
     * Render the Automations page.
     *
     * @return void
     */
    public function render_automations_page() {
        AIPS_Admin_Menu_Helper::safe_render(function() {
            $controller = new AIPS_Automations_Controller();
            $controller->render_page();
        }, __('Automations', 'ai-post-scheduler'));
    }

    /**
     * Render the Studio page.
     *
     * @return void
     */
    public function render_studio_page() {
        AIPS_Admin_Menu_Helper::safe_render(function() {
            $controller = new AIPS_Studio_Controller();
            $controller->render_page();
        }, __('Studio', 'ai-post-scheduler'));
    }

    /**
     * Safely redirect a legacy or consolidated subpage to its new hub and tab,
     * preserving all existing query parameters (filters, search, pagination, etc.).
     *
     * @param string $hub_page   Target parent hub slug (e.g. 'aips-studio').
     * @param string $tab        Optional target tab identifier within the hub.
     * @param array  $extra_args Additional query parameters to include or override.
     * @return void
     */
    public function redirect_to_hub($hub_page, $tab = '', $extra_args = array()) {
        $query_args = array();

        if (!empty($_GET) && is_array($_GET)) {
            foreach ($_GET as $key => $val) {
                $sanitized_key = sanitize_key(wp_unslash($key));
                if ('page' === $sanitized_key) {
                    continue;
                }
                if (is_array($val)) {
                    $query_args[$sanitized_key] = array_map('sanitize_text_field', wp_unslash($val));
                } else {
                    $query_args[$sanitized_key] = sanitize_text_field(wp_unslash($val));
                }
            }
        }

        $query_args['page'] = $hub_page;
        if (!empty($tab)) {
            $query_args['tab'] = $tab;
        }

        if (!empty($extra_args)) {
            $query_args = array_merge($query_args, $extra_args);
        }

        $target_url = add_query_arg($query_args, admin_url('admin.php'));
        wp_safe_redirect($target_url);
        AIPS_Request_Terminator::terminate('redirect_to_hub');
    }

    /**
     * Render the Voices management page.
     *
     * Delegates rendering to the AIPS_Voices class.
     *
     * @return void
     */
    public function render_voices_page() {
        $this->redirect_to_hub('aips-studio', 'voices');
    }

    /**
     * Render the Templates management page.
     *
     * Delegates rendering to the AIPS_Templates class.
     *
     * @return void
     */
    public function render_templates_page() {
        $this->redirect_to_hub('aips-studio', 'templates');
    }

    /**
     * Render the Schedule management page.
     *
     * Includes the schedule template file.
     *
     * @return void
     */
    public function render_schedule_page() {
        $this->redirect_to_hub('aips-automations', 'schedules');
    }

    /**
     * Render the Campaigns page.
     *
     * Delegates to the Campaigns controller.
     *
     * @return void
     */
    public function render_campaigns_page() {
        AIPS_Admin_Menu_Helper::safe_render(function() {
            $controller = new AIPS_Campaigns_Controller();
            $controller->render_page();
        }, __('Campaigns', 'ai-post-scheduler'));
    }

    /**
     * Render the campaign wizard page.
     */
    public function render_campaign_wizard_page() {
        AIPS_Admin_Menu_Helper::safe_render(function() {
            $controller = new AIPS_Campaigns_Controller();
            $controller->render_wizard_page();
        }, __('Campaign Wizard', 'ai-post-scheduler'));
    }


    /**
     * Render the campaign detail page.
     */
    public function render_campaign_detail_page() {
        AIPS_Admin_Menu_Helper::safe_render(function() {
            $controller = new AIPS_Campaigns_Controller();
            $controller->render_detail_page();
        }, __('Campaign Details', 'ai-post-scheduler'));
    }

    /**
     * Render the Trending Topics Research page.
     *
     * Includes the research template file.
     *
     * @return void
     */
    public function render_research_page() {
        AIPS_Admin_Menu_Helper::safe_render(function() {
            include AIPS_PLUGIN_DIR . 'templates/admin/research.php';
        }, __('Research', 'ai-post-scheduler'));
    }

    /**
     * Render the Authors management page.
     *
     * Includes the authors template file.
     *
     * @return void
     */
    public function render_authors_page() {
        $this->redirect_to_hub('aips-automations', 'authors');
    }

    /**
     * Render the Post Slices management page.
     *
     * @return void
     */
    public function render_post_slices_page() {
        $this->redirect_to_hub('aips-studio', 'post-slices');
    }

    /**
     * Render the Author Topics page.
     *
     * Displays all AI-generated topics for a specific author with full
     * management capabilities (approve, reject, edit, delete, generate post).
     *
     * @return void
     */
    public function render_author_topics_page() {
        $this->redirect_to_hub('aips-automations', 'author-topics');
    }

    /**
     * Render the Generated Posts page.
     *
     * @return void
     */
    public function render_generated_posts_page() {
        AIPS_Admin_Menu_Helper::safe_render(function() {
            $controller = new AIPS_Generated_Posts_Controller();
            $controller->render_page();
        }, __('Content', 'ai-post-scheduler'));
    }

    /*
     * Render the Article Structures page.
     *
     * Fetches structures and sections from repositories and passes them to the template.
     *
     * @return void
     */
    public function render_structures_page() {
        $this->redirect_to_hub('aips-studio', 'structures');
    }

    /**
     * Render the History page.
     *
     * Delegates rendering to AIPS_History_Page.
     *
     * @return void
     */
    public function render_history_page() {
        AIPS_Admin_Menu_Helper::safe_render(function() {
            (new AIPS_History_Page())->render();
        }, __('History', 'ai-post-scheduler'));
    }

    /**
     * Render the Diagnostics page.
     *
     * @return void
     */
    public function render_diagnostics_page() {
        AIPS_Admin_Menu_Helper::safe_render(function() {
            $controller = new AIPS_Diagnostics_Controller();
            $controller->render_page();
        }, __('Diagnostics', 'ai-post-scheduler'));
    }

    public function render_operations_insights_page() {
        $this->redirect_to_hub('aips-diagnostics', 'insights');
    }

    /**
     * Render the Sources page.
     *
     * Loads all sources from the repository and includes the sources template.
     *
     * @return void
     */
    public function render_sources_page() {
        $this->redirect_to_hub('aips-automations', 'sources');
    }

    /**
     * Render the Source Data page.
     *
     * @return void
     */
    public function render_source_data_page() {
        AIPS_Admin_Menu_Helper::safe_render(function() {
            $source_id      = isset($_GET['source_id']) ? absint(wp_unslash($_GET['source_id'])) : 0;
            $is_global_view = $source_id <= 0;

            $repo    = new AIPS_Sources_Repository();
            $source  = $source_id ? $repo->get_by_id($source_id) : null;
            $sources = $is_global_view ? $repo->get_all(false) : array();

            $source_data_table = new AIPS_Source_Data_List_Table(array('source_id' => $source_id));
            if ($is_global_view || $source) {
                $source_data_table->prepare_items();
            }

            include AIPS_PLUGIN_DIR . 'templates/admin/source-data.php';
        }, __('Source Data', 'ai-post-scheduler'));
    }

    /**
     * Render the Settings page.
     *
     * Includes the settings template file.
     *
     * @return void
     */
    public function render_settings_page() {
        AIPS_Admin_Menu_Helper::safe_render(function() {
            include AIPS_PLUGIN_DIR . 'templates/admin/settings.php';
        }, __('Settings', 'ai-post-scheduler'));
    }

    /**
     * Render the System Status page.
     *
     * Delegates rendering to the AIPS_System_Status class.
     *
     * @return void
     */
    public function render_status_page() {
        $this->redirect_to_hub('aips-diagnostics', 'system-info');
    }

    /**
     * Render the Stress Test page.
     *
     * Delegates rendering to AIPS_Stress_Test_Controller.
     *
     * @return void
     */
    public function render_stress_test_page() {
        $this->redirect_to_hub('aips-diagnostics', 'stress-test');
    }

    /**
     * Render the Dev Tools page.
     *
     * Delegates rendering to the AIPS_Dev_Tools class.
     *
     * @return void
     */
    public function render_dev_tools_page() {
        $this->redirect_to_hub('aips-diagnostics', 'dev-tools');
    }

    /**
     * Render the Logs page by redirecting to the Diagnostics hub logs tab.
     *
     * @return void
     */
    public function render_logs_page() {
        $this->redirect_to_hub('aips-diagnostics', 'logs');
    }

    /**
     * Render the Taxonomy page.
     *
     * Includes the taxonomy template file.
     *
     * @return void
     */
    public function render_taxonomy_page() {
        $this->redirect_to_hub('aips-automations', 'taxonomy');
    }

    /**
     * Render the Internal Links page.
     *
     * Reuses the globally-registered controller instance to avoid
     * re-registering AJAX hooks.
     *
     * @return void
     */
    public function render_affiliate_links_page() {
        $this->redirect_to_hub('aips-automations', 'affiliate-links');
    }

    public function render_internal_links_page() {
        $this->redirect_to_hub('aips-automations', 'internal-links');
    }

    public function render_content_intelligence_page() {
        $this->redirect_to_hub('aips-generated-posts', 'aips-content-indexer');
    }

    public function render_post_clusters_page() {
        $this->redirect_to_hub('aips-generated-posts', 'aips-content-clusters');
    }

    public function render_cannibalization_page() {
        $this->redirect_to_hub('aips-generated-posts', 'aips-content-cannibalization');
    }

    public function render_content_indexer_page() {
        $this->redirect_to_hub('aips-generated-posts', 'aips-content-indexer');
    }
}
