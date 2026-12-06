<?php
/**
 * Service for Unified Monetization Blocks (Comparison Tables, Lead-Gen CTAs,
 * WooCommerce Cross-Selling, and Content Paywall Teasers).
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Monetization_Block_Service {

	/** @var AIPS_Monetization_Block_Repository */
	private $repo;

	public function __construct( $repo = null ) {
		$this->repo = $repo ? $repo : new AIPS_Monetization_Block_Repository();
	}

	/**
	 * Render a monetization block into HTML.
	 *
	 * @param object $block Monetization block row.
	 * @return string
	 */
	public function render_block( $block ) {
		$config = json_decode( (string) $block->config_json, true );
		if ( ! is_array( $config ) ) {
			$config = array();
		}

		switch ( $block->block_type ) {
			case 'comparison_table':
				return $this->render_comparison_table( $block, $config );
			case 'woocommerce':
				return $this->render_woocommerce_block( $block, $config );
			case 'paywall':
				return $this->render_paywall_teaser( $block, $config );
			case 'lead_gen':
			default:
				return $this->render_lead_gen_cta( $block, $config );
		}
	}

	/**
	 * Render a Comparison Table block.
	 */
	private function render_comparison_table( $block, array $config ) {
		$rows = isset( $config['rows'] ) && is_array( $config['rows'] ) ? $config['rows'] : array();
		if ( empty( $rows ) ) {
			return '';
		}
		$html = '<div class="aips-monetization-block aips-comparison-table"><h4>' . esc_html( $block->name ) . '</h4><table><thead><tr><th>' . esc_html__( 'Product', 'ai-post-scheduler' ) . '</th><th>' . esc_html__( 'Price', 'ai-post-scheduler' ) . '</th><th>' . esc_html__( 'Action', 'ai-post-scheduler' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$title = esc_html( $row['title'] ?? '' );
			$price = esc_html( $row['price'] ?? '' );
			$url   = esc_url( $row['url'] ?? '#' );
			$cta   = esc_html( $row['cta'] ?? __( 'View Offer', 'ai-post-scheduler' ) );
			$html .= '<tr><td>' . $title . '</td><td>' . $price . '</td><td><a href="' . $url . '" rel="nofollow sponsored noopener" target="_blank" class="aips-cta-btn">' . $cta . '</a></td></tr>';
		}
		$html .= '</tbody></table></div>';
		return $html;
	}

	/**
	 * Render a Lead-Generation / Email-Capture CTA block.
	 */
	private function render_lead_gen_cta( $block, array $config ) {
		$heading = esc_html( $config['heading'] ?? $block->name );
		$body    = wp_kses_post( $config['body'] ?? '' );
		$cta_url = esc_url( $config['cta_url'] ?? '#' );
		$cta_txt = esc_html( $config['cta_text'] ?? __( 'Subscribe Now', 'ai-post-scheduler' ) );

		return '<div class="aips-monetization-block aips-lead-gen-cta"><h4>' . $heading . '</h4><p>' . $body . '</p><a href="' . $cta_url . '" class="aips-cta-btn">' . $cta_txt . '</a></div>';
	}

	/**
	 * Render a WooCommerce / Digital Product Cross-Sell block (gracefully degrades if WC is inactive).
	 */
	private function render_woocommerce_block( $block, array $config ) {
		$product_id = absint( $config['product_id'] ?? 0 );
		if ( $product_id && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				return '<div class="aips-monetization-block aips-wc-cross-sell"><h4>' . esc_html( $product->get_name() ) . '</h4><p>' . wp_kses_post( $product->get_price_html() ) . '</p><a href="' . esc_url( $product->get_permalink() ) . '" class="aips-cta-btn">' . esc_html__( 'Buy Now', 'ai-post-scheduler' ) . '</a></div>';
			}
		}

		// Fallback when WooCommerce is inactive or product_id is not found.
		$title = esc_html( $config['fallback_title'] ?? $block->name );
		$url   = esc_url( $config['fallback_url'] ?? '#' );
		return '<div class="aips-monetization-block aips-wc-cross-sell"><h4>' . $title . '</h4><a href="' . $url . '" class="aips-cta-btn">' . esc_html__( 'Learn More', 'ai-post-scheduler' ) . '</a></div>';
	}

	/**
	 * Render a Content Paywall & Membership Teaser block.
	 */
	private function render_paywall_teaser( $block, array $config ) {
		$heading = esc_html( $config['heading'] ?? __( 'Unlock Full Access', 'ai-post-scheduler' ) );
		$cta_url = esc_url( $config['cta_url'] ?? '#' );
		$cta_txt = esc_html( $config['cta_text'] ?? __( 'Join Now', 'ai-post-scheduler' ) );

		return '<div class="aips-monetization-block aips-paywall-teaser"><h4>' . $heading . '</h4><a href="' . $cta_url . '" class="aips-cta-btn">' . $cta_txt . '</a></div>';
	}
}
