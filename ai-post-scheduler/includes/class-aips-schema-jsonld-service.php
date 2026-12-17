<?php
/**
 * Service for Structured JSON-LD Schema Injection (Product, Review, Offer)
 * from CPT meta / custom fields.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Schema_Jsonld_Service {

	/**
	 * Build a schema.org JSON-LD payload for a post from its meta fields.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null Associative array ready for wp_json_encode(), or null if no schema meta found.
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

		$price    = get_post_meta( $post_id, 'price', true );
		$rating   = get_post_meta( $post_id, 'rating', true );
		$currency = get_post_meta( $post_id, 'currency', true );
		$sku      = get_post_meta( $post_id, 'sku', true );
		$brand    = get_post_meta( $post_id, 'brand', true );
		$url      = get_post_meta( $post_id, 'affiliate_url', true );

		if ( '' === $price && '' === $rating && '' === $sku ) {
			return null;
		}

		$schema = array(
			'@context' => 'https://schema.org',
			'@type'    => 'Product',
			'name'     => get_the_title( $post ),
		);

		if ( '' !== $sku ) {
			$schema['sku'] = (string) $sku;
		}
		if ( '' !== $brand ) {
			$schema['brand'] = array(
				'@type' => 'Brand',
				'name'  => (string) $brand,
			);
		}
		if ( '' !== $price ) {
			$schema['offers'] = array(
				'@type'         => 'Offer',
				'price'         => (string) $price,
				'priceCurrency' => '' !== $currency ? strtoupper( (string) $currency ) : 'USD',
				'availability'  => 'https://schema.org/InStock',
				'url'           => '' !== $url ? esc_url_raw( (string) $url ) : get_permalink( $post ),
			);
		}
		if ( '' !== $rating && is_numeric( $rating ) ) {
			$schema['aggregateRating'] = array(
				'@type'       => 'AggregateRating',
				'ratingValue' => (float) $rating,
				'bestRating'  => 5,
				'worstRating' => 1,
				'ratingCount' => max( 1, absint( get_post_meta( $post_id, 'rating_count', true ) ) ),
			);
		}

		return $schema;
	}

	/**
	 * Render the <script type="application/ld+json"> tag for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public function render_script_tag( $post_id ) {
		$schema = $this->build_schema_for_post( $post_id );
		if ( empty( $schema ) ) {
			return '';
		}
		return '<script type="application/ld+json">' . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES ) . '</script>';
	}
}
