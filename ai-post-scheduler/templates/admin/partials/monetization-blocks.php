<?php
/**
 * Monetization tab: Blocks view (comparison tables, lead capture,
 * WooCommerce cross-sell and paywall teasers), its create/edit modal and the
 * client-side row templates used by assets/js/admin-monetization-blocks.js.
 *
 * Included from templates/admin/affiliate-links.php.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$aips_mb_categories = get_categories( array( 'hide_empty' => false ) );
$aips_mb_wc_active  = class_exists( 'WooCommerce' );

$aips_mb_types = array(
	'comparison_table' => __( 'Comparison Table', 'ai-post-scheduler' ),
	'lead_gen'         => __( 'Lead Capture / CTA', 'ai-post-scheduler' ),
	'woocommerce'      => __( 'WooCommerce Cross-Sell', 'ai-post-scheduler' ),
	'paywall'          => __( 'Paywall Teaser', 'ai-post-scheduler' ),
);

$aips_mb_placements = array(
	'append'       => __( 'End of post', 'ai-post-scheduler' ),
	'prepend'      => __( 'Start of post', 'ai-post-scheduler' ),
	'after_intro'  => __( 'After the first paragraph', 'ai-post-scheduler' ),
	'mid_post'     => __( 'Middle of post', 'ai-post-scheduler' ),
	'wrap_paywall' => __( 'After the intro, wrapping the rest (paywall)', 'ai-post-scheduler' ),
);
?>

<!-- View: Monetization Blocks -->
<div id="aips-mblk-view" class="aips-content-panel aips-monetization-view aips-is-hidden" data-view="blocks">
	<div class="aips-filter-bar">
		<div class="aips-filter-left">
			<p class="aips-text-muted aips-mblk-intro"><?php esc_html_e( 'Blocks are inserted into newly generated posts that match their categories and keywords.', 'ai-post-scheduler' ); ?></p>
		</div>
		<div class="aips-filter-right">
			<button type="button" id="aips-mblk-refresh-btn" class="aips-btn aips-btn-sm aips-btn-ghost" title="<?php esc_attr_e( 'Refresh list', 'ai-post-scheduler' ); ?>" aria-label="<?php esc_attr_e( 'Refresh list', 'ai-post-scheduler' ); ?>">
				<span class="dashicons dashicons-update" aria-hidden="true"></span>
			</button>
			<button type="button" id="aips-mblk-add-btn" class="aips-btn aips-btn-sm aips-btn-primary">
				<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
				<?php esc_html_e( 'Add Block', 'ai-post-scheduler' ); ?>
			</button>
		</div>
	</div>

	<div class="aips-panel-body no-padding">
		<table class="aips-table" id="aips-mblk-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Name', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Type', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Placement', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Matching', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Status', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'ai-post-scheduler' ); ?></th>
				</tr>
			</thead>
			<tbody id="aips-mblk-tbody">
				<tr class="aips-table-loading">
					<td colspan="6">
						<span class="spinner is-active aips-spinner-inline"></span>
						<?php esc_html_e( 'Loading…', 'ai-post-scheduler' ); ?>
					</td>
				</tr>
			</tbody>
		</table>
	</div>

	<div id="aips-mblk-error-state" class="aips-empty-state aips-is-hidden">
		<div class="dashicons dashicons-warning aips-empty-state-icon" aria-hidden="true"></div>
		<h3 class="aips-empty-state-title"><?php esc_html_e( 'Blocks could not be loaded', 'ai-post-scheduler' ); ?></h3>
		<p class="aips-empty-state-description" id="aips-mblk-error-message"></p>
		<div class="aips-empty-state-actions">
			<button type="button" class="aips-btn aips-btn-secondary" id="aips-mblk-retry-btn">
				<span class="dashicons dashicons-update" aria-hidden="true"></span>
				<?php esc_html_e( 'Try Again', 'ai-post-scheduler' ); ?>
			</button>
		</div>
	</div>

	<div id="aips-mblk-empty-state" class="aips-empty-state aips-is-hidden">
		<div class="dashicons dashicons-layout aips-empty-state-icon" aria-hidden="true"></div>
		<h3 class="aips-empty-state-title"><?php esc_html_e( 'No Monetization Blocks Yet', 'ai-post-scheduler' ); ?></h3>
		<p class="aips-empty-state-description"><?php esc_html_e( 'Add comparison tables, lead capture calls to action, product cross-sells or paywall teasers to generated posts.', 'ai-post-scheduler' ); ?></p>
		<div class="aips-empty-state-actions">
			<button type="button" class="aips-btn aips-btn-primary" id="aips-mblk-empty-add-btn">
				<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
				<?php esc_html_e( 'Add Block', 'ai-post-scheduler' ); ?>
			</button>
		</div>
	</div>
</div>

<!-- Monetization Block Create / Edit Modal -->
<div id="aips-mblk-modal" class="aips-modal aips-is-hidden" role="dialog" aria-modal="true" aria-labelledby="aips-mblk-modal-title">
	<div class="aips-modal-overlay"></div>
	<div class="aips-modal-content aips-modal-large">
		<div class="aips-modal-header">
			<h2 id="aips-mblk-modal-title" class="aips-modal-title"><?php esc_html_e( 'Monetization Block', 'ai-post-scheduler' ); ?></h2>
			<button type="button" class="aips-modal-close aips-mblk-modal-close" aria-label="<?php esc_attr_e( 'Close', 'ai-post-scheduler' ); ?>">&times;</button>
		</div>
		<div class="aips-modal-body">
			<input type="hidden" id="aips-mblk-id" value="">

			<div class="aips-form-grid aips-form-grid-2">
				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-mblk-name"><?php esc_html_e( 'Name', 'ai-post-scheduler' ); ?> <span class="required">*</span></label>
					<input type="text" id="aips-mblk-name" class="aips-form-input" maxlength="191" placeholder="<?php esc_attr_e( 'e.g. Best VPS Hosting 2026', 'ai-post-scheduler' ); ?>">
					<p class="aips-form-help"><?php esc_html_e( 'Used as the heading of comparison tables and as the default heading elsewhere.', 'ai-post-scheduler' ); ?></p>
				</div>

				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-mblk-type"><?php esc_html_e( 'Block Type', 'ai-post-scheduler' ); ?></label>
					<select id="aips-mblk-type" class="aips-form-select">
						<?php foreach ( $aips_mb_types as $aips_mb_type_key => $aips_mb_type_label ) : ?>
							<option value="<?php echo esc_attr( $aips_mb_type_key ); ?>"><?php echo esc_html( $aips_mb_type_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>

				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-mblk-placement"><?php esc_html_e( 'Placement', 'ai-post-scheduler' ); ?></label>
					<select id="aips-mblk-placement" class="aips-form-select">
						<?php foreach ( $aips_mb_placements as $aips_mb_placement_key => $aips_mb_placement_label ) : ?>
							<option value="<?php echo esc_attr( $aips_mb_placement_key ); ?>"><?php echo esc_html( $aips_mb_placement_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="aips-form-help"><?php esc_html_e( 'Where the block goes in the post. Posts with too few paragraphs get the block at the end.', 'ai-post-scheduler' ); ?></p>
				</div>

				<div class="aips-form-group">
					<label class="aips-form-label aips-toggle-label">
						<input type="checkbox" id="aips-mblk-active" checked>
						<?php esc_html_e( 'Active', 'ai-post-scheduler' ); ?>
					</label>
					<p class="aips-form-help"><?php esc_html_e( 'Inactive blocks are kept but never inserted.', 'ai-post-scheduler' ); ?></p>
				</div>
			</div>

			<div class="aips-form-grid aips-form-grid-2">
				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-mblk-categories"><?php esc_html_e( 'Categories', 'ai-post-scheduler' ); ?></label>
					<select id="aips-mblk-categories" class="aips-form-select aips-mblk-categories-select" multiple size="5">
						<?php foreach ( $aips_mb_categories as $aips_mb_cat ) : ?>
							<option value="<?php echo esc_attr( $aips_mb_cat->term_id ); ?>"><?php echo esc_html( $aips_mb_cat->name ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="aips-form-help"><?php esc_html_e( 'Only posts in one of these categories get the block (hold Ctrl / Cmd to select several). Leave empty for every category.', 'ai-post-scheduler' ); ?></p>
				</div>

				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-mblk-keywords"><?php esc_html_e( 'Keywords', 'ai-post-scheduler' ); ?></label>
					<input type="text" id="aips-mblk-keywords" class="aips-form-input" placeholder="<?php esc_attr_e( 'e.g. vps, web hosting, cloud server', 'ai-post-scheduler' ); ?>">
					<p class="aips-form-help"><?php esc_html_e( 'Comma-separated. When set, the post text must contain at least one of them. Leave empty to skip the keyword check.', 'ai-post-scheduler' ); ?></p>
				</div>
			</div>

			<hr class="aips-divider">

			<!-- Type: Comparison Table -->
			<div class="aips-mblk-type-section aips-is-hidden" data-type="comparison_table">
				<h3 class="aips-heading-sm aips-mb-md"><?php esc_html_e( 'Comparison Rows', 'ai-post-scheduler' ); ?></h3>
				<p class="aips-form-help"><?php esc_html_e( 'Each row shows a product, its price and a button. A table with no rows is not inserted.', 'ai-post-scheduler' ); ?></p>
				<table class="aips-table aips-mblk-rows-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Product', 'ai-post-scheduler' ); ?></th>
							<th><?php esc_html_e( 'Price', 'ai-post-scheduler' ); ?></th>
							<th><?php esc_html_e( 'Button Label', 'ai-post-scheduler' ); ?></th>
							<th><?php esc_html_e( 'Button URL', 'ai-post-scheduler' ); ?></th>
							<th class="aips-mblk-rows-actions-col"><span class="screen-reader-text"><?php esc_html_e( 'Row actions', 'ai-post-scheduler' ); ?></span></th>
						</tr>
					</thead>
					<tbody id="aips-mblk-rows"></tbody>
				</table>
				<p id="aips-mblk-rows-empty" class="aips-text-muted aips-is-hidden"><?php esc_html_e( 'No rows yet.', 'ai-post-scheduler' ); ?></p>
				<button type="button" id="aips-mblk-add-row-btn" class="aips-btn aips-btn-sm aips-btn-secondary">
					<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
					<?php esc_html_e( 'Add Row', 'ai-post-scheduler' ); ?>
				</button>
			</div>

			<!-- Type: Lead Capture -->
			<div class="aips-mblk-type-section aips-is-hidden" data-type="lead_gen">
				<h3 class="aips-heading-sm aips-mb-md"><?php esc_html_e( 'Lead Capture Settings', 'ai-post-scheduler' ); ?></h3>
				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-mblk-lead-heading"><?php esc_html_e( 'Heading', 'ai-post-scheduler' ); ?></label>
					<input type="text" id="aips-mblk-lead-heading" class="aips-form-input" placeholder="<?php esc_attr_e( 'Defaults to the block name', 'ai-post-scheduler' ); ?>">
				</div>
				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-mblk-lead-body"><?php esc_html_e( 'Text', 'ai-post-scheduler' ); ?></label>
					<textarea id="aips-mblk-lead-body" class="aips-form-input" rows="3" placeholder="<?php esc_attr_e( 'e.g. Get our weekly hosting deals straight to your inbox.', 'ai-post-scheduler' ); ?>"></textarea>
					<p class="aips-form-help"><?php esc_html_e( 'Basic HTML such as links and bold text is allowed.', 'ai-post-scheduler' ); ?></p>
				</div>
				<div class="aips-form-grid aips-form-grid-2">
					<div class="aips-form-group">
						<label class="aips-form-label" for="aips-mblk-lead-cta-text"><?php esc_html_e( 'Button Label', 'ai-post-scheduler' ); ?></label>
						<input type="text" id="aips-mblk-lead-cta-text" class="aips-form-input" placeholder="<?php esc_attr_e( 'Subscribe Now', 'ai-post-scheduler' ); ?>">
					</div>
					<div class="aips-form-group">
						<label class="aips-form-label" for="aips-mblk-lead-cta-url"><?php esc_html_e( 'Button URL', 'ai-post-scheduler' ); ?></label>
						<input type="url" id="aips-mblk-lead-cta-url" class="aips-form-input" placeholder="https://…">
						<p class="aips-form-help"><?php esc_html_e( 'Link to your signup page or form.', 'ai-post-scheduler' ); ?></p>
					</div>
				</div>
			</div>

			<!-- Type: WooCommerce Cross-Sell -->
			<div class="aips-mblk-type-section aips-is-hidden" data-type="woocommerce">
				<h3 class="aips-heading-sm aips-mb-md"><?php esc_html_e( 'Cross-Sell Product', 'ai-post-scheduler' ); ?></h3>
				<?php if ( ! $aips_mb_wc_active ) : ?>
					<div class="notice notice-warning inline aips-mblk-notice">
						<p><?php esc_html_e( 'WooCommerce is not active, so products cannot be searched. The block shows the fallback title and URL below until WooCommerce is active and a product ID is set.', 'ai-post-scheduler' ); ?></p>
					</div>
				<?php else : ?>
					<div class="aips-form-group">
						<label class="aips-form-label" for="aips-mblk-wc-search"><?php esc_html_e( 'Find a Product', 'ai-post-scheduler' ); ?></label>
						<div class="aips-mblk-wc-search-row">
							<input type="search" id="aips-mblk-wc-search" class="aips-form-input" placeholder="<?php esc_attr_e( 'Search products by name…', 'ai-post-scheduler' ); ?>">
							<button type="button" id="aips-mblk-wc-search-btn" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Search', 'ai-post-scheduler' ); ?></button>
						</div>
						<ul id="aips-mblk-wc-results" class="aips-mblk-wc-results aips-is-hidden"></ul>
					</div>
				<?php endif; ?>
				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-mblk-wc-product-id"><?php esc_html_e( 'Product ID', 'ai-post-scheduler' ); ?></label>
					<input type="number" id="aips-mblk-wc-product-id" class="aips-form-input aips-mblk-wc-product-id" min="0" step="1">
					<p class="aips-form-help" id="aips-mblk-wc-product-name"></p>
					<p class="aips-form-help"><?php esc_html_e( 'The block shows the product name, price and a Buy Now button. If the product is missing, the fallback below is used.', 'ai-post-scheduler' ); ?></p>
				</div>
				<div class="aips-form-grid aips-form-grid-2">
					<div class="aips-form-group">
						<label class="aips-form-label" for="aips-mblk-wc-fallback-title"><?php esc_html_e( 'Fallback Title', 'ai-post-scheduler' ); ?></label>
						<input type="text" id="aips-mblk-wc-fallback-title" class="aips-form-input" placeholder="<?php esc_attr_e( 'Defaults to the block name', 'ai-post-scheduler' ); ?>">
					</div>
					<div class="aips-form-group">
						<label class="aips-form-label" for="aips-mblk-wc-fallback-url"><?php esc_html_e( 'Fallback URL', 'ai-post-scheduler' ); ?></label>
						<input type="url" id="aips-mblk-wc-fallback-url" class="aips-form-input" placeholder="https://…">
					</div>
				</div>
			</div>

			<!-- Type: Paywall Teaser -->
			<div class="aips-mblk-type-section aips-is-hidden" data-type="paywall">
				<h3 class="aips-heading-sm aips-mb-md"><?php esc_html_e( 'Paywall Teaser', 'ai-post-scheduler' ); ?></h3>
				<div class="notice notice-info inline aips-mblk-notice">
					<p><?php esc_html_e( 'This block shows a heading and a join button. It does not restrict access by itself: with the "wrapping the rest (paywall)" placement, the rest of the post is wrapped in an aips-paywall-locked container that your membership plugin or theme must hide for non-members.', 'ai-post-scheduler' ); ?></p>
				</div>
				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-mblk-paywall-heading"><?php esc_html_e( 'Heading', 'ai-post-scheduler' ); ?></label>
					<input type="text" id="aips-mblk-paywall-heading" class="aips-form-input" placeholder="<?php esc_attr_e( 'Unlock Full Access', 'ai-post-scheduler' ); ?>">
				</div>
				<div class="aips-form-grid aips-form-grid-2">
					<div class="aips-form-group">
						<label class="aips-form-label" for="aips-mblk-paywall-cta-text"><?php esc_html_e( 'Button Label', 'ai-post-scheduler' ); ?></label>
						<input type="text" id="aips-mblk-paywall-cta-text" class="aips-form-input" placeholder="<?php esc_attr_e( 'Join Now', 'ai-post-scheduler' ); ?>">
					</div>
					<div class="aips-form-group">
						<label class="aips-form-label" for="aips-mblk-paywall-cta-url"><?php esc_html_e( 'Button URL', 'ai-post-scheduler' ); ?></label>
						<input type="url" id="aips-mblk-paywall-cta-url" class="aips-form-input" placeholder="https://…">
					</div>
				</div>
			</div>

			<hr class="aips-divider">

			<!-- Preview -->
			<div class="aips-mblk-preview">
				<div class="aips-mblk-preview-header">
					<h3 class="aips-heading-sm"><?php esc_html_e( 'Preview', 'ai-post-scheduler' ); ?></h3>
					<button type="button" id="aips-mblk-preview-btn" class="aips-btn aips-btn-sm aips-btn-secondary">
						<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
						<?php esc_html_e( 'Refresh Preview', 'ai-post-scheduler' ); ?>
					</button>
				</div>
				<p id="aips-mblk-preview-status" class="aips-text-muted"><?php esc_html_e( 'Shows the block as the generator renders it, without your theme styles. Nothing is saved.', 'ai-post-scheduler' ); ?></p>
				<iframe id="aips-mblk-preview-frame" class="aips-mblk-preview-frame" sandbox="" title="<?php esc_attr_e( 'Block preview', 'ai-post-scheduler' ); ?>"></iframe>
			</div>
		</div>
		<div class="aips-modal-footer">
			<button type="button" class="aips-btn aips-btn-ghost aips-mblk-modal-close"><?php esc_html_e( 'Cancel', 'ai-post-scheduler' ); ?></button>
			<button type="button" id="aips-mblk-save-btn" class="aips-btn aips-btn-primary"><?php esc_html_e( 'Save Block', 'ai-post-scheduler' ); ?></button>
		</div>
	</div>
</div>

<script type="text/html" id="aips-tmpl-mblk-row">
	<tr data-id="{{id}}">
		<td><strong>{{name}}</strong></td>
		<td>{{typeLabel}}</td>
		<td>{{placementLabel}}</td>
		<td class="aips-mblk-matching">{{matching}}</td>
		<td><span class="aips-badge {{statusClass}}">{{statusLabel}}</span></td>
		<td class="aips-mblk-row-actions">
			<button type="button" class="aips-btn aips-btn-xs aips-btn-secondary aips-mblk-edit" data-id="{{id}}">{{editLabel}}</button>
			<button type="button" class="aips-btn aips-btn-xs aips-btn-ghost aips-mblk-toggle" data-id="{{id}}">{{toggleLabel}}</button>
			<button type="button" class="aips-btn aips-btn-xs aips-btn-danger aips-mblk-delete" data-id="{{id}}">{{deleteLabel}}</button>
		</td>
	</tr>
</script>

<script type="text/html" id="aips-tmpl-mblk-message-row">
	<tr class="aips-table-loading">
		<td colspan="6">{{message}}</td>
	</tr>
</script>

<script type="text/html" id="aips-tmpl-mblk-comparison-row">
	<tr class="aips-mblk-comparison-row">
		<td><input type="text" class="aips-form-input aips-mblk-row-title" value="{{title}}" aria-label="{{titleLabel}}"></td>
		<td><input type="text" class="aips-form-input aips-mblk-row-price" value="{{price}}" aria-label="{{priceLabel}}"></td>
		<td><input type="text" class="aips-form-input aips-mblk-row-cta" value="{{cta}}" placeholder="{{ctaPlaceholder}}" aria-label="{{ctaLabel}}"></td>
		<td><input type="url" class="aips-form-input aips-mblk-row-url" value="{{url}}" placeholder="https://…" aria-label="{{urlLabel}}"></td>
		<td class="aips-mblk-rows-actions-col">
			<button type="button" class="aips-btn aips-btn-xs aips-btn-ghost aips-mblk-row-up" title="{{upLabel}}" aria-label="{{upLabel}}"><span class="dashicons dashicons-arrow-up-alt2" aria-hidden="true"></span></button>
			<button type="button" class="aips-btn aips-btn-xs aips-btn-ghost aips-mblk-row-down" title="{{downLabel}}" aria-label="{{downLabel}}"><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></button>
			<button type="button" class="aips-btn aips-btn-xs aips-btn-danger aips-mblk-row-remove" title="{{removeLabel}}" aria-label="{{removeLabel}}"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
		</td>
	</tr>
</script>

<script type="text/html" id="aips-tmpl-mblk-wc-result">
	<li>
		<button type="button" class="aips-btn aips-btn-xs aips-btn-ghost aips-mblk-wc-pick" data-id="{{id}}" data-name="{{name}}">{{name}} <span class="aips-text-muted">#{{id}} {{price}}</span></button>
	</li>
</script>
