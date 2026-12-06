<?php
if (!defined('ABSPATH')) {
	exit;
}

/**
 * Read-only Diagnostics Overview snapshot (status cards + support bundle).
 */
class AIPS_Diagnostics_Overview_Service {

	/**
	 * @var AIPS_History_Repository
	 */
	private $history_repository;

	/**
	 * @var AIPS_Resilience_Service
	 */
	private $resilience_service;

	/**
	 * @var AIPS_Background_Processes_Controller|null
	 */
	private $background_processes;

	/**
	 * @var AIPS_Logger
	 */
	private $logger;

	/**
	 * @param AIPS_History_Repository|null                   $history_repository    Optional history repository.
	 * @param AIPS_Resilience_Service|null                   $resilience_service    Optional resilience service.
	 * @param AIPS_Background_Processes_Controller|null      $background_processes Optional process controller.
	 * @param AIPS_Logger|null                               $logger                Optional logger.
	 */
	public function __construct($history_repository = null, $resilience_service = null, $background_processes = null, $logger = null) {
		$container = AIPS_Container::get_instance();

		$this->history_repository = $history_repository instanceof AIPS_History_Repository
			? $history_repository
			: ($container->has(AIPS_History_Repository::class) ? $container->make(AIPS_History_Repository::class) : new AIPS_History_Repository());

		$this->resilience_service = $resilience_service instanceof AIPS_Resilience_Service
			? $resilience_service
			: ($container->has(AIPS_Resilience_Service::class) ? $container->make(AIPS_Resilience_Service::class) : new AIPS_Resilience_Service());

		if ($background_processes instanceof AIPS_Background_Processes_Controller) {
			$this->background_processes = $background_processes;
		} elseif ($container->has(AIPS_Background_Processes_Controller::class)) {
			$this->background_processes = $container->make(AIPS_Background_Processes_Controller::class);
		} else {
			$this->background_processes = null;
		}

		$this->logger = $logger instanceof AIPS_Logger
			? $logger
			: ($container->has(AIPS_Logger::class) ? $container->make(AIPS_Logger::class) : new AIPS_Logger());
	}

	/**
	 * Assemble Overview cards, overall status, and recommended next action.
	 *
	 * @return array{overall: array{label:string, type:string}, cards: array<int, array<string, string>>, recommended: array{label:string, href:string}}
	 */
	public function get_snapshot() {
		$tab_url = function ($tab) {
			return add_query_arg(
				array(
					'page' => AIPS_Diagnostics_Controller::PAGE_SLUG,
					'tab'  => $tab,
				),
				admin_url('admin.php')
			);
		};

		$next_cron = wp_next_scheduled('aips_generate_scheduled_posts');
		$cron_ok   = (bool) $next_cron;
		$cron_card = array(
			'key'   => 'cron',
			'label' => __('Cron', 'ai-post-scheduler'),
			'value' => $cron_ok ? __('Active', 'ai-post-scheduler') : __('Inactive', 'ai-post-scheduler'),
			'type'  => $cron_ok ? 'success' : 'error',
			'href'  => $tab_url('health'),
		);

		$provider     = AIPS_AI_Provider_Factory::create();
		$ai_available = $provider->is_available();
		$ai_card      = array(
			'key'   => 'ai_provider',
			'label' => __('AI Provider', 'ai-post-scheduler'),
			'value' => $ai_available ? $provider->get_label() : __('Not available', 'ai-post-scheduler'),
			'type'  => $ai_available ? 'success' : 'error',
			'href'  => AIPS_Admin_Menu_Helper::get_page_url('settings'),
		);

		$cb_state = $this->resilience_service->get_circuit_breaker_status();
		$cb_raw   = isset($cb_state['state']) ? (string) $cb_state['state'] : 'closed';
		$cb_open  = ('open' === $cb_raw);
		$cb_label = array(
			'closed'    => __('Closed', 'ai-post-scheduler'),
			'open'      => __('Open', 'ai-post-scheduler'),
			'half_open' => __('Half-open', 'ai-post-scheduler'),
		);
		$circuit_card = array(
			'key'   => 'circuit',
			'label' => __('Circuit breaker', 'ai-post-scheduler'),
			'value' => isset($cb_label[$cb_raw]) ? $cb_label[$cb_raw] : $cb_raw,
			'type'  => $cb_open ? 'error' : (('half_open' === $cb_raw) ? 'warning' : 'success'),
			'href'  => $tab_url('health'),
		);

		$active_jobs = 0;
		if ($this->background_processes) {
			foreach ($this->background_processes->get_snapshots() as $snapshot) {
				if (!empty($snapshot['is_active'])) {
					$active_jobs++;
				}
			}
		}
		$jobs_card = array(
			'key'   => 'jobs',
			'label' => __('Background jobs', 'ai-post-scheduler'),
			'value' => $active_jobs > 0
				? sprintf(
					/* translators: %d: number of running jobs */
					_n('%d running', '%d running', $active_jobs, 'ai-post-scheduler'),
					$active_jobs
				)
				: __('Idle', 'ai-post-scheduler'),
			'type'  => $active_jobs > 0 ? 'info' : 'success',
			'href'  => $tab_url('background-processes'),
		);

		$last_failed = false;
		$last_value  = __('None yet', 'ai-post-scheduler');
		$history     = $this->history_repository->get_history(
			array(
				'per_page'    => 1,
				'page'        => 1,
				'record_kind' => 'generation',
				'fields'      => 'list',
			)
		);
		$items = isset($history['items']) && is_array($history['items']) ? $history['items'] : array();
		if (!empty($items[0])) {
			$row         = $items[0];
			$status      = isset($row->status) ? (string) $row->status : '';
			$last_failed = ('failed' === $status);
			$title       = !empty($row->generated_title) ? (string) $row->generated_title : $status;
			$last_value  = $status ? ($status . ': ' . $title) : $title;
		}
		$last_card = array(
			'key'   => 'last_generation',
			'label' => __('Last generation', 'ai-post-scheduler'),
			'value' => $last_value,
			'type'  => $last_failed ? 'warning' : 'neutral',
			'href'  => $tab_url('insights'),
		);

		$db_raw     = AIPS_Config::get_instance()->get_option('aips_db_version');
		$db_version = is_scalar($db_raw) ? trim((string) $db_raw) : '';
		$db_ok      = ('' !== $db_version && version_compare($db_version, AIPS_VERSION, '=='));
		$db_card    = array(
			'key'   => 'db_version',
			'label' => __('Database version', 'ai-post-scheduler'),
			'value' => '' !== $db_version ? $db_version : __('Unknown', 'ai-post-scheduler'),
			'type'  => $db_ok ? 'success' : 'warning',
			'href'  => $tab_url('health'),
		);

		$cards = array($cron_card, $ai_card, $circuit_card, $jobs_card, $last_card, $db_card);

		$overall_type  = 'success';
		$overall_label = __('Operational', 'ai-post-scheduler');
		if (!$cron_ok || !$ai_available || $cb_open) {
			$overall_type  = 'error';
			$overall_label = __('Needs attention', 'ai-post-scheduler');
		} elseif (!$db_ok || $last_failed) {
			$overall_type  = 'warning';
			$overall_label = __('Warning', 'ai-post-scheduler');
		}

		$settings_url = AIPS_Admin_Menu_Helper::get_page_url('settings');
		if (!$cron_ok) {
			$recommended = array(
				'label' => __('Resync cron on Repair', 'ai-post-scheduler'),
				'href'  => $tab_url('health'),
			);
		} elseif ($cb_open) {
			$recommended = array(
				'label' => __('Reset circuit breakers', 'ai-post-scheduler'),
				'href'  => $tab_url('health'),
			);
		} elseif (!$ai_available) {
			$recommended = array(
				'label' => __('Open Settings', 'ai-post-scheduler'),
				'href'  => $settings_url,
			);
		} elseif (!$db_ok) {
			$recommended = array(
				'label' => __('Repair database', 'ai-post-scheduler'),
				'href'  => $tab_url('health'),
			);
		} elseif ($active_jobs > 0) {
			$recommended = array(
				'label' => __('View background processes', 'ai-post-scheduler'),
				'href'  => $tab_url('background-processes'),
			);
		} else {
			$recommended = array(
				'label' => __('View insights', 'ai-post-scheduler'),
				'href'  => $tab_url('insights'),
			);
		}

		return array(
			'overall'     => array(
				'label' => $overall_label,
				'type'  => $overall_type,
			),
			'cards'       => $cards,
			'recommended' => $recommended,
		);
	}

