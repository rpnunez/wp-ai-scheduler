<?php
/**
 * Embeddings model catalog.
 *
 * Lists the embedding models an admin can pick (models advertised by the
 * configured WordPress AI connectors, plus well-known presets), describes where
 * embeddings will actually run for a given model, and checks vector sizes.
 *
 * @package AI_Post_Scheduler
 * @since 4.1.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Embeddings_Model_Catalog
 */
class AIPS_Embeddings_Model_Catalog {

	/** Transient prefix for discovered models; suffixed with a hash of the connector set. */
	const CACHE_PREFIX = 'aips_emb_models_';

	/** How long a discovered model list is reused. Discovery can hit the connector's model catalog. */
	const CACHE_TTL = HOUR_IN_SECONDS;

	/** Fully-qualified AI Client classes used for discovery (guarded: absent before WordPress 7.2). */
	private const CLIENT_CLASS       = 'WordPress\\AiClient\\AiClient';
	private const REQUIREMENTS_CLASS = 'WordPress\\AiClient\\Providers\\Models\\DTO\\ModelRequirements';
	private const CAPABILITY_CLASS   = 'WordPress\\AiClient\\Providers\\Models\\Enums\\CapabilityEnum';

	/**
	 * @var AIPS_WP_AI_Client_Provider
	 */
	private $wp_ai;

	/**
	 * @var AIPS_Config
	 */
	private $config;

	/**
	 * @param AIPS_WP_AI_Client_Provider|null $wp_ai  WordPress AI Client adapter.
	 * @param AIPS_Config|null                $config Config instance.
	 */
	public function __construct(?AIPS_WP_AI_Client_Provider $wp_ai = null, ?AIPS_Config $config = null) {
		$this->wp_ai  = $wp_ai ?: new AIPS_WP_AI_Client_Provider();
		$this->config = $config ?: AIPS_Config::get_instance();
	}

	/**
	 * Well-known embedding models and the vector sizes they accept.
	 *
	 * Used to label models, suggest sizes, and validate the Vector Dimensions
	 * setting. Discovered models not in this list are still selectable.
	 *
	 * @return array<string,array{label:string,vendor:string,default_dimensions:int,min_dimensions:int,max_dimensions:int,recommended:int[]}>
	 */
	public static function get_presets(): array {
		$presets = array(
			'gemini-embedding-2'     => array(
				'label'              => 'Gemini Embedding 2',
				'vendor'             => 'Google',
				'default_dimensions' => 3072,
				'min_dimensions'     => 128,
				'max_dimensions'     => 3072,
				'recommended'        => array(768, 1536, 3072),
			),
			'gemini-embedding-001'   => array(
				'label'              => 'Gemini Embedding 001',
				'vendor'             => 'Google',
				'default_dimensions' => 3072,
				'min_dimensions'     => 128,
				'max_dimensions'     => 3072,
				'recommended'        => array(768, 1536, 3072),
			),
			'text-embedding-3-small' => array(
				'label'              => 'OpenAI text-embedding-3-small',
				'vendor'             => 'OpenAI',
				'default_dimensions' => 1536,
				'min_dimensions'     => 1,
				'max_dimensions'     => 1536,
				'recommended'        => array(512, 1536),
			),
			'text-embedding-3-large' => array(
				'label'              => 'OpenAI text-embedding-3-large',
				'vendor'             => 'OpenAI',
				'default_dimensions' => 3072,
				'min_dimensions'     => 1,
				'max_dimensions'     => 3072,
				'recommended'        => array(256, 1024, 3072),
			),
		);

		/**
		 * Filters the known embedding model presets.
		 *
		 * @param array $presets Presets keyed by model ID.
		 */
		return (array) apply_filters('aips_embeddings_model_presets', $presets);
	}

