<?php
/**
 * Settings markup for the embeddings model and vector dimensions fields.
 *
 * @package AI_Post_Scheduler
 * @since 4.1.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Embeddings_Model_Field
 *
 * Renders the model input with a list of available models (from the WordPress
 * AI connectors and presets), a note on where embeddings will run, and size
 * guidance for the dimensions field. All values are escaped here.
 */
class AIPS_Embeddings_Model_Field {

	/**
	 * Model input with a suggestion list, routing note, and re-index reminder.
	 *
	 * A text input with a datalist keeps free-text model IDs working (for AI
	 * Engine environments or models a connector does not advertise).
	 *
	 * @param string                        $model   Current model ID.
	 * @param AIPS_Embeddings_Model_Catalog $catalog Model catalog.
	 * @return string HTML.
	 */
	public static function render_model_field(string $model, AIPS_Embeddings_Model_Catalog $catalog): string {
		try {
			$choices = $catalog->get_choices();
			$routing = $model !== '' ? $catalog->describe_routing($model) : null;
		} catch (Throwable $e) {
			$choices = array();
			$routing = null;
		}

		$discovered = count(array_filter($choices, static function ($choice) {
			return 'wp_ai' === $choice['source'];
		}));

		ob_start();
		?>
		<input type="text" name="aips_embeddings_model" id="aips_embeddings_model" value="<?php echo esc_attr($model); ?>" class="regular-text" list="aips_embeddings_model_options" autocomplete="off" data-original-model="<?php echo esc_attr($model); ?>">
		<datalist id="aips_embeddings_model_options">
			<?php foreach ($choices as $choice) : ?>
				<option value="<?php echo esc_attr($choice['id']); ?>" label="<?php echo esc_attr($choice['label']); ?>"><?php echo esc_html($choice['label']); ?></option>
			<?php endforeach; ?>
		</datalist>
		<p class="description">
			<?php
			if ($discovered > 0) {
				echo esc_html(sprintf(
					/* translators: %d: number of models found */
					_n('%d embedding model found on your WordPress AI connectors. Click the field to pick one, or type any model ID.', '%d embedding models found on your WordPress AI connectors. Click the field to pick one, or type any model ID.', $discovered, 'ai-post-scheduler'),
					$discovered
				));
			} else {
				esc_html_e('No WordPress AI connector lists embedding models, so only presets are suggested. You can type any model ID.', 'ai-post-scheduler');
			}
			?>
		</p>
		<?php if (is_array($routing) && $routing['message'] !== '') : ?>
			<?php $notice_class = 'info' === $routing['level'] ? 'notice-info' : ('error' === $routing['level'] ? 'notice-error' : 'notice-warning'); ?>
			<div class="notice inline <?php echo esc_attr($notice_class); ?> aips-embeddings-routing-notice" data-backend="<?php echo esc_attr($routing['backend']); ?>">
				<p><?php echo esc_html($routing['message']); ?></p>
			</div>
		<?php endif; ?>
		<p class="description aips-embeddings-model-reindex-note">
			<?php esc_html_e('Vectors from different models cannot be compared. After changing the model, re-index from Content Intelligence.', 'ai-post-scheduler'); ?>
		</p>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Dimensions input with the selected model's supported sizes.
	 *
	 * @param int    $dimensions Current vector size.
	 * @param string $model      Current model ID.
	 * @return string HTML.
	 */
	public static function render_dimensions_field(int $dimensions, string $model): string {
		$presets = AIPS_Embeddings_Model_Catalog::get_presets();
		$warning = AIPS_Embeddings_Model_Catalog::validate_dimensions($model, $dimensions);

		ob_start();
		?>
		<input type="number" name="aips_embeddings_dimensions" id="aips_embeddings_dimensions" value="<?php echo esc_attr((string) $dimensions); ?>" min="1" step="1" class="small-text">
		<?php if (isset($presets[$model])) : ?>
			<p class="description">
				<?php
				echo esc_html(sprintf(
					/* translators: 1: model ID 2: minimum size 3: maximum size 4: comma-separated recommended sizes */
					__('%1$s supports %2$d to %3$d dimensions. Recommended: %4$s.', 'ai-post-scheduler'),
					$model,
					(int) $presets[$model]['min_dimensions'],
					(int) $presets[$model]['max_dimensions'],
					implode(', ', array_map('intval', (array) $presets[$model]['recommended']))
				));
				?>
			</p>
		<?php endif; ?>
		<?php if ($warning !== '') : ?>
			<div class="notice inline notice-warning aips-embeddings-dimensions-notice"><p><?php echo esc_html($warning); ?></p></div>
		<?php endif; ?>
		<?php
		return (string) ob_get_clean();
	}
}
