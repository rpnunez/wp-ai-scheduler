<?php
/**
 * Monetization > Analytics view, plus the reusable statistics modal.
 *
 * Included at the end of templates/admin/affiliate-links.php. The view is a
 * .aips-monetization-view panel that loads its data the first time it is
 * shown (assets/js/admin-monetization-analytics.js). The statistics modal
 * sits outside the panel so ad-set and offer Stats buttons work from any
 * Monetization view.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$aips_mon_kpis = array(
	'impressions' => array(
		'label' => __( 'Ad impressions', 'ai-post-scheduler' ),
		'icon'  => 'dashicons-visibility',
		'help'  => __( 'Ad slots at least half visible', 'ai-post-scheduler' ),
	),
	'clicks'      => array(
		'label' => __( 'Clicks', 'ai-post-scheduler' ),
		'icon'  => 'dashicons-external',
		'help'  => '',
	),
	'ctr'         => array(
		'label' => __( 'Ad CTR', 'ai-post-scheduler' ),
		'icon'  => 'dashicons-chart-line',
		'help'  => __( 'Ad clicks ÷ ad impressions', 'ai-post-scheduler' ),
	),
	'conversions' => array(
		'label' => __( 'Conversions', 'ai-post-scheduler' ),
		'icon'  => 'dashicons-yes-alt',
		'help'  => __( 'Recorded conversion events', 'ai-post-scheduler' ),
	),
	'revenue'     => array(
		'label' => __( 'Revenue (estimated)', 'ai-post-scheduler' ),
		'icon'  => 'dashicons-money-alt',
		'help'  => __( 'Sum of recorded conversion values', 'ai-post-scheduler' ),
	),
	'epc'         => array(
		'label' => __( 'EPC', 'ai-post-scheduler' ),
		'icon'  => 'dashicons-tag',
		'help'  => __( 'Offer revenue ÷ affiliate clicks', 'ai-post-scheduler' ),
	),
	'rpm'         => array(
		'label' => __( 'Ad RPM', 'ai-post-scheduler' ),
		'icon'  => 'dashicons-megaphone',
		'help'  => __( 'Ad revenue per 1,000 ad impressions', 'ai-post-scheduler' ),
	),
);

$aips_mon_ad_set_columns = array(
	'name'        => __( 'Ad set', 'ai-post-scheduler' ),
	'impressions' => __( 'Impressions', 'ai-post-scheduler' ),
	'clicks'      => __( 'Clicks', 'ai-post-scheduler' ),
	'ctr'         => __( 'CTR', 'ai-post-scheduler' ),
	'conversions' => __( 'Conversions', 'ai-post-scheduler' ),
	'revenue'     => __( 'Revenue', 'ai-post-scheduler' ),
	'rpm'         => __( 'Ad RPM', 'ai-post-scheduler' ),
);

$aips_mon_offer_columns = array(
	'label'       => __( 'Offer', 'ai-post-scheduler' ),
	'clicks'      => __( 'Clicks', 'ai-post-scheduler' ),
	'conversions' => __( 'Conversions', 'ai-post-scheduler' ),
	'revenue'     => __( 'Revenue', 'ai-post-scheduler' ),
	'epc'         => __( 'EPC', 'ai-post-scheduler' ),
);
?>

<!-- View: Monetization Analytics -->
<div id="aips-mon-analytics-view" class="aips-content-panel aips-monetization-view aips-is-hidden" data-view="analytics">
	<div class="aips-filter-bar aips-mon-filter-bar">
		<div class="aips-filter-left">
			<label for="aips-mon-range" class="aips-mon-range-label"><?php esc_html_e( 'Date range', 'ai-post-scheduler' ); ?></label>
			<select id="aips-mon-range" class="aips-form-select">
				<option value="7"><?php esc_html_e( 'Last 7 days', 'ai-post-scheduler' ); ?></option>
				<option value="30" selected><?php esc_html_e( 'Last 30 days', 'ai-post-scheduler' ); ?></option>
				<option value="90"><?php esc_html_e( 'Last 90 days', 'ai-post-scheduler' ); ?></option>
				<option value="custom"><?php esc_html_e( 'Custom range', 'ai-post-scheduler' ); ?></option>
			</select>
			<span id="aips-mon-custom-range" class="aips-mon-custom-range aips-is-hidden">
				<label class="screen-reader-text" for="aips-mon-start-date"><?php esc_html_e( 'Start date (UTC)', 'ai-post-scheduler' ); ?></label>
				<input type="date" id="aips-mon-start-date" class="aips-form-input">
				<span aria-hidden="true">–</span>
				<label class="screen-reader-text" for="aips-mon-end-date"><?php esc_html_e( 'End date (UTC)', 'ai-post-scheduler' ); ?></label>
				<input type="date" id="aips-mon-end-date" class="aips-form-input">
				<button type="button" id="aips-mon-apply-range" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Apply', 'ai-post-scheduler' ); ?></button>
			</span>
			<span id="aips-mon-range-text" class="aips-text-muted aips-mon-range-text" aria-live="polite"></span>
		</div>
		<div class="aips-filter-right">
			<button type="button" id="aips-mon-refresh" class="aips-btn aips-btn-sm aips-btn-ghost">
				<span class="dashicons dashicons-update aips-afl-icon-mr" aria-hidden="true"></span><?php esc_html_e( 'Refresh', 'ai-post-scheduler' ); ?>
			</button>
			<button type="button" id="aips-mon-export" class="aips-btn aips-btn-sm aips-btn-secondary">
				<span class="dashicons dashicons-download aips-afl-icon-mr" aria-hidden="true"></span><?php esc_html_e( 'Download CSV', 'ai-post-scheduler' ); ?>
			</button>
		</div>
	</div>

	<div class="aips-panel-body">
		<div id="aips-mon-loading" class="aips-mon-loading aips-is-hidden" role="status">
			<span class="spinner is-active aips-spinner-inline"></span>
			<?php esc_html_e( 'Loading analytics…', 'ai-post-scheduler' ); ?>
		</div>

		<div id="aips-mon-error" class="aips-notice aips-notice-error aips-is-hidden" role="alert">
			<p>
				<span id="aips-mon-error-text"></span>
				<button type="button" id="aips-mon-retry" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Try again', 'ai-post-scheduler' ); ?></button>
			</p>
		</div>

		<div id="aips-mon-empty" class="aips-empty-state aips-is-hidden">
			<div class="dashicons dashicons-chart-area aips-empty-state-icon" aria-hidden="true"></div>
			<h3 class="aips-empty-state-title"><?php esc_html_e( 'No monetization events in this range', 'ai-post-scheduler' ); ?></h3>
			<p class="aips-empty-state-description"><?php esc_html_e( 'Impressions are recorded when an ad slot scrolls into view on a published post, and clicks when a visitor follows a cloaked /go/ link for an offer or image ad. Try a longer range, or check that your ads and cloaked offers are live.', 'ai-post-scheduler' ); ?></p>
		</div>

		<div id="aips-mon-content" class="aips-is-hidden">
			<div class="aips-stats-grid aips-mon-kpis" id="aips-mon-kpis">
				<?php foreach ( $aips_mon_kpis as $aips_mon_key => $aips_mon_kpi ) : ?>
					<div class="aips-stat-card aips-mon-kpi" data-kpi="<?php echo esc_attr( $aips_mon_key ); ?>">
						<div class="aips-stat-header">
							<p class="aips-stat-label"><?php echo esc_html( $aips_mon_kpi['label'] ); ?></p>
							<span class="dashicons <?php echo esc_attr( $aips_mon_kpi['icon'] ); ?> aips-stat-icon" aria-hidden="true"></span>
						</div>
						<div class="aips-stat-value-wrap">
							<span class="aips-stat-value">—</span>
						</div>
						<p class="aips-mon-kpi-help aips-text-muted"><?php echo esc_html( $aips_mon_kpi['help'] ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>

			<div class="aips-mon-card">
				<h3 class="aips-mon-card-title"><?php esc_html_e( 'Daily trend', 'ai-post-scheduler' ); ?></h3>
				<div class="aips-mon-chart-wrap">
					<canvas id="aips-mon-trend-chart" role="img" aria-label="<?php esc_attr_e( 'Daily ad impressions, ad clicks and affiliate clicks', 'ai-post-scheduler' ); ?>"></canvas>
				</div>
			</div>

			<div class="aips-mon-card">
				<h3 class="aips-mon-card-title"><?php esc_html_e( 'Ad sets', 'ai-post-scheduler' ); ?></h3>
				<table class="aips-table aips-mon-table" id="aips-mon-ad-sets-table" data-table="ad_sets">
					<thead>
						<tr>
							<?php foreach ( $aips_mon_ad_set_columns as $aips_mon_key => $aips_mon_label ) : ?>
								<th scope="col" data-key="<?php echo esc_attr( $aips_mon_key ); ?>"><button type="button" class="aips-mon-sort" data-table="ad_sets" data-key="<?php echo esc_attr( $aips_mon_key ); ?>"><?php echo esc_html( $aips_mon_label ); ?></button></th>
							<?php endforeach; ?>
							<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'ai-post-scheduler' ); ?></span></th>
						</tr>
					</thead>
					<tbody id="aips-mon-ad-sets-tbody"></tbody>
				</table>
			</div>

			<div class="aips-mon-card">
				<h3 class="aips-mon-card-title"><?php esc_html_e( 'Affiliate offers', 'ai-post-scheduler' ); ?></h3>
				<table class="aips-table aips-mon-table" id="aips-mon-offers-table" data-table="offers">
					<thead>
						<tr>
							<?php foreach ( $aips_mon_offer_columns as $aips_mon_key => $aips_mon_label ) : ?>
								<th scope="col" data-key="<?php echo esc_attr( $aips_mon_key ); ?>"><button type="button" class="aips-mon-sort" data-table="offers" data-key="<?php echo esc_attr( $aips_mon_key ); ?>"><?php echo esc_html( $aips_mon_label ); ?></button></th>
							<?php endforeach; ?>
							<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'ai-post-scheduler' ); ?></span></th>
						</tr>
					</thead>
					<tbody id="aips-mon-offers-tbody"></tbody>
				</table>
			</div>
		</div>

		<details class="aips-mon-method">
			<summary><?php esc_html_e( 'How this is measured', 'ai-post-scheduler' ); ?></summary>
			<ul>
				<li><?php esc_html_e( 'An ad impression is counted when at least 50% of an ad slot is visible in the visitor’s browser, once per ad set per page view, and at most once per visitor, ad set and post every 30 minutes.', 'ai-post-scheduler' ); ?></li>
				<li><?php esc_html_e( 'A click is counted when a visitor follows a cloaked /go/ link for an affiliate offer or an image ad. Ad clicks and affiliate clicks are reported separately; CTR uses ad clicks and ad impressions only.', 'ai-post-scheduler' ); ?></li>
				<li><?php esc_html_e( 'Visitors with ad blockers or JavaScript turned off are not counted, nor are known bots. These are the plugin’s own counts, not impressions certified by an ad network.', 'ai-post-scheduler' ); ?></li>
				<li><?php esc_html_e( 'Revenue is the sum of the values on recorded conversion events. Where none were recorded, revenue, EPC and ad RPM show as unavailable (—) rather than zero. Ad RPM is per 1,000 ad impressions, not page RPM.', 'ai-post-scheduler' ); ?></li>
				<li><?php esc_html_e( 'All dates and daily totals are in UTC. Presets cover today and the days before it; a custom range runs from 00:00 on the start date to 23:59 on the end date.', 'ai-post-scheduler' ); ?></li>
				<li><?php esc_html_e( 'The CSV export uses the selected range and has one row per ad set and per offer, with columns: type, id, name, impressions, clicks, ctr, conversions, revenue, epc, range_start, range_end, generated_at_utc. Empty cells mean not applicable or unavailable.', 'ai-post-scheduler' ); ?></li>
			</ul>
		</details>
	</div>
</div>

<!-- Reusable statistics modal (AIPS.MonetizationAnalytics.openAdSetStats / openOfferStats) -->
<div id="aips-mon-stats-modal" class="aips-modal aips-is-hidden" role="dialog" aria-modal="true" aria-labelledby="aips-mon-stats-title">
	<div class="aips-modal-overlay"></div>
	<div class="aips-modal-content aips-modal-large">
		<div class="aips-modal-header">
			<h2 id="aips-mon-stats-title" class="aips-modal-title"></h2>
			<button type="button" class="aips-modal-close aips-mon-stats-close" aria-label="<?php esc_attr_e( 'Close', 'ai-post-scheduler' ); ?>">&times;</button>
		</div>
		<div class="aips-modal-body">
			<p id="aips-mon-stats-range" class="aips-text-muted"></p>
			<div id="aips-mon-stats-loading" class="aips-mon-loading" role="status">
				<span class="spinner is-active aips-spinner-inline"></span>
				<?php esc_html_e( 'Loading…', 'ai-post-scheduler' ); ?>
			</div>
			<div id="aips-mon-stats-error" class="aips-notice aips-notice-error aips-is-hidden" role="alert">
				<p>
					<span id="aips-mon-stats-error-text"></span>
					<button type="button" id="aips-mon-stats-retry" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Try again', 'ai-post-scheduler' ); ?></button>
				</p>
			</div>
			<div id="aips-mon-stats-content" class="aips-is-hidden">
				<div id="aips-mon-stats-kpis" class="aips-stats-grid aips-mon-kpis"></div>
				<p id="aips-mon-stats-empty" class="aips-text-muted aips-is-hidden"></p>
				<div class="aips-mon-chart-wrap aips-mon-chart-wrap-sm">
					<canvas id="aips-mon-stats-chart" role="img" aria-label="<?php esc_attr_e( 'Daily trend', 'ai-post-scheduler' ); ?>"></canvas>
				</div>
			</div>
		</div>
		<div class="aips-modal-footer">
			<button type="button" class="aips-btn aips-btn-ghost aips-modal-close aips-mon-stats-close"><?php esc_html_e( 'Close', 'ai-post-scheduler' ); ?></button>
		</div>
	</div>
</div>

<script type="text/html" id="aips-tmpl-mon-stat">
	<div class="aips-stat-card">
		<div class="aips-stat-header"><p class="aips-stat-label">{{label}}</p></div>
		<div class="aips-stat-value-wrap"><span class="aips-stat-value" title="{{title}}">{{value}}</span><span class="screen-reader-text">{{srText}}</span></div>
	</div>
</script>

<script type="text/html" id="aips-tmpl-mon-ad-set-row">
	<tr>
		<td><strong>{{name}}</strong></td>
		<td class="aips-mon-num">{{impressions}}</td>
		<td class="aips-mon-num">{{clicks}}</td>
		<td class="aips-mon-num" title="{{ctrTitle}}">{{ctr}}</td>
		<td class="aips-mon-num">{{conversions}}</td>
		<td class="aips-mon-num" title="{{revenueTitle}}">{{revenue}}</td>
		<td class="aips-mon-num" title="{{rpmTitle}}">{{rpm}}</td>
		<td><button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-ad-set-stats-btn" data-ad-set-id="{{id}}" data-ad-set-name="{{name}}"><?php esc_html_e( 'Stats', 'ai-post-scheduler' ); ?></button></td>
	</tr>
</script>

<script type="text/html" id="aips-tmpl-mon-offer-row">
	<tr>
		<td><strong>{{label}}</strong></td>
		<td class="aips-mon-num">{{clicks}}</td>
		<td class="aips-mon-num">{{conversions}}</td>
		<td class="aips-mon-num" title="{{revenueTitle}}">{{revenue}}</td>
		<td class="aips-mon-num" title="{{epcTitle}}">{{epc}}</td>
		<td><button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-afl-offer-stats-btn" data-offer-id="{{id}}" data-offer-name="{{label}}"><?php esc_html_e( 'Stats', 'ai-post-scheduler' ); ?></button></td>
	</tr>
</script>

<script type="text/html" id="aips-tmpl-mon-table-empty">
	<tr><td colspan="{{colspan}}" class="aips-text-muted">{{message}}</td></tr>
</script>
