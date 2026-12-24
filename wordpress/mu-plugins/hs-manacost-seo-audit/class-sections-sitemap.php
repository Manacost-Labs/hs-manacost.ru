<?php
/**
 * Sitemaps for virtual site sections and active deck archetypes.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Serves /sitemap-sections.xml (virtual Arena & Battlegrounds section pages not listed elsewhere)
 * and /sitemap-deck-archetypes.xml (active archetype pages matching their canonical mode URLs).
 */
final class HS_Manacost_SEO_Sections_Sitemap {

	public const SECTIONS_PATH   = '/sitemap-sections.xml';
	public const ARCHETYPES_PATH = '/sitemap-deck-archetypes.xml';

	/** Section pages already offered to IndexNow. */
	private const INDEXNOW_OPTION = 'hs_sections_indexnow';

	/**
	 * Section paths and the class that can disable each route.
	 *
	 * @var array<string, string>
	 */
	private const SECTIONS = array(
		'/arena/class-tier-list/'  => 'HS_Arena_Class_Tiers_Page',
		'/arena/legendary-groups/' => 'HS_Arena_Legendaries_Page',
		'/expansions/'             => 'HS_Expansions_Page',
		'/patches/'                => 'HS_Expansions_Page',
		'/battleground/seasons/'   => 'HS_Expansions_Page',
		'/battleground/video/'     => 'HS_BG_Video_Page',
	);

	/** Run after mirror redirect (-1000) and IndexPilot router (1). */
	public static function register(): void {
		add_action( 'parse_request', array( self::class, 'serve' ), 2 );
		add_filter( 'robots_txt', array( self::class, 'robots' ), 30, 2 );
		// IndexPilot's own send event, right before it takes the queue (10).
		add_action( 'indexpilot_indexnow_send', array( self::class, 'offer' ), 5, 0 );
	}

	/**
	 * Adds the section pages that appeared since the last send to IndexPilot's IndexNow queue: a new patch page
	 * should not wait for the next reading of the sitemap, which can be days away.
	 */
	public static function offer(): void {
		$factory  = array( 'IndexPilot\\Plugin', 'instance' );
		$notifier = is_callable( $factory ) ? $factory()->indexnow() : null;
		if ( null === $notifier || ! $notifier->enabled() || ! self::available() ) {
			return;
		}
		$urls  = self::section_urls();
		$known = get_option( self::INDEXNOW_OPTION, array() );
		foreach ( array_diff( $urls, is_array( $known ) ? $known : array() ) as $url ) {
			$notifier->queue()->add( $url );
		}
		update_option( self::INDEXNOW_OPTION, $urls, false );
	}

	/** Only advertise and serve on the public primary production host. */
	public static function available(): bool {
		return 'production' === wp_get_environment_type()
			&& 'https://hs-manacost.ru' === home_url()
			&& ( ! class_exists( 'Manacost_Domain_Mirror' ) || ( ! Manacost_Domain_Mirror::is_mirror() && ! Manacost_Domain_Mirror::is_direct_host() ) )
			&& '1' === (string) get_option( 'blog_public' );
	}

	/**
	 * Returns indexable virtual section URLs.
	 *
	 * @return list<string>
	 */
	public static function section_urls(): array {
		$urls = array();
		foreach ( self::SECTIONS as $path => $owner_class ) {
			if ( class_exists( $owner_class ) && method_exists( $owner_class, 'disabled' ) && $owner_class::disabled() ) {
				continue;
			}
			$urls[] = home_url( $path );
			if ( '/patches/' === $path && class_exists( 'HS_Patch_Archive' ) ) {
				$urls = array_merge( $urls, HS_Patch_Archive::urls() );
			}
		}
		// Meta lists are noindex until their own default slice has rows for the current patch.
		if ( class_exists( 'HS_Meta_Page' ) && ! HS_Meta_Page::disabled() ) {
			foreach ( HS_Meta_Page::PATHS as $format => $path ) {
				if ( HS_Meta_Data::view( $format, HS_Meta_Data::DEFAULTS )['rows'] ) {
					$urls[] = home_url( $path );
				}
			}
		}
		return $urls;
	}

