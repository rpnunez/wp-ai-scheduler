<?php
/**
 * Background Process Assets
 *
 * Enqueues the shared background-process script and styles (live status via
 * Heartbeat, pulsing indicators, control buttons) wherever they are needed:
 * the admin toolbar, the Internal Links page and the Diagnostics tab.
 *
 * @package AI_Post_Scheduler
 * @since 3.7.11
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Background_Process_Assets {

	/**
	 * Enqueue the script and styles once per request.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		if (!current_user_can('manage_options')) {
			return;
		}

		wp_register_style(
			'aips-design-tokens',
			AIPS_PLUGIN_URL . 'assets/css/design-tokens.css',
			array(),
			AIPS_Admin_Bar::asset_version('assets/css/design-tokens.css')
		);

		wp_enqueue_style(
			'aips-background-processes',
			AIPS_PLUGIN_URL . 'assets/css/background-processes.css',
			array('aips-design-tokens'),
			AIPS_Admin_Bar::asset_version('assets/css/background-processes.css')
		);

		if (wp_script_is('aips-background-processes', 'enqueued')) {
			return;
		}

		wp_enqueue_script(
			'aips-background-processes',
			AIPS_PLUGIN_URL . 'assets/js/background-processes.js',
			array('jquery', 'heartbeat'),
			AIPS_Admin_Bar::asset_version('assets/js/background-processes.js'),
			true
		);

		$controller = AIPS_Container::get_instance()->make(AIPS_Background_Processes_Controller::class);

		wp_localize_script('aips-background-processes', 'aipsBgL10n', array(
			'ajaxUrl'        => admin_url('admin-ajax.php'),
			'nonce'          => wp_create_nonce(AIPS_Background_Processes_Controller::NONCE_ACTION),
			'initial'        => $controller->get_summary(),
			'serverTime'     => time(),
			'statusLabels'   => AIPS_Background_Processes_Controller::get_status_labels(),
			'lastRun'        => __('last run: %s', 'ai-post-scheduler'),
			'resumesIn'      => __('Resumes in %s', 'ai-post-scheduler'),
			'lessThanMinute' => __('under a minute', 'ai-post-scheduler'),
			'minutes'        => __('min', 'ai-post-scheduler'),
			'hours'          => __('h', 'ai-post-scheduler'),
			'days'           => __('d', 'ai-post-scheduler'),
			'noneRunning'    => __('No background processes running', 'ai-post-scheduler'),
			'playing'        => __('Playing', 'ai-post-scheduler'),
			'pause'          => __('Pause', 'ai-post-scheduler'),
			'resume'         => __('Resume', 'ai-post-scheduler'),
			'stop'           => __('Stop', 'ai-post-scheduler'),
			'cancel'         => __('Cancel', 'ai-post-scheduler'),
			'start'          => __('Start', 'ai-post-scheduler'),
			'startHeading'   => __('Start background process', 'ai-post-scheduler'),
			'budgetLabel'    => __('AI call budget (optional)', 'ai-post-scheduler'),
			'budgetHelp'     => __('Pause this run after it has made this many AI calls. 0 means no limit.', 'ai-post-scheduler'),
			'startFallback'  => __('Start this process? It runs in the background and can be paused or stopped at any time.', 'ai-post-scheduler'),
			'stopHeading'    => __('Stop process', 'ai-post-scheduler'),
			'confirmStop'    => __('Stop this process? Work already done is kept, but it will not continue unless you start it again.', 'ai-post-scheduler'),
			'confirmStopAgain' => __('Click Stop again within 5 seconds to stop this process.', 'ai-post-scheduler'),
			'startElsewhere'   => __('Open Diagnostics > Background Processes to start this process.', 'ai-post-scheduler'),
			'requestFailed'  => __('Request failed. Please try again.', 'ai-post-scheduler'),
		));
	}

	/**
	 * Enqueue the Jobs panel script (Diagnostics → Background Processes only).
	 *
	 * Depends on the shared background-process script for the Heartbeat payload
	 * and on the plugin's Templates / Utilities modules for rendering and dialogs.
	 *
	 * @return void
	 */
	public static function enqueue_jobs(): void {
		if (!current_user_can('manage_options')) {
			return;
		}

		self::enqueue();

		if (wp_script_is('aips-background-jobs', 'enqueued')) {
			return;
		}

		wp_enqueue_script(
			'aips-background-jobs',
			AIPS_PLUGIN_URL . 'assets/js/background-jobs.js',
			array('jquery', 'heartbeat', 'aips-background-processes', 'aips-templates-script', 'aips-utilities-script'),
			AIPS_Admin_Bar::asset_version('assets/js/background-jobs.js'),
			true
		);

		$jobs = AIPS_Container::get_instance()->make(AIPS_Background_Jobs_Controller::class);

		wp_localize_script('aips-background-jobs', 'aipsJobsL10n', array(
			'ajaxUrl'        => admin_url('admin-ajax.php'),
			'nonce'          => wp_create_nonce(AIPS_Background_Jobs_Controller::NONCE_ACTION),
			'processes'      => $jobs->get_process_directory(),
			'statusFilters'  => AIPS_Background_Jobs_Controller::get_status_filter_labels(),
			/* translators: %s: what started the job, e.g. "Author: Jane Doe · Manual". */
			'initiatedBy'    => __('Initiated by: %s', 'ai-post-scheduler'),
			/* translators: %s: background process name, e.g. "Bulk Post Generation". */
			'showingProcess' => __('Showing jobs for %s', 'ai-post-scheduler'),
			/* translators: %s: number of items that failed. */
			'failedCount'    => __('%s failed', 'ai-post-scheduler'),
			/* translators: %s: date and time. */
			'created'        => __('Created %s', 'ai-post-scheduler'),
			/* translators: %s: date and time. */
			'started'        => __('Started %s', 'ai-post-scheduler'),
			/* translators: %s: date and time. */
			'finished'       => __('Finished %s', 'ai-post-scheduler'),
			/* translators: %s: date and time. */
			'nextRun'        => __('Next run %s', 'ai-post-scheduler'),
			/* translators: 1: first row number, 2: last row number, 3: total number of jobs. */
			'range'          => __('%1$s–%2$s of %3$s', 'ai-post-scheduler'),
			'noJobs'         => __('No jobs yet. Jobs appear here when a background process or bulk run starts.', 'ai-post-scheduler'),
			'noMatches'      => __('No jobs match these filters.', 'ai-post-scheduler'),
			'noProcessJobs'  => __('This process has no jobs to list.', 'ai-post-scheduler'),
			'loadFailed'     => __('Could not load jobs. Please try again.', 'ai-post-scheduler'),
			'requestFailed'  => __('Request failed. Please try again.', 'ai-post-scheduler'),
			'stop'           => __('Stop', 'ai-post-scheduler'),
			'cancel'         => __('Cancel', 'ai-post-scheduler'),
			'stopHeading'    => __('Stop job', 'ai-post-scheduler'),
			'confirmStop'    => __('Stop this job? Work already done is kept, but the job cannot be resumed.', 'ai-post-scheduler'),
			'cancelHeading'  => __('Cancel job', 'ai-post-scheduler'),
			'confirmCancel'  => __('Cancel this job? Work already done is kept, but the job cannot be resumed.', 'ai-post-scheduler'),
			'keepJob'        => __('Keep job', 'ai-post-scheduler'),
			'sessionExpired' => __('Your session has expired. Reload the page and try again.', 'ai-post-scheduler'),
			'statusLabels'   => AIPS_Background_Jobs_Controller::get_status_labels(),
		));
	}
}