	/**
	 * Embedding models advertised by the configured WordPress AI connectors.
	 *
	 * @param bool $refresh Skip the cache.
	 * @return array<int,array{id:string,label:string,provider:string,provider_label:string}>
	 */
	public function get_discovered_models(bool $refresh = false): array {
		$connectors = $this->get_embedding_connectors();
		if (empty($connectors)) {
			return array();
		}

		$cache_key = self::CACHE_PREFIX . md5(implode(',', array_keys($connectors)));
		if (!$refresh) {
			$cached = get_transient($cache_key);
			if (is_array($cached)) {
				return $cached;
			}
		}

		$models = array();
		foreach ($this->query_registry(array_keys($connectors)) as $provider_id => $provider_models) {
			if (!isset($connectors[$provider_id])) {
				continue;
			}

			$provider_label = isset($connectors[$provider_id]['name']) ? (string) $connectors[$provider_id]['name'] : (string) $provider_id;

			foreach ((array) $provider_models as $model) {
				$id = isset($model['id']) ? trim((string) $model['id']) : '';
				if ($id === '') {
					continue;
				}

				$models[] = array(
					'id'             => $id,
					'label'          => !empty($model['name']) ? (string) $model['name'] : $id,
					'provider'       => (string) $provider_id,
					'provider_label' => $provider_label,
				);
			}
		}

		set_transient($cache_key, $models, self::CACHE_TTL);

		return $models;
	}

	/**
	 * Every model to offer in the settings field: discovered first, then presets not already listed.
	 *
	 * @return array<int,array{id:string,label:string,source:string}>
	 */
	public function get_choices(): array {
		$choices = array();
		$seen    = array();

		foreach ($this->get_discovered_models() as $model) {
			if (isset($seen[$model['id']])) {
				continue;
			}
			$seen[$model['id']] = true;

			$choices[] = array(
				'id'     => $model['id'],
				/* translators: 1: model name, 2: connector name (e.g. Google) */
				'label'  => sprintf(__('%1$s (%2$s via WordPress AI)', 'ai-post-scheduler'), $model['label'], $model['provider_label']),
				'source' => 'wp_ai',
			);
		}

		foreach (self::get_presets() as $id => $preset) {
			if (isset($seen[$id])) {
				continue;
			}

			$choices[] = array(
				'id'     => (string) $id,
				/* translators: %s: model name */
				'label'  => sprintf(__('%s (preset)', 'ai-post-scheduler'), $preset['label']),
				'source' => 'preset',
			);
		}

		return $choices;
	}

	/**
	 * Connectors that advertise a model for embeddings.
	 *
	 * @param string $model Model ID.
	 * @return string[] Connector IDs.
	 */
	public function find_native_providers(string $model): array {
		$providers = array();

		foreach ($this->get_discovered_models() as $entry) {
			if ($entry['id'] === $model) {
				$providers[] = $entry['provider'];
			}
		}

		return array_values(array_unique($providers));
	}

	/**
	 * Check a vector size against a known model's limits.
	 *
	 * @param string $model      Model ID.
	 * @param int    $dimensions Configured vector size.
	 * @return string Empty when valid or the model is unknown; otherwise a warning.
	 */
	public static function validate_dimensions(string $model, int $dimensions): string {
		$presets = self::get_presets();
		if (!isset($presets[$model]) || $dimensions <= 0) {
			return '';
		}

		$preset = $presets[$model];
		if ($dimensions < (int) $preset['min_dimensions'] || $dimensions > (int) $preset['max_dimensions']) {
			return sprintf(
				/* translators: 1: model ID 2: minimum size 3: maximum size 4: configured size */
				__('%1$s produces vectors of %2$d to %3$d dimensions, but Vector Dimensions is set to %4$d.', 'ai-post-scheduler'),
				$model,
				(int) $preset['min_dimensions'],
				(int) $preset['max_dimensions'],
				$dimensions
			);
		}

		return '';
	}