	/**
	 * Returns canonical URLs of active deck_archetype pages (with mode query when set).
	 *
	 * @return list<string>
	 */
	public static function archetype_urls(): array {
		if ( ! function_exists( 'taxonomy_exists' ) || ! taxonomy_exists( 'deck_archetype' ) ) {
			return array();
		}
		$cache_key = 'hs_seo_archetype_sitemap_urls_v2';
		if ( function_exists( 'get_transient' ) ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return array_values( array_filter( array_map( 'strval', $cached ) ) );
			}
		}
		$terms = get_terms(
			array(
				'taxonomy'   => 'deck_archetype',
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'number'     => 500,
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}

		$placeholders = array( 'chernovik', 'bez-arhetipa', 'other', 'draft' );
		$urls         = array();
		foreach ( $terms as $term ) {
			if ( in_array( $term->slug, $placeholders, true ) || $term->count < 1 ) {
				continue;
			}
			if ( function_exists( 'get_term_meta' ) && filter_var( get_term_meta( (int) $term->term_id, '_indexpilot_noindex', true ), FILTER_VALIDATE_BOOLEAN ) ) {
				continue;
			}
			$link = get_term_link( $term, 'deck_archetype' );
			if ( ! is_string( $link ) || '' === $link ) {
				continue;
			}
			$mode = self::primary_mode_for_archetype( (int) $term->term_id );
			// The canonical stats detail has its own sitemap and indexability rules.
			if ( class_exists( 'HS_Archetypes_Links' ) && '' !== HS_Archetypes_Links::archive_path( (int) $term->term_id, $mode ) ) {
				continue;
			}
			if ( '' !== $mode ) {
				$link = add_query_arg( 'hs_mode', $mode, $link );
			}
			$urls[] = $link;
		}
		$urls = array_values( array_unique( $urls ) );
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $cache_key, $urls, 15 * MINUTE_IN_SECONDS );
		}
		return $urls;
	}

	/**
	 * Advertises both sitemaps in robots.txt on the public primary host only.
	 *
	 * @param string $output    Existing robots.txt content.
	 * @param bool   $is_public WordPress visibility flag.
	 */
	public static function robots( string $output, bool $is_public ): string {
		if ( ! $is_public || ! self::available() ) {
			return $output;
		}
		$text  = rtrim( $output );
		$paths = array( self::SECTIONS_PATH );
		if ( ! function_exists( 'taxonomy_exists' ) || taxonomy_exists( 'deck_archetype' ) ) {
			$paths[] = self::ARCHETYPES_PATH;
		}
		foreach ( $paths as $path ) {
			$line = 'Sitemap: ' . home_url( $path );
			if ( ! str_contains( $text, $line ) ) {
				$text = '' === $text ? $line : $text . "\n" . $line;
			}
		}
		return $text . "\n";
	}

	/** Serves the XML sitemap when the exact path matches. */
	public static function serve(): void {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- exact path comparison only.
		if ( ! is_string( $uri ) || ! self::available() ) {
			return;
		}
		$path = explode( '?', $uri, 2 )[0];
		if ( self::SECTIONS_PATH === $path ) {
			self::output_xml( self::section_urls() );
		}
		if ( self::ARCHETYPES_PATH === $path ) {
			self::output_xml( self::archetype_urls() );
		}
	}

	/**
	 * Emits a standard sitemap urlset and exits.
	 *
	 * @param array<int, string> $urls Canonical URLs.
	 * @phpstan-param list<string> $urls
	 */
	private static function output_xml( array $urls ): void {
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		foreach ( $urls as $url ) {
			echo '<url><loc>' . esc_xml( $url ) . '</loc></url>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_xml escapes XML output.
		}
		echo '</urlset>' . "\n";
		exit;
	}

	/**
	 * Resolves the latest non-archived deck's mode slug for an archetype term.
	 *
	 * @param int $term_id Archetype term ID.
	 */
	private static function primary_mode_for_archetype( int $term_id ): string {
		if ( $term_id < 1 || ! function_exists( 'get_posts' ) ) {
			return '';
		}
		$ids = get_posts(
			array(
				'post_type'      => 'hs_deck',
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- single-row ID lookup cached for 15 minutes in archetype_urls().
					array(
						'taxonomy' => 'deck_archetype',
						'field'    => 'term_id',
						'terms'    => $term_id,
					),
				),
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- single-row ID lookup excluding hidden/archived decks, cached 15 minutes.
					'relation' => 'AND',
					array(
						'relation' => 'OR',
						array(
							'key'     => '_hide_from_feed',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => '_hide_from_feed',
							'value'   => '1',
							'compare' => '!=',
						),
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => '_hs_deck_archived',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => '_hs_deck_archived',
							'value'   => '1',
							'compare' => '!=',
						),
					),
				),
			)
		);
		if ( array() === $ids ) {
			return '';
		}
		$modes = get_the_terms( (int) $ids[0], 'deck_mode' );
		if ( ! is_array( $modes ) || array() === $modes ) {
			return '';
		}
		$slug = sanitize_title( (string) ( $modes[0]->slug ?? '' ) );
		return in_array( $slug, array( 'standart', 'volnyj', 'tavern' ), true ) ? $slug : '';
	}
}
