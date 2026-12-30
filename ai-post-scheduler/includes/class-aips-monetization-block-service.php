<?php
/**
 * Service for Unified Monetization Blocks (Comparison Tables, Lead-Gen CTAs,
 * WooCommerce Cross-Selling, and Content Paywall Teasers).
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Monetization_Block_Service {

	/** @var AIPS_Monetization_Block_Repository */
	private $repo;

	public function __construct( $repo = null ) {
		$this->repo = $repo ? $repo : new AIPS_Monetization_Block_Repository();
	}

	/** Supported placement positions. */
	const POSITIONS = array( 'append', 'prepend', 'after_intro', 'mid_post', 'wrap_paywall' );

	/**
	 * Insert every matching active block into generated content.
	 *
	 * A block applies when its category list (if any) includes one of the post's
	 * categories and, when it has keywords, at least one keyword appears in the
	 * content. Each block is placed at its own placement_position.
	 *
	 * @param string          $content       Post HTML.
	 * @param int|string|array $post_category Post category ID(s): int, array, JSON, or comma list.
	 * @param object[]|null   $blocks        Candidate blocks; defaults to all active blocks.
	 * @return string
	 */
	public function apply_to_content( $content, $post_category = 0, $blocks = null ) {
		if ( '' === trim( (string) $content ) ) {
			return $content;
		}

		$blocks = null === $blocks ? $this->repo->get_all( true ) : $blocks;

		/**
		 * Filters the monetization blocks considered for a generated post, so a
		 * site can opt posts or templates in or out.
		 *
		 * @param object[]         $blocks        Candidate blocks.
		 * @param string           $content       Post HTML.
		 * @param int|string|array $post_category Post category ID(s).
		 */
		$blocks = apply_filters( 'aips_monetization_blocks_for_post', $blocks, $content, $post_category );
		if ( empty( $blocks ) ) {
			return $content;
		}

		$post_cats     = self::normalize_category_ids( $post_category );
		$content_lower = strtolower( wp_strip_all_tags( $content ) );

		foreach ( $blocks as $block ) {
			$block_cats = self::normalize_category_ids( $block->category_ids ?? '' );
			if ( ! empty( $block_cats ) && empty( array_intersect( $block_cats, $post_cats ) ) ) {
				continue;
			}

			if ( ! empty( $block->keywords ) ) {
				$matched = false;
				foreach ( array_filter( array_map( 'trim', explode( ',', strtolower( (string) $block->keywords ) ) ) ) as $keyword ) {
					if ( false !== strpos( $content_lower, $keyword ) ) {
						$matched = true;
						break;
					}
				}
				if ( ! $matched ) {
					continue;
				}
			}

			$rendered = $this->render_block( $block );
			if ( '' !== $rendered ) {
				$content = $this->place( $content, $rendered, (string) ( $block->placement_position ?? 'append' ) );
			}
		}

		return $content;
	}

	/**
	 * Normalize a category value (int, array, JSON array, comma/space list) to int IDs.
	 *
	 * @param mixed $raw Raw category value.
	 * @return int[]
	 */
	public static function normalize_category_ids( $raw ) {
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : preg_split( '/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		}
		if ( ! is_array( $raw ) ) {
			$raw = array( $raw );
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $raw ) ) ) );
	}

	/**
	 * Insert rendered block HTML at a placement position.
	 *
	 * @param string $content  Post HTML.
	 * @param string $html     Rendered block.
	 * @param string $position One of self::POSITIONS (unknown values append).
	 * @return string
	 */
	private function place( $content, $html, $position ) {
		switch ( $position ) {
			case 'prepend':
				return $html . "
" . $content;

			case 'after_intro':
				return $this->insert_after_paragraph( $content, $html, 1 );

			case 'mid_post':
				$total = preg_match_all( '/<\/p>/i', $content );
				return $total >= 2 ? $this->insert_after_paragraph( $content, $html, (int) floor( $total / 2 ) ) : $content . "
" . $html;

			case 'wrap_paywall':
				// Teaser after the intro; everything after it is wrapped so a
				// membership plugin or theme can gate it.
				$parts = preg_split( '/(<\/p>)/i', $content, 3, PREG_SPLIT_DELIM_CAPTURE );
				if ( count( $parts ) < 3 || '' === trim( (string) end( $parts ) ) ) {
					return $content . "
" . $html;
				}
				$rest = array_pop( $parts );
				return implode( '', $parts ) . "
" . $html . "
" . '<div class="aips-paywall-locked">' . $rest . '</div>';

			case 'append':
			default:
				return $content . "
" . $html;
		}
	}

	/**
	 * @param string $content   Post HTML.
	 * @param string $html      HTML to insert.
	 * @param int    $paragraph 1-based paragraph to insert after.
	 * @return string Content with the HTML appended when there are fewer paragraphs.
	 */
	private function insert_after_paragraph( $content, $html, $paragraph ) {
		$parts = preg_split( '/(<\/p>)/i', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
		$index = max( 1, (int) $paragraph ) * 2; // Index just after the nth </p>.
		if ( $index > count( $parts ) - 1 ) {
			return $content . "
" . $html;
		}
		array_splice( $parts, $index, 0, array( "
" . $html ) );
		return implode( '', $parts );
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
