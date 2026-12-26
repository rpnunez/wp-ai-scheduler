<?php
/**
 * Affiliate Link Inserter Service
 *
 * Injects affiliate CTA blocks into post content based on mapping configuration.
 * Optionally uses AI to find a natural in-content anchor location.
 *
 * @package AI_Post_Scheduler
 * @since 3.1.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Affiliate_Link_Inserter_Service {

	/**
	 * Post meta key that records which mapping IDs have already been injected,
	 * preventing duplicate injection across generation-time and post-save paths.
	 */
	const INJECTED_META_KEY = '_aips_affiliate_injected';

	/**
	 * Placeholder substituted with the affiliate URL in cta_html templates.
	 */
	const URL_PLACEHOLDER = '{{affiliate_url}}';

	/**
	 * @var AIPS_AI_Service
	 */
	private $ai_service;

	/**
	 * @var AIPS_Logger
	 */
	private $logger;

	public function __construct( $ai_service = null, $logger = null ) {
		$this->ai_service = $ai_service ?: new AIPS_AI_Service();
		$this->logger     = $logger     ?: new AIPS_Logger();
	}

	// -------------------------------------------------------------------------
	// Post-save path
	// -------------------------------------------------------------------------

	/**
	 * Inject affiliate links into an existing saved post.
	 *
	 * Reads the post content, applies all applicable mappings that have not
	 * been injected yet, then saves via wp_update_post().
	 *
	 * @param int      $post_id  WordPress post ID.
	 * @param object[] $mappings Mapping rows from AIPS_Affiliate_Links_Repository.
	 * @return void
	 */
	public function inject( $post_id, array $mappings ) {
		$post = get_post( absint( $post_id ) );

		if ( ! $post ) {
			$this->logger->log( "Affiliate link injection skipped: post {$post_id} not found.", 'warning' );
			return;
		}

		$already_injected = $this->get_injected_ids( $post_id );
		$content          = $post->post_content;
		$injected_ids     = array();

		foreach ( $mappings as $mapping ) {
			$mapping_id = (int) $mapping->id;

			if ( in_array( $mapping_id, $already_injected, true ) ) {
				continue;
			}

			$content      = $this->apply_mapping( $content, $mapping );
			$injected_ids[] = $mapping_id;
		}

		if ( empty( $injected_ids ) ) {
			return;
		}

		$updated = wp_update_post( array(
			'ID'           => $post_id,
			'post_content' => wp_slash( $content ),
		) );

		if ( ! is_wp_error( $updated ) && 0 !== $updated ) {
			$this->record_injected_ids( $post_id, array_merge( $already_injected, $injected_ids ) );
			$this->logger->log(
				sprintf( 'Affiliate links injected into post %d: mapping IDs %s', $post_id, implode( ', ', $injected_ids ) ),
				'info'
			);
		} else {
			$this->logger->log(
				sprintf( 'Failed to update post %d during affiliate link injection', $post_id ),
				'error'
			);
		}
	}

	// -------------------------------------------------------------------------
	// Generation-time path
	// -------------------------------------------------------------------------

	/**
	 * Inject affiliate links into a content string before the post is saved.
	 *
	 * Returns the modified content. Duplicate tracking is not possible here
	 * (no post ID yet), so every matching mapping is applied.
	 *
	 * @param string   $content  Raw post content.
	 * @param object[] $mappings Mapping rows from AIPS_Affiliate_Links_Repository.
	 * @return string Modified content.
	 */
	public function inject_into_content( $content, array $mappings ) {
		foreach ( $mappings as $mapping ) {
			$content = $this->apply_mapping( $content, $mapping );
		}

		return $content;
	}

	// -------------------------------------------------------------------------
	// Core injection logic
	// -------------------------------------------------------------------------

	/**
	 * The URL readers see for an offer: its /go/<cloak_slug> link when cloaked,
	 * otherwise the raw affiliate URL.
	 *
	 * @param object $mapping Mapping row.
	 * @return string
	 */
	public function get_public_url( $mapping ) {
		return self::public_url_for( $mapping );
	}

	/**
	 * Static form of get_public_url(), for callers (e.g. deal expiration) that
	 * need an offer's public URL without constructing the AI-backed inserter.
	 *
	 * @param object $mapping Mapping row.
	 * @return string
	 */
	public static function public_url_for( $mapping ) {
		if ( ! empty( $mapping->cloak_slug ) ) {
			return home_url( AIPS_Cloak_Redirect_Service::PATH_PREFIX . sanitize_title( $mapping->cloak_slug ) );
		}
		return isset( $mapping->affiliate_url ) ? (string) $mapping->affiliate_url : '';
	}

	/**
	 * Apply a single mapping to content: CTA block placement + optional AI injection.
	 *
	 * @param string $content Post content.
	 * @param object $mapping Mapping row.
	 * @return string Modified content.
	 */
	private function apply_mapping( $content, $mapping ) {
		// Cloaked offers link through /go/<slug> so the click is tracked.
		$affiliate_url = $this->get_public_url( $mapping );
		$cta_html      = (string) $mapping->cta_html;
		$max           = max( 1, (int) $mapping->cta_max_insertions );

		if ( ! empty( $cta_html ) ) {
			$rendered_cta = str_replace( self::URL_PLACEHOLDER, esc_url( $affiliate_url ), $cta_html );
			$content      = $this->insert_cta_block( $content, $rendered_cta, $mapping, $max );
		}

		if ( ! empty( $mapping->use_ai_injection ) ) {
			$content = $this->apply_ai_injection( $content, $affiliate_url, (string) $mapping->tag );
		}

		return $content;
	}

	/**
	 * Place the CTA block at the configured position within the content.
	 *
	 * @param string $content      Post content.
	 * @param string $rendered_cta Rendered CTA HTML (URL already substituted).
	 * @param object $mapping      Mapping row.
	 * @param int    $max          Maximum insertions allowed.
	 * @return string
	 */
	private function insert_cta_block( $content, $rendered_cta, $mapping, $max ) {
		$position = (string) $mapping->cta_position;

		switch ( $position ) {
			case 'prepend':
				return $rendered_cta . "\n" . $content;

			case 'after_heading':
				return $this->insert_after_heading( $content, $rendered_cta, (string) $mapping->cta_heading, $max );

			case 'after_text':
				return $this->insert_after_text( $content, $rendered_cta, (string) $mapping->cta_match_text, $max );

			case 'append':
			default:
				return $content . "\n" . $rendered_cta;
		}
	}

	/**
	 * Insert the CTA block after each occurrence of a heading (up to $max times).
	 *
	 * Heading matching is case-insensitive and works with h1–h6 tags.
	 *
	 * @param string $content       Post content.
	 * @param string $rendered_cta  CTA HTML.
	 * @param string $heading_text  Heading text to match.
	 * @param int    $max           Maximum insertions.
	 * @return string
	 */
	private function insert_after_heading( $content, $rendered_cta, $heading_text, $max ) {
		if ( empty( $heading_text ) ) {
			return $content . "\n" . $rendered_cta;
		}

		$escaped   = preg_quote( $heading_text, '/' );
		$inserted  = 0;

		$content = preg_replace_callback(
			'/<h[1-6][^>]*>\s*(?:<[^>]+>)*\s*' . $escaped . '\s*(?:<\/[^>]+>)*\s*<\/h[1-6]>/i',
			function ( $match ) use ( $rendered_cta, $max, &$inserted ) {
				if ( $inserted >= $max ) {
					return $match[0];
				}
				$inserted++;
				return $match[0] . "\n" . $rendered_cta;
			},
			$content
		);

		if ( 0 === $inserted ) {
			$content .= "\n" . $rendered_cta;
		}

		return $content;
	}

	/**
	 * Insert the CTA block after each occurrence of an arbitrary text snippet (up to $max times).
	 *
	 * @param string $content      Post content.
	 * @param string $rendered_cta CTA HTML.
	 * @param string $match_text   Text to search for.
	 * @param int    $max          Maximum insertions.
	 * @return string
	 */
	private function insert_after_text( $content, $rendered_cta, $match_text, $max ) {
		if ( empty( $match_text ) ) {
			return $content . "\n" . $rendered_cta;
		}

		$inserted = 0;
		$escaped  = preg_quote( $match_text, '/' );

		$content = preg_replace_callback(
			'/(<[^>]+>)|(' . $escaped . ')/i',
			function ( $match ) use ( $rendered_cta, $max, &$inserted ) {
				if ( ! empty( $match[1] ) ) {
					return $match[0];
				}
				if ( $inserted >= $max ) {
					return $match[0];
				}
				$inserted++;
				return $match[0] . "\n" . $rendered_cta;
			},
			$content
		);

		if ( 0 === $inserted ) {
			$content .= "\n" . $rendered_cta;
		}

		return $content;
	}

	/**
	 * Use AI to identify a natural sentence in the content to anchor the affiliate URL.
	 *
	 * The AI is asked to return the exact sentence that should become an anchor and
	 * the anchor text wrapped in [[double brackets]]. On failure the content is
	 * returned unchanged.
	 *
	 * @param string $content       Post content.
	 * @param string $affiliate_url Affiliate URL.
	 * @param string $tag           Tag name (for context).
	 * @return string
	 */
	private function apply_ai_injection( $content, $affiliate_url, $tag ) {
		$component = new AIPS_Affiliate_Links_Post_Component( null, $this->ai_service, $this->logger );
		return $component->inject_affiliate_link( (string) $content, (string) $affiliate_url, (string) $tag );
	}

	// -------------------------------------------------------------------------
	// Duplicate tracking
	// -------------------------------------------------------------------------

	/**
	 * Return the list of mapping IDs already injected into a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	private function get_injected_ids( $post_id ) {
		$meta = get_post_meta( $post_id, self::INJECTED_META_KEY, true );
		return is_array( $meta ) ? array_map( 'intval', $meta ) : array();
	}

	/**
	 * Persist the updated list of injected mapping IDs.
	 *
	 * @param int   $post_id Post ID.
	 * @param int[] $ids     Combined list of already-injected IDs.
	 * @return void
	 */
	private function record_injected_ids( $post_id, array $ids ) {
		update_post_meta( $post_id, self::INJECTED_META_KEY, array_unique( $ids ) );
	}

	/**
	 * Ensure rel="nofollow sponsored" and target="_blank" are present on target affiliate link in content.
	 *
	 * @param string $content Post content.
	 * @param string $affiliate_url Affiliate URL.
	 * @return string Modified content.
	 */
	public function normalize_affiliate_attributes( $content, $affiliate_url ) {
		if ( empty( $content ) || empty( $affiliate_url ) ) {
			return $content;
		}

		$variants = array_unique( array(
			$affiliate_url,
			esc_url_raw( $affiliate_url ),
			esc_url( $affiliate_url ),
			htmlspecialchars( $affiliate_url, ENT_QUOTES, 'UTF-8' ),
		) );

		foreach ( $variants as $variant ) {
			$md_pattern = '/\[([^\]]+)\]\(' . preg_quote( $variant, '/' ) . '\)/i';
			$content    = preg_replace_callback( $md_pattern, static function ( $mm ) use ( $affiliate_url ) {
				return '<a href="' . esc_url( $affiliate_url ) . '">' . esc_html( $mm[1] ) . '</a>';
			}, (string) $content );
		}

		$escaped_variants = implode( '|', array_map( static function ( $v ) { return preg_quote( $v, '/' ); }, $variants ) );
		return preg_replace_callback(
			'/<a\s+([^>]*?)href=(["\'])(' . $escaped_variants . ')\2([^>]*?)>/i',
			function( $m ) {
				$before = $m[1];
				$url    = html_entity_decode( $m[3], ENT_QUOTES, 'UTF-8' );
				$after  = $m[4];
				$tag    = $before . ' ' . $after;

				// Remove existing rel and target to re-add cleanly.
				$tag = preg_replace( '/(?:^|\s)rel=(["\']).*?\1/i', '', $tag );
				$tag = preg_replace( '/(?:^|\s)target=(["\']).*?\1/i', '', $tag );

				$clean_tag = trim( (string) $tag );
				$prefix    = ! empty( $clean_tag ) ? ' ' . $clean_tag : '';

				return '<a' . $prefix . ' href="' . esc_url( $url ) . '" rel="nofollow sponsored noopener" target="_blank">';
			},
			$content
		);
	}

	/**
	 * Verify <a> tags matching host+path of $affiliate_url and restore exact query parameters
	 * if the AI model stripped or altered them.
	 *
	 * @param string $content           Post HTML content.
	 * @param string $affiliate_url     Canonical affiliate URL.
	 * @param bool   $enforce_sponsored Whether to enforce rel="nofollow sponsored noopener" and target="_blank".
	 * @return string
	 */
	public function verify_and_restore_query_params( $content, $affiliate_url, $enforce_sponsored = true ) {
		if ( '' === $content || '' === $affiliate_url || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $content;
		}

		$target_parts = wp_parse_url( $affiliate_url );
		if ( empty( $target_parts['host'] ) ) {
			return $content;
		}

		$target_host  = strtolower( $target_parts['host'] );
		$target_path  = isset( $target_parts['path'] ) ? untrailingslashit( $target_parts['path'] ) : '';
		$target_query = array();
		if ( isset( $target_parts['query'] ) ) {
			parse_str( $target_parts['query'], $target_query );
		}

		// Nothing to restore for URLs without query parameters, and a bare-host
		// URL would match every link to that domain.
		$restore_query = ! empty( $target_query ) && '' !== $target_path;

		$processor = new WP_HTML_Tag_Processor( $content );
		while ( $processor->next_tag( 'a' ) ) {
			$href = $processor->get_attribute( 'href' );
			if ( ! is_string( $href ) || '' === $href ) {
				continue;
			}
			$href_parts = wp_parse_url( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ) );
			if ( empty( $href_parts['host'] ) ) {
				continue;
			}
			$href_host = strtolower( $href_parts['host'] );
			$href_path = isset( $href_parts['path'] ) ? untrailingslashit( $href_parts['path'] ) : '';

			if ( $href_host !== $target_host || $href_path !== $target_path ) {
				continue;
			}

			if ( $restore_query ) {
				$href_query = array();
				if ( isset( $href_parts['query'] ) ) {
					parse_str( $href_parts['query'], $href_query );
				}
				// A link whose parameters conflict with this offer's belongs to a
				// different offer on the same host and path: leave it alone.
				$conflict = false;
				foreach ( $href_query as $key => $value ) {
					if ( isset( $target_query[ $key ] ) && $target_query[ $key ] !== $value ) {
						$conflict = true;
						break;
					}
				}
				if ( $conflict ) {
					continue;
				}
				$processor->set_attribute( 'href', esc_url_raw( $affiliate_url ) );
			}

			if ( $enforce_sponsored ) {
				$processor->set_attribute( 'rel', 'nofollow sponsored noopener' );
				$processor->set_attribute( 'target', '_blank' );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Append or prepend FTC affiliate disclosure if enabled.
	 *
	 * @param string $content Post content.
	 * @return string Modified content.
	 */
	public function apply_disclosure( $content ) {
		$config = AIPS_Config::get_instance();
		if ( ! $config->get_option( 'aips_affiliate_disclosure_enabled', false ) ) {
			return $content;
		}

		$text = trim( (string) $config->get_option( 'aips_affiliate_disclosure_text', '' ) );
		if ( empty( $text ) ) {
			return $content;
		}

		$pos  = $config->get_option( 'aips_affiliate_disclosure_position', 'top' );
		$html = '<div class="aips-affiliate-disclosure"><p><em>' . wp_kses_post( $text ) . '</em></p></div>';

		// Avoid duplicate disclosure.
		if ( strpos( $content, 'aips-affiliate-disclosure' ) !== false || strpos( $content, esc_html( $text ) ) !== false ) {
			return $content;
		}

		return ( 'bottom' === $pos ) ? $content . "\n\n" . $html : $html . "\n\n" . $content;
	}
}
