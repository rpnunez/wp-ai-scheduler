<?php
/**
 * Affiliate Links Admin Partial Template
 *
 * @package AI_Post_Scheduler
 * @since 3.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$aips_all_categories       = get_categories( array( 'hide_empty' => false ) );
$aips_disclosure_enabled   = (bool) AIPS_Config::get_instance()->get_option( 'aips_affiliate_disclosure_enabled' );
$aips_disclosure_position  = AIPS_Config::get_instance()->get_option( 'aips_affiliate_disclosure_position' );
$aips_disclosure_text      = AIPS_Config::get_instance()->get_option( 'aips_affiliate_disclosure_text' );
?>

<!-- Sub Navigation View Switcher -->
<div class="aips-subnav-bar aips-afl-subnav-bar">
	<div class="aips-btn-group" role="tablist">
		<button type="button" class="aips-btn aips-btn-sm aips-afl-view-tab aips-btn-primary" data-view="offers">
			<span class="dashicons dashicons-money-alt aips-afl-icon-mr"></span><?php esc_html_e( 'Affiliate Offers', 'ai-post-scheduler' ); ?>
		</button>
		<button type="button" class="aips-btn aips-btn-sm aips-afl-view-tab aips-btn-secondary" data-view="suggestions">
			<span class="dashicons dashicons-lightbulb aips-afl-icon-mr"></span><?php esc_html_e( 'Retroactive Suggestions Queue', 'ai-post-scheduler' ); ?>
		</button>
		<button type="button" class="aips-btn aips-btn-sm aips-afl-view-tab aips-btn-secondary" data-view="ad-config">
			<span class="dashicons dashicons-megaphone aips-afl-icon-mr"></span><?php esc_html_e( 'Ads', 'ai-post-scheduler' ); ?>
		</button>
		<button type="button" class="aips-btn aips-btn-sm aips-afl-view-tab aips-btn-secondary" data-view="blocks">
			<span class="dashicons dashicons-layout aips-afl-icon-mr"></span><?php esc_html_e( 'Blocks', 'ai-post-scheduler' ); ?>
		</button>
		<button type="button" class="aips-btn aips-btn-sm aips-afl-view-tab aips-btn-secondary" data-view="analytics">
			<span class="dashicons dashicons-chart-area aips-afl-icon-mr"></span><?php esc_html_e( 'Analytics', 'ai-post-scheduler' ); ?>
		</button>
	</div>
	<div id="aips-afl-suggestions-top-actions" class="aips-is-hidden">
		<button type="button" id="aips-afl-scan-posts-btn" class="aips-btn aips-btn-sm aips-btn-secondary">
			<span class="dashicons dashicons-search aips-afl-icon-mr"></span><?php esc_html_e( 'Scan Published Posts', 'ai-post-scheduler' ); ?>
		</button>
	</div>
</div>

<!-- View 1: Offers Panel -->
<div id="aips-afl-offers-view" class="aips-content-panel aips-monetization-view" data-view="offers">
	<!-- Filter Bar -->
	<div class="aips-filter-bar">
		<div class="aips-filter-left">
			<label class="screen-reader-text" for="aips-afl-search"><?php esc_html_e( 'Search mappings:', 'ai-post-scheduler' ); ?></label>
			<input type="search" id="aips-afl-search" class="aips-form-input aips-min-w-240 aips-afl-search-input" placeholder="<?php esc_attr_e( 'Search by tag, label or keyword…', 'ai-post-scheduler' ); ?>">
			<button type="button" id="aips-afl-search-clear" class="aips-btn aips-btn-sm aips-btn-ghost" title="<?php esc_attr_e('Clear', 'ai-post-scheduler'); ?>" aria-label="<?php esc_attr_e('Clear', 'ai-post-scheduler'); ?>" style="display:none;"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span></button>
		</div>
		<div class="aips-filter-right">
			<button type="button" id="aips-afl-orphans-scan-btn" class="aips-btn aips-btn-sm aips-btn-secondary" title="<?php esc_attr_e( 'Find posts whose injected affiliate offer was deleted', 'ai-post-scheduler' ); ?>">
				<span class="dashicons dashicons-warning aips-afl-icon-mr"></span><?php esc_html_e( 'Find Orphaned References', 'ai-post-scheduler' ); ?>
			</button>
		</div>
	</div>

	<div class="aips-panel-body no-padding">
		<table class="aips-table" id="aips-afl-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Tag / Offer', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Label', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Affiliate URL', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Keywords / Guidance', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'CTA Position', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'AI Injection', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Enabled', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'ai-post-scheduler' ); ?></th>
				</tr>
			</thead>
			<tbody id="aips-afl-tbody">
				<tr class="aips-table-loading">
					<td colspan="8">
						<span class="spinner is-active aips-spinner-inline"></span>
						<?php esc_html_e( 'Loading…', 'ai-post-scheduler' ); ?>
					</td>
				</tr>
			</tbody>
		</table>
	</div>

	<div id="aips-afl-empty-state" class="aips-empty-state aips-afl-empty-state aips-is-hidden">
		<div class="dashicons dashicons-money-alt aips-empty-state-icon" aria-hidden="true"></div>
		<h3 class="aips-empty-state-title"><?php esc_html_e( 'No Affiliate Mappings Yet', 'ai-post-scheduler' ); ?></h3>
		<p class="aips-empty-state-description"><?php esc_html_e( 'Map post tags, categories, and keywords to affiliate links to automatically inject recommendations and CTAs into generated posts.', 'ai-post-scheduler' ); ?></p>
		<div class="aips-empty-state-actions">
			<button type="button" class="aips-btn aips-btn-primary" id="aips-afl-empty-add-btn">
				<span class="dashicons dashicons-plus-alt2"></span>
				<?php esc_html_e( 'Add Mapping', 'ai-post-scheduler' ); ?>
			</button>
		</div>
	</div>

	<div id="aips-afl-search-empty-state" class="aips-empty-state aips-afl-empty-state aips-is-hidden">
		<div class="dashicons dashicons-search aips-empty-state-icon" aria-hidden="true"></div>
		<h3 class="aips-empty-state-title"><?php esc_html_e( 'No Mappings Found', 'ai-post-scheduler' ); ?></h3>
		<p class="aips-empty-state-description"><?php esc_html_e( 'No affiliate mappings match your search term.', 'ai-post-scheduler' ); ?></p>
		<div class="aips-empty-state-actions">
			<button type="button" class="aips-btn aips-btn-secondary" id="aips-afl-clear-search-btn">
				<span class="dashicons dashicons-dismiss"></span>
				<?php esc_html_e( 'Clear Search', 'ai-post-scheduler' ); ?>
			</button>
		</div>
	</div>

	<!-- Pagination -->
	<div class="aips-panel-footer aips-is-hidden" id="aips-afl-pagination">
		<div class="aips-pagination">
			<button type="button" id="aips-afl-prev" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( '&laquo; Prev', 'ai-post-scheduler' ); ?></button>
			<span id="aips-afl-page-info" class="aips-page-info"></span>
			<button type="button" id="aips-afl-next" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Next &raquo;', 'ai-post-scheduler' ); ?></button>
		</div>
	</div>
</div>

<!-- View 2: Suggestions Panel -->
<div id="aips-afl-suggestions-view" class="aips-content-panel aips-monetization-view aips-is-hidden" data-view="suggestions">
	<div class="aips-filter-bar">
		<div class="aips-filter-left aips-afl-filter-left">
			<label for="aips-sug-filter-status" class="screen-reader-text"><?php esc_html_e( 'Filter by status', 'ai-post-scheduler' ); ?></label>
			<select id="aips-sug-filter-status" class="aips-form-select">
				<option value="pending"><?php esc_html_e( 'Pending Review', 'ai-post-scheduler' ); ?></option>
				<option value="applied"><?php esc_html_e( 'Applied', 'ai-post-scheduler' ); ?></option>
				<option value="rejected"><?php esc_html_e( 'Rejected', 'ai-post-scheduler' ); ?></option>
				<option value=""><?php esc_html_e( 'All Statuses', 'ai-post-scheduler' ); ?></option>
			</select>

			<div class="aips-bulk-actions aips-afl-bulk-actions">
				<select id="aips-sug-bulk-action" class="aips-form-select">
					<option value=""><?php esc_html_e( 'Bulk Actions', 'ai-post-scheduler' ); ?></option>
					<option value="apply"><?php esc_html_e( 'Approve & Inject', 'ai-post-scheduler' ); ?></option>
					<option value="reject"><?php esc_html_e( 'Reject', 'ai-post-scheduler' ); ?></option>
				</select>
				<button type="button" id="aips-sug-bulk-apply-btn" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Apply', 'ai-post-scheduler' ); ?></button>
			</div>
		</div>
		<div class="aips-filter-right">
			<button type="button" id="aips-sug-refresh-btn" class="aips-btn aips-btn-sm aips-btn-ghost" title="<?php esc_attr_e( 'Refresh list', 'ai-post-scheduler' ); ?>">
				<span class="dashicons dashicons-update"></span>
			</button>
		</div>
	</div>

	<div class="aips-panel-body no-padding">
		<table class="aips-table" id="aips-sug-table">
			<thead>
				<tr>
					<th class="aips-afl-col-checkbox"><input type="checkbox" id="aips-sug-select-all" aria-label="<?php esc_attr_e( 'Select all', 'ai-post-scheduler' ); ?>"></th>
					<th><?php esc_html_e( 'Post Title', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Matched Offer', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Anchor Text / Mode', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Context Preview', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Status', 'ai-post-scheduler' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'ai-post-scheduler' ); ?></th>
				</tr>
			</thead>
			<tbody id="aips-sug-tbody">
				<tr class="aips-table-loading">
					<td colspan="7">
						<span class="spinner is-active aips-spinner-inline"></span>
						<?php esc_html_e( 'Loading suggestions…', 'ai-post-scheduler' ); ?>
					</td>
				</tr>
			</tbody>
		</table>
	</div>

	<div id="aips-sug-empty-state" class="aips-empty-state aips-afl-empty-state aips-is-hidden">
		<div class="dashicons dashicons-yes-alt aips-empty-state-icon" aria-hidden="true"></div>
		<h3 class="aips-empty-state-title"><?php esc_html_e( 'No Suggestions in Queue', 'ai-post-scheduler' ); ?></h3>
		<p class="aips-empty-state-description"><?php esc_html_e( 'Click "Scan Published Posts" to analyze existing articles and stage affiliate link opportunities.', 'ai-post-scheduler' ); ?></p>
	</div>

	<!-- Suggestions Pagination -->
	<div class="aips-panel-footer aips-is-hidden" id="aips-sug-pagination">
		<div class="aips-pagination">
			<button type="button" id="aips-sug-prev" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( '&laquo; Prev', 'ai-post-scheduler' ); ?></button>
			<span id="aips-sug-page-info" class="aips-page-info"></span>
			<button type="button" id="aips-sug-next" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Next &raquo;', 'ai-post-scheduler' ); ?></button>
		</div>
	</div>
</div>

<?php include AIPS_PLUGIN_DIR . 'templates/admin/partials/monetization-ad-config.php'; ?>
<?php include AIPS_PLUGIN_DIR . 'templates/admin/partials/monetization-blocks.php'; ?>

<!-- Create / Edit Modal -->
<div id="aips-afl-modal" class="aips-modal aips-is-hidden" role="dialog" aria-modal="true" aria-labelledby="aips-afl-modal-title">
	<div class="aips-modal-overlay"></div>
	<div class="aips-modal-content aips-modal-large">
		<div class="aips-modal-header">
			<h2 id="aips-afl-modal-title" class="aips-modal-title"><?php esc_html_e( 'Affiliate Link Mapping', 'ai-post-scheduler' ); ?></h2>
			<button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e( 'Close', 'ai-post-scheduler' ); ?>">&times;</button>
		</div>
		<div class="aips-modal-body">
			<input type="hidden" id="aips-afl-id" value="">
			<input type="hidden" id="aips-afl-original-url" value="">

			<!-- Basic Fields -->
			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-tag"><?php esc_html_e( 'Tag / Offer Key', 'ai-post-scheduler' ); ?> <span class="required">*</span></label>
				<input type="text" id="aips-afl-tag" class="aips-form-input" placeholder="<?php esc_attr_e( 'e.g. VPS, Namecheap, Hosting', 'ai-post-scheduler' ); ?>">
				<p class="aips-form-help"><?php esc_html_e( 'Primary tag name to match (case-insensitive).', 'ai-post-scheduler' ); ?></p>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-label"><?php esc_html_e( 'Label / Provider Name', 'ai-post-scheduler' ); ?></label>
				<input type="text" id="aips-afl-label" class="aips-form-input" placeholder="<?php esc_attr_e( 'e.g. Namecheap VPS & Hosting', 'ai-post-scheduler' ); ?>">
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-url"><?php esc_html_e( 'Affiliate Destination URL', 'ai-post-scheduler' ); ?> <span class="required">*</span></label>
				<input type="url" id="aips-afl-url" class="aips-form-input" placeholder="https://…">
				<p class="aips-form-help"><?php esc_html_e( 'Full tracking / referral URL including affiliate parameters.', 'ai-post-scheduler' ); ?></p>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-keywords"><?php esc_html_e( 'Keywords / Semantic Matches', 'ai-post-scheduler' ); ?></label>
				<input type="text" id="aips-afl-keywords" class="aips-form-input" placeholder="<?php esc_attr_e( 'e.g. web hosting, cloud server, vps hosting, cheap domains', 'ai-post-scheduler' ); ?>">
				<p class="aips-form-help"><?php esc_html_e( 'Comma-separated keywords used for relevance scoring and semantic offer matching.', 'ai-post-scheduler' ); ?></p>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-categories"><?php esc_html_e( 'Target Categories', 'ai-post-scheduler' ); ?></label>
				<select id="aips-afl-categories" class="aips-form-select aips-afl-categories-select" multiple size="4">
					<?php foreach ( $aips_all_categories as $cat ) : ?>
						<option value="<?php echo esc_attr( $cat->term_id ); ?>"><?php echo esc_html( $cat->name ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="aips-form-help"><?php esc_html_e( 'Select categories to restrict this offer to (hold Ctrl / Cmd to multi-select). Leave unselected to apply to all categories.', 'ai-post-scheduler' ); ?></p>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-prompt-guidance"><?php esc_html_e( 'Prompt Guidance / Instructions', 'ai-post-scheduler' ); ?></label>
				<textarea id="aips-afl-prompt-guidance" class="aips-form-input" rows="3" placeholder="<?php esc_attr_e( 'e.g. Naturally highlight their 99.9% uptime guarantee and 24/7 support when recommending.', 'ai-post-scheduler' ); ?>"></textarea>
				<p class="aips-form-help"><?php esc_html_e( 'Specific talking points instructed to the AI model during generation-time prompt assembly.', 'ai-post-scheduler' ); ?></p>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label aips-toggle-label">
					<input type="checkbox" id="aips-afl-enabled" checked>
					<?php esc_html_e( 'Enabled', 'ai-post-scheduler' ); ?>
				</label>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label aips-toggle-label">
					<input type="checkbox" id="aips-afl-fallback">
					<?php esc_html_e( 'Use as Global Fallback Offer', 'ai-post-scheduler' ); ?>
				</label>
				<p class="aips-form-help"><?php esc_html_e( 'If enabled, this offer can be chosen when no specific tag or category match is found.', 'ai-post-scheduler' ); ?></p>
			</div>

			<!-- Offer expiry (issue #2480): stored in UTC, entered in site time -->
			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-expires-at"><?php esc_html_e( 'Expires', 'ai-post-scheduler' ); ?></label>
				<input type="datetime-local" id="aips-afl-expires-at" class="aips-form-input" step="60">
				<p class="aips-form-help">
					<?php
					printf(
						/* translators: %s: site timezone, e.g. "America/New_York" or "UTC+2". */
						esc_html__( 'Optional. After this date and time (%s) the offer is no longer added to new or existing posts. Leave empty for an offer that never expires.', 'ai-post-scheduler' ),
						esc_html( wp_timezone_string() )
					);
					?>
				</p>
				<p id="aips-afl-expiry-status" class="aips-notice aips-notice-warning aips-is-hidden" role="status"></p>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-fallback-offer"><?php esc_html_e( 'Fallback Offer After Expiry', 'ai-post-scheduler' ); ?></label>
				<select id="aips-afl-fallback-offer" class="aips-form-select">
					<option value=""><?php esc_html_e( 'None', 'ai-post-scheduler' ); ?></option>
				</select>
				<p class="aips-form-help"><?php esc_html_e( 'Optional. Once this offer expires, posts that carry it switch to this offer. It must be an enabled offer, and its own fallback chain cannot lead back to this one.', 'ai-post-scheduler' ); ?></p>
			</div>

			<hr class="aips-divider">

			<!-- Monetization v2: promo code, preferred anchors, injection mode, cloak -->
			<h3 class="aips-heading-sm aips-mb-md"><?php esc_html_e( 'Monetization & Attribution', 'ai-post-scheduler' ); ?></h3>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-promo-code"><?php esc_html_e( 'Promo Code', 'ai-post-scheduler' ); ?></label>
				<input type="text" id="aips-afl-promo-code" class="aips-form-input" placeholder="<?php esc_attr_e( 'e.g. RN3005', 'ai-post-scheduler' ); ?>">
				<p class="aips-form-help"><?php esc_html_e( 'Optional. The AI may mention this code next to the offer; it is not appended to the destination URL automatically.', 'ai-post-scheduler' ); ?></p>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-preferred-anchors"><?php esc_html_e( 'Preferred Anchor Phrases', 'ai-post-scheduler' ); ?></label>
				<input type="text" id="aips-afl-preferred-anchors" class="aips-form-input" placeholder="<?php esc_attr_e( 'e.g. grab the deal, get started today', 'ai-post-scheduler' ); ?>">
				<p class="aips-form-help"><?php esc_html_e( 'Comma-separated 2-5 word phrases the AI should prefer for the link anchor text, instead of generic phrasing.', 'ai-post-scheduler' ); ?></p>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-injection-mode"><?php esc_html_e( 'Injection Mode', 'ai-post-scheduler' ); ?></label>
				<select id="aips-afl-injection-mode" class="aips-form-select">
					<option value="hybrid"><?php esc_html_e( 'Hybrid — AI in-text injection with a deterministic CTA fallback', 'ai-post-scheduler' ); ?></option>
					<option value="ai_only"><?php esc_html_e( 'AI Only — no fallback block if the AI omits the link', 'ai-post-scheduler' ); ?></option>
					<option value="fallback_only"><?php esc_html_e( 'Fallback Only — deterministic CTA block, no AI in-text injection', 'ai-post-scheduler' ); ?></option>
				</select>
				<p class="aips-form-help"><?php esc_html_e( 'Governs how this offer is placed during generation. Separate from the legacy "Use AI in-content injection" toggle below, which only controls whether the prompt builder attempts in-text injection at all.', 'ai-post-scheduler' ); ?></p>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-cloak-slug"><?php esc_html_e( 'Cloak Slug', 'ai-post-scheduler' ); ?></label>
				<div class="aips-input-row">
					<input type="text" id="aips-afl-cloak-slug" class="aips-form-input" placeholder="<?php esc_attr_e( 'e.g. namecheap-vps', 'ai-post-scheduler' ); ?>" data-cloak-base="<?php echo esc_attr( home_url( AIPS_Cloak_Redirect_Service::PATH_PREFIX ) ); ?>">
					<button type="button" id="aips-afl-cloak-copy-btn" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Copy', 'ai-post-scheduler' ); ?></button>
				</div>
				<p class="aips-form-help">
					<?php esc_html_e( 'Internal redirect the AI and CTA block use instead of the raw affiliate URL, so destination changes do not require rewriting old posts. Leave blank to generate one from the tag when saving.', 'ai-post-scheduler' ); ?>
					<br>
					<code id="aips-afl-cloak-preview"></code>
				</p>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label"><?php esc_html_e( 'FTC Disclosure (site-wide setting)', 'ai-post-scheduler' ); ?></label>
				<?php if ( $aips_disclosure_enabled ) : ?>
					<div class="aips-notice aips-notice-info aips-ftc-disclosure-preview"><?php echo wp_kses_post( $aips_disclosure_text ); ?></div>
					<p class="aips-form-help">
						<?php
						printf(
							/* translators: %s: disclosure placement, e.g. "Top of Post" */
							esc_html__( 'Shown at: %s. This banner applies site-wide to every post with an affiliate link, not per-offer.', 'ai-post-scheduler' ),
							'bottom' === $aips_disclosure_position ? esc_html__( 'Bottom of Post', 'ai-post-scheduler' ) : esc_html__( 'Top of Post', 'ai-post-scheduler' )
						);
						?>
					</p>
				<?php else : ?>
					<p class="aips-form-help">
						<?php esc_html_e( 'The automated FTC disclosure banner is currently disabled site-wide.', 'ai-post-scheduler' ); ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=aips-settings&tab=settings-monetization' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Enable it in Settings', 'ai-post-scheduler' ); ?></a>
					</p>
				<?php endif; ?>
			</div>

			<hr class="aips-divider">

			<!-- CTA Configuration -->
			<h3 class="aips-heading-sm aips-mb-md"><?php esc_html_e( 'CTA Block Configuration (Optional Fallback / Append)', 'ai-post-scheduler' ); ?></h3>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-cta-html"><?php esc_html_e( 'CTA HTML', 'ai-post-scheduler' ); ?></label>
				<textarea id="aips-afl-cta-html" class="aips-form-input" rows="3" placeholder="<?php esc_attr_e( '<p>Check out <a href="{{affiliate_url}}">this deal</a>.</p>', 'ai-post-scheduler' ); ?>"></textarea>
				<p class="aips-form-help"><?php esc_html_e( 'Use {{affiliate_url}} as the placeholder for the affiliate URL.', 'ai-post-scheduler' ); ?></p>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-cta-position"><?php esc_html_e( 'Insertion Position', 'ai-post-scheduler' ); ?></label>
				<select id="aips-afl-cta-position" class="aips-form-select">
					<option value="append"><?php esc_html_e( 'Append to post', 'ai-post-scheduler' ); ?></option>
					<option value="prepend"><?php esc_html_e( 'Prepend to post', 'ai-post-scheduler' ); ?></option>
					<option value="after_heading"><?php esc_html_e( 'After heading', 'ai-post-scheduler' ); ?></option>
					<option value="after_text"><?php esc_html_e( 'After text snippet', 'ai-post-scheduler' ); ?></option>
				</select>
			</div>

			<div class="aips-form-group aips-is-hidden" id="aips-afl-heading-group">
				<label class="aips-form-label" for="aips-afl-cta-heading"><?php esc_html_e( 'Heading Text to Match', 'ai-post-scheduler' ); ?></label>
				<input type="text" id="aips-afl-cta-heading" class="aips-form-input" placeholder="<?php esc_attr_e( 'e.g. Getting Started', 'ai-post-scheduler' ); ?>">
				<p class="aips-form-help"><?php esc_html_e( 'CTA will be inserted after the first heading that contains this text (case-insensitive).', 'ai-post-scheduler' ); ?></p>
			</div>

			<div class="aips-form-group aips-is-hidden" id="aips-afl-text-group">
				<label class="aips-form-label" for="aips-afl-cta-match-text"><?php esc_html_e( 'Text Snippet to Match', 'ai-post-scheduler' ); ?></label>
				<input type="text" id="aips-afl-cta-match-text" class="aips-form-input" placeholder="<?php esc_attr_e( 'e.g. In conclusion', 'ai-post-scheduler' ); ?>">
				<p class="aips-form-help"><?php esc_html_e( 'CTA will be inserted after each occurrence of this text (case-insensitive).', 'ai-post-scheduler' ); ?></p>
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label" for="aips-afl-max-insertions"><?php esc_html_e( 'Max Insertions per Post', 'ai-post-scheduler' ); ?></label>
				<input type="number" id="aips-afl-max-insertions" class="aips-form-input aips-w-xs" value="1" min="1" max="20">
			</div>

			<div class="aips-form-group">
				<label class="aips-form-label aips-toggle-label">
					<input type="checkbox" id="aips-afl-ai-injection" checked>
					<?php esc_html_e( 'Use AI in-content injection', 'ai-post-scheduler' ); ?>
				</label>
				<p class="aips-form-help"><?php esc_html_e( 'Instruct the AI prompt builder to embed natural in-text hyperlinks during generation.', 'ai-post-scheduler' ); ?></p>
			</div>

			<div class="aips-form-group">
				<button type="button" id="aips-afl-cta-preview-btn" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Preview CTA', 'ai-post-scheduler' ); ?></button>
				<div id="aips-afl-cta-preview" class="aips-cta-preview aips-is-hidden"></div>
			</div>
		</div>
		<div class="aips-modal-footer">
			<button type="button" class="aips-btn aips-btn-ghost aips-modal-close"><?php esc_html_e( 'Cancel', 'ai-post-scheduler' ); ?></button>
			<button type="button" id="aips-afl-save-btn" class="aips-btn aips-btn-primary"><?php esc_html_e( 'Save Mapping', 'ai-post-scheduler' ); ?></button>
		</div>
	</div>
