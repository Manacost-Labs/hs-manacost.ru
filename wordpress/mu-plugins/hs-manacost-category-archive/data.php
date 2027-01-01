<?php
/**
 * Data for category pages: header art, rubric tabs, counters and article rows.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds plain arrays for the category template; the view escapes them.
 */
final class HS_Category_Archive_Data {

	/** Class rubric slugs mapped to class keys, in the in-game class order. */
	public const CLASSES = array(
		'deathknight-hearthstone' => 'deathknight',
		'oxotnik-na-demonov'      => 'demonhunter',
		'druid-hearthstone'       => 'druid',
		'hunter-hearthstone'      => 'hunter',
		'mage-hearthstone'        => 'mage',
		'paladin-hearthstone'     => 'paladin',
		'zhrec'                   => 'priest',
		'rogue-hearthstone'       => 'rogue',
		'shaman-hearthstone'      => 'shaman',
		'lock-hearthstone'        => 'warlock',
		'warrior-hearthstone'     => 'warrior',
	);

	/**
	 * Header picture per rubric: a page key of heads/ or a shared art of HS_Category_Archive::ARTS; sub-rubrics
	 * inherit their parent's picture.
	 * Class rubrics use their hero, anything unlisted the hero line-up.
	 */
	public const ART_BY_SLUG = array(
		'novosti'                              => 'news',
		'polya-srazhenij'                      => 'bg-section',
		'top-decks-article'                    => 'deck-articles',
		'arena-hearthstone'                    => 'arena-articles',
		'volnyj-rezhim'                        => 'wild-articles',
		'pot'                                  => 'tavern-brawl',
		'vip'                                  => 'vip',
		'meta-game'                            => 'meta-game',
		'gajdy-hearthstone'                    => 'guides',
		'bluepost'                             => 'bluepost',
		'new-dopolnenie'                       => 'new-set',
		'video-hearthstone'                    => 'video',
		'analitika-hearthstone'                => 'analytics',
		'fun-kolodi'                           => 'fun-articles',
		'new-player-hearthstone'               => 'newbies',
		'istoriya'                             => 'history',
		'delaem-kolodu-deshevle'               => 'cheap',
		'priklyuchenie'                        => 'adventure',
		'klassicheskij-rezhim'                 => 'classic',
		'class_in_meta'                        => 'class-meta',
		'duels'                                => 'duels',
		'tvist'                                => 'twist',
		'naemniki'                             => 'mercenaries',
		'blog'                                 => 'blog',
		'anti-guides'                          => 'anti-guides',
		'gajdy-geroi-polej-srazhenij'          => 'bg-guides-heroes',
		'gajdy-po-strategijam-polej-srazhenij' => 'bg-guides-strategies',
		'gajdy-polja-srazhenij'                => 'bg-guides',
	);

	/** Shared listing filter. Older workers without it must omit unfiltered excerpts. */
	public const PUBLIC_INTRO = array( self::class, 'public_intro' );

	public const VIP_SLUG      = 'vip';
	public const VIEWS_META    = 'post_views_count';
	public const NEW_SECONDS   = 3 * DAY_IN_SECONDS;
	public const RECENT_DAYS   = 30;
	public const RELATED_MIN   = 10;
	public const RELATED_LIMIT = 5;
	public const STATS_TTL     = 30 * MINUTE_IN_SECONDS;
	public const RELATED_TTL   = 12 * HOUR_IN_SECONDS;
	public const TAG_RUBRICS   = 6;
	public const TOPIC_MIN     = 2;

	/**
	 * Topic words of tag pages (search title and intro), by the rubrics the tag's posts are filed under.
	 * Class rubrics hold deck guides, so they count as «колоды» too (see topic()).
	 */
	public const TOPICS = array(
		'гайды'   => array( 'gajdy-hearthstone', 'new-player-hearthstone', 'arena-hearthstone', 'anti-guides', 'duels', 'klassicheskij-rezhim', 'priklyuchenie', 'gajdy-geroi-polej-srazhenij', 'gajdy-po-strategijam-polej-srazhenij', 'gajdy-polja-srazhenij' ),
		'колоды'  => array( 'top-decks-article', 'meta-game', 'fun-kolodi', 'delaem-kolodu-deshevle', 'class_in_meta' ),
		'новости' => array( 'novosti', 'new-dopolnenie', 'bluepost' ),
	);

