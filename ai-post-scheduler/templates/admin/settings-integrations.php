<?php
/**
 * Admin Settings - Integrations Tab
 *
 * Manages webhook endpoints (generic HMAC-signed webhooks and ntfy.sh presets),
 * test delivery, and recent delivery logs.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$endpoints_repo  = AIPS_Webhooks_Repository::instance();
$deliveries_repo = AIPS_Webhook_Deliveries_Repository::instance();
$endpoints       = $endpoints_repo->get_all();
$deliveries      = $deliveries_repo->get_recent( 25 );
$summary_time    = AIPS_Config::get_instance()->get_option( 'aips_daily_summary_time' );
?>
<div class="aips-settings-section-card" id="aips-integrations-webhooks-card">
	<h3 class="aips-settings-card-title"><?php esc_html_e( 'Webhook &amp; Push Integrations', 'ai-post-scheduler' ); ?></h3>
	<p class="description">
		<?php esc_html_e( 'Send real-time alerts to generic HMAC-SHA256 signed webhooks or ntfy.sh topics. Failed deliveries are retried automatically via WP-Cron (1m, 5m, 30m).', 'ai-post-scheduler' ); ?>
	</p>

	<table class="form-table" role="presentation">
		<tr>
			<th scope="row">
				<label for="aips_daily_summary_time"><?php esc_html_e( 'Daily Summary Time', 'ai-post-scheduler' ); ?></label>
			</th>
			<td>
				<input type="time" id="aips_daily_summary_time" name="aips_daily_summary_time" value="<?php echo esc_attr( $summary_time ?: '08:00' ); ?>" class="regular-text" />
				<p class="description"><?php esc_html_e( 'Site time (HH:MM) to dispatch the daily operational summary.', 'ai-post-scheduler' ); ?></p>
			</td>
		</tr>
	</table>

	<div id="aips-webhook-endpoints-list" class="aips-webhook-endpoints-list">
		<?php if ( empty( $endpoints ) ) : ?>
			<p class="description"><?php esc_html_e( 'No webhook endpoints configured yet. Add one below.', 'ai-post-scheduler' ); ?></p>
		<?php else : ?>
			<?php foreach ( $endpoints as $ep ) : ?>
				<div class="aips-webhook-endpoint-row" data-endpoint-id="<?php echo esc_attr( $ep->id ); ?>" style="border:1px solid #dcdcde;padding:12px;margin-bottom:10px;background:#fff;">
					<p>
						<strong><?php echo esc_html( $ep->name ?: __( 'Unnamed Endpoint', 'ai-post-scheduler' ) ); ?></strong>
						(<code><?php echo esc_html( $ep->type ); ?></code>)
						— <code><?php echo esc_html( $ep->url ); ?></code>
						<?php if ( $ep->is_active ) : ?>
							<span class="aips-badge aips-badge-success"><?php esc_html_e( 'Active', 'ai-post-scheduler' ); ?></span>
						<?php else : ?>
							<span class="aips-badge"><?php esc_html_e( 'Inactive', 'ai-post-scheduler' ); ?></span>
						<?php endif; ?>
					</p>
					<p>
						<button type="button" class="button button-secondary aips-test-webhook-btn" data-endpoint-id="<?php echo esc_attr( $ep->id ); ?>">
							<?php esc_html_e( 'Send Test', 'ai-post-scheduler' ); ?>
						</button>
						<span class="aips-test-webhook-status" style="margin-left:8px;"></span>
					</p>
				</div>
			<?php endforeach; ?>
		<?php endif; ?>
	</div>

	<p>
		<button type="button" class="button button-primary" id="aips-add-webhook-btn">
			<?php esc_html_e( 'Add Webhook Endpoint', 'ai-post-scheduler' ); ?>
		</button>
		<button type="button" class="button button-secondary" id="aips-save-webhooks-btn">
			<?php esc_html_e( 'Save Webhooks', 'ai-post-scheduler' ); ?>
		</button>
	</p>
</div>

<div class="aips-settings-section-card" id="aips-integrations-deliveries-card" style="margin-top:20px;">
	<h3 class="aips-settings-card-title"><?php esc_html_e( 'Recent Webhook Deliveries', 'ai-post-scheduler' ); ?></h3>
	<table class="widefat striped" id="aips-webhook-deliveries-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'ID', 'ai-post-scheduler' ); ?></th>
				<th><?php esc_html_e( 'Endpoint', 'ai-post-scheduler' ); ?></th>
				<th><?php esc_html_e( 'Event', 'ai-post-scheduler' ); ?></th>
				<th><?php esc_html_e( 'Status', 'ai-post-scheduler' ); ?></th>
				<th><?php esc_html_e( 'Attempts', 'ai-post-scheduler' ); ?></th>
				<th><?php esc_html_e( 'HTTP Code', 'ai-post-scheduler' ); ?></th>
				<th><?php esc_html_e( 'Error', 'ai-post-scheduler' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $deliveries ) ) : ?>
				<tr>
					<td colspan="7"><?php esc_html_e( 'No webhook deliveries recorded yet.', 'ai-post-scheduler' ); ?></td>
				</tr>
			<?php else : ?>
				<?php foreach ( $deliveries as $delivery ) : ?>
					<tr>
						<td><?php echo esc_html( $delivery->id ); ?></td>
						<td><?php echo esc_html( $delivery->endpoint_name ?: '#' . $delivery->endpoint_id ); ?></td>
						<td><code><?php echo esc_html( $delivery->event ); ?></code></td>
						<td><?php echo esc_html( $delivery->status ); ?></td>
						<td><?php echo esc_html( $delivery->attempts ); ?></td>
						<td><?php echo esc_html( $delivery->response_code ); ?></td>
						<td><?php echo esc_html( $delivery->last_error ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>
</div>