</div>

<!-- URL Change Replacement Confirmation Modal -->
<div id="aips-afl-replace-modal" class="aips-modal aips-is-hidden" role="dialog" aria-modal="true" aria-labelledby="aips-afl-replace-title">
	<div class="aips-modal-overlay"></div>
	<div class="aips-modal-content aips-modal-large aips-afl-replace-modal-content">
		<div class="aips-modal-header">
			<h2 id="aips-afl-replace-title" class="aips-modal-title"><?php esc_html_e( 'Update Existing Published Posts?', 'ai-post-scheduler' ); ?></h2>
			<button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e( 'Close', 'ai-post-scheduler' ); ?>">&times;</button>
		</div>
		<div class="aips-modal-body">
			<p id="aips-afl-replace-message" class="aips-afl-replace-message"></p>
			<div class="aips-notice aips-notice-info aips-afl-replace-notice">
				<p class="aips-afl-replace-notice-text"><?php esc_html_e( 'A background process will update published post content and the link index without interrupting site visitors.', 'ai-post-scheduler' ); ?></p>
			</div>
		</div>
		<div class="aips-modal-footer">
			<button type="button" id="aips-afl-replace-skip-btn" class="aips-btn aips-btn-secondary"><?php esc_html_e( 'No, Save Offer Only', 'ai-post-scheduler' ); ?></button>
			<button type="button" id="aips-afl-replace-confirm-btn" class="aips-btn aips-btn-primary"><?php esc_html_e( 'Yes, Update All Posts', 'ai-post-scheduler' ); ?></button>
		</div>
	</div>