	/**
	 * Whether the term is a post tag rather than a rubric.
	 *
	 * @param WP_Term $term Category or tag.
	 */
	public static function is_tag( WP_Term $term ): bool {
		return 'post_tag' === $term->taxonomy;
	}

	/**
	 * Use the public category name. Title-case the first letter only for tags.
	 *
	 * @param WP_Term $term Category or tag.
	 */
	public static function heading_name( WP_Term $term ): string {
		$name = html_entity_decode( self::display_name( $term ), ENT_QUOTES, 'UTF-8' );
		return self::is_tag( $term ) ? mb_strtoupper( mb_substr( $name, 0, 1 ) ) . mb_substr( $name, 1 ) : $name;
	}

	/**
	 * Class key of a class rubric, or an empty string.
	 *
	 * @param WP_Term $term Category; a tag never is a class rubric, whatever its slug.
	 */
	public static function class_key( WP_Term $term ): string {
		return self::is_tag( $term ) ? '' : ( self::CLASSES[ $term->slug ] ?? '' );
	}

	/**
	 * Header art key: a class hero, a picture inherited from an ancestor, or the common one of the rubrics.
	 *
	 * A tag shows the art of the rubric most of its posts are filed under; the hs_category_archive_art
	 * filter then receives that rubric.
	 *
	 * @param WP_Term $term Category or tag.
	 */
	public static function art_key( WP_Term $term ): string {
		if ( self::is_tag( $term ) ) {
			$rubric = self::tag_rubrics( $term )[0] ?? null;
			return $rubric instanceof WP_Term ? self::art_key( $rubric ) : 'rubric';
		}
		$class = self::class_key( $term );
		if ( '' !== $class ) {
			return 'class-' . $class;
		}
		$key = 'rubric';
		foreach ( array_merge( array( $term ), self::ancestors( $term ) ) as $node ) {
			if ( isset( self::ART_BY_SLUG[ $node->slug ] ) ) {
				$key = self::ART_BY_SLUG[ $node->slug ];
				break;
			}
		}
		/**
		 * Filters the header art of a category page.
		 *
		 * @param string  $key  Art key: a page key of heads/, class-{class} or a key of HS_Category_Archive::ARTS.
		 * @param WP_Term $term Category.
		 */
		$filtered = apply_filters( 'hs_category_archive_art', $key, $term );
		return preg_match( '/^[a-z-]+$/', $filtered ) ? $filtered : $key;
	}

	/**
	 * Parent categories, nearest first; none for a tag.
	 *
	 * @param WP_Term $term Category or tag.
	 * @return list<WP_Term>
	 */
	public static function ancestors( WP_Term $term ): array {
		$out = array();
		if ( self::is_tag( $term ) ) {
			return $out;
		}
		foreach ( get_ancestors( $term->term_id, 'category', 'taxonomy' ) as $id ) {
			$node = get_term( (int) $id, 'category' );
			if ( $node instanceof WP_Term ) {
				$out[] = $node;
			}
		}
		return $out;
	}

	/**
	 * Breadcrumb trail from the home page to the current rubric or tag.
	 *
	 * @param WP_Term $term Category or tag.
	 * @return list<array{label: string, url: string}>
	 */
	public static function crumbs( WP_Term $term ): array {
		$out = array(
			array(
				'label' => 'Главная',
				'url'   => home_url( '/' ),
			),
		);
		foreach ( array_reverse( self::ancestors( $term ) ) as $node ) {
			$out[] = array(
				'label' => self::display_name( $node ),
				'url'   => self::link( $node ),
			);
		}
		$out[] = array(
			'label' => self::is_tag( $term ) ? 'Тег «' . $term->name . '»' : self::display_name( $term ),
			'url'   => '',
		);
		return $out;
	}

