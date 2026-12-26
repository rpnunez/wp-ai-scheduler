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

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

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
	/** Model used when the setting is empty, matching AIPS_Embeddings_Service::get_active_model(). */
	public const DEFAULT_MODEL = 'text-embedding-3-small';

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
	 * Sanitize the Embeddings Model setting; an empty value means the default model.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_model($value): string {
		$model = trim(sanitize_text_field((string) $value));

		return $model !== '' ? $model : self::DEFAULT_MODEL;
	}

	/**
	 * Describe where embeddings for a model will run, for the settings screen.
	 *
	 * Mirrors AIPS_AI_Service::generate_embedding(): the embeddings provider is
	 * aips_embeddings_provider (or the text provider when empty), and when it is
	 * unavailable embeddings fall back to the text provider if that one is
	 * available and can embed.
	 *
	 * @param string $model Model ID.
	 * @return array{backend:string,level:string,message:string,providers:string[]}
	 */
	public function describe_routing(string $model): array {
		$text_provider = $this->use_adapter(AIPS_AI_Provider_Factory::create());
		$selected_id   = (string) $this->config->get_option('aips_embeddings_provider');
		$provider      = $selected_id !== '' ? $this->use_adapter(AIPS_AI_Provider_Factory::create($selected_id)) : $text_provider;

		if (!$provider->is_available()) {
			$text_can_take_over = $provider->get_id() !== $text_provider->get_id()
				&& $text_provider->is_available()
				&& $text_provider->supports_embeddings();

			if (!$text_can_take_over) {
				return $this->routing(
					'none',
					'error',
					'none' === $provider->get_id()
						? __('No AI provider is available, so embeddings will fail. Set up WordPress AI or AI Engine first.', 'ai-post-scheduler')
						/* translators: %s: provider ID */
						: sprintf(__('The embeddings provider (%s) is not available, and the text provider cannot generate embeddings in its place. Embeddings will fail.', 'ai-post-scheduler'), $provider->get_id())
				);
			}

			$provider = $text_provider;
		}

		$provider_id = $provider->get_id();
		$text_id     = $text_provider->get_id();

		if ('none' === $provider_id) {
			return $this->routing('none', 'error', __('No AI provider is available, so embeddings will fail. Set up WordPress AI or AI Engine first.', 'ai-post-scheduler'));
		}

		if ('wp_ai_client' === $provider_id) {
			$providers = $this->find_native_providers($model);

			if (!empty($providers)) {
				/* translators: 1: model ID 2: comma-separated connector IDs */
				return $this->routing('wp_ai', 'info', sprintf(__('Embeddings with %1$s run through WordPress AI (%2$s).', 'ai-post-scheduler'), $model, implode(', ', $providers)), $providers);
			}

			$meow = new AIPS_Meow_AI_Provider();
			if ($meow->is_available() && $meow->supports_embeddings()) {
				$message = 'wp_ai_client' === $text_id
					/* translators: %s: model ID */
					? sprintf(__('None of your WordPress AI connectors lists %s, so embeddings fall back to AI Engine (usually OpenAI) while text uses WordPress AI. Pick a model from the list to keep both on the same provider.', 'ai-post-scheduler'), $model)
					/* translators: %s: model ID */
					: sprintf(__('None of your WordPress AI connectors lists %s, so embeddings fall back to AI Engine. Pick a model from the list to run them on WordPress AI.', 'ai-post-scheduler'), $model);

				return $this->routing('ai_engine', 'warning', $message);
			}

			/* translators: %s: model ID */
			return $this->routing('none', 'error', sprintf(__('None of your WordPress AI connectors lists %s, and AI Engine is not available. Embeddings will fail until you pick a listed model.', 'ai-post-scheduler'), $model));
		}

		if (!$provider->supports_embeddings()) {
			/* translators: %s: provider ID */
			return $this->routing('none', 'error', sprintf(__('The %s provider cannot generate embeddings on this site. Embeddings will fail.', 'ai-post-scheduler'), $provider_id));
		}

		if ('meow' === $provider_id) {
			return 'wp_ai_client' === $text_id
				? $this->routing('ai_engine', 'warning', __('Embeddings run through AI Engine while text uses WordPress AI. If AI Engine uses OpenAI, its quota errors will affect embeddings only.', 'ai-post-scheduler'))
				: $this->routing('ai_engine', 'info', __('Embeddings run through AI Engine.', 'ai-post-scheduler'));
		}

		/* translators: %s: provider ID */
		return $this->routing($provider_id, 'info', sprintf(__('Embeddings run through the %s provider.', 'ai-post-scheduler'), $provider_id));
	}

	/**
	 * Use this catalog's WordPress AI adapter in place of a factory instance.
	 *
	 * @param AIPS_AI_Provider_Interface $provider Provider from the factory.
	 * @return AIPS_AI_Provider_Interface
	 */
	private function use_adapter(AIPS_AI_Provider_Interface $provider): AIPS_AI_Provider_Interface {
		return 'wp_ai_client' === $provider->get_id() ? $this->wp_ai : $provider;
	}

	/**
	 * Build a routing description.
	 *
	 * @param string   $backend   wp_ai, ai_engine, none, or another provider ID.
	 * @param string   $level     info, warning, or error.
	 * @param string   $message   Notice text.
	 * @param string[] $providers Connectors serving the model natively.
	 * @return array{backend:string,level:string,message:string,providers:string[]}
	 */
	private function routing(string $backend, string $level, string $message, array $providers = array()): array {
		return array(
			'backend'   => $backend,
			'level'     => $level,
			'message'   => $message,
			'providers' => $providers,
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