</div>

<!-- Associated Posts Modal -->
<div id="aips-afl-posts-modal" class="aips-modal aips-is-hidden" role="dialog" aria-modal="true" aria-labelledby="aips-afl-posts-title">
	<div class="aips-modal-overlay"></div>
	<div class="aips-modal-content">
		<div class="aips-modal-header">
			<h2 id="aips-afl-posts-title" class="aips-modal-title"><?php esc_html_e( 'Associated Posts', 'ai-post-scheduler' ); ?></h2>
			<button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e( 'Close', 'ai-post-scheduler' ); ?>">&times;</button>
		</div>
		<div class="aips-modal-body">
			<input type="hidden" id="aips-afl-posts-offer-id" value="">
			<input type="hidden" id="aips-afl-posts-page" value="1">
			<div id="aips-afl-posts-loading" class="aips-afl-posts-loading aips-is-hidden"><?php esc_html_e( 'Loading…', 'ai-post-scheduler' ); ?></div>
			<div id="aips-afl-posts-empty" class="aips-empty-state aips-is-hidden"><p><?php esc_html_e( 'No posts currently have this offer injected.', 'ai-post-scheduler' ); ?></p></div>
			<div id="aips-afl-posts-error" class="aips-notice aips-notice-error aips-is-hidden"></div>
			<table class="aips-table aips-is-hidden" id="aips-afl-posts-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Title', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Status', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Date', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Links', 'ai-post-scheduler' ); ?></th>
					</tr>
				</thead>
				<tbody id="aips-afl-posts-tbody"></tbody>
			</table>
			<div class="aips-panel-footer aips-is-hidden" id="aips-afl-posts-pagination">
				<div class="aips-pagination">
					<button type="button" id="aips-afl-posts-prev" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( '&laquo; Prev', 'ai-post-scheduler' ); ?></button>
					<span id="aips-afl-posts-page-info" class="aips-page-info"></span>
					<button type="button" id="aips-afl-posts-next" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Next &raquo;', 'ai-post-scheduler' ); ?></button>
				</div>
			</div>
		</div>
		<div class="aips-modal-footer">
			<button type="button" class="aips-btn aips-btn-ghost aips-modal-close"><?php esc_html_e( 'Close', 'ai-post-scheduler' ); ?></button>
		</div>
	</div>
