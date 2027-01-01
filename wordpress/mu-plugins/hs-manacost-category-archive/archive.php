<?php
/**
 * Category and tag pages: template switch, «Популярные» order, assets and cache hooks.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-static-assets/version.php';
require_once __DIR__ . '/../common-virtual-page/masthead.php';

/**
 * Replaces the Newspaper category and tag templates with the Manacost header and article list.
 *
 * Kill switch: define( 'HS_CATEGORY_ARCHIVE_DISABLED', true ) in wp-config.php.
 */
final class HS_Category_Archive {

	public const VERSION = '1.2.6';
	public const POPULAR = 'popular';

	/** Bundled card art: width and height of the large file, horizontal focus on phones (%). */
	public const ARTS = array(
		'ragnaros'         => array( 1400, 467, 60 ),
		'gurubashi'        => array( 1319, 439, 45 ),
		'reno'             => array( 1200, 400, 45 ),
		'brawl'            => array( 1400, 466, 50 ),
		'deathwing'        => array( 862, 287, 50 ),
		'ysera'            => array( 1018, 339, 55 ),
		'brann'            => array( 1200, 400, 45 ),
		'cho'              => array( 1024, 341, 50 ),
		'elise'            => array( 1200, 400, 50 ),
		'leeroy'           => array( 1050, 350, 40 ),
		'arcane-intellect' => array( 1371, 457, 50 ),
		'millhouse'        => array( 721, 240, 50 ),
		'novice-engineer'  => array( 1400, 466, 60 ),
		'sylvanas'         => array( 1068, 356, 50 ),
		'harrison'         => array( 882, 294, 50 ),
		'finley'           => array( 1000, 333, 50 ),
		'onyxia'           => array( 750, 250, 55 ),
		'malygos'          => array( 750, 250, 60 ),
		'tirion'           => array( 800, 266, 45 ),
		'kelthuzad'        => array( 1024, 341, 50 ),
		'alexstrasza'      => array( 1042, 347, 40 ),
	);

