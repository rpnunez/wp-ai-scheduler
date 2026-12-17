<?php
/**
 * Notification Templates Registry
 *
 * Holds all registered AIPS_Notification_Template instances.  Built-in plugin
 * templates are added by register_defaults(); third-party code can add or
 * replace templates via the `aips_notification_templates` filter.
 *
 * @package AI_Post_Scheduler
 * @since 1.9.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Notification_Templates
 *
 * Registry of every notification template known to the plugin.  Usage:
 *
 *   $registry = new AIPS_Notification_Templates();
 *
 *   // Retrieve a template:
 *   $tpl = $registry->get('generation_failed');
 *
 *   // Register a custom template at run-time:
 *   $registry->register( new AIPS_Notification_Template( 'my_event', ... ) );
 *
 * Developers may also hook into `aips_notification_templates` (filter) to
 * add or override templates before the registry is used for the first time.
 */
class AIPS_Notification_Templates {

	/**
	 * Path to the shared email layout template, relative to the plugin root.
	 *
	 * @var string
	 */
	const EMAIL_LAYOUT_PATH = 'templates/email/email_layout.php';

	/**
	 * Registered templates keyed by type slug.
	 *
	 * @var AIPS_Notification_Template[]
	 */
	private $templates = array();

	/**
	 * Type slugs still backed by the plugin's own built-in template.
	 *
	 * Used by uses_design_system() to tell a built-in template apart from one a
	 * third party has registered or replaced through the
	 * `aips_notification_templates` hook.  A third-party template carries its own
	 * body, which must keep rendering through the legacy `{{token}}` path rather
	 * than being discarded in favour of the designed layout.
	 *
	 * An earlier revision compared `spl_object_id()` instead.  That is unsafe:
	 * PHP reuses object ids once an object is garbage collected, so a *second*
	 * replacement of the same slug could be allocated onto the freed built-in's
	 * id and be mistaken for the built-in itself.  Tracking the slug and clearing
	 * it on registration has no such failure mode.
	 *
	 * @var array<string, true>
	 */
	private $builtin_types = array();

	/**
	 * True once register_defaults() has finished.
	 *
	 * Every register() call after that point comes from third-party code.
	 *
	 * @var bool
	 */
	private $defaults_locked = false;

	/**
	 * Constructor – registers built-in templates then fires the action hook.
	 */
	public function __construct() {
		$this->register_defaults();

		// Record which templates are the plugin's own, and latch, before
		// third-party code gets a chance to add or replace any.
		$this->builtin_types   = array_fill_keys(array_keys($this->templates), true);
		$this->defaults_locked = true;

		/**
		 * Action: aips_notification_templates
		 *
		 * Fires after built-in templates are registered, allowing third-party
		 * code to add, replace, or remove templates via register().
		 *
		 * @since 1.9.0
		 * @param AIPS_Notification_Templates $registry This registry instance.
		 */
		do_action('aips_notification_templates', $this);
	}

	/**
	 * Register a template.  If a template with the same type already exists it
	 * will be replaced.
	 *
	 * @param AIPS_Notification_Template $template Template to register.
	 * @return void
	 */
	public function register(AIPS_Notification_Template $template) {
		$type = $template->get_type();

		// Any registration after the defaults were locked comes from third-party
		// code, so this slug stops being a built-in — permanently, no matter how
		// many times it is replaced afterwards.
		if ($this->defaults_locked) {
			unset($this->builtin_types[$type]);
		}

		$this->templates[$type] = $template;
	}

	/**
	 * Retrieve a template by type slug.
	 *
	 * @param string $type Template type slug.
	 * @return AIPS_Notification_Template|null Null when the type is not registered.
	 */
	public function get($type) {
		return isset($this->templates[$type]) ? $this->templates[$type] : null;
	}

	/**
	 * Return all registered templates.
	 *
	 * @return AIPS_Notification_Template[]
	 */
	public function all() {
		return $this->templates;
	}

	/**
	 * Whether a notification type should be rendered through the designed email
	 * layout rather than its template's own `{{token}}` body.
	 *
	 * Only the plugin's own, unmodified built-in templates qualify.  A type added
	 * by third-party code, or a built-in type whose template another plugin has
	 * replaced through the `aips_notification_templates` hook, keeps rendering its
	 * registered body — otherwise that custom body (and any custom tokens in it)
	 * would be silently dropped in favour of the generic designed view.
	 *
	 * @param string $type Notification type slug.
	 * @return bool
	 */
	public function uses_design_system($type) {
		$type = (string) $type;

		$is_builtin = isset($this->templates[$type]) && isset($this->builtin_types[$type]);

		/**
		 * Filter: aips_email_uses_design_system
		 *
		 * Lets an integration opt a custom notification type into the designed
		 * layout (return true), or opt a built-in type back out of it (return
		 * false) so its template body is used instead.
		 *
		 * @since 3.8.0
		 * @param bool   $uses_design_system Whether the designed layout is used.
		 * @param string $type               Notification type slug.
		 */
		return (bool) apply_filters('aips_email_uses_design_system', $is_builtin, $type);
	}

