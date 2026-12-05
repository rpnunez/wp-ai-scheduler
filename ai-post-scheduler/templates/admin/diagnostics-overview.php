<?php
if (!defined('ABSPATH')) {
	exit;
}

/** @var array $snapshot */
/** @var string $support_bundle */

$snapshot        = isset($snapshot) && is_array($snapshot) ? $snapshot : array();
$overall         = isset($snapshot['overall']) && is_array($snapshot['overall']) ? $snapshot['overall'] : array('label' => '', 'type' => 'neutral');
$cards           = isset($snapshot['cards']) && is_array($snapshot['cards']) ? $snapshot['cards'] : array();
$recommended     = isset($snapshot['recommended']) && is_array($snapshot['recommended']) ? $snapshot['recommended'] : array('label' => '', 'href' => '');
$support_bundle  = isset($support_bundle) ? (string) $support_bundle : '';
$overall_type    = isset($overall['type']) ? (string) $overall['type'] : 'neutral';
?>
<div class="aips-status-page aips-diagnostics-overview">
	<div class="aips-system-health-panel">
		<div class="aips-system-health-header aips-flex-header">
			<div>
				<h2><span class="dashicons dashicons-dashboard"></span> <?php esc_html_e('Overview', 'ai-post-scheduler'); ?></h2>
				<p><?php esc_html_e('Live plugin health. Repair tools live under Repair; specs live under System Info.', 'ai-post-scheduler'); ?></p>
			</div>
			<div class="aips-system-info-actions">
				<textarea id="aips-support-bundle-raw" class="aips-clipboard-hidden" readonly><?php echo esc_textarea($support_bundle); ?></textarea>
				<button type="button" class="aips-btn aips-btn-secondary aips-copy-support-bundle">
					<span class="dashicons dashicons-clipboard"></span>
					<?php esc_html_e('Copy Support Bundle', 'ai-post-scheduler'); ?>
				</button>
			</div>
		</div>
	</div>

	<div class="aips-content-panel">
		<div class="aips-panel-body">
			<p>
				<?php
				echo AIPS_Admin_UI_Primitives::render_status_badge(
					array(
						'label' => isset($overall['label']) ? $overall['label'] : '',
						'type'  => $overall_type,
					)
				);
				?>
			</p>
			<?php if (!empty($recommended['href']) && !empty($recommended['label'])) : ?>
				<p>
					<a class="aips-btn aips-btn-primary" href="<?php echo esc_url($recommended['href']); ?>">
						<?php echo esc_html($recommended['label']); ?>
					</a>
				</p>
			<?php endif; ?>
		</div>
	</div>

	<div class="aips-status-grid">
		<?php foreach ($cards as $card) : ?>
			<?php
			$card_type  = isset($card['type']) ? (string) $card['type'] : 'neutral';
			$card_href  = isset($card['href']) ? (string) $card['href'] : '';
			$card_label = isset($card['label']) ? (string) $card['label'] : '';
			$card_value = isset($card['value']) ? (string) $card['value'] : '';
			?>
			<div class="aips-content-panel aips-status-card">
				<div class="aips-panel-header">
					<h2><?php echo esc_html($card_label); ?></h2>
				</div>
				<div class="aips-panel-body">
					<p>
						<?php
						echo AIPS_Admin_UI_Primitives::render_status_badge(
							array(
								'label' => $card_value,
								'type'  => $card_type,
							)
						);
						?>
					</p>
					<?php if ('' !== $card_href) : ?>
						<p><a href="<?php echo esc_url($card_href); ?>"><?php esc_html_e('Open', 'ai-post-scheduler'); ?></a></p>
					<?php endif; ?>
				</div>
			</div>
		<?php endforeach; ?>
	</div>
</div>
