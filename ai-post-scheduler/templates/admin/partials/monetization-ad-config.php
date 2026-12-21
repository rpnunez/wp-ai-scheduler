<?php
/**
 * Monetization tab: Ad configuration view (Ad-Slot Profiles and Ad Sets).
 *
 * Presentation only. Rows are loaded over AJAX by assets/js/admin-ad-config.js
 * (AIPS.AdConfig) the first time the "Ads" sub-view is opened, using the
 * aips_ad_profiles_* and aips_ad_set* actions of AIPS_Ad_Config_Controller.
 * The ads.txt card is loaded the same way by AIPS.AdsTxt, using the
 * aips_ads_txt_* actions of AIPS_Ads_Txt_Controller.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<!-- View: Ad configuration (Ad-Slot Profiles & Ad Sets) -->
<div id="aips-adcfg-view" class="aips-monetization-view aips-is-hidden" data-view="ad-config">

	<!-- Ad-Slot Profiles -->
	<div class="aips-content-panel aips-adcfg-panel">
		<div class="aips-filter-bar">
			<div class="aips-filter-left">
				<div>
					<h3 class="aips-adcfg-panel-title"><?php esc_html_e( 'Ad-Slot Profiles', 'ai-post-scheduler' ); ?></h3>
					<p class="aips-form-help aips-adcfg-panel-desc"><?php esc_html_e( 'A profile decides when and where ads go into a generated post. Assign a profile to a template or schedule, then add ad sets (the creatives) to it.', 'ai-post-scheduler' ); ?></p>
				</div>
			</div>
			<div class="aips-filter-right">
				<button type="button" id="aips-adcfg-add-profile-btn" class="aips-btn aips-btn-sm aips-btn-primary">
					<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
					<?php esc_html_e( 'Add Profile', 'ai-post-scheduler' ); ?>
				</button>
			</div>
		</div>

		<div class="aips-panel-body no-padding">
			<div id="aips-adcfg-profiles-loading" class="aips-adcfg-state">
				<span class="spinner is-active aips-spinner-inline"></span>
				<?php esc_html_e( 'Loading ad-slot profiles…', 'ai-post-scheduler' ); ?>
			</div>

			<div id="aips-adcfg-profiles-error" class="aips-adcfg-state aips-is-hidden" role="alert">
				<span class="dashicons dashicons-warning" aria-hidden="true"></span>
				<span id="aips-adcfg-profiles-error-text"><?php esc_html_e( 'Ad-slot profiles could not be loaded.', 'ai-post-scheduler' ); ?></span>
				<button type="button" id="aips-adcfg-profiles-retry-btn" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Try again', 'ai-post-scheduler' ); ?></button>
			</div>

			<table class="aips-table aips-adcfg-table aips-is-hidden" id="aips-adcfg-profiles-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Profile', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Placement', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Rules', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Status', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'ai-post-scheduler' ); ?></th>
					</tr>
				</thead>
				<tbody id="aips-adcfg-profiles-tbody"></tbody>
			</table>

			<div id="aips-adcfg-profiles-empty" class="aips-empty-state aips-afl-empty-state aips-is-hidden">
				<div class="dashicons dashicons-megaphone aips-empty-state-icon" aria-hidden="true"></div>
				<h3 class="aips-empty-state-title"><?php esc_html_e( 'No Ad-Slot Profiles Yet', 'ai-post-scheduler' ); ?></h3>
				<p class="aips-empty-state-description"><?php esc_html_e( 'Create a profile to set where ads are placed, how many a post may carry and on which days they run.', 'ai-post-scheduler' ); ?></p>
				<div class="aips-empty-state-actions">
					<button type="button" class="aips-btn aips-btn-primary aips-adcfg-add-profile-trigger">
						<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
						<?php esc_html_e( 'Add Profile', 'ai-post-scheduler' ); ?>
					</button>
				</div>
			</div>
		</div>
	</div>

	<!-- Ad Sets of the selected profile -->
	<div id="aips-adcfg-sets-panel" class="aips-content-panel aips-adcfg-panel aips-is-hidden" data-profile-id="">
		<div class="aips-filter-bar">
			<div class="aips-filter-left">
				<div>
					<h3 class="aips-adcfg-panel-title">
						<?php esc_html_e( 'Ad Sets for', 'ai-post-scheduler' ); ?>
						<span id="aips-adcfg-sets-profile-name"></span>
					</h3>
					<p class="aips-form-help aips-adcfg-panel-desc"><?php esc_html_e( 'Each time a slot is filled, one active ad set is picked at random, weighted by its weight.', 'ai-post-scheduler' ); ?></p>
				</div>
			</div>
			<div class="aips-filter-right">
				<button type="button" id="aips-adcfg-add-set-btn" class="aips-btn aips-btn-sm aips-btn-primary">
					<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
					<?php esc_html_e( 'Add Ad Set', 'ai-post-scheduler' ); ?>
				</button>
				<button type="button" id="aips-adcfg-close-sets-btn" class="aips-btn aips-btn-sm aips-btn-ghost" aria-label="<?php esc_attr_e( 'Close ad sets', 'ai-post-scheduler' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
		</div>

		<div class="aips-panel-body no-padding">
			<div id="aips-adcfg-sets-loading" class="aips-adcfg-state">
				<span class="spinner is-active aips-spinner-inline"></span>
				<?php esc_html_e( 'Loading ad sets…', 'ai-post-scheduler' ); ?>
			</div>

			<div id="aips-adcfg-sets-error" class="aips-adcfg-state aips-is-hidden" role="alert">
				<span class="dashicons dashicons-warning" aria-hidden="true"></span>
				<span id="aips-adcfg-sets-error-text"><?php esc_html_e( 'Ad sets could not be loaded.', 'ai-post-scheduler' ); ?></span>
				<button type="button" id="aips-adcfg-sets-retry-btn" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Try again', 'ai-post-scheduler' ); ?></button>
			</div>

			<table class="aips-table aips-adcfg-table aips-is-hidden" id="aips-adcfg-sets-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Ad Set', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Type', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Weight', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Tracked Link', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Status', 'ai-post-scheduler' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'ai-post-scheduler' ); ?></th>
					</tr>
				</thead>
				<tbody id="aips-adcfg-sets-tbody"></tbody>
			</table>

			<div id="aips-adcfg-sets-empty" class="aips-empty-state aips-afl-empty-state aips-is-hidden">
				<div class="dashicons dashicons-format-image aips-empty-state-icon" aria-hidden="true"></div>
				<h3 class="aips-empty-state-title"><?php esc_html_e( 'No Ad Sets in This Profile', 'ai-post-scheduler' ); ?></h3>
				<p class="aips-empty-state-description"><?php esc_html_e( 'A profile places nothing until it has at least one active ad set. Add an HTML snippet or an image banner.', 'ai-post-scheduler' ); ?></p>
				<div class="aips-empty-state-actions">
					<button type="button" class="aips-btn aips-btn-primary aips-adcfg-add-set-trigger">
						<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
						<?php esc_html_e( 'Add Ad Set', 'ai-post-scheduler' ); ?>
					</button>
				</div>
			</div>
		</div>
	</div>

	<!-- ads.txt (AIPS_Ads_Txt_Controller: aips_ads_txt_get / _validate / _save) -->
	<div id="aips-adstxt-panel" class="aips-content-panel aips-adcfg-panel">
		<div class="aips-filter-bar">
			<div class="aips-filter-left">
				<div>
					<h3 class="aips-adcfg-panel-title">
						<?php esc_html_e( 'ads.txt', 'ai-post-scheduler' ); ?>
						<span id="aips-adstxt-status" class="aips-badge aips-badge-neutral aips-is-hidden"></span>
					</h3>
					<p class="aips-form-help aips-adcfg-panel-desc"><?php esc_html_e( 'List the ad networks and resellers allowed to sell your ad space (IAB ads.txt). When serving is on, the plugin answers /ads.txt at the root of your domain.', 'ai-post-scheduler' ); ?></p>
				</div>
			</div>
		</div>

		<div class="aips-panel-body">
			<div id="aips-adstxt-loading" class="aips-adcfg-state">
				<span class="spinner is-active aips-spinner-inline"></span>
				<?php esc_html_e( 'Loading ads.txt…', 'ai-post-scheduler' ); ?>
			</div>

			<div id="aips-adstxt-error" class="aips-adcfg-state aips-is-hidden" role="alert">
				<span class="dashicons dashicons-warning" aria-hidden="true"></span>
				<span id="aips-adstxt-error-text"><?php esc_html_e( 'ads.txt could not be loaded.', 'ai-post-scheduler' ); ?></span>
				<button type="button" id="aips-adstxt-retry-btn" class="aips-btn aips-btn-sm aips-btn-secondary"><?php esc_html_e( 'Try again', 'ai-post-scheduler' ); ?></button>
			</div>

			<div id="aips-adstxt-form" class="aips-is-hidden">
				<div id="aips-adstxt-notice-physical" class="notice notice-warning inline aips-is-hidden">
					<p><?php esc_html_e( 'A file named ads.txt already exists in the site folder. The web server sends that file before WordPress runs, so the content below is not served. Delete or rename that file to use this one.', 'ai-post-scheduler' ); ?></p>
				</div>
				<div id="aips-adstxt-notice-subdir" class="notice notice-warning inline aips-is-hidden">
					<p><?php esc_html_e( 'This site is not at the root of its domain. Buyers only read ads.txt from the domain root, so it cannot be served from this site. Add it to the site at the domain root instead.', 'ai-post-scheduler' ); ?></p>
				</div>

				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-adstxt-body"><?php esc_html_e( 'Content', 'ai-post-scheduler' ); ?></label>
					<textarea id="aips-adstxt-body" class="aips-form-input aips-adcfg-code" rows="10" spellcheck="false" autocomplete="off" placeholder="<?php esc_attr_e( 'google.com, pub-0000000000000000, DIRECT, f08c47fec0942fa0', 'ai-post-scheduler' ); ?>"></textarea>
					<p class="aips-form-help"><?php esc_html_e( 'One seller per line: advertising system domain, your publisher account ID, DIRECT or RESELLER, and optionally the certification authority ID. Lines starting with # are comments; contact=, subdomain=, ownerdomain= and managerdomain= lines are allowed. Up to 64 KB.', 'ai-post-scheduler' ); ?></p>
				</div>

				<div class="aips-form-group">
					<label class="aips-form-label aips-toggle-label">
						<input type="checkbox" id="aips-adstxt-enabled">
						<?php esc_html_e( 'Serve this file at /ads.txt', 'ai-post-scheduler' ); ?>
					</label>
					<p class="aips-form-help">
						<?php esc_html_e( 'Off by default. Buyers read it from:', 'ai-post-scheduler' ); ?>
						<a id="aips-adstxt-url" href="#" target="_blank" rel="noopener noreferrer"></a>
					</p>
				</div>

				<div id="aips-adstxt-results" class="aips-adstxt-results aips-is-hidden" aria-live="polite">
					<p id="aips-adstxt-summary" class="aips-adstxt-summary"></p>
					<ul id="aips-adstxt-issues" class="aips-adstxt-issues"></ul>
				</div>

				<div class="aips-adstxt-actions">
					<button type="button" id="aips-adstxt-validate-btn" class="aips-btn aips-btn-secondary"><?php esc_html_e( 'Validate', 'ai-post-scheduler' ); ?></button>
					<button type="button" id="aips-adstxt-save-btn" class="aips-btn aips-btn-primary"><?php esc_html_e( 'Save ads.txt', 'ai-post-scheduler' ); ?></button>
				</div>
			</div>
		</div>
	</div>
</div>

<!-- Ad-Slot Profile Modal -->
<div id="aips-adcfg-profile-modal" class="aips-modal aips-adcfg-modal aips-is-hidden" role="dialog" aria-modal="true" aria-labelledby="aips-adcfg-profile-modal-title">
	<div class="aips-modal-overlay aips-adcfg-modal-dismiss"></div>
	<div class="aips-modal-content aips-modal-large">
		<div class="aips-modal-header">
			<h2 id="aips-adcfg-profile-modal-title" class="aips-modal-title"><?php esc_html_e( 'Ad-Slot Profile', 'ai-post-scheduler' ); ?></h2>
			<button type="button" class="aips-modal-close aips-adcfg-modal-dismiss" aria-label="<?php esc_attr_e( 'Close', 'ai-post-scheduler' ); ?>">&times;</button>
		</div>
		<div class="aips-modal-body">
			<form id="aips-adcfg-profile-form" novalidate>
				<input type="hidden" id="aips-adcfg-profile-id" value="">

				<div class="aips-form-grid aips-form-grid-2">
					<div class="aips-form-group">
						<label class="aips-form-label" for="aips-adcfg-profile-name"><?php esc_html_e( 'Profile Name', 'ai-post-scheduler' ); ?> <span class="required">*</span></label>
						<input type="text" id="aips-adcfg-profile-name" class="aips-form-input" maxlength="191" required placeholder="<?php esc_attr_e( 'e.g. Long-form articles', 'ai-post-scheduler' ); ?>">
					</div>
					<div class="aips-form-group">
						<label class="aips-form-label" for="aips-adcfg-profile-slug"><?php esc_html_e( 'Slug', 'ai-post-scheduler' ); ?></label>
						<input type="text" id="aips-adcfg-profile-slug" class="aips-form-input" maxlength="191" placeholder="<?php esc_attr_e( 'long-form-articles', 'ai-post-scheduler' ); ?>">
						<p class="aips-form-help"><?php esc_html_e( 'Optional. Made from the name when left blank.', 'ai-post-scheduler' ); ?></p>
					</div>
				</div>

				<div class="aips-form-group">
					<label class="aips-form-label aips-toggle-label">
						<input type="checkbox" id="aips-adcfg-profile-active" checked>
						<?php esc_html_e( 'Active', 'ai-post-scheduler' ); ?>
					</label>
					<p class="aips-form-help"><?php esc_html_e( 'Inactive profiles place no ads, even when a template or schedule still uses them.', 'ai-post-scheduler' ); ?></p>
				</div>

				<hr class="aips-divider">
				<h3 class="aips-heading-sm"><?php esc_html_e( 'Placement', 'ai-post-scheduler' ); ?></h3>

				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-adcfg-profile-placement"><?php esc_html_e( 'Placement Position', 'ai-post-scheduler' ); ?></label>
					<select id="aips-adcfg-profile-placement" class="aips-form-select">
						<option value="after_paragraphs"><?php esc_html_e( 'Every few paragraphs', 'ai-post-scheduler' ); ?></option>
						<option value="mid_post"><?php esc_html_e( 'Once, in the middle of the post', 'ai-post-scheduler' ); ?></option>
						<option value="end_of_post"><?php esc_html_e( 'Once, at the end of the post', 'ai-post-scheduler' ); ?></option>
					</select>
					<p class="aips-form-help"><?php esc_html_e( 'Mid-post and end-of-post place a single ad; the paragraph settings below apply to "Every few paragraphs".', 'ai-post-scheduler' ); ?></p>
				</div>

				<div class="aips-form-grid aips-form-grid-3">
					<div class="aips-form-group aips-adcfg-after-paragraphs-only">
						<label class="aips-form-label" for="aips-adcfg-profile-interval"><?php esc_html_e( 'Paragraph Interval', 'ai-post-scheduler' ); ?></label>
						<input type="number" id="aips-adcfg-profile-interval" class="aips-form-input" min="1" max="50" step="1" value="3">
						<p class="aips-form-help"><?php esc_html_e( 'Place an ad after every N paragraphs.', 'ai-post-scheduler' ); ?></p>
					</div>
					<div class="aips-form-group aips-adcfg-after-paragraphs-only">
						<label class="aips-form-label" for="aips-adcfg-profile-max-ads"><?php esc_html_e( 'Max Ads per Post', 'ai-post-scheduler' ); ?></label>
						<input type="number" id="aips-adcfg-profile-max-ads" class="aips-form-input" min="1" max="50" step="1" value="3">
						<p class="aips-form-help"><?php esc_html_e( 'Upper limit for one post.', 'ai-post-scheduler' ); ?></p>
					</div>
					<div class="aips-form-group aips-adcfg-after-paragraphs-only">
						<label class="aips-form-label" for="aips-adcfg-profile-min-before"><?php esc_html_e( 'Paragraphs Before First Ad', 'ai-post-scheduler' ); ?></label>
						<input type="number" id="aips-adcfg-profile-min-before" class="aips-form-input" min="0" max="50" step="1" value="2">
						<p class="aips-form-help"><?php esc_html_e( 'No ad before this many paragraphs. 0 lets the first slot count.', 'ai-post-scheduler' ); ?></p>
					</div>
				</div>

				<div class="aips-form-group">
					<label class="aips-form-label aips-toggle-label">
						<input type="checkbox" id="aips-adcfg-profile-avoid-end" checked>
						<?php esc_html_e( 'Keep ads away from the end of the post', 'ai-post-scheduler' ); ?>
					</label>
					<p class="aips-form-help"><?php esc_html_e( 'Never place an ad after the last paragraph (does not apply to end-of-post placement).', 'ai-post-scheduler' ); ?></p>
				</div>

				<div class="aips-form-group">
					<label class="aips-form-label aips-toggle-label">
						<input type="checkbox" id="aips-adcfg-profile-avoid-adjacent" checked>
						<?php esc_html_e( 'Keep ads away from affiliate links and other monetization', 'ai-post-scheduler' ); ?>
					</label>
					<p class="aips-form-help"><?php esc_html_e( 'Skip slots next to a paragraph with an affiliate link, a monetization block or another ad.', 'ai-post-scheduler' ); ?></p>
				</div>

				<hr class="aips-divider">
				<h3 class="aips-heading-sm"><?php esc_html_e( 'Rotation', 'ai-post-scheduler' ); ?></h3>

				<div class="aips-form-grid aips-form-grid-2">
					<div class="aips-form-group">
						<label class="aips-form-label" for="aips-adcfg-profile-max-per-set"><?php esc_html_e( 'Max Uses of One Ad Set per Post', 'ai-post-scheduler' ); ?></label>
						<input type="number" id="aips-adcfg-profile-max-per-set" class="aips-form-input" min="0" max="50" step="1" value="1">
						<p class="aips-form-help"><?php esc_html_e( 'How often the same ad set may appear in one post. 0 means no limit.', 'ai-post-scheduler' ); ?></p>
					</div>
					<div class="aips-form-group">
						<label class="aips-form-label" for="aips-adcfg-profile-repeat-spacing"><?php esc_html_e( 'Repeat Spacing', 'ai-post-scheduler' ); ?></label>
						<input type="number" id="aips-adcfg-profile-repeat-spacing" class="aips-form-input" min="0" max="50" step="1" value="1">
						<p class="aips-form-help"><?php esc_html_e( 'How many other ads must come between two uses of the same ad set. 0 allows the same ad back-to-back.', 'ai-post-scheduler' ); ?></p>
					</div>
				</div>

				<hr class="aips-divider">
				<h3 class="aips-heading-sm"><?php esc_html_e( 'Conditions', 'ai-post-scheduler' ); ?></h3>

				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-adcfg-profile-min-chars"><?php esc_html_e( 'Minimum Post Length (characters)', 'ai-post-scheduler' ); ?></label>
					<input type="number" id="aips-adcfg-profile-min-chars" class="aips-form-input aips-w-xs" min="0" max="1000000" step="1" value="500">
					<p class="aips-form-help"><?php esc_html_e( 'Posts with less plain text than this get no ads. 0 places ads in posts of any length.', 'ai-post-scheduler' ); ?></p>
				</div>

				<fieldset class="aips-form-group aips-adcfg-days">
					<legend class="aips-form-label"><?php esc_html_e( 'Days of the Month', 'ai-post-scheduler' ); ?></legend>
					<div class="aips-adcfg-days-grid" id="aips-adcfg-profile-days">
						<?php for ( $aips_day = 1; $aips_day <= 31; $aips_day++ ) : ?>
							<label class="aips-adcfg-day">
								<input type="checkbox" class="aips-adcfg-day-cb" value="<?php echo esc_attr( $aips_day ); ?>">
								<span><?php echo esc_html( number_format_i18n( $aips_day ) ); ?></span>
							</label>
						<?php endfor; ?>
					</div>
					<p class="aips-form-help">
						<?php esc_html_e( 'Leave every day unticked to run ads on any day. Days use the site time zone, and are checked when the post is generated.', 'ai-post-scheduler' ); ?>
						<button type="button" id="aips-adcfg-days-clear-btn" class="button-link"><?php esc_html_e( 'Clear days', 'ai-post-scheduler' ); ?></button>
					</p>
				</fieldset>
			</form>
		</div>
		<div class="aips-modal-footer">
			<button type="button" class="aips-btn aips-btn-ghost aips-adcfg-modal-dismiss"><?php esc_html_e( 'Cancel', 'ai-post-scheduler' ); ?></button>
			<button type="button" id="aips-adcfg-profile-save-btn" class="aips-btn aips-btn-primary"><?php esc_html_e( 'Save Profile', 'ai-post-scheduler' ); ?></button>
		</div>
	</div>
</div>

<!-- Ad Set Modal -->
<div id="aips-adcfg-set-modal" class="aips-modal aips-adcfg-modal aips-is-hidden" role="dialog" aria-modal="true" aria-labelledby="aips-adcfg-set-modal-title">
	<div class="aips-modal-overlay aips-adcfg-modal-dismiss"></div>
	<div class="aips-modal-content aips-modal-large">
		<div class="aips-modal-header">
			<h2 id="aips-adcfg-set-modal-title" class="aips-modal-title"><?php esc_html_e( 'Ad Set', 'ai-post-scheduler' ); ?></h2>
			<button type="button" class="aips-modal-close aips-adcfg-modal-dismiss" aria-label="<?php esc_attr_e( 'Close', 'ai-post-scheduler' ); ?>">&times;</button>
		</div>
		<div class="aips-modal-body">
			<form id="aips-adcfg-set-form" novalidate>
				<input type="hidden" id="aips-adcfg-set-id" value="">
				<input type="hidden" id="aips-adcfg-set-image-id" value="">

				<div class="aips-form-group">
					<label class="aips-form-label" for="aips-adcfg-set-name"><?php esc_html_e( 'Ad Set Name', 'ai-post-scheduler' ); ?> <span class="required">*</span></label>
					<input type="text" id="aips-adcfg-set-name" class="aips-form-input" maxlength="191" required placeholder="<?php esc_attr_e( 'e.g. Hosting banner 728x90', 'ai-post-scheduler' ); ?>">
					<p class="aips-form-help"><?php esc_html_e( 'Also used as the alt text of image ads.', 'ai-post-scheduler' ); ?></p>
				</div>

				<fieldset class="aips-form-group">
					<legend class="aips-form-label"><?php esc_html_e( 'Ad Type', 'ai-post-scheduler' ); ?></legend>
					<label class="aips-adcfg-radio">
						<input type="radio" name="aips-adcfg-set-type" value="html" checked>
						<?php esc_html_e( 'HTML snippet', 'ai-post-scheduler' ); ?>
					</label>
					<label class="aips-adcfg-radio">
						<input type="radio" name="aips-adcfg-set-type" value="image">
						<?php esc_html_e( 'Image banner', 'ai-post-scheduler' ); ?>
					</label>
				</fieldset>

				<div class="aips-form-group aips-adcfg-type-html">
					<label class="aips-form-label" for="aips-adcfg-set-html"><?php esc_html_e( 'Ad HTML', 'ai-post-scheduler' ); ?></label>
					<textarea id="aips-adcfg-set-html" class="aips-form-input aips-adcfg-code" rows="6" placeholder="<?php esc_attr_e( '<a href="https://…"><img src="https://…" alt="…"></a>', 'ai-post-scheduler' ); ?>"></textarea>
					<p class="aips-form-help"><?php esc_html_e( 'Saved through WordPress post-content filtering (wp_kses_post), the same rules as post content. <script> tags, inline event handlers and iframes are removed, so ad-network code that needs JavaScript will not work here.', 'ai-post-scheduler' ); ?></p>
				</div>

				<div class="aips-form-group aips-adcfg-type-image aips-is-hidden">
					<span class="aips-form-label"><?php esc_html_e( 'Banner Image', 'ai-post-scheduler' ); ?> <span class="required">*</span></span>
					<div class="aips-input-row">
						<input type="url" id="aips-adcfg-set-image-url" class="aips-form-input" readonly aria-label="<?php esc_attr_e( 'Banner image URL', 'ai-post-scheduler' ); ?>" placeholder="<?php esc_attr_e( 'Choose an image from the Media Library', 'ai-post-scheduler' ); ?>">
						<button type="button" id="aips-adcfg-set-image-btn" class="aips-btn aips-btn-sm aips-btn-secondary">
							<span class="dashicons dashicons-format-image" aria-hidden="true"></span>
							<?php esc_html_e( 'Choose Image', 'ai-post-scheduler' ); ?>
						</button>
						<button type="button" id="aips-adcfg-set-image-clear-btn" class="aips-btn aips-btn-sm aips-btn-ghost"><?php esc_html_e( 'Remove', 'ai-post-scheduler' ); ?></button>
					</div>
				</div>

				<div class="aips-form-group aips-adcfg-type-image aips-is-hidden">
					<label class="aips-form-label" for="aips-adcfg-set-target-url"><?php esc_html_e( 'Destination URL', 'ai-post-scheduler' ); ?></label>
					<input type="url" id="aips-adcfg-set-target-url" class="aips-form-input" maxlength="500" placeholder="https://…">
					<p class="aips-form-help"><?php esc_html_e( 'Where a click on the banner goes. Posts link to a tracked /go/ad-<ID> address that redirects here, so clicks are counted. Leave blank for an image without a link.', 'ai-post-scheduler' ); ?></p>
				</div>

				<div class="aips-form-group aips-adcfg-tracked-row aips-is-hidden">
					<span class="aips-form-label"><?php esc_html_e( 'Tracked Link', 'ai-post-scheduler' ); ?></span>
					<div class="aips-input-row">
						<input type="text" id="aips-adcfg-set-tracked-url" class="aips-form-input" readonly aria-label="<?php esc_attr_e( 'Tracked link', 'ai-post-scheduler' ); ?>">
						<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-adcfg-copy-btn" data-copy-target="#aips-adcfg-set-tracked-url"><?php esc_html_e( 'Copy', 'ai-post-scheduler' ); ?></button>
					</div>
				</div>

				<div class="aips-form-grid aips-form-grid-2">
					<div class="aips-form-group">
						<label class="aips-form-label" for="aips-adcfg-set-weight"><?php esc_html_e( 'Weight', 'ai-post-scheduler' ); ?></label>
						<input type="number" id="aips-adcfg-set-weight" class="aips-form-input" min="1" max="100" step="1" value="1">
						<p class="aips-form-help"><?php esc_html_e( 'Relative chance of being picked. An ad set with weight 2 is shown about twice as often as one with weight 1.', 'ai-post-scheduler' ); ?></p>
					</div>
					<div class="aips-form-group">
						<span class="aips-form-label"><?php esc_html_e( 'Status', 'ai-post-scheduler' ); ?></span>
						<label class="aips-form-label aips-toggle-label">
							<input type="checkbox" id="aips-adcfg-set-active" checked>
							<?php esc_html_e( 'Active', 'ai-post-scheduler' ); ?>
						</label>
						<p class="aips-form-help"><?php esc_html_e( 'Inactive ad sets are never placed, and their tracked link stops redirecting.', 'ai-post-scheduler' ); ?></p>
					</div>
				</div>

				<div class="aips-form-group">
					<span class="aips-form-label"><?php esc_html_e( 'Preview', 'ai-post-scheduler' ); ?></span>
					<div class="aips-cta-preview aips-adcfg-preview">
						<p id="aips-adcfg-set-preview-empty" class="aips-form-help"><?php esc_html_e( 'Nothing to preview yet.', 'ai-post-scheduler' ); ?></p>
						<iframe id="aips-adcfg-set-preview-frame" class="aips-adcfg-preview-frame aips-is-hidden" sandbox="" title="<?php esc_attr_e( 'Ad HTML preview', 'ai-post-scheduler' ); ?>"></iframe>
						<img id="aips-adcfg-set-preview-img" class="aips-adcfg-preview-img aips-is-hidden" alt="">
					</div>
					<p class="aips-form-help aips-adcfg-type-html"><?php esc_html_e( 'The preview runs no scripts and shows the HTML as typed; the saved version may lose markup that the filtering above removes.', 'ai-post-scheduler' ); ?></p>
				</div>
			</form>
		</div>
		<div class="aips-modal-footer">
			<button type="button" class="aips-btn aips-btn-ghost aips-adcfg-modal-dismiss"><?php esc_html_e( 'Cancel', 'ai-post-scheduler' ); ?></button>
			<button type="button" id="aips-adcfg-set-save-btn" class="aips-btn aips-btn-primary"><?php esc_html_e( 'Save Ad Set', 'ai-post-scheduler' ); ?></button>
		</div>
	</div>
</div>

<!-- Row templates (rendered by AIPS.Templates in admin-ad-config.js) -->
<script type="text/html" id="aips-tmpl-adcfg-profile-row">
	<tr class="aips-adcfg-profile-row {{row_class}}" data-profile-id="{{id}}">
		<td>
			<strong>{{name}}</strong>
			<div class="aips-form-help"><code>{{slug}}</code></div>
		</td>
		<td>{{placement_label}}</td>
		<td class="aips-adcfg-rules">{{rules}}</td>
		<td><span class="aips-badge {{status_class}}">{{status_label}}</span></td>
		<td class="cell-actions">
			<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-adcfg-sets-btn" data-profile-id="{{id}}" aria-pressed="{{selected}}">
				<span class="dashicons dashicons-images-alt2" aria-hidden="true"></span>{{sets_label}}
			</button>
			<button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-adcfg-edit-profile-btn" data-profile-id="{{id}}" aria-label="{{edit_label}}">
				<span class="dashicons dashicons-edit" aria-hidden="true"></span>
			</button>
			<button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-btn-danger aips-adcfg-delete-profile-btn" data-profile-id="{{id}}" aria-label="{{delete_label}}">
				<span class="dashicons dashicons-trash" aria-hidden="true"></span>
			</button>
		</td>
	</tr>
</script>

<script type="text/html" id="aips-tmpl-adcfg-set-row">
	<tr class="aips-adcfg-set-row" data-ad-set-id="{{id}}">
		<td>
			<strong>{{name}}</strong>
			<div class="aips-form-help">{{summary}}</div>
		</td>
		<td><span class="aips-badge aips-badge-info">{{type_label}}</span></td>
		<td>{{weight}}</td>
		<td class="aips-adcfg-tracked-cell"></td>
		<td><span class="aips-badge {{status_class}}">{{status_label}}</span></td>
		<td class="cell-actions">
			<button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-adcfg-edit-set-btn" data-ad-set-id="{{id}}" aria-label="{{edit_label}}">
				<span class="dashicons dashicons-edit" aria-hidden="true"></span>
			</button>
			<button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-ad-set-stats-btn" data-ad-set-id="{{id}}" data-ad-set-name="{{name}}">
				<span class="dashicons dashicons-chart-bar" aria-hidden="true"></span>{{stats_label}}
			</button>
			<button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-btn-danger aips-adcfg-delete-set-btn" data-ad-set-id="{{id}}" aria-label="{{delete_label}}">
				<span class="dashicons dashicons-trash" aria-hidden="true"></span>
			</button>
		</td>
	</tr>
</script>

<script type="text/html" id="aips-tmpl-adcfg-tracked-link">
	<div class="aips-input-row aips-adcfg-tracked-link">
		<code class="aips-adcfg-tracked-url" title="{{target_url}}">{{url}}</code>
		<button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-adcfg-copy-btn" data-copy-text="{{url}}" aria-label="{{copy_label}}">
			<span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
		</button>
	</div>
</script>

<script type="text/html" id="aips-tmpl-adstxt-issue">
	<li class="aips-adstxt-issue">
		<span class="aips-badge {{badge_class}}">{{severity_label}}</span>
		<strong class="aips-adstxt-issue-line">{{line_label}}</strong>
		<span class="aips-adstxt-issue-message">{{message}}</span>
		<code class="aips-adstxt-issue-content">{{content}}</code>
	</li>
</script>

<script type="text/html" id="aips-tmpl-adcfg-muted">
	<span class="aips-text-muted">{{text}}</span>
</script>