	/**
	 * Describe where embeddings for a model will run, for the settings screen.
	 *
	 * @param string $model Model ID.
	 * @return array{backend:string,level:string,message:string,providers:string[]}
	 */
	public function describe_routing(string $model): array {
		$provider_id = (string) $this->config->get_option('aips_embeddings_provider');
		$text_id     = (string) $this->config->get_option('aips_ai_provider');

		if ($provider_id === '') {
			$provider_id = $text_id !== '' ? $text_id : AIPS_AI_Provider_Factory::create()->get_id();
		}

		$meow           = new AIPS_Meow_AI_Provider();
		$meow_can_embed = $meow->is_available() && $meow->supports_embeddings();

		if ($provider_id === 'wp_ai_client') {
			$providers = $this->find_native_providers($model);

			if (!empty($providers)) {
				return array(
					'backend'   => 'wp_ai',
					'level'     => 'info',
					/* translators: 1: model ID 2: comma-separated connector IDs */
					'message'   => sprintf(__('Embeddings with %1$s run through WordPress AI (%2$s).', 'ai-post-scheduler'), $model, implode(', ', $providers)),
					'providers' => $providers,
				);
			}

			if ($meow_can_embed) {
				return array(
					'backend'   => 'ai_engine',
					'level'     => 'warning',
					/* translators: %s: model ID */
					'message'   => sprintf(__('None of your WordPress AI connectors lists %s, so embeddings fall back to AI Engine (usually OpenAI) while text uses WordPress AI. Pick a model from the list to keep both on the same provider.', 'ai-post-scheduler'), $model),
					'providers' => array(),
				);
			}

			return array(
				'backend'   => 'none',
				'level'     => 'error',
				/* translators: %s: model ID */
				'message'   => sprintf(__('None of your WordPress AI connectors lists %s, and AI Engine is not available. Embeddings will fail until you pick a listed model.', 'ai-post-scheduler'), $model),
				'providers' => array(),
			);
		}

		if ($provider_id === 'meow') {
			$level   = $text_id === 'wp_ai_client' ? 'warning' : 'info';
			$message = $text_id === 'wp_ai_client'
				? __('Embeddings run through AI Engine while text uses WordPress AI. If AI Engine uses OpenAI, its quota errors will affect embeddings only.', 'ai-post-scheduler')
				: __('Embeddings run through AI Engine.', 'ai-post-scheduler');

			return array(
				'backend'   => 'ai_engine',
				'level'     => $meow_can_embed ? $level : 'error',
				'message'   => $meow_can_embed ? $message : __('Embeddings are set to AI Engine, but AI Engine cannot generate embeddings on this site.', 'ai-post-scheduler'),
				'providers' => array(),
			);
		}

		return array(
			'backend'   => $provider_id,
			'level'     => 'info',
			/* translators: %s: provider ID */
			'message'   => sprintf(__('Embeddings run through the %s provider.', 'ai-post-scheduler'), $provider_id),
			'providers' => array(),
		);
	}

	/**
	 * Connectors embeddings may use, keyed by ID.
	 *
	 * @return array<string,array>
	 */
	private function get_embedding_connectors(): array {
		$ids = $this->wp_ai->get_embedding_connector_ids();
		if (empty($ids)) {
			return array();
		}

		$all        = $this->wp_ai->get_active_ai_connectors();
		$connectors = array();
		foreach ($ids as $id) {
			$connectors[$id] = isset($all[$id]) && is_array($all[$id]) ? $all[$id] : array();
		}

		return $connectors;
	}

	/**
	 * Ask the AI Client registry which models each connector offers for embeddings.
	 *
	 * @param string[] $provider_ids Connector IDs.
	 * @return array<string,array<int,array{id:string,name:string}>>
	 */
	private function query_registry(array $provider_ids): array {
		/**
		 * Short-circuits embedding model discovery.
		 *
		 * Return an array keyed by connector ID, each a list of array('id' => ..., 'name' => ...).
		 *
		 * @param array|null $models       Null to query the WordPress AI Client registry.
		 * @param string[]   $provider_ids Connector IDs being queried.
		 */
		$override = apply_filters('aips_embeddings_model_registry', null, $provider_ids);
		if (is_array($override)) {
			return $override;
		}

		$client       = self::CLIENT_CLASS;
		$requirements = self::REQUIREMENTS_CLASS;
		$capability   = self::CAPABILITY_CLASS;

		if (!class_exists($client) || !class_exists($requirements) || !class_exists($capability)) {
			return array();
		}

		$results = array();

		try {
			$registry = $client::defaultRegistry();
			$needs    = new $requirements(array($capability::embeddingGeneration()), array());
		} catch (Throwable $e) {
			return array();
		}

		foreach ($provider_ids as $provider_id) {
			try {
				foreach ($registry->findProviderModelsMetadataForSupport($provider_id, $needs) as $metadata) {
					$results[$provider_id][] = array(
						'id'   => (string) $metadata->getId(),
						'name' => (string) $metadata->getName(),
					);
				}
			} catch (Throwable $e) {
				// One connector's catalog failing must not hide the others.
				continue;
			}
		}

		return $results;
	}
}