	/**
	 * Markdown support bundle (system report + snapshot + log tail + recent AI errors).
	 *
	 * @return string
	 */
	public function get_support_bundle_markdown() {
		$provider = new AIPS_System_Info_Provider();
		$parts    = array($provider->get_markdown_report());

		$snapshot = $this->get_snapshot();
		$lines    = array(
			'',
			'## Overview snapshot',
			'',
			'- Overall: ' . $snapshot['overall']['label'] . ' (' . $snapshot['overall']['type'] . ')',
		);
		foreach ($snapshot['cards'] as $card) {
			$lines[] = '- ' . $card['label'] . ': ' . $card['value'];
		}
		$parts[] = implode("\n", $lines);

		$log_section = array('', '## Last log lines', '');
		$files       = $this->logger->get_log_files();
		$active_name = '';
		foreach ($files as $file) {
			if (!empty($file['is_active'])) {
				$active_name = isset($file['name']) ? (string) $file['name'] : '';
				break;
			}
		}
		if ('' === $active_name && !empty($files[0]['name'])) {
			$active_name = (string) $files[0]['name'];
		}
		if ('' === $active_name) {
			$log_section[] = '(no log files)';
		} else {
			$content = $this->logger->get_log_file_content($active_name, 80, 'all', '');
			if (is_array($content) && !empty($content['raw_content'])) {
				$log_section[] = '```';
				$log_section[] = (string) $content['raw_content'];
				$log_section[] = '```';
			} else {
				$log_section[] = '(no log files)';
			}
		}
		$parts[] = implode("\n", $log_section);

		$error_section = array('', '## Recent AI errors', '');
		$errors        = $this->history_repository->get_ai_errors(
			array(
				'per_page' => 5,
				'page'     => 1,
			)
		);
		$error_items   = isset($errors['items']) && is_array($errors['items']) ? $errors['items'] : array();
		if (empty($error_items)) {
			$error_section[] = '(see Diagnostics → AI Errors)';
		} else {
			foreach ($error_items as $item) {
				$msg = '';
				if (is_array($item)) {
					$msg = isset($item['message']) ? (string) $item['message'] : (isset($item['error_message']) ? (string) $item['error_message'] : wp_json_encode($item));
				} elseif (is_object($item)) {
					$msg = isset($item->message) ? (string) $item->message : (isset($item->error_message) ? (string) $item->error_message : '');
				}
				$error_section[] = '- ' . $msg;
			}
		}
		$parts[] = implode("\n", $error_section);

		return implode("\n", $parts);
	}
}