	// -----------------------------------------------------------------------
	// Built-in templates
	// -----------------------------------------------------------------------

	/**
	 * Register the plugin's built-in email templates.
	 *
	 * @return void
	 */
	private function register_defaults() {
		$this->register($this->build_standard_alert_template('generation_failed', __('Generation Failed', 'ai-post-scheduler'), '#b32d2e'));
		$this->register($this->build_standard_alert_template('quota_alert', __('Quota Alert', 'ai-post-scheduler'), '#b32d2e'));
		$this->register($this->build_standard_alert_template('integration_error', __('Integration Error', 'ai-post-scheduler'), '#b32d2e'));
		$this->register($this->build_standard_alert_template('scheduler_error', __('Scheduler Error', 'ai-post-scheduler'), '#b32d2e'));
		$this->register($this->build_standard_alert_template('system_error', __('System Error', 'ai-post-scheduler'), '#b32d2e'));
		$this->register($this->build_standard_event_template('template_generated', __('Template Generation Completed', 'ai-post-scheduler'), '#2271b1'));
		$this->register($this->build_standard_event_template('manual_generation_completed', __('Manual Generation Completed', 'ai-post-scheduler'), '#2271b1'));
		$this->register($this->build_standard_event_template('post_ready_for_review', __('Post Ready For Review', 'ai-post-scheduler'), '#2271b1'));
		$this->register($this->build_standard_event_template('post_rejected', __('Post Rejected', 'ai-post-scheduler'), '#dba617'));
		$this->register($this->build_standard_event_template('partial_generation_completed', __('Partial Generation Completed', 'ai-post-scheduler'), '#dba617'));
		$this->register($this->build_post_generated_template());
		$this->register($this->build_standard_event_template('daily_digest', __('Daily Digest', 'ai-post-scheduler'), '#2271b1'));
		$this->register($this->build_standard_event_template('weekly_summary', __('Weekly Summary', 'ai-post-scheduler'), '#2271b1'));
		$this->register($this->build_standard_event_template('monthly_report', __('Monthly Report', 'ai-post-scheduler'), '#2271b1'));
		$this->register($this->build_summarized_digest_template());
	}

	/**
	 * Build a standard alert-style email template.
	 *
	 * @param string $type         Notification type.
	 * @param string $header_title Email header title.
	 * @param string $header_color Email header color.
	 * @return AIPS_Notification_Template
	 */
	private function build_standard_alert_template($type, $header_title, $header_color) {
		$subject      = '[{{site_name}}] {{notification_title}}';
		$body_content = $this->render_email_body_template('template-alert.php');
		$body         = $this->render_layout($header_title, $header_color, $body_content);

		return new AIPS_Notification_Template(
			$type,
			$subject,
			$body,
			$header_title,
			$header_color
		);
	}

	/**
	 * Build a standard non-error event email template.
	 *
	 * @param string $type         Notification type.
	 * @param string $header_title Email header title.
	 * @param string $header_color Email header color.
	 * @return AIPS_Notification_Template
	 */
	private function build_standard_event_template($type, $header_title, $header_color) {
		$subject      = '[{{site_name}}] {{notification_title}}';
		$body_content = $this->render_email_body_template('template-event.php');
		$body         = $this->render_layout($header_title, $header_color, $body_content);

		return new AIPS_Notification_Template(
			$type,
			$subject,
			$body,
			$header_title,
			$header_color
		);
	}

	/**
	 * Build the "Post Generated" email template.
	 *
	 * Uses a bespoke body (not build_standard_event_template()'s generic alert
	 * box) so it can present the full generated post as an email-safe HTML
	 * table: title, featured image (if any), excerpt, content, source/status,
	 * and edit/view links.
	 *
	 * @return AIPS_Notification_Template
	 */
	private function build_post_generated_template() {
		$header_title = __('Post Generated', 'ai-post-scheduler');
		$header_color = '#2271b1';
		$subject      = '[{{site_name}}] ' . __('Post Generated', 'ai-post-scheduler') . ' — {{source_label}} — {{post_status_label}}';
		$body_content = $this->render_email_body_template('template-post-generated.php');
		$body         = $this->render_layout($header_title, $header_color, $body_content);

		return new AIPS_Notification_Template(
			'post_generated',
			$subject,
			$body,
			$header_title,
			$header_color
		);
	}

