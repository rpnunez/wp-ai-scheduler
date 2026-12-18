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
?>
<?php // Inputs carry no "name" so the surrounding settings form never submits them. ?>
<div class="aips-settings-section-card" id="aips-integrations-webhooks-card">
	<h3 class="aips-settings-card-title"><?php esc_html_e( 'Webhook &amp; Push Integrations', 'ai-post-scheduler' ); ?></h3>
	<p class="description">
		<?php esc_html_e( 'Send real-time alerts to generic HMAC-SHA256 signed webhooks or ntfy.sh topics. Failed deliveries are retried automatically via WP-Cron (1m, 5m, 30m).', 'ai-post-scheduler' ); ?>
	</p>

	<div id="aips-webhook-endpoints-list" class="aips-webhook-endpoints-list"></div>
	<p class="description" id="aips-webhook-empty" hidden><?php esc_html_e( 'No webhook endpoints configured yet.', 'ai-post-scheduler' ); ?></p>

	<p>
		<button type="button" class="aips-btn aips-btn-secondary" id="aips-add-webhook-btn"><?php esc_html_e( 'Add Webhook Endpoint', 'ai-post-scheduler' ); ?></button>
		<button type="button" class="aips-btn aips-btn-primary" id="aips-save-webhooks-btn"><?php esc_html_e( 'Save Webhooks', 'ai-post-scheduler' ); ?></button>
	</p>
</div>

<div class="aips-settings-section-card" id="aips-integrations-deliveries-card">
	<h3 class="aips-settings-card-title"><?php esc_html_e( 'Recent Webhook Deliveries', 'ai-post-scheduler' ); ?></h3>
	<table class="aips-table" id="aips-webhook-deliveries-table">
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
		<tbody></tbody>
	</table>
</div>

<script type="text/html" id="aips-tmpl-webhook-endpoint">
	<fieldset class="aips-webhook-endpoint-row">
		<p>
			<label><?php esc_html_e( 'Name', 'ai-post-scheduler' ); ?> <input type="text" data-field="name" class="regular-text" /></label>
			<label><?php esc_html_e( 'Type', 'ai-post-scheduler' ); ?>
				<select data-field="type">
					<option value="generic"><?php esc_html_e( 'Signed webhook', 'ai-post-scheduler' ); ?></option>
					<option value="ntfy">ntfy</option>
				</select>
			</label>
			<label><input type="checkbox" data-field="is_active" checked /> <?php esc_html_e( 'Active', 'ai-post-scheduler' ); ?></label>
		</p>
		<p><label><?php esc_html_e( 'URL (leave blank for a random ntfy topic)', 'ai-post-scheduler' ); ?> <input type="url" data-field="url" class="large-text" /></label></p>
		<p><label><?php esc_html_e( 'Signing secret (blank keeps or generates one)', 'ai-post-scheduler' ); ?> <input type="text" data-field="secret" class="regular-text" autocomplete="off" /></label></p>
		<p><label><?php esc_html_e( 'ntfy access token', 'ai-post-scheduler' ); ?> <input type="password" data-field="access_token" class="regular-text" autocomplete="new-password" /></label></p>
		<p><label><?php esc_html_e( 'Events (comma-separated, blank for all)', 'ai-post-scheduler' ); ?> <input type="text" data-field="events" class="large-text" placeholder="generation_failed, daily_summary" /></label></p>
		<p>
			<button type="button" class="aips-btn aips-btn-secondary aips-test-webhook-btn"><?php esc_html_e( 'Send Test', 'ai-post-scheduler' ); ?></button>
			<button type="button" class="aips-btn aips-btn-danger aips-remove-webhook-btn"><?php esc_html_e( 'Remove', 'ai-post-scheduler' ); ?></button>
		</p>
	</fieldset>
</script>

<script type="text/html" id="aips-tmpl-webhook-delivery">
	<tr>
		<td>{{id}}</td>
		<td>{{endpoint}}</td>
		<td><code>{{event}}</code></td>
		<td>{{status}}</td>
		<td>{{attempts}}</td>
		<td>{{response_code}}</td>
		<td>{{last_error}}</td>
	</tr>
</script>

<script type="text/html" id="aips-tmpl-webhook-no-deliveries">
	<tr><td colspan="7"><?php esc_html_e( 'No webhook deliveries recorded yet.', 'ai-post-scheduler' ); ?></td></tr>
</script>