</div>

<!-- Orphaned Offer References Modal -->
<div id="aips-afl-orphans-modal" class="aips-modal aips-is-hidden" role="dialog" aria-modal="true" aria-labelledby="aips-afl-orphans-title">
	<div class="aips-modal-overlay"></div>
	<div class="aips-modal-content aips-modal-large">
		<div class="aips-modal-header">
			<h2 id="aips-afl-orphans-title" class="aips-modal-title"><?php esc_html_e( 'Orphaned Offer References', 'ai-post-scheduler' ); ?></h2>
			<button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e( 'Close', 'ai-post-scheduler' ); ?>">&times;</button>
		</div>
		<div class="aips-modal-body">
			<p class="aips-form-help"><?php esc_html_e( 'These posts still reference an affiliate offer that has since been deleted. Pick a replacement offer for each missing offer ID to repoint every affected post at once, or leave it as-is.', 'ai-post-scheduler' ); ?></p>
			<div id="aips-afl-orphans-loading"><?php esc_html_e( 'Scanning…', 'ai-post-scheduler' ); ?></div>
			<div id="aips-afl-orphans-empty" class="aips-empty-state aips-is-hidden"><p><?php esc_html_e( 'No orphaned offer references found.', 'ai-post-scheduler' ); ?></p></div>
			<div id="aips-afl-orphans-error" class="aips-notice aips-notice-error aips-is-hidden"></div>
			<table class="aips-table aips-is-hidden" id="aips-afl-orphans-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Missing Offer ID', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Affected Posts', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Replace With', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Action', 'ai-post-scheduler' ); ?></th>
					</tr>
				</thead>
				<tbody id="aips-afl-orphans-tbody"></tbody>
			</table>
		</div>
		<div class="aips-modal-footer">
			<button type="button" class="aips-btn aips-btn-ghost aips-modal-close"><?php esc_html_e( 'Close', 'ai-post-scheduler' ); ?></button>
		</div>
	</div>
</div>

<?php include AIPS_PLUGIN_DIR . 'templates/admin/partials/monetization-analytics.php'; ?>