	/** Hook everything unless the kill switch is set. */
	public static function register(): void {
		if ( defined( 'HS_CATEGORY_ARCHIVE_DISABLED' ) && HS_CATEGORY_ARCHIVE_DISABLED ) {
			return;
		}
		// After tdc_template_include (99), which hands category.php and tag.php to the Standard Pack.
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
		// Our template has no Newspaper featured grid. Keep its posts in the main loop.
		add_filter( 'tdb_category_template_query_overwrite', static fn( $handled ) => $handled || self::is_request() );
		add_action( 'pre_get_posts', array( self::class, 'order' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		// After IndexPilot (999), which replaces the whole directive set.
		add_filter( 'wp_robots', array( self::class, 'robots' ), 1000 );
		add_filter( 'aioseo_robots_meta', array( self::class, 'aioseo_robots' ) );
		add_action( 'transition_post_status', array( self::class, 'forget' ), 10, 3 );
		add_action( 'set_object_terms', array( self::class, 'forget_terms' ), 10, 6 );
		add_action( 'deleted_term_relationships', array( self::class, 'forget_removed_terms' ), 10, 3 );
		HS_Category_Archive_Hubs::register();
		HS_Category_Archive_Top_Decks::register();
	}

	/**
	 * Use our template for category and tag archives.
	 *
	 * @param string $template Template chosen so far.
	 */
	public static function template( string $template ): string {
		return self::is_request() ? __DIR__ . '/template.php' : $template;
	}

	/** Whether the current request is a category or tag page this plugin renders. */
	public static function is_request(): bool {
		return ( is_category() || is_tag() ) && ! is_feed() && get_queried_object() instanceof WP_Term;
	}

	/**
	 * «Популярные» sorts the main category or tag query by the Newspaper view counter.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function order( WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() || $query->is_feed() || ! ( $query->is_category() || $query->is_tag() ) || self::POPULAR !== self::sort() ) {
			return;
		}
		$query->set( 'meta_key', HS_Category_Archive_Data::VIEWS_META ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- explicit opt-in sort on one archive page.
		$query->set(
			'orderby',
			array(
				'meta_value_num' => 'DESC',
				'date'           => 'DESC',
			)
		);
	}

	/** Requested order: «popular» or «new». */
	public static function sort(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display switch.
		$raw = isset( $_GET['sort'] ) ? sanitize_key( wp_unslash( $_GET['sort'] ) ) : '';
		return self::POPULAR === $raw ? self::POPULAR : 'new';
	}

	/**
	 * Keep «Популярные» and duplicate hub variants out of the index.
	 *
	 * @param array<string, bool|string> $robots Robots directives.
	 * @return array<string, bool|string>
	 */
	public static function robots( array $robots ): array {
		if ( self::is_variant() ) {
			unset( $robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}
		return $robots;
	}

	/**
	 * Same rule for All in One SEO, which removes core wp_robots filters (active on staging).
	 *
	 * @param mixed $attributes AIOSEO robots attributes.
	 * @return array<string, string>
	 */
	public static function aioseo_robots( $attributes ): array {
		$attributes = is_array( $attributes ) ? $attributes : array();
		if ( self::is_variant() ) {
			$attributes['noindex'] = 'noindex';
			unset( $attributes['index'] );
		}
		return $attributes;
	}

	/** Whether this page repeats another one: «Популярные» order, or a duplicate hub variant. */
	private static function is_variant(): bool {
		return ( ( is_category() || is_tag() ) && self::POPULAR === self::sort() ) || HS_Category_Archive_Hubs::is_variant();
	}

	/** Category styling is also used by tier lists without archive pagination. */
	public static function enqueue_style(): void {
		HS_Section_Masthead::enqueue_style();
	}

	/** Scoped stylesheet and the «Показать ещё» script, only on category, tag and hub pages. */
	public static function enqueue(): void {
		if ( ! self::is_request() && ! HS_Category_Archive_Hubs::is_request() && ! HS_Category_Archive_Top_Decks::is_request() ) {
			return;
		}
		self::enqueue_style();
		wp_enqueue_script(
			'hs-category-archive',
			plugin_dir_url( __FILE__ ) . 'category-archive.js',
			array(),
			hs_static_asset_version( __DIR__ . '/category-archive.js', self::VERSION ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Drop cached counters when a post enters or leaves the published state.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public static function forget( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'post' === $post->post_type && ( 'publish' === $new_status || 'publish' === $old_status ) ) {
			HS_Category_Archive_Data::forget_post( $post->ID );
			HS_Category_Archive_Hubs::forget();
		}
	}

	/**
	 * Drop cached counters when a published post gains or loses a rubric or tag.
	 *
	 * Status changes are handled by forget(); this covers editing the terms of a post that stays published.
	 *
	 * @param int|string $object_id  Object ID.
	 * @param mixed      $terms      Terms as passed to wp_set_object_terms().
	 * @param mixed      $tt_ids     New term taxonomy IDs.
	 * @param string     $taxonomy   Taxonomy.
	 * @param bool       $append     Whether the terms were appended.
	 * @param mixed      $old_tt_ids Previous term taxonomy IDs.
	 */
	public static function forget_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ): void {
		unset( $terms, $append );
		if ( 'post_tag' !== $taxonomy && 'category' !== $taxonomy ) {
			return;
		}
		$post = get_post( (int) $object_id );
		if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || 'publish' !== $post->post_status ) {
			return;
		}
		$new     = array_map( 'intval', is_array( $tt_ids ) ? $tt_ids : array() );
		$old     = array_map( 'intval', is_array( $old_tt_ids ) ? $old_tt_ids : array() );
		$changed = array_unique( array_merge( array_diff( $new, $old ), array_diff( $old, $new ) ) );
		$ids     = array();
		foreach ( $changed as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', $tt_id, $taxonomy );
			if ( $term instanceof WP_Term ) {
				$ids[] = (int) $term->term_id;
			}
		}
		if ( array() === $ids ) {
			return;
		}
		if ( 'post_tag' === $taxonomy ) {
			array_map( array( HS_Category_Archive_Data::class, 'forget_tag' ), $ids );
			return;
		}
		HS_Category_Archive_Data::forget_rubrics( $ids );
		HS_Category_Archive_Hubs::forget();
		// The tabs, art and topic words of the post's tags follow the rubrics of their posts.
		$tags = wp_get_post_tags( (int) $object_id, array( 'fields' => 'ids' ) );
		foreach ( is_array( $tags ) ? $tags : array() as $tag ) {
			HS_Category_Archive_Data::forget_tag_rubrics( (int) $tag );
		}
	}

	/**
	 * Same for terms removed one by one with wp_remove_object_terms() (`wp post term remove`, plugins).
	 *
	 * @param int|string $object_id Object ID.
	 * @param mixed      $tt_ids    Removed term taxonomy IDs.
	 * @param string     $taxonomy  Taxonomy.
	 */
	public static function forget_removed_terms( $object_id, $tt_ids, $taxonomy ): void {
		self::forget_terms( $object_id, array(), array(), $taxonomy, false, $tt_ids );
	}

	/**
	 * Everything the template prints.
	 *
	 * @return array<string, mixed>
	 */
	public static function page_model(): array {
		global $wp_query;
		$term = get_queried_object();
		if ( ! $term instanceof WP_Term || ! $wp_query instanceof WP_Query ) {
			return array();
		}

		$url  = get_term_link( $term );
		$url  = is_string( $url ) ? $url : home_url( '/' );
		$page = self::model( $term, $wp_query, max( 1, (int) get_query_var( 'paged' ) ), $url );
		if ( 'new' === $page['sort'] ) {
			// The main query counts exactly what the list shows.
			$page['stats']['total'] = (int) $wp_query->found_posts;
		}
		return $page + self::heading( $term, (int) $page['stats']['total'], $page['crest_base'] );
	}

	/**
	 * Title, description, breadcrumbs, crest, tabs and layout of a category or tag page.
	 *
	 * @param WP_Term $term       Category or tag.
	 * @param int     $total      Posts in the listing.
	 * @param string  $crest_base Crest directory URL.
	 * @return array<string, mixed>
	 */
	public static function heading( WP_Term $term, int $total, string $crest_base ): array {
		$tag         = HS_Category_Archive_Data::is_tag( $term );
		$name        = HS_Category_Archive_Data::heading_name( $term );
		$description = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( term_description( $term->term_id ) ) ) );
		$class       = HS_Category_Archive_Data::class_key( $term );
		$heading     = array(
			'title'       => $name,
			'description' => $description,
			'crumbs'      => HS_Category_Archive_Data::crumbs( $term ),
			'crest'       => '' !== $class ? $crest_base . $class . '.webp' : '',
			'tabs'        => HS_Category_Archive_Data::tabs( $term, $total ),
			'sidebar'     => self::has_sidebar( $term ),
		);
		if ( $tag ) {
			// Tags are often lower case («интервью») and have no description in WordPress.
			$heading['description'] = '' !== $description ? $description : HS_Category_Archive_Seo::intro( $term );
			$heading['empty']       = 'С этим тегом пока нет материалов.';
		} else {
			$heading['title'] = match ( $term->slug ) {
				'polya-srazhenij' => 'Поля сражений Hearthstone',
				'novosti' => 'Новости и патчи Hearthstone',
				'meta-game' => 'Мета Hearthstone',
				default => $heading['title'],
			};
		}
		return $heading;
	}

	/**
	 * Header art, counters, rows, sort switch and paging of one page of a rubric listing.
	 *
	 * Shared by category pages and the hub pages built on a rubric (HS_Category_Archive_Hubs).
	 *
	 * @param WP_Term  $term  Rubric.
	 * @param WP_Query $query Query of the listed page.
	 * @param int      $paged Current page number.
	 * @param string   $url   First page URL of this listing, without the sort argument.
	 * @return array<string, mixed>
	 */
	public static function model( WP_Term $term, WP_Query $query, int $paged, string $url ): array {
		$now   = time();
		$max   = (int) $query->max_num_pages;
		$links = paginate_links(
			array(
				'type'      => 'array',
				'current'   => $paged,
				'total'     => $max,
				'mid_size'  => 1,
				'end_size'  => 1,
				'prev_text' => '<span aria-hidden="true">‹</span><span class="screen-reader-text">Предыдущая страница</span>',
				'next_text' => '<span aria-hidden="true">›</span><span class="screen-reader-text">Следующая страница</span>',
			)
		);
		$base  = plugin_dir_url( __FILE__ );

		// The listing queries hold post objects; ID-only queries never reach this template.
		$posts = array_values( array_filter( $query->posts, static fn( $post ): bool => $post instanceof WP_Post ) );
		if ( function_exists( 'update_post_thumbnail_cache' ) ) {
			update_post_thumbnail_cache( $query );
		}

		return array(
			'now'        => $now,
			'art'        => self::term_art( $term, $base ),
			'crest_base' => $base . 'crests/',
			'stats'      => HS_Category_Archive_Data::stats( $term ),
			'rows'       => HS_Category_Archive_Data::rows( $posts, $term, $now ),
			'sort'       => self::sort(),
			'sort_urls'  => array(
				'new'     => $url,
				'popular' => add_query_arg( 'sort', self::POPULAR, $url ),
			),
			'paged'      => $paged,
			'max_pages'  => $max,
			'page_links' => is_array( $links ) ? $links : array(),
			'next_url'   => $paged < $max ? get_pagenum_link( $paged + 1 ) : '',
		);
	}

	/**
	 * Header image of a rubric or tag page: a term's own wide art when a plugin gives one through
	 * hs_category_archive_term_art (the expansions page does it for the tags of expansions,
	 * mini-sets and Battlegrounds seasons), else the bundled art for its key.
	 *
	 * @param WP_Term $term Rubric or tag.
	 * @param string  $base Plugin URL.
	 * @return array{kind: string, src: string, srcset: string, sizes: string, width: int, height: int, focus: int}
	 */
	public static function term_art( WP_Term $term, string $base ): array {
		/**
		 * Filters the header image of one rubric or tag page.
		 *
		 * @param array<string, mixed>|null $art  Null, or src, srcset, sizes, width, height and focus (0–100) of a wide image.
		 * @param WP_Term                   $term Rubric or tag.
		 */
		$own = apply_filters( 'hs_category_archive_term_art', null, $term );
		if ( is_array( $own ) && self::valid_art( $own ) ) {
			return array(
				'kind'   => 'wide',
				'src'    => (string) $own['src'],
				'srcset' => (string) $own['srcset'],
				'sizes'  => (string) $own['sizes'],
				'width'  => (int) $own['width'],
				'height' => (int) $own['height'],
				'focus'  => (int) $own['focus'],
			);
		}
		return self::art( HS_Category_Archive_Data::art_key( $term ), $base );
	}

	/**
	 * Whether a filtered header image is complete and sane: an http(s) or root-relative address
	 * (plugin URLs follow the site's own scheme; never protocol-relative), a size and a focus in range.
	 *
	 * @param array<mixed> $art Filtered image.
	 */
	private static function valid_art( array $art ): bool {
		foreach ( array( 'src', 'srcset', 'sizes' ) as $key ) {
			if ( ! is_string( $art[ $key ] ?? null ) ) {
				return false;
			}
		}
		return 1 === preg_match( '#^(https?://|/(?!/))[^\s"\'<>]+$#D', $art['src'] )
			&& is_int( $art['width'] ?? null ) && $art['width'] > 0
			&& is_int( $art['height'] ?? null ) && $art['height'] > 0
			&& is_int( $art['focus'] ?? null ) && $art['focus'] >= 0 && $art['focus'] <= 100;
	}

	/**
	 * Header image: src, srcset and the layout kind. A page's own head picture goes before the shared art.
	 *
	 * @param string $key  Art key.
	 * @param string $base Plugin URL.
	 * @return array{kind: string, src: string, srcset: string, sizes: string, width: int, height: int, focus: int}
	 */
	public static function art( string $key, string $base ): array {
		return HS_Section_Masthead::head_art( $key ) ?? self::shared_art( $key, $base );
	}

	/**
	 * Shared art of a key: the fallback of a header, and the picture of small tiles, which a wide head would crop.
	 *
	 * @param string $key  Art key.
	 * @param string $base Plugin URL.
	 * @return array{kind: string, src: string, srcset: string, sizes: string, width: int, height: int, focus: int}
	 */
	public static function shared_art( string $key, string $base ): array {
		if ( str_starts_with( $key, 'class-' ) && is_readable( __DIR__ . '/art/' . $key . '.webp' ) ) {
			return array(
				'kind'   => 'class',
				'src'    => $base . 'art/' . $key . '.webp',
				'srcset' => '',
				'sizes'  => '',
				'width'  => 512,
				'height' => 512,
				'focus'  => 50,
			);
		}
		if ( isset( self::ARTS[ $key ] ) ) {
			list( $width, $height, $focus ) = self::ARTS[ $key ];
			return array(
				'kind'   => 'wide',
				'src'    => $base . 'art/' . $key . '-700.webp',
				'srcset' => $base . 'art/' . $key . '-700.webp 700w, ' . $base . 'art/' . $key . '-1400.webp ' . $width . 'w',
				'sizes'  => '(max-width: 640px) 100vw, 820px',
				'width'  => $width,
				'height' => $height,
				'focus'  => $focus,
			);
		}
		if ( 'battlegrounds' === $key ) {
			return array(
				'kind'   => 'wide',
				'src'    => $base . 'art/battlegrounds-820.webp',
				'srcset' => $base . 'art/battlegrounds-820.webp 820w, ' . $base . 'art/battlegrounds-1640.webp 1640w',
				'sizes'  => '(max-width: 640px) 100vw, 820px',
				'width'  => 1640,
				'height' => 630,
				'focus'  => 50,
			);
		}
		return array(
			'kind'   => 'heroes',
			'src'    => $base . 'art/heroes-838.webp',
			'srcset' => $base . 'art/heroes-838.webp 838w, ' . $base . 'art/heroes-1676.webp 1676w',
			'sizes'  => '(max-width: 640px) 200vw, 838px',
			'width'  => 1676,
			'height' => 432,
			'focus'  => 100,
		);
	}

	/**
	 * Whether the rubric or tag keeps the theme sidebar (VIP is set to «no sidebar» in Newspaper).
	 *
	 * @param WP_Term $term Category or tag.
	 */
	private static function has_sidebar( WP_Term $term ): bool {
		// Newspaper keeps both the per-rubric and the global settings in its td_011 option; tags have one global setting.
		$options = get_option( 'td_011' );
		$options = is_array( $options ) ? $options : array();
		if ( HS_Category_Archive_Data::is_tag( $term ) ) {
			return 'no_sidebar' !== (string) ( $options['tds_tag_sidebar_pos'] ?? '' );
		}
		$position = (string) ( $options['category_options'][ $term->term_id ]['tdc_sidebar_pos'] ?? '' );
		if ( '' === $position ) {
			$position = (string) ( $options['tds_category_sidebar_pos'] ?? '' );
		}
		return 'no_sidebar' !== $position;
	}
}