	/**
	 * Build the "Summarized Digest" email template.
	 *
	 * Uses a structured layout that embeds the grouped digest items table
	 * and a call-to-action button linking directly to the Generated Posts screen.
	 *
	 * @return AIPS_Notification_Template
	 */
	private function build_summarized_digest_template() {
		$header_title = __('Activity Digest', 'ai-post-scheduler');
		$header_color = '#2271b1';
		$subject      = '[{{site_name}}] ' . __('Notification Digest', 'ai-post-scheduler') . ' ({{item_count}} ' . __('updates', 'ai-post-scheduler') . ')';
		$body_content = $this->render_email_body_template('template-summarized-digest.php');
		$body         = $this->render_layout($header_title, $header_color, $body_content);

		return new AIPS_Notification_Template(
			'summarized_digest',
			$subject,
			$body,
			$header_title,
			$header_color
		);
	}

	// -----------------------------------------------------------------------
	// Shared layout and template helpers
	// -----------------------------------------------------------------------

	/**
	 * Render the summarized digest items HTML table from a list of queued notification items.
	 *
	 * Groups items by type and renders templates/email/summarized-digest.php using output buffering.
	 *
	 * @param array $items List of queued notification item arrays.
	 * @return string Rendered HTML fragment.
	 */
	public static function render_summarized_digest_items( array $items ) {
		$grouped       = array();
		$type_registry = AIPS_Notification_Registry::get_type_registry();

		foreach ($items as $item) {
			$type = isset($item['type']) ? $item['type'] : 'unknown';
			if (!isset($grouped[$type])) {
				$label = isset($type_registry[$type]['label']) ? $type_registry[$type]['label'] : ucwords(str_replace('_', ' ', $type));
				$grouped[$type] = array(
					'label' => $label,
					'items' => array(),
				);
			}
			$grouped[$type]['items'][] = $item;
		}

		return self::render_email_template('summarized-digest.php', array('grouped' => $grouped));
	}

	/**
	 * Render an email content template using output buffering.
	 *
	 * @param string $template_filename Filename inside templates/email/ (e.g. 'template-alert.php').
	 * @param array  $args              Optional variables to pass to the template scope.
	 * @return string Rendered template content, or empty string if file does not exist.
	 */
	public static function render_email_template($template_filename, array $args = array()) {
		$template_path = AIPS_PLUGIN_DIR . 'templates/email/' . $template_filename;

		if (!file_exists($template_path)) {
			return '';
		}

		if (!empty($args)) {
			extract($args, EXTR_SKIP);
		}

		ob_start();
		include $template_path;
		return (string) ob_get_clean();
	}

	/**
	 * Render an email content template using output buffering (internal alias).
	 *
	 * @param string $template_filename Filename inside templates/email/ (e.g. 'template-alert.php').
	 * @param array  $args              Optional variables to pass to the template scope.
	 * @return string Rendered template content, or empty string if file does not exist.
	 */
	private function render_email_body_template($template_filename, array $args = array()) {
		return self::render_email_template($template_filename, $args);
	}

	/**
	 * Render the shared email layout template with the given content.
	 *
	 * Loads `templates/email/email_layout.php`, injects the required variables,
	 * and returns the full HTML string.  All shared chrome (DOCTYPE, CSS, header
	 * banner, footer) lives in the layout template; only the body content fragment
	 * is passed in here.
	 *
	 * @param string $header_title  Text for the coloured header banner.
	 * @param string $header_color  CSS colour for the header banner.
	 * @param string $body_content  HTML fragment for the email body section.  May contain `{{token}}` placeholders.
	 * @return string Full HTML email document (with any remaining `{{token}}` placeholders intact).
	 */
	private function render_layout($header_title, $header_color, $body_content) {
		$layout_path = AIPS_PLUGIN_DIR . self::EMAIL_LAYOUT_PATH;

		if (!file_exists($layout_path)) {
			// Graceful fallback: wrap the body content in a minimal shell.
			return '<!DOCTYPE html><html><body>' . $body_content . '</body></html>';
		}

		// Expose local variables to the template scope.
		$site_name = get_bloginfo('name');

		ob_start();
		include $layout_path;
		return ob_get_clean();
	}
}