	/**
	 * Tabs under the header. Every tab is a link to a rubric page.
	 *
	 * Class rubrics show all class crests; a rubric with children (or a child rubric) shows its family;
	 * a stand-alone rubric shows the rubrics its posts are most often filed under as well; a tag shows
	 * the rubrics its own posts are filed under.
	 *
	 * @param WP_Term $term  Current category or tag.
	 * @param int     $total Posts in the current listing.
	 * @return list<array{label: string, url: string, count: int|null, current: bool, crest: string}>
	 */
	public static function tabs( WP_Term $term, int $total ): array {
		if ( '' !== self::class_key( $term ) ) {
			return self::class_tabs( $term );
		}

		$tag      = self::is_tag( $term );
		$children = $tag ? array() : self::children( $term );
		$parent   = $term->parent ? get_term( $term->parent, 'category' ) : null;
		if ( array() === $children && $parent instanceof WP_Term ) {
			$root     = $parent;
			$children = self::children( $parent );
		} else {
			$root = $term;
		}

		$first = array(
			'label'   => 'Все',
			'url'     => self::link( $root ),
			'count'   => $tag ? $total : null,
			'current' => $root->term_id === $term->term_id,
			'crest'   => '',
		);
		if ( array() !== $children ) {
			$members = $children;
		} else {
			$members = $tag ? self::tag_rubrics( $term ) : self::related( $term );
		}
		if ( array() === $members ) {
			return array();
		}

		$text   = array();
		$crests = array();
		foreach ( $members as $node ) {
			$class = self::class_key( $node );
			$tab   = array(
				'label'   => self::display_name( $node ),
				'url'     => self::link( $node ),
				// A link opens another archive, whose total is unrelated to the current listing.
				'count'   => null,
				'current' => $node->term_id === $term->term_id && $node->taxonomy === $term->taxonomy,
				'crest'   => $class,
			);
			if ( '' === $class ) {
				$text[] = $tab;
			} else {
				$crests[ $class ] = $tab;
			}
		}
		// «Прочие…» goes last; the order of everything else comes from the query.
		usort(
			$text,
			static function ( array $a, array $b ): int {
				return (int) self::is_misc( $a['label'] ) <=> (int) self::is_misc( $b['label'] );
			}
		);
		return array_merge( array( $first ), $text, self::in_class_order( $crests ) );
	}