<script type="text/javascript">
(function($) {
	'use strict';

	var aflState = {
		activeView: 'offers',
		page: 1,
		perPage: 20,
		totalPages: 1,
		search: '',
	};

	var sugState = {
		page: 1,
		perPage: 20,
		totalPages: 1,
		status: 'pending',
	};

	var pendingSavePayload = null;
	var nonce = '<?php echo esc_js( wp_create_nonce( 'aips_ajax_nonce' ) ); ?>';

	function aflRequest(action, data, cb) {
		$.post(ajaxurl, $.extend({ action: action, nonce: nonce }, data), cb).fail(function() {
			alert('<?php echo esc_js( __( 'Request failed. Please try again.', 'ai-post-scheduler' ) ); ?>');
		});
	}

	// View switching
	$(document).on('click', '.aips-afl-view-tab', function() {
		var view = $(this).data('view');
		$('.aips-afl-view-tab').removeClass('aips-btn-primary').addClass('aips-btn-secondary');
		$(this).removeClass('aips-btn-secondary').addClass('aips-btn-primary');
		aflState.activeView = view;

		// Every Monetization sub-view is a .aips-monetization-view panel with a
		// matching data-view. Views other than offers and suggestions live in
		// their own partials and scripts, and load on the event below.
		// .aips-is-hidden is display:none !important, so toggle the class
		// rather than calling .show()/.hide().
		$('.aips-monetization-view').addClass('aips-is-hidden');
		$('.aips-monetization-view[data-view="' + view + '"]').removeClass('aips-is-hidden');
		$('#aips-afl-suggestions-top-actions').toggleClass('aips-is-hidden', view !== 'suggestions');
		$('#aips-afl-add-btn').toggleClass('aips-is-hidden', view !== 'offers');

		if (view === 'offers') {
			loadList();
		} else if (view === 'suggestions') {
			loadSuggestions();
		}

		$(document).trigger('aips:monetization:view', [view]);
	});

	function loadList() {
		$('#aips-afl-tbody').html('<tr><td colspan="8"><span class="spinner is-active aips-afl-spinner"></span><?php echo esc_js( __( 'Loading…', 'ai-post-scheduler' ) ); ?></td></tr>');
		aflRequest('aips_affiliate_links_list', { page: aflState.page, per_page: aflState.perPage, search: aflState.search }, function(res) {
			if (!res.success) { return; }
			var d = res.data;
			aflState.totalPages = d.total_pages || 1;
			renderRows(d.items || []);
			renderPagination(d.page, d.total_pages, d.total);
		});
	}

	var positionLabels = {
		append: '<?php echo esc_js( __( 'Append', 'ai-post-scheduler' ) ); ?>',
		prepend: '<?php echo esc_js( __( 'Prepend', 'ai-post-scheduler' ) ); ?>',
		after_heading: '<?php echo esc_js( __( 'After Heading', 'ai-post-scheduler' ) ); ?>',
		after_text: '<?php echo esc_js( __( 'After Text', 'ai-post-scheduler' ) ); ?>',
	};

	function renderRows(items) {
		var tbody = $('#aips-afl-tbody');
		var table = $('#aips-afl-table');
		var emptyState = $('#aips-afl-empty-state');
		var searchEmptyState = $('#aips-afl-search-empty-state');

		if (!items.length) {
			table.hide();
			tbody.empty();
			if (aflState.search && aflState.search.trim().length > 0) {
				emptyState.hide();
				searchEmptyState.show();
			} else {
				searchEmptyState.hide();
				emptyState.show();
			}
			return;
		}

		table.show();
		emptyState.hide();
		searchEmptyState.hide();

		var rows = items.map(function(item) {
			var enabledToggle = '<label class="aips-toggle" title="<?php echo esc_js( __( 'Toggle enabled', 'ai-post-scheduler' ) ); ?>">'
				+ '<input type="checkbox" class="aips-afl-toggle" data-id="' + item.id + '"' + (item.enabled == 1 ? ' checked' : '') + ' aria-label="<?php echo esc_js( __( 'Toggle enabled', 'ai-post-scheduler' ) ); ?>">'
				+ '<span class="screen-reader-text"><?php echo esc_js( __( 'Toggle enabled', 'ai-post-scheduler' ) ); ?></span>'
				+ '<span class="aips-toggle-slider"></span></label>';

			var aiIcon = item.use_ai_injection == 1
				? '<span class="dashicons dashicons-yes-alt aips-text-success" title="<?php echo esc_js( __( 'AI injection enabled', 'ai-post-scheduler' ) ); ?>"></span>'
				: '<span class="aips-text-muted">—</span>';

			var fallbackBadge = item.is_global_fallback == 1
				? ' <span class="aips-badge aips-badge-info aips-afl-badge-sm"><?php echo esc_js( __( 'Fallback', 'ai-post-scheduler' ) ); ?></span>'
				: '';

			var expiryBadge = '';
			if (item.is_expired) {
				expiryBadge = ' <span class="aips-badge aips-badge-warning aips-afl-badge-sm" title="' + $('<span>').text(item.expires_at_display || '').html() + '"><?php echo esc_js( __( 'Expired', 'ai-post-scheduler' ) ); ?></span>';
			} else if (item.expires_at_display) {
				expiryBadge = ' <span class="aips-badge aips-badge-neutral aips-afl-badge-sm">' + $('<span>').text('<?php echo esc_js( __( 'Expires %s', 'ai-post-scheduler' ) ); ?>'.replace('%s', item.expires_at_display)).html() + '</span>';
			}

			var keywordsSnippet = item.keywords ? item.keywords : '—';
			if (keywordsSnippet.length > 25) {
				keywordsSnippet = keywordsSnippet.substring(0, 25) + '…';
			}

			var shortUrl = item.affiliate_url.length > 35 ? item.affiliate_url.substring(0, 35) + '…' : item.affiliate_url;
			return '<tr data-id="' + Number(item.id) + '">'
				+ '<td><code>' + $('<span>').text('#' + item.tag).html() + '</code>' + fallbackBadge + expiryBadge + '</td>'
				+ '<td><strong>' + $('<span>').text(item.label || item.tag).html() + '</strong></td>'
				+ '<td><a href="' + $('<span>').text(AIPS.Utilities.sanitizeUrl(item.affiliate_url)).html() + '" target="_blank" rel="noopener">' + $('<span>').text(shortUrl).html() + '</a></td>'
				+ '<td class="aips-text-muted aips-afl-keywords-cell">' + $('<span>').text(keywordsSnippet).html() + '</td>'
				+ '<td>' + (positionLabels[item.cta_position] || $('<span>').text(item.cta_position || '').html()) + '</td>'
				+ '<td class="aips-afl-center-cell">' + aiIcon + '</td>'
				+ '<td>' + enabledToggle + '</td>'
				+ '<td>'
					+ '<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-afl-edit-btn" data-id="' + Number(item.id) + '"><?php echo esc_js( __( 'Edit', 'ai-post-scheduler' ) ); ?></button> '
					+ '<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-afl-posts-btn" data-id="' + Number(item.id) + '" data-label="' + $('<span>').text(item.label || item.tag).html() + '"><?php echo esc_js( __( 'Posts', 'ai-post-scheduler' ) ); ?></button> '
					+ '<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-afl-offer-stats-btn" data-offer-id="' + Number(item.id) + '" data-offer-name="' + AIPS.Templates.escape(item.label || item.tag) + '"><?php echo esc_js( __( 'Stats', 'ai-post-scheduler' ) ); ?></button> '
					+ '<button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-btn-danger aips-afl-delete-btn" data-id="' + Number(item.id) + '"><?php echo esc_js( __( 'Delete', 'ai-post-scheduler' ) ); ?></button>'
				+ '</td>'
			+ '</tr>';
		});
		tbody.html(rows.join(''));
	}

	function renderPagination(page, totalPages, total) {
		var pag = $('#aips-afl-pagination');
		if (totalPages <= 1) { pag.hide(); return; }
		pag.show();
		$('#aips-afl-page-info').text('<?php echo esc_js( __( 'Page', 'ai-post-scheduler' ) ); ?> ' + page + ' <?php echo esc_js( __( 'of', 'ai-post-scheduler' ) ); ?> ' + totalPages + ' (' + total + ')');
		$('#aips-afl-prev').prop('disabled', page <= 1);
		$('#aips-afl-next').prop('disabled', page >= totalPages);
	}

	function openModal(item) {
		var isEdit = !!item;
		$('#aips-afl-modal-title').text(isEdit ? '<?php echo esc_js( __( 'Edit Mapping', 'ai-post-scheduler' ) ); ?>' : '<?php echo esc_js( __( 'Add Mapping', 'ai-post-scheduler' ) ); ?>');
		$('#aips-afl-id').val(isEdit ? item.id : '');
		$('#aips-afl-original-url').val(isEdit ? item.affiliate_url : '');
		$('#aips-afl-tag').val(isEdit ? item.tag : '');
		$('#aips-afl-label').val(isEdit ? item.label : '');
		$('#aips-afl-url').val(isEdit ? item.affiliate_url : '');
		$('#aips-afl-keywords').val(isEdit ? (item.keywords || '') : '');
		$('#aips-afl-prompt-guidance').val(isEdit ? (item.prompt_guidance || '') : '');
		$('#aips-afl-fallback').prop('checked', isEdit && item.is_global_fallback == 1);
		$('#aips-afl-enabled').prop('checked', !isEdit || item.enabled == 1);

		// Categories
		$('#aips-afl-categories option').prop('selected', false);
		if (isEdit && item.category_ids) {
			var catIds = [];
			try {
				catIds = JSON.parse(item.category_ids || '[]');
			} catch (e) {
				catIds = (item.category_ids || '').split(',').map(function(s) { return s.trim(); }).filter(Boolean);
			}
			catIds.forEach(function(cid) {
				$('#aips-afl-categories option[value="' + cid + '"]').prop('selected', true);
			});
		}

		$('#aips-afl-cta-html').val(isEdit ? item.cta_html : '');
		$('#aips-afl-cta-position').val(isEdit ? item.cta_position : 'append').trigger('change');
		$('#aips-afl-cta-heading').val(isEdit ? item.cta_heading : '');
		$('#aips-afl-cta-match-text').val(isEdit ? item.cta_match_text : '');
		$('#aips-afl-max-insertions').val(isEdit ? item.cta_max_insertions : 1);
		$('#aips-afl-ai-injection').prop('checked', !isEdit || item.use_ai_injection == 1);

		$('#aips-afl-promo-code').val(isEdit ? (item.promo_code || '') : '');
		$('#aips-afl-preferred-anchors').val(isEdit ? (item.preferred_anchors || '') : '');
		$('#aips-afl-injection-mode').val(isEdit && item.injection_mode ? item.injection_mode : 'hybrid');
		$('#aips-afl-cloak-slug').val(isEdit ? (item.cloak_slug || '') : '');
		updateCloakPreview();

		// Offer expiry (#2480). The API returns site time as 'Y-m-d H:i';
		// a datetime-local input wants 'Y-m-dTH:i'.
		var expiresValue = isEdit && item.expires_at_site ? String(item.expires_at_site).replace(' ', 'T') : '';
		$('#aips-afl-expires-at').val(expiresValue).data('original', expiresValue);
		if (isEdit && item.is_expired) {
			$('#aips-afl-expiry-status')
				.text('<?php echo esc_js( __( 'This offer expired on %s and is no longer being added to posts.', 'ai-post-scheduler' ) ); ?>'.replace('%s', item.expires_at_display || item.expires_at_site))
				.removeClass('aips-is-hidden');
		} else {
			$('#aips-afl-expiry-status').addClass('aips-is-hidden').text('');
		}
		loadFallbackOfferOptions(isEdit ? Number(item.id) : 0, isEdit ? Number(item.fallback_offer_id || 0) : 0);
		$('#aips-afl-cta-preview').addClass('aips-is-hidden').empty();

		$('#aips-afl-modal').removeClass('aips-is-hidden').show();
		$('#aips-afl-tag').focus();
	}

	var fallbackOptionsSeq = 0;

	/**
	 * Fill the "Fallback Offer After Expiry" select with every other offer.
	 *
	 * Pages through aips_affiliate_links_list (100 per page, at most 10
	 * pages). Disabled offers are listed but cannot be picked, because the
	 * server rejects them. A saved fallback that is missing from the list
	 * stays selected as "#ID" so saving the form does not clear it.
	 *
	 * @param {number} currentId  Offer being edited (0 when adding).
	 * @param {number} selectedId Saved fallback offer ID (0 for none).
	 */
	function loadFallbackOfferOptions(currentId, selectedId) {
		var seq = ++fallbackOptionsSeq;
		var select = $('#aips-afl-fallback-offer');
		var options = [];
		var maxPages = 10;

		select.find('option').not('[value=""]').remove();
		select.val('').prop('disabled', true).data('original', selectedId ? String(selectedId) : '');

		function finish() {
			if (seq !== fallbackOptionsSeq) { return; }
			var found = false;
			options.forEach(function(item) {
				var id = Number(item.id);
				if (!id || id === currentId) { return; }
				var text = item.label ? item.label + ' (#' + item.tag + ')' : '#' + (item.tag || id);
				if (item.enabled != 1) {
					text += ' — <?php echo esc_js( __( 'disabled', 'ai-post-scheduler' ) ); ?>';
				} else if (item.is_expired) {
					text += ' — <?php echo esc_js( __( 'expired', 'ai-post-scheduler' ) ); ?>';
				}
				var option = $('<option>').val(String(id)).text(text);
				if (item.enabled != 1 && id !== selectedId) {
					option.prop('disabled', true);
				}
				if (id === selectedId) { found = true; }
				select.append(option);
			});
			if (selectedId && !found) {
				select.append($('<option>').val(String(selectedId)).text('#' + selectedId + ' — <?php echo esc_js( __( 'not found', 'ai-post-scheduler' ) ); ?>'));
			}
			select.val(selectedId ? String(selectedId) : '').prop('disabled', false);
		}

		function loadPage(page) {
			aflRequest('aips_affiliate_links_list', { page: page, per_page: 100, search: '' }, function(res) {
				if (seq !== fallbackOptionsSeq) { return; }
				if (!res.success) { finish(); return; }
				options = options.concat(res.data.items || []);
				if (page < (res.data.total_pages || 1) && page < maxPages) {
					loadPage(page + 1);
					return;
				}
				finish();
			});
		}

		loadPage(1);
	}

	function updateCloakPreview() {
		var slugField = $('#aips-afl-cloak-slug');
		var slug = (slugField.val() || '').trim();
		var preview = $('#aips-afl-cloak-preview');
		if (!slug) { preview.text(''); return; }
		preview.text(slugField.data('cloak-base') + slug);
	}

	$(document).on('input', '#aips-afl-cloak-slug', updateCloakPreview);

	$(document).on('click', '#aips-afl-cloak-copy-btn', function() {
		var slug = ($('#aips-afl-cloak-slug').val() || '').trim();
		if (!slug) { return; }
		var url = $('#aips-afl-cloak-slug').data('cloak-base') + slug;
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(url);
		} else {
			var tmp = $('<input>').val(url).appendTo('body').select();
			document.execCommand('copy');
			tmp.remove();
		}
		if (window.AIPS && AIPS.Utilities && AIPS.Utilities.showToast) {
			AIPS.Utilities.showToast('<?php echo esc_js( __( 'Cloak URL copied.', 'ai-post-scheduler' ) ); ?>', 'success');
		}
	});

	$(document).on('click', '#aips-afl-cta-preview-btn', function() {
		var panel = $('#aips-afl-cta-preview');
		if (!panel.hasClass('aips-is-hidden')) { panel.addClass('aips-is-hidden'); return; }

		var html = $('#aips-afl-cta-html').val() || '';
		var slug = ($('#aips-afl-cloak-slug').val() || '').trim();
		var destination = slug ? ($('#aips-afl-cloak-slug').data('cloak-base') + slug) : ($('#aips-afl-url').val() || '#');
		html = html.split('{{affiliate_url}}').join(destination);

		if (!html.trim()) {
			panel.text('<?php echo esc_js( __( 'No CTA HTML configured.', 'ai-post-scheduler' ) ); ?>');
		} else {
			// Admin-authored CTA HTML, same trust boundary as the textarea it came from.
			panel.html(html);
		}
		panel.removeClass('aips-is-hidden');
	});

	function closeModal() {
		$('#aips-afl-modal').addClass('aips-is-hidden');
		$('#aips-afl-replace-modal').addClass('aips-is-hidden');
		$('#aips-afl-posts-modal').addClass('aips-is-hidden');
		$('#aips-afl-orphans-modal').addClass('aips-is-hidden');
	}

	var AFL_POSTS_PER_PAGE = 20;

	function loadOfferPosts(offerId, page) {
		$('#aips-afl-posts-page').val(page);
		$('#aips-afl-posts-loading').removeClass('aips-is-hidden');
		$('#aips-afl-posts-error, #aips-afl-posts-empty, #aips-afl-posts-table, #aips-afl-posts-pagination').addClass('aips-is-hidden');

		aflRequest('aips_affiliate_offer_posts', { offer_id: offerId, page: page, per_page: AFL_POSTS_PER_PAGE }, function(res) {
			$('#aips-afl-posts-loading').addClass('aips-is-hidden');

			if (!res.success) {
				$('#aips-afl-posts-error').text(res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Failed to load associated posts.', 'ai-post-scheduler' ) ); ?>').removeClass('aips-is-hidden');
				return;
			}

			var posts = res.data.posts || [];
			if (!posts.length) {
				$('#aips-afl-posts-empty').removeClass('aips-is-hidden');
				return;
			}

			var statusLabels = {
				publish: '<?php echo esc_js( __( 'Published', 'ai-post-scheduler' ) ); ?>',
				draft:   '<?php echo esc_js( __( 'Draft', 'ai-post-scheduler' ) ); ?>',
				future:  '<?php echo esc_js( __( 'Scheduled', 'ai-post-scheduler' ) ); ?>'
			};

			var rows = posts.map(function(p) {
				var title = $('<span>').text(p.post_title || '<?php echo esc_js( __( '(no title)', 'ai-post-scheduler' ) ); ?>').html();
				var status = statusLabels[p.post_status] || $('<span>').text(p.post_status || '').html();
				var date = p.post_date ? $('<span>').text(p.post_date).html() : '—';
				var links = '';
				if (p.edit_link) {
					links += '<a href="' + $('<span>').text(p.edit_link).html() + '" target="_blank" rel="noopener"><?php echo esc_js( __( 'Edit', 'ai-post-scheduler' ) ); ?></a>';
				}
				if (p.view_link) {
					links += (links ? ' · ' : '') + '<a href="' + $('<span>').text(p.view_link).html() + '" target="_blank" rel="noopener"><?php echo esc_js( __( 'View', 'ai-post-scheduler' ) ); ?></a>';
				}
				return '<tr><td>' + title + '</td><td>' + status + '</td><td>' + date + '</td><td>' + (links || '—') + '</td></tr>';
			});
			$('#aips-afl-posts-tbody').html(rows.join(''));
			$('#aips-afl-posts-table').removeClass('aips-is-hidden');

			var totalPages = res.data.total_pages || 1;
			if (totalPages > 1) {
				$('#aips-afl-posts-page-info').text(
					'<?php echo esc_js( __( 'Page', 'ai-post-scheduler' ) ); ?> ' + page + ' <?php echo esc_js( __( 'of', 'ai-post-scheduler' ) ); ?> ' + totalPages + ' (' + res.data.total + ')'
				);
				$('#aips-afl-posts-prev').prop('disabled', page <= 1);
				$('#aips-afl-posts-next').prop('disabled', page >= totalPages);
				$('#aips-afl-posts-pagination').removeClass('aips-is-hidden');
			}
		});
	}

	$(document).on('click', '.aips-afl-posts-btn', function() {
		var id = $(this).data('id');
		var label = $(this).data('label') || '';
		$('#aips-afl-posts-offer-id').val(id);
		$('#aips-afl-posts-title').text('<?php echo esc_js( __( 'Associated Posts', 'ai-post-scheduler' ) ); ?>' + (label ? ' — ' + label : ''));
		$('#aips-afl-posts-modal').removeClass('aips-is-hidden').show();
		loadOfferPosts(id, 1);
	});

	$(document).on('click', '#aips-afl-posts-prev', function() {
		var page = Math.max(1, parseInt($('#aips-afl-posts-page').val(), 10) - 1);
		loadOfferPosts($('#aips-afl-posts-offer-id').val(), page);
	});

	$(document).on('click', '#aips-afl-posts-next', function() {
		var page = parseInt($('#aips-afl-posts-page').val(), 10) + 1;
		loadOfferPosts($('#aips-afl-posts-offer-id').val(), page);
	});

	// Orphaned Offer References (deleted-offer cleanup)
	var orphansOffersCache = null;

	function fetchAllOffersForDropdown(cb) {
		if (orphansOffersCache) { cb(orphansOffersCache); return; }
		aflRequest('aips_affiliate_links_list', { page: 1, per_page: 100 }, function(res) {
			orphansOffersCache = (res.success && res.data.items) ? res.data.items : [];
			cb(orphansOffersCache);
		});
	}

	function buildOfferOptionsHtml(offers) {
		var html = '<option value=""><?php echo esc_js( __( '— Select a replacement offer —', 'ai-post-scheduler' ) ); ?></option>';
		offers.forEach(function(o) {
			html += '<option value="' + Number(o.id) + '">#' + $('<span>').text(o.tag).html() + ' — ' + $('<span>').text(o.label || o.tag).html() + '</option>';
		});
		return html;
	}

	function loadOrphans() {
		$('#aips-afl-orphans-loading').show();
		$('#aips-afl-orphans-error, #aips-afl-orphans-empty, #aips-afl-orphans-table').addClass('aips-is-hidden');
		orphansOffersCache = null;

		aflRequest('aips_affiliate_orphans_scan', {}, function(res) {
			$('#aips-afl-orphans-loading').hide();

			if (!res.success) {
				$('#aips-afl-orphans-error').text(res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Failed to scan for orphaned offer references.', 'ai-post-scheduler' ) ); ?>').removeClass('aips-is-hidden');
				return;
			}

			var orphans = res.data.orphans || [];
			var byMissingId = {};
			orphans.forEach(function(row) {
				(row.missing_offer_ids || []).forEach(function(mid) {
					mid = Number(mid);
					if (!byMissingId[mid]) { byMissingId[mid] = { count: 0, titles: [] }; }
					byMissingId[mid].count++;
					byMissingId[mid].titles.push(row.post_title || ('#' + row.ID));
				});
			});

			var missingIds = Object.keys(byMissingId);
			if (!missingIds.length) {
				$('#aips-afl-orphans-empty').removeClass('aips-is-hidden');
				return;
			}

			fetchAllOffersForDropdown(function(offers) {
				var optionsHtml = buildOfferOptionsHtml(offers);
				var rows = missingIds.map(function(mid) {
					var info = byMissingId[mid];
					var titleList = $('<span>').text(info.titles.join(', ')).html();
					return '<tr data-missing-id="' + Number(mid) + '">'
						+ '<td><code>#' + Number(mid) + '</code></td>'
						+ '<td title="' + titleList + '">' + info.count + ' <?php echo esc_js( __( 'post(s)', 'ai-post-scheduler' ) ); ?></td>'
						+ '<td><select class="aips-form-select aips-afl-orphan-target-select">' + optionsHtml + '</select></td>'
						+ '<td><button type="button" class="aips-btn aips-btn-sm aips-btn-primary aips-afl-orphan-replace-btn" data-missing-id="' + Number(mid) + '" data-post-count="' + info.count + '" disabled><?php echo esc_js( __( 'Replace', 'ai-post-scheduler' ) ); ?></button></td>'
					+ '</tr>';
				});
				$('#aips-afl-orphans-tbody').html(rows.join(''));
				$('#aips-afl-orphans-table').removeClass('aips-is-hidden');
			});
		});
	}

	$(document).on('click', '#aips-afl-orphans-scan-btn', function() {
		$('#aips-afl-orphans-modal').removeClass('aips-is-hidden').show();
		loadOrphans();
	});

	$(document).on('change', '.aips-afl-orphan-target-select', function() {
		$(this).closest('tr').find('.aips-afl-orphan-replace-btn').prop('disabled', !$(this).val());
	});

	$(document).on('click', '.aips-afl-orphan-replace-btn', function() {
		var btn        = $(this);
		var row        = btn.closest('tr');
		var missingId  = btn.data('missing-id');
		var postCount  = btn.data('post-count');
		var targetSel  = row.find('.aips-afl-orphan-target-select');
		var targetId   = targetSel.val();
		if (!targetId) { return; }
		var targetLabel = targetSel.find('option:selected').text();

		/* translators: 1: number of affected posts, 2: the missing offer ID being replaced, 3: the chosen replacement offer's label */
		var confirmMsg = '<?php echo esc_js( __( 'This repoints the stored offer reference on %1$d post(s) that currently point to the deleted offer #%2$s, so they point to "%3$s" instead. It only updates the stored reference — it does not rewrite post content — and cannot be undone.', 'ai-post-scheduler' ) ); ?>'
			.replace('%1$d', postCount)
			.replace('%2$s', missingId)
			.replace('%3$s', targetLabel);

		AIPS.Utilities.confirm(
			confirmMsg,
			'<?php echo esc_js( __( 'Replace Missing Offer Reference?', 'ai-post-scheduler' ) ); ?>',
			[
				{ label: '<?php echo esc_js( __( 'Cancel', 'ai-post-scheduler' ) ); ?>', className: 'aips-btn aips-btn-secondary' },
				{ label: '<?php echo esc_js( __( 'Yes, Replace', 'ai-post-scheduler' ) ); ?>', className: 'aips-btn aips-btn-primary', action: function() {
					btn.prop('disabled', true).text('<?php echo esc_js( __( 'Replacing…', 'ai-post-scheduler' ) ); ?>');
					aflRequest('aips_affiliate_replace_offer', { source_offer_id: missingId, target_offer_id: targetId }, function(res) {
						if (res.success) {
							AIPS.Utilities.showToast(res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Offer reference replaced.', 'ai-post-scheduler' ) ); ?>', 'success');
							loadOrphans();
						} else {
							AIPS.Utilities.showToast(res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Replace failed.', 'ai-post-scheduler' ) ); ?>', 'error');
							btn.prop('disabled', false).text('<?php echo esc_js( __( 'Replace', 'ai-post-scheduler' ) ); ?>');
						}
					});
				} }
			]
		);
	});

	$(document).on('change', '#aips-afl-cta-position', function() {
		var val = $(this).val();
		$('#aips-afl-heading-group').toggle(val === 'after_heading');
		$('#aips-afl-text-group').toggle(val === 'after_text');
	});

	$(document).on('click', '#aips-afl-add-btn, #aips-afl-empty-add-btn', function() { openModal(null); });
	$(document).on('click', '.aips-modal-close, .aips-modal-overlay, .aips-modal-backdrop', closeModal);

	$(document).on('click', '.aips-afl-edit-btn', function() {
		var id = $(this).data('id');
		aflRequest('aips_affiliate_links_get', { id: id }, function(res) {
			if (res.success) { openModal(res.data.item); }
		});
	});

	$(document).on('click', '.aips-afl-delete-btn', function() {
		if (!confirm('<?php echo esc_js( __( 'Delete this mapping? This cannot be undone.', 'ai-post-scheduler' ) ); ?>')) { return; }
		var id = $(this).data('id');
		aflRequest('aips_affiliate_links_delete', { id: id }, function(res) {
			if (res.success) { loadList(); }
			else { alert(res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Delete failed.', 'ai-post-scheduler' ) ); ?>'); }
		});
	});

	$(document).on('change', '.aips-afl-toggle', function() {
		var id      = $(this).data('id');
		var enabled = $(this).is(':checked') ? 1 : 0;
		aflRequest('aips_affiliate_links_toggle', { id: id, enabled: enabled }, function(res) {
			if (!res.success) { loadList(); }
		});
	});

	function executeSaveOffer(data) {
		var btn = $('#aips-afl-save-btn').prop('disabled', true).text('<?php echo esc_js( __( 'Saving…', 'ai-post-scheduler' ) ); ?>');
		var action = data.id ? 'aips_affiliate_links_update' : 'aips_affiliate_links_create';
		aflRequest(action, data, function(res) {
			btn.prop('disabled', false).text('<?php echo esc_js( __( 'Save Mapping', 'ai-post-scheduler' ) ); ?>');
			if (res.success) {
				closeModal();
				loadList();
				if (res.data && res.data.warning) {
					// Cloak redirect could not be provisioned/updated (e.g. the slug
					// is already used by another redirect); the offer itself saved.
					alert(res.data.warning);
				}
			} else {
				alert(res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Save failed.', 'ai-post-scheduler' ) ); ?>');
			}
		});
	}

	$(document).on('click', '#aips-afl-save-btn', function() {
		var id = $('#aips-afl-id').val();
		var originalUrl = $('#aips-afl-original-url').val();
		var selectedCategories = $('#aips-afl-categories').val() || [];

		var data = {
			tag:                $('#aips-afl-tag').val(),
			label:              $('#aips-afl-label').val(),
			affiliate_url:      $('#aips-afl-url').val(),
			keywords:           $('#aips-afl-keywords').val(),
			prompt_guidance:    $('#aips-afl-prompt-guidance').val(),
			category_ids:       selectedCategories,
			is_global_fallback: $('#aips-afl-fallback').is(':checked') ? 1 : 0,
			enabled:            $('#aips-afl-enabled').is(':checked') ? 1 : 0,
			cta_html:           $('#aips-afl-cta-html').val(),
			cta_position:       $('#aips-afl-cta-position').val(),
			cta_heading:        $('#aips-afl-cta-heading').val(),
			cta_match_text:     $('#aips-afl-cta-match-text').val(),
			cta_max_insertions: $('#aips-afl-max-insertions').val(),
			use_ai_injection:   $('#aips-afl-ai-injection').is(':checked') ? 1 : 0,
			promo_code:         $('#aips-afl-promo-code').val(),
			preferred_anchors:  $('#aips-afl-preferred-anchors').val(),
			injection_mode:     $('#aips-afl-injection-mode').val(),
			cloak_slug:         $('#aips-afl-cloak-slug').val(),
		};

		// Offer expiry (#2480). On update, send each field only when it
		// changed: an unsent field keeps its saved value. That keeps a
		// date-only expiry's 23:59:59 and does not re-validate a saved
		// fallback that has since been disabled.
		var expiresField = $('#aips-afl-expires-at');
		var expiresAt = expiresField.val() || '';
		if (!id || expiresAt !== (expiresField.data('original') || '')) {
			data.expires_at = expiresAt;
		}
		var fallbackSelect = $('#aips-afl-fallback-offer');
		var fallbackId = fallbackSelect.val() || '';
		if (!fallbackSelect.prop('disabled') && (!id || fallbackId !== String(fallbackSelect.data('original') || ''))) {
			data.fallback_offer_id = fallbackId;
		}

		var expiresInput = $('#aips-afl-expires-at')[0];
		if (expiresInput && expiresInput.validity && expiresInput.validity.badInput) {
			AIPS.Utilities.showToast('<?php echo esc_js( __( 'Finish the expiry date and time, or clear it.', 'ai-post-scheduler' ) ); ?>', 'error');
			$('#aips-afl-expires-at').trigger('focus');
			return;
		}

		if (!data.tag) { alert('<?php echo esc_js( __( 'Tag is required.', 'ai-post-scheduler' ) ); ?>'); return; }
		if (!data.affiliate_url) { alert('<?php echo esc_js( __( 'Affiliate URL is required.', 'ai-post-scheduler' ) ); ?>'); return; }

		if (!data.cloak_slug) {
			data.cloak_slug = data.tag.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').substring(0, 180);
		}

		if (id) {
			data.id = id;
			// Check if URL changed and check affected posts count
			if (originalUrl && originalUrl.trim() !== data.affiliate_url.trim()) {
				pendingSavePayload = { data: data, old_url: originalUrl, new_url: data.affiliate_url };
				aflRequest('aips_affiliate_links_count_affected_posts', { url: originalUrl }, function(res) {
					if (res.success && res.data.count > 0) {
						var count = res.data.count;
						var msg = '<?php echo esc_js( __( 'This affiliate URL is currently present in %d published post(s). Would you like to automatically replace the old URL with the new URL across all affected posts via background process?', 'ai-post-scheduler' ) ); ?>'.replace('%d', count);
						$('#aips-afl-replace-message').text(msg);
						$('#aips-afl-replace-modal').removeClass('aips-is-hidden').show();
						return;
					}
					executeSaveOffer(data);
				});
				return;
			}
		}

		executeSaveOffer(data);
	});

	// URL Replacement Modal actions
	$(document).on('click', '#aips-afl-replace-skip-btn', function() {
		if (pendingSavePayload && pendingSavePayload.data) {
			executeSaveOffer(pendingSavePayload.data);
			pendingSavePayload = null;
		}
		$('#aips-afl-replace-modal').addClass('aips-is-hidden');
	});

	$(document).on('click', '#aips-afl-replace-confirm-btn', function() {
		if (!pendingSavePayload) { return; }
		var payload = pendingSavePayload;
		var btn = $(this).prop('disabled', true).text('<?php echo esc_js( __( 'Starting Batch…', 'ai-post-scheduler' ) ); ?>');

		aflRequest('aips_affiliate_url_replace_start', { old_url: payload.old_url, new_url: payload.new_url }, function(res) {
			btn.prop('disabled', false).text('<?php echo esc_js( __( 'Yes, Update All Posts', 'ai-post-scheduler' ) ); ?>');
			$('#aips-afl-replace-modal').addClass('aips-is-hidden');
			if (res && res.success) {
				executeSaveOffer(payload.data);
				alert('<?php echo esc_js( __( 'Background URL update process started! Check progress in Diagnostics -> Background Processes.', 'ai-post-scheduler' ) ); ?>');
			} else {
				alert((res && res.data && res.data.message) ? res.data.message : '<?php echo esc_js( __( 'Failed to start URL replacement.', 'ai-post-scheduler' ) ); ?>');
			}
			pendingSavePayload = null;
		});
	});

	// Suggestions Queue Logic
	function loadSuggestions() {
		$('#aips-sug-tbody').html('<tr><td colspan="7"><span class="spinner is-active aips-afl-spinner"></span><?php echo esc_js( __( 'Loading suggestions…', 'ai-post-scheduler' ) ); ?></td></tr>');
		aflRequest('aips_affiliate_suggestions_list', {
			page: sugState.page,
			per_page: sugState.perPage,
			status: $('#aips-sug-filter-status').val()
		}, function(res) {
			if (!res.success) { return; }
			var d = res.data;
			sugState.totalPages = d.total_pages || 1;
			renderSuggestionRows(d.items || []);
			renderSuggestionPagination(d.page, d.total_pages, d.total);
		});
	}

	function renderSuggestionRows(items) {
		var tbody = $('#aips-sug-tbody');
		var table = $('#aips-sug-table');
		var emptyState = $('#aips-sug-empty-state');

		if (!items.length) {
			table.hide();
			tbody.empty();
			emptyState.show();
			return;
		}

		table.show();
		emptyState.hide();

		var rows = items.map(function(sug) {
			var postTitle = sug.post_title || ('Post #' + sug.post_id);
			var editUrl = 'post.php?post=' + sug.post_id + '&action=edit';

			var statusBadges = {
				pending: '<span class="aips-badge aips-badge-warning aips-afl-badge-sm"><?php echo esc_js( __( 'Pending', 'ai-post-scheduler' ) ); ?></span>',
				applied: '<span class="aips-badge aips-badge-success aips-afl-badge-sm"><?php echo esc_js( __( 'Applied', 'ai-post-scheduler' ) ); ?></span>',
				rejected: '<span class="aips-badge aips-badge-secondary aips-afl-badge-sm"><?php echo esc_js( __( 'Rejected', 'ai-post-scheduler' ) ); ?></span>'
			};

			var actionsHtml = '';
			if (sug.status === 'pending') {
				actionsHtml = '<button type="button" class="aips-btn aips-btn-sm aips-btn-primary aips-sug-apply-btn" data-id="' + sug.id + '"><?php echo esc_js( __( 'Approve', 'ai-post-scheduler' ) ); ?></button> '
					+ '<button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-btn-danger aips-sug-reject-btn" data-id="' + sug.id + '"><?php echo esc_js( __( 'Reject', 'ai-post-scheduler' ) ); ?></button>';
			} else {
				actionsHtml = '<span class="aips-text-muted">—</span>';
			}

			var targetUrl = sug.affiliate_url || sug.target_url || '';
			var snippetText = sug.before_snippet || sug.after_snippet || sug.context_snippet || '';
			var snippet = snippetText ? ('<code class="aips-afl-snippet-code">' + $('<span>').text(snippetText).html() + '</code>') : '—';
			var shortUrl = targetUrl.length > 30 ? targetUrl.substring(0, 30) + '…' : targetUrl;

			return '<tr data-id="' + sug.id + '">'
				+ '<td><input type="checkbox" class="aips-sug-cb" value="' + sug.id + '"></td>'
				+ '<td><a href="' + editUrl + '" target="_blank"><strong>' + $('<span>').text(postTitle).html() + '</strong></a></td>'
				+ '<td><a href="' + $('<span>').text(targetUrl).html() + '" target="_blank" rel="noopener">' + $('<span>').text(shortUrl).html() + '</a></td>'
				+ '<td><code>' + $('<span>').text(sug.anchor_text || sug.match_type || sug.insertion_mode || '—').html() + '</code></td>'
				+ '<td>' + snippet + '</td>'
				+ '<td>' + (statusBadges[sug.status] || sug.status) + '</td>'
				+ '<td>' + actionsHtml + '</td>'
			+ '</tr>';
		});
		tbody.html(rows.join(''));
	}

	function renderSuggestionPagination(page, totalPages, total) {
		var pag = $('#aips-sug-pagination');
		if (totalPages <= 1) { pag.hide(); return; }
		pag.show();
		$('#aips-sug-page-info').text('<?php echo esc_js( __( 'Page', 'ai-post-scheduler' ) ); ?> ' + page + ' <?php echo esc_js( __( 'of', 'ai-post-scheduler' ) ); ?> ' + totalPages + ' (' + total + ')');
		$('#aips-sug-prev').prop('disabled', page <= 1);
		$('#aips-sug-next').prop('disabled', page >= totalPages);
	}

	$(document).on('change', '#aips-sug-filter-status', function() {
		sugState.page = 1;
		loadSuggestions();
	});

	$(document).on('click', '#aips-sug-refresh-btn', function() {
		loadSuggestions();
	});

	$(document).on('click', '#aips-sug-prev', function() { if (sugState.page > 1) { sugState.page--; loadSuggestions(); } });
	$(document).on('click', '#aips-sug-next', function() { if (sugState.page < sugState.totalPages) { sugState.page++; loadSuggestions(); } });

	$(document).on('change', '#aips-sug-select-all', function() {
		$('.aips-sug-cb').prop('checked', $(this).is(':checked'));
	});

	$(document).on('click', '.aips-sug-apply-btn', function() {
		var id = $(this).data('id');
		var btn = $(this).prop('disabled', true);
		aflRequest('aips_affiliate_suggestions_apply', { id: id, suggestion_id: id }, function(res) {
			if (res.success) { loadSuggestions(); }
			else { alert(res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Failed to apply suggestion.', 'ai-post-scheduler' ) ); ?>'); btn.prop('disabled', false); }
		});
	});

	$(document).on('click', '.aips-sug-reject-btn', function() {
		var id = $(this).data('id');
		var btn = $(this).prop('disabled', true);
		aflRequest('aips_affiliate_suggestions_reject', { id: id, suggestion_id: id }, function(res) {
			if (res.success) { loadSuggestions(); }
			else { alert(res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Failed to reject suggestion.', 'ai-post-scheduler' ) ); ?>'); btn.prop('disabled', false); }
		});
	});

	$(document).on('click', '#aips-sug-bulk-apply-btn', function() {
		var action = $('#aips-sug-bulk-action').val();
		if (!action) { return; }
		var ids = [];
		$('.aips-sug-cb:checked').each(function() { ids.push($(this).val()); });
		if (!ids.length) { alert('<?php echo esc_js( __( 'Please select at least one suggestion.', 'ai-post-scheduler' ) ); ?>'); return; }

		aflRequest('aips_affiliate_suggestions_bulk', { bulk_action: action, ids: ids, suggestion_ids: ids }, function(res) {
			if (res.success) {
				$('#aips-sug-select-all').prop('checked', false);
				loadSuggestions();
			} else {
				alert(res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Bulk operation failed.', 'ai-post-scheduler' ) ); ?>');
			}
		});
	});

	$(document).on('click', '#aips-afl-scan-posts-btn', function() {
		var btn = $(this).prop('disabled', true).text('<?php echo esc_js( __( 'Starting Scan…', 'ai-post-scheduler' ) ); ?>');
		aflRequest('aips_affiliate_scan_start', {}, function(res) {
			btn.prop('disabled', false).html('<span class="dashicons dashicons-search aips-afl-icon-mr"></span><?php echo esc_js( __( 'Scan Published Posts', 'ai-post-scheduler' ) ); ?>');
			if (res.success) {
				alert('<?php echo esc_js( __( 'Retroactive affiliate scan started in the background! As matching posts are analyzed, suggestions will populate here.', 'ai-post-scheduler' ) ); ?>');
				loadSuggestions();
			} else {
				alert(res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Could not start scan.', 'ai-post-scheduler' ) ); ?>');
			}
		});
	});

	// Pagination
	$(document).on('click', '#aips-afl-prev', function() { if (aflState.page > 1) { aflState.page--; loadList(); } });
	$(document).on('click', '#aips-afl-next', function() { if (aflState.page < aflState.totalPages) { aflState.page++; loadList(); } });

	// Search
	var searchTimer;
	$(document).on('input', '#aips-afl-search', function() {
		var val = $(this).val();
		$('#aips-afl-search-clear').toggle(val.length > 0);
		clearTimeout(searchTimer);
		searchTimer = setTimeout(function() { aflState.search = val; aflState.page = 1; loadList(); }, 350);
	});
	$(document).on('click', '#aips-afl-search-clear, #aips-afl-clear-search-btn', function() {
		$('#aips-afl-search').val('');
		$('#aips-afl-search-clear').hide();
		aflState.search = '';
		aflState.page   = 1;
		loadList();
	});

	// Escape key closes modal
	$(document).on('keydown', function(e) { if (e.key === 'Escape') { closeModal(); } });

	// Initial load
	loadList();

}(jQuery));
</script>
