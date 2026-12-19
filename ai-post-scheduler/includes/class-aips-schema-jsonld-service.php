<?php
/**
 * Service for Structured JSON-LD Schema Injection: Product, Offer and
 * AggregateRating from post custom fields, and FAQPage from the FAQ
 * accordion that content sections add to generated posts (3.12.0).
 *
 * Custom fields read from the post (all optional):
 *   price, currency, availability, sku, brand, affiliate_url, rating,
 *   rating_count, offer_expires_at (see AIPS_Deal_Expiration_Service).
 *
 * Only data that is actually present is emitted; nothing is defaulted or
 * invented:
 *   - `offers` needs a numeric `price` AND a 3-letter `currency` (Google
 *     requires priceCurrency on an Offer), and is omitted for expired deals.
 *   - `availability` is only emitted when the field maps to a schema.org
 *     ItemAvailability value.
 *   - `aggregateRating` needs both a numeric `rating` and a positive
 *     `rating_count`.
 *   - When neither `offers` nor `aggregateRating` can be built, no markup is
 *     produced, because a bare Product is flagged as incomplete by search
 *     engines.
 *
 * Frontend output is printed in `wp_head` for singular views of published,
 * non-password-protected posts. It is suppressed by default where another
 * plugin is known to print Product schema for the same page (WooCommerce /
 * Yoast WooCommerce SEO on `product` posts, Rank Math posts with a Product
 * schema), and can be forced on or off with the `aips_output_product_jsonld`
 * filter. Rich results are never guaranteed.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Schema_Jsonld_Service {

	/**
	 * schema.org ItemAvailability values, keyed by a normalised lookup key.
	 *
	 * @var array<string,string>
	 */
	const AVAILABILITY = array(
		'backorder'           => 'BackOrder',
		'discontinued'        => 'Discontinued',
		'instock'             => 'InStock',
		'instoreonly'         => 'InStoreOnly',
		'limitedavailability' => 'LimitedAvailability',
		'madetoorder'         => 'MadeToOrder',
		'onlineonly'          => 'OnlineOnly',
		'outofstock'          => 'OutOfStock',
		'preorder'            => 'PreOrder',
		'presale'             => 'PreSale',
		'reserved'            => 'Reserved',
		'soldout'             => 'SoldOut',
	);

	/**
	 * Register the frontend `wp_head` output.
	 *
	 * @return void
	 */
	public function register_frontend() {
		add_action( 'wp_head', array( $this, 'print_head_markup' ), 30 );
	}

	/**
	 * `wp_head` callback: print the Product JSON-LD for the queried post.
	 *
	 * @return void
	 */
	public function print_head_markup() {
		if ( ! is_singular() ) {
			return;
		}

		$post = get_queried_object();
		if ( ! ( $post instanceof WP_Post ) ) {
			return;
		}

		if ( 'publish' !== $post->post_status || post_password_required( $post ) || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}

		$markup = array();

		if ( $this->should_output_for_post( $post->ID ) ) {
			$markup[] = $this->render_script_tag( $post->ID );
		}

		if ( $this->should_output_faq_for_post( $post->ID ) ) {
			$markup[] = $this->render_faq_script_tag( $post->ID );
		}

		foreach ( array_filter( $markup ) as $tag ) {
			// JSON is encoded with JSON_HEX_TAG, so it cannot close the script element.
			echo $tag . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Whether AIPS should print FAQPage JSON-LD for a post.
	 *
	 * Only posts generated with the template's FAQ structured data turned on
	 * carry the opt-in meta. Defaults to false when a known SEO plugin
	 * already prints FAQ markup for the post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function should_output_faq_for_post( $post_id ) {
		$post_id = absint( $post_id );
		$default = (bool) get_post_meta( $post_id, AIPS_Content_Sections::META_FAQ_SCHEMA, true )
			&& ! $this->has_conflicting_faq_schema( $post_id );

		/**
		 * Filter whether AIPS prints FAQPage JSON-LD for a post.
		 *
		 * Return false to suppress it, or true to force it on for a post
		 * whose content has an AIPS FAQ accordion.
		 *
		 * @since 3.12.0
		 *
		 * @param bool $output  Default: true when the post opted in and no conflicting plugin is detected.
		 * @param int  $post_id Post ID.
		 */
		return (bool) apply_filters( 'aips_output_faq_jsonld', $default, $post_id );
	}

	/**
	 * Detect an SEO plugin that already prints FAQ markup for the post:
	 * the FAQ blocks of Yoast SEO, Rank Math, All in One SEO and SEOPress, or
	 * a Rank Math FAQ schema attached to the post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function has_conflicting_faq_schema( $post_id ) {
		$post_id = absint( $post_id );
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}

		if ( function_exists( 'has_block' ) ) {
			foreach ( array( 'yoast/faq-block', 'rank-math/faq-block', 'aioseo/faq', 'wpseopress/faq-block' ) as $block ) {
				if ( has_block( $block, $post ) ) {
					return true;
				}
			}
		}

		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			foreach ( array_keys( (array) get_post_meta( $post_id ) ) as $meta_key ) {
				if ( 0 === strpos( (string) $meta_key, 'rank_math_schema_' ) && false !== stripos( (string) $meta_key, 'faq' ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Build a FAQPage payload from the FAQ accordion in the post content.
	 *
	 * Reading the saved content (not a copy kept at generation time) keeps
	 * the markup in step with edits made in the editor.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	public function build_faq_schema_for_post( $post_id ) {
		$post = get_post( absint( $post_id ) );
		if ( ! $post ) {
			return null;
		}

		$pairs = ( new AIPS_Content_Sections_Service() )->extract_faq_from_markup( (string) $post->post_content );
		if ( empty( $pairs ) ) {
			return null;
		}

		$entities = array();
		foreach ( $pairs as $pair ) {
			$entities[] = array(
				'@type'          => 'Question',
				'name'           => $this->plain_text( $pair['question'] ),
				'acceptedAnswer' => array(
					'@type' => 'Answer',
					'text'  => $this->plain_text( $pair['answer'] ),
				),
			);
		}

		$schema = array(
			'@context'   => 'https://schema.org',
			'@type'      => 'FAQPage',
			'mainEntity' => $entities,
		);

		/**
		 * Filter the FAQPage JSON-LD built for a post.
		 *
		 * Return null to emit nothing.
		 *
		 * @since 3.12.0
		 *
		 * @param array $schema  FAQPage schema.
		 * @param int   $post_id Post ID.
		 */
		$schema = apply_filters( 'aips_faq_jsonld_schema', $schema, $post->ID );

		return is_array( $schema ) && ! empty( $schema ) ? $schema : null;
	}

	/**
	 * Render the FAQPage <script type="application/ld+json"> tag for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public function render_faq_script_tag( $post_id ) {
		return $this->encode_script_tag( $this->build_faq_schema_for_post( $post_id ) );
	}

	/**
	 * Whether AIPS should print Product JSON-LD for a post.
	 *
	 * Defaults to false when a known SEO/e-commerce plugin already prints
	 * Product schema for that post, true otherwise.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function should_output_for_post( $post_id ) {
		$post_id = absint( $post_id );
		$default = ! $this->has_conflicting_product_schema( $post_id );

		/**
		 * Filter whether AIPS prints Product JSON-LD for a post.
		 *
		 * Return false to suppress it (e.g. when another plugin already
		 * prints Product schema), or true to force it on.
		 *
		 * @param bool $output  Default: false when a known conflicting plugin is detected.
		 * @param int  $post_id Post ID.
		 */
		return (bool) apply_filters( 'aips_output_product_jsonld', $default, $post_id );
	}

	/**
	 * Detect another plugin that already prints Product schema for the post.
	 *
	 * - WooCommerce (and Yoast WooCommerce SEO, which extends it) prints
	 *   Product structured data on single `product` pages.
	 * - Rank Math prints a Product schema when one is attached to the post
	 *   (`rank_math_schema_*` meta naming a Product, or the legacy
	 *   `rank_math_rich_snippet` = product).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function has_conflicting_product_schema( $post_id ) {
		$post_id   = absint( $post_id );
		$post_type = get_post_type( $post_id );

		if ( 'product' === $post_type && ( class_exists( 'WooCommerce' ) || defined( 'WPSEO_WOO_VERSION' ) ) ) {
			return true;
		}

		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			if ( 'product' === $post_type && class_exists( 'WooCommerce' ) ) {
				return true;
			}
			if ( 'product' === strtolower( (string) get_post_meta( $post_id, 'rank_math_rich_snippet', true ) ) ) {
				return true;
			}
			foreach ( array_keys( (array) get_post_meta( $post_id ) ) as $meta_key ) {
				if ( 0 === strpos( (string) $meta_key, 'rank_math_schema_' ) && false !== stripos( (string) $meta_key, 'product' ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Build a schema.org JSON-LD payload for a post from its meta fields.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null Associative array ready for wp_json_encode(), or null if there is nothing genuine to describe.
	 */
	public function build_schema_for_post( $post_id ) {
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			return null;
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return null;
		}

		$price        = $this->meta( $post_id, 'price' );
		$currency     = $this->meta( $post_id, 'currency' );
		$availability = $this->meta( $post_id, 'availability' );
		$rating       = $this->meta( $post_id, 'rating' );
		$rating_count = $this->meta( $post_id, 'rating_count' );
		$sku          = $this->meta( $post_id, 'sku' );
		$brand        = $this->meta( $post_id, 'brand' );
		$url          = $this->meta( $post_id, 'affiliate_url' );

		if ( '' === $price && '' === $rating && '' === $sku ) {
			return null;
		}

		$schema = array(
			'@context' => 'https://schema.org',
			'@type'    => 'Product',
			'name'     => $this->plain_text( get_the_title( $post ) ),
			'url'      => get_permalink( $post ),
		);

		$description = $this->get_description( $post );
		if ( '' !== $description ) {
			$schema['description'] = $description;
		}

		if ( has_post_thumbnail( $post ) ) {
			$image = get_the_post_thumbnail_url( $post, 'full' );
			if ( $image ) {
				$schema['image'] = esc_url_raw( $image );
			}
		}

		if ( '' !== $sku ) {
			$schema['sku'] = $sku;
		}

		if ( '' !== $brand ) {
			$schema['brand'] = array(
				'@type' => 'Brand',
				'name'  => $brand,
			);
		}

		$offer = $this->build_offer( $post, $price, $currency, $availability, $url );
		if ( null !== $offer ) {
			$schema['offers'] = $offer;
		}

		if ( is_numeric( $rating ) && is_numeric( $rating_count ) && (int) $rating_count > 0 ) {
			$schema['aggregateRating'] = array(
				'@type'       => 'AggregateRating',
				'ratingValue' => (float) $rating,
				'ratingCount' => (int) $rating_count,
			);
		}

		if ( ! isset( $schema['offers'] ) && ! isset( $schema['aggregateRating'] ) ) {
			return null;
		}

		/**
		 * Filter the Product JSON-LD built for a post.
		 *
		 * Return null to emit nothing.
		 *
		 * @param array $schema  Product schema.
		 * @param int   $post_id Post ID.
		 */
		$schema = apply_filters( 'aips_product_jsonld_schema', $schema, $post_id );

		return is_array( $schema ) && ! empty( $schema ) ? $schema : null;
	}

	/**
	 * Build the Offer node, or null when required data is missing or the
	 * deal has expired.
	 *
	 * @param WP_Post $post         Post.
	 * @param string  $price        Raw price.
	 * @param string  $currency     Raw currency.
	 * @param string  $availability Raw availability.
	 * @param string  $url          Raw affiliate URL.
	 * @return array|null
	 */
	private function build_offer( $post, $price, $currency, $availability, $url ) {
		if ( '' === $price || ! is_numeric( $price ) || (float) $price < 0 ) {
			return null;
		}

		if ( ! preg_match( '/^[A-Za-z]{3}$/', $currency ) ) {
			return null;
		}

		if ( AIPS_Deal_Expiration_Service::is_expired( $post->ID ) ) {
			return null;
		}

		$offer = array(
			'@type'         => 'Offer',
			'price'         => $price,
			'priceCurrency' => strtoupper( $currency ),
			'url'           => '' !== $url ? esc_url_raw( $url ) : get_permalink( $post ),
		);

		$mapped = $this->map_availability( $availability );
		if ( null !== $mapped ) {
			$offer['availability'] = 'https://schema.org/' . $mapped;
		}

		$expiry = AIPS_Deal_Expiration_Service::parse_expiry( get_post_meta( $post->ID, AIPS_Deal_Expiration_Service::META_EXPIRES, true ) );
		if ( null !== $expiry ) {
			$offer['priceValidUntil'] = wp_date( 'Y-m-d', $expiry );
		}

		return $offer;
	}

	/**
	 * Map a free-form availability value (`InStock`, `in_stock`,
	 * `https://schema.org/InStock`, ...) to a schema.org ItemAvailability.
	 *
	 * @param string $value Raw value.
	 * @return string|null
	 */
	private function map_availability( $value ) {
		$value = preg_replace( '#^https?://schema\.org/#i', '', (string) $value );
		$key   = strtolower( (string) preg_replace( '/[^A-Za-z]/', '', $value ) );

		return isset( self::AVAILABILITY[ $key ] ) ? self::AVAILABILITY[ $key ] : null;
	}

	/**
	 * A plain-text description from the excerpt, or the start of the content.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private function get_description( $post ) {
		$source = '' !== trim( (string) $post->post_excerpt ) ? (string) $post->post_excerpt : strip_shortcodes( (string) $post->post_content );
		return $this->plain_text( wp_trim_words( wp_strip_all_tags( $source ), 55, '' ) );
	}

	/**
	 * Trimmed string post meta.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return string
	 */
	private function meta( $post_id, $key ) {
		$value = get_post_meta( $post_id, $key, true );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Strip tags and decode entities so JSON carries plain text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function plain_text( $text ) {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Render the <script type="application/ld+json"> tag for a post.
	 *
	 * JSON_HEX_TAG / JSON_HEX_AMP encode `<`, `>` and `&` as \u escapes, so a
	 * value containing `</script>` cannot break out of the element.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public function render_script_tag( $post_id ) {
		return $this->encode_script_tag( $this->build_schema_for_post( $post_id ) );
	}

	/**
	 * Encode a schema payload as a JSON-LD script tag.
	 *
	 * @param array|null $schema Payload.
	 * @return string
	 */
	private function encode_script_tag( $schema ) {
		if ( empty( $schema ) ) {
			return '';
		}

		$json = wp_json_encode( $schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json ) {
			return '';
		}

		return '<script type="application/ld+json">' . $json . '</script>';
	}
}