	/**
	 * Counters for the header, cached per rubric or tag and dropped when a post in it changes status.
	 *
	 * @param WP_Term $term Category or tag.
	 * @return array{total: int, recent: int, latest: int}
	 */
	public static function stats( WP_Term $term ): array {
		$tag    = self::is_tag( $term );
		$key    = ( $tag ? 'hs_tag_stats_' : 'hs_cat_stats_' ) . $term->term_id;
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['total'], $cached['recent'], $cached['latest'] ) ) {
			return array(
				'total'  => (int) $cached['total'],
				'recent' => (int) $cached['recent'],
				'latest' => (int) $cached['latest'],
			);
		}

		$base = array(
			'post_type'              => 'post',
			'post_status'            => 'publish',
			'posts_per_page'         => 1,
			'ignore_sticky_posts'    => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		// «cat» also counts the posts of child rubrics; tags have no children.
		$base[ $tag ? 'tag_id' : 'cat' ] = $term->term_id;

		$latest = new WP_Query( $base );
		$recent = new WP_Query(
			$base + array(
				'fields'     => 'ids',
				'date_query' => array( array( 'after' => self::RECENT_DAYS . ' days ago' ) ),
			)
		);
		$first  = $latest->posts[0] ?? null;
		$stats  = array(
			'total'  => (int) $latest->found_posts,
			'recent' => (int) $recent->found_posts,
			'latest' => $first instanceof WP_Post ? (int) get_post_time( 'U', true, $first ) : 0,
		);
		set_transient( $key, $stats, self::STATS_TTL );
		return $stats;
	}

	/**
	 * Drop cached counters of every rubric the post belongs to, and the counters and rubrics of its tags.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function forget_post( int $post_id ): void {
		$tags = wp_get_post_tags( $post_id, array( 'fields' => 'ids' ) );
		foreach ( is_array( $tags ) ? $tags : array() as $id ) {
			self::forget_tag( (int) $id );
		}
		$ids = wp_get_post_categories( $post_id, array( 'fields' => 'ids' ) );
		if ( is_array( $ids ) ) {
			self::forget_rubrics( array_map( 'intval', $ids ) );
		}
	}

	/**
	 * Drop cached counters of rubrics and their parents.
	 *
	 * @param int[] $ids Category IDs.
	 */
	public static function forget_rubrics( array $ids ): void {
		$all = array();
		foreach ( $ids as $id ) {
			$all[] = (int) $id;
			foreach ( get_ancestors( (int) $id, 'category', 'taxonomy' ) as $parent ) {
				$all[] = (int) $parent;
			}
		}
		foreach ( array_unique( $all ) as $id ) {
			delete_transient( 'hs_cat_stats_' . $id );
		}
	}

	/**
	 * Drop cached counters, rubrics and topics of a tag.
	 *
	 * @param int $id Tag ID.
	 */
	public static function forget_tag( int $id ): void {
		delete_transient( 'hs_tag_stats_' . $id );
		self::forget_tag_rubrics( $id );
	}

	/**
	 * Drop what a tag takes from the rubrics of its posts: rubric tabs, header art and topic words.
	 *
	 * @param int $id Tag ID.
	 */
	public static function forget_tag_rubrics( int $id ): void {
		delete_transient( 'hs_tag_rubrics_' . $id );
		delete_transient( 'hs_tag_topics_' . $id );
	}

	/**
	 * Rows for the article list.
	 *
	 * @param WP_Post[] $posts Posts of the current page.
	 * @param WP_Term   $term  Current category.
	 * @param int       $now   Current Unix time.
	 * @return list<array<string, mixed>>
	 */
	public static function rows( array $posts, WP_Term $term, int $now ): array {
		$skip = array( $term->term_id => true );
		foreach ( self::ancestors( $term ) as $node ) {
			$skip[ $node->term_id ] = true;
		}

		$rows = array();
		foreach ( $posts as $post ) {
			$time    = (int) get_post_time( 'U', true, $post );
			$cats    = get_the_category( $post->ID );
			$vip     = false;
			$rubrics = array();
			foreach ( $cats as $cat ) {
				if ( self::VIP_SLUG === $cat->slug ) {
					$vip = true;
					continue;
				}
				if ( isset( $skip[ $cat->term_id ] ) ) {
					continue;
				}
				$rubrics[] = array(
					'label' => $cat->name,
					'url'   => self::link( $cat ),
				);
			}
			$rows[] = array(
				'id'      => $post->ID,
				'url'     => (string) get_permalink( $post ),
				'title'   => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
				'time'    => $time,
				'views'   => (int) get_post_meta( $post->ID, self::VIEWS_META, true ),
				'excerpt' => self::excerpt( $post ),
				'image'   => self::image( $post ),
				'vip'     => $vip,
				'new'     => ! $vip && $time > 0 && $now - $time < self::NEW_SECONDS,
				'rubrics' => array_slice( $rubrics, 0, 2 ),
			);
		}
		return $rows;
	}

	/**
	 * Public text ends at the first access gate, even for nested or unfinished blocks.
	 * Match restricted Shortcodes Ultimate names with any site prefix. Listing pages can
	 * render without that regular plugin, including during an upgrade.
	 *
	 * @param string $text Raw content, excerpt or SEO description.
	 */
	public static function public_intro( string $text ): string {
		$gate = '~wp:svl/locker|\[(?:vip_locker|panelVIP|access|is_user_logged_in|members_access|members_logged_in|[^\s\[\]/]*?(?:private|members|guests|conditional))(?![\w-])~i';
		if ( 0 === preg_match( $gate, $text, $match, PREG_OFFSET_CAPTURE ) ) {
			return $text;
		}
		return substr( $text, 0, (int) ( $match[0][1] ?? 0 ) );
	}

	/**
	 * Short description: the SEO description written by the editor, else the excerpt or the text start.
	 *
	 * @param WP_Post $post Post.
	 */
	public static function excerpt( WP_Post $post ): string {
		if ( '' !== $post->post_password ) {
			return '';
		}
		$text = (string) get_post_meta( $post->ID, '_indexpilot_description', true );
		if ( '' === trim( $text ) ) {
			// Intros are often wrapped in [su_note]; drop the shortcode tags but keep the text inside.
			$text = '' !== trim( $post->post_excerpt ) ? $post->post_excerpt : mb_substr( $post->post_content, 0, 3000 );
		}
		$text = self::public_intro( $text );
		$text = (string) preg_replace( '/\[\/?[a-z][^\]]*\]/iu', ' ', $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return wp_trim_words( $text, 32, '…' );
	}

	/**
	 * Responsive featured image markup, or an empty string.
	 *
	 * @param WP_Post $post Post.
	 * @param bool    $lead Image of the hub lead card.
	 */
	public static function image( WP_Post $post, bool $lead = false ): string {
		$id = (int) get_post_thumbnail_id( $post );
		if ( $id <= 0 ) {
			return '';
		}
		// The lead card of a hub page is the largest image above the fold: no lazy loading, a wider size.
		return (string) wp_get_attachment_image(
			$id,
			$lead ? 'large' : 'medium',
			false,
			array(
				'class'           => 'hs-cat-row__img',
				'alt'             => '',
				'loading'         => $lead ? 'eager' : 'lazy',
				'decoding'        => 'async',
				'sizes'           => $lead ? '(max-width: 640px) 100vw, 520px' : '(max-width: 640px) 112px, 218px',
				'data-no-lazy'    => '1',
				'data-cover-id'   => (string) $id,
				'data-article-id' => (string) $post->ID,
			)
		);
	}

	/**
	 * Visible child rubrics, most populated first.
	 *
	 * @param WP_Term $term Category.
	 * @return list<WP_Term>
	 */
	private static function children( WP_Term $term ): array {
		$kids = get_terms(
			array(
				'taxonomy'   => 'category',
				'parent'     => $term->term_id,
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		return is_array( $kids ) ? array_values( $kids ) : array();
	}

	/**
	 * Rubrics that share the most posts with this one over the last year.
	 *
	 * @param WP_Term $term Category.
	 * @return list<WP_Term>
	 */
	private static function related( WP_Term $term ): array {
		$key = 'hs_cat_related_' . $term->term_id;
		$ids = get_transient( $key );
		if ( ! is_array( $ids ) ) {
			global $wpdb;
			$since = gmdate( 'Y-m-d H:i:s', time() - YEAR_IN_SECONDS );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregated once and cached in a transient.
			$found = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT tb.term_id FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->term_relationships} ra ON ra.object_id = p.ID
					INNER JOIN {$wpdb->term_taxonomy} ta ON ta.term_taxonomy_id = ra.term_taxonomy_id AND ta.taxonomy = 'category' AND ta.term_id = %d
					INNER JOIN {$wpdb->term_relationships} rb ON rb.object_id = p.ID
					INNER JOIN {$wpdb->term_taxonomy} tb ON tb.term_taxonomy_id = rb.term_taxonomy_id AND tb.taxonomy = 'category' AND tb.term_id <> %d
					WHERE p.post_type = 'post' AND p.post_status = 'publish' AND p.post_date_gmt > %s
					GROUP BY tb.term_id HAVING COUNT(*) >= %d ORDER BY COUNT(*) DESC LIMIT %d",
					$term->term_id,
					$term->term_id,
					$since,
					self::RELATED_MIN,
					self::RELATED_LIMIT + 3
				)
			);
			$ids   = array_map( 'intval', is_array( $found ) ? $found : array() );
			set_transient( $key, $ids, self::RELATED_TTL );
		}

		$skip = array( $term->term_id => true );
		foreach ( self::ancestors( $term ) as $node ) {
			$skip[ $node->term_id ] = true;
		}
		$out = array();
		foreach ( $ids as $id ) {
			$node = get_term( (int) $id, 'category' );
			if ( $node instanceof WP_Term && ! isset( $skip[ $node->term_id ] ) && $node->count > 0 ) {
				$out[] = $node;
			}
		}
		return array_slice( $out, 0, self::RELATED_LIMIT );
	}

	/**
	 * Rubrics the posts of a tag are filed under, most shared first.
	 *
	 * Counted over all time: most tags belong to one expansion or event and stop being used after it.
	 *
	 * @param WP_Term $tag Tag.
	 * @return list<WP_Term>
	 */
	public static function tag_rubrics( WP_Term $tag ): array {
		$key = 'hs_tag_rubrics_' . $tag->term_id;
		$ids = get_transient( $key );
		if ( ! is_array( $ids ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregated once and cached in a transient.
			$found = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT tc.term_id FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->term_relationships} rt ON rt.object_id = p.ID
					INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = rt.term_taxonomy_id AND tt.taxonomy = 'post_tag' AND tt.term_id = %d
					INNER JOIN {$wpdb->term_relationships} rc ON rc.object_id = p.ID
					INNER JOIN {$wpdb->term_taxonomy} tc ON tc.term_taxonomy_id = rc.term_taxonomy_id AND tc.taxonomy = 'category'
					WHERE p.post_type = 'post' AND p.post_status = 'publish'
					GROUP BY tc.term_id ORDER BY COUNT(*) DESC, tc.term_id ASC LIMIT %d",
					$tag->term_id,
					self::TAG_RUBRICS + 3
				)
			);
			$ids   = array_map( 'intval', is_array( $found ) ? $found : array() );
			set_transient( $key, $ids, self::RELATED_TTL );
		}

		$out = array();
		foreach ( $ids as $id ) {
			$node = get_term( (int) $id, 'category' );
			if ( $node instanceof WP_Term && $node->count > 0 ) {
				$out[] = $node;
			}
		}
		return array_slice( $out, 0, self::TAG_RUBRICS );
	}

	/**
	 * What the posts of a tag are, by the rubrics they are filed under (self::TOPICS), most posts first.
	 *
	 * A word needs TOPIC_MIN posts and at least a tenth of the tag's posts. Counted over all time and
	 * cached like the rubrics of the tag.
	 *
	 * @param WP_Term $tag Tag.
	 * @return list<string>
	 */
	public static function tag_topics( WP_Term $tag ): array {
		$key    = 'hs_tag_topics_' . $tag->term_id;
		$cached = get_transient( $key );
		if ( ! is_array( $cached ) || ! isset( $cached['total'], $cached['topics'] ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregated once and cached in a transient.
			$rows   = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DISTINCT p.ID AS post_id, tc.term_id AS term_id FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->term_relationships} rt ON rt.object_id = p.ID
					INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = rt.term_taxonomy_id AND tt.taxonomy = 'post_tag' AND tt.term_id = %d
					INNER JOIN {$wpdb->term_relationships} rc ON rc.object_id = p.ID
					INNER JOIN {$wpdb->term_taxonomy} tc ON tc.term_taxonomy_id = rc.term_taxonomy_id AND tc.taxonomy = 'category'
					WHERE p.post_type = 'post' AND p.post_status = 'publish'",
					$tag->term_id
				),
				ARRAY_A
			);
			$posts  = array();
			$topics = array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$post           = (int) $row['post_id'];
				$posts[ $post ] = true;
				$topic          = self::topic( (int) $row['term_id'] );
				if ( '' !== $topic ) {
					$topics[ $topic ][ $post ] = true;
				}
			}
			$cached = array(
				'total'  => count( $posts ),
				'topics' => array_map( 'count', $topics ),
			);
			set_transient( $key, $cached, self::RELATED_TTL );
		}

		$counts = is_array( $cached['topics'] ) ? $cached['topics'] : array();
		$found  = array();
		foreach ( array_keys( self::TOPICS ) as $topic ) {
			$count = (int) ( $counts[ $topic ] ?? 0 );
			if ( $count >= self::TOPIC_MIN && $count * 10 >= (int) $cached['total'] ) {
				$found[ $topic ] = $count;
			}
		}
		// Most posts first; PHP sorts are stable, so equal counts keep the word order of self::TOPICS.
		arsort( $found );
		return array_map( 'strval', array_keys( $found ) );
	}

	/**
	 * Topic word of a rubric, or an empty string.
	 *
	 * @param int $id Category ID.
	 */
	private static function topic( int $id ): string {
		$term = get_term( $id, 'category' );
		if ( ! $term instanceof WP_Term ) {
			return '';
		}
		if ( isset( self::CLASSES[ $term->slug ] ) ) {
			return 'колоды';
		}
		foreach ( self::TOPICS as $topic => $slugs ) {
			if ( in_array( $term->slug, $slugs, true ) ) {
				return $topic;
			}
		}
		return '';
	}

	/**
	 * Tabs for a class rubric: a link back to the guides and every class crest.
	 *
	 * @param WP_Term $term Class category.
	 * @return list<array{label: string, url: string, count: int|null, current: bool, crest: string}>
	 */
	private static function class_tabs( WP_Term $term ): array {
		$out    = array();
		$parent = $term->parent ? get_term( $term->parent, 'category' ) : null;
		if ( $parent instanceof WP_Term ) {
			$out[] = array(
				'label'   => 'Все классы',
				'url'     => self::link( $parent ),
				'count'   => null,
				'current' => false,
				'crest'   => '',
			);
		}
		$terms  = get_terms(
			array(
				'taxonomy'   => 'category',
				'slug'       => array_keys( self::CLASSES ),
				'hide_empty' => true,
			)
		);
		$crests = array();
		foreach ( is_array( $terms ) ? $terms : array() as $node ) {
			$crests[ self::CLASSES[ $node->slug ] ] = array(
				'label'   => $node->name,
				'url'     => self::link( $node ),
				'count'   => null,
				'current' => $node->term_id === $term->term_id,
				'crest'   => self::CLASSES[ $node->slug ],
			);
		}
		return array_merge( $out, self::in_class_order( $crests ) );
	}

	/**
	 * Crest tabs sorted in the in-game class order.
	 *
	 * @param array<string, array{label: string, url: string, count: int|null, current: bool, crest: string}> $crests Tabs keyed by class.
	 * @return list<array{label: string, url: string, count: int|null, current: bool, crest: string}>
	 */
	private static function in_class_order( array $crests ): array {
		$out = array();
		foreach ( self::CLASSES as $class ) {
			if ( isset( $crests[ $class ] ) ) {
				$out[] = $crests[ $class ];
			}
		}
		return $out;
	}

	/**
	 * Use the same public name as the VIP hub without changing the saved term.
	 *
	 * @param WP_Term $term Category or tag.
	 */
	private static function display_name( WP_Term $term ): string {
		return 'category' === $term->taxonomy && self::VIP_SLUG === $term->slug ? 'VIP-раздел' : $term->name;
	}

	/**
	 * Whether a rubric name is a catch-all «Прочие…».
	 *
	 * @param string $label Rubric name.
	 */
	private static function is_misc( string $label ): bool {
		return 0 === mb_stripos( $label, 'Прочие' );
	}

	/**
	 * Rubric URL, or an empty string on error.
	 *
	 * @param WP_Term $term Category.
	 */
	private static function link( WP_Term $term ): string {
		$url = get_term_link( $term );
		return is_string( $url ) ? $url : '';
	}
}
