<?php
/**
 * Search meta of tag pages under IndexPilot: template variables and the rule for service tags.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tag pages are indexable (IndexPilot → Настройки → Таксономии → Метки); IndexPilot itself keeps tags
 * with fewer than three posts out of the index and the sitemap. This class adds what IndexPilot cannot
 * know about this site:
 *
 * - %hs_tag_topics%  — what the tag's posts are, by their rubrics: «гайды, колоды и новости»;
 * - %hs_tag_summary% — a factual description: number of posts, topics, date of the latest post;
 * - service tags (SERVICE_TAGS) stay out of the index and the sitemap.
 *
 * Template settings and rollback: docs/runbooks/tag-pages-seo.md.
 */
final class HS_Category_Archive_Seo {

	/** Tags that pick posts for home page blocks rather than name a topic: their pages repeat the home feed. */
	public const SERVICE_TAGS = array( 'home' );

	/** Hook registration; independent of the template kill switch, the meta does not depend on it. */
	public static function register(): void {
		add_action( 'indexpilot_register_variables', array( self::class, 'variables' ) );
		// IndexPilot passes the page context; the same filter decides the robots meta and the sitemap entry.
		add_filter( 'indexpilot_robots', array( self::class, 'robots' ), 20, 2 );
	}

	/**
	 * Register the template variables of tag pages.
	 *
	 * @param mixed $registry IndexPilot\Variables\VariableRegistry.
	 */
	public static function variables( $registry ): void {
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'register' ) ) {
			return;
		}
		$registry->register(
			'hs_tag_topics',
			static function ( $context ): string {
				$tag = self::tag( $context );
				return null === $tag ? '' : self::topics_text( HS_Category_Archive_Data::tag_topics( $tag ) );
			}
		);
		$registry->register(
			'hs_tag_summary',
			static function ( $context ): string {
				$tag = self::tag( $context );
				return null === $tag ? '' : self::summary( $tag );
			}
		);
	}

	/**
	 * Keep service tags out of the index (and so out of the IndexPilot sitemap); links stay followed.
	 *
	 * @param mixed $robots  Directives, e.g. array( 'index', 'follow', 'max-snippet:-1' ).
	 * @param mixed $context IndexPilot\Resolver\Context.
	 * @return mixed
	 */
	public static function robots( $robots, $context = null ) {
		$tag = self::tag( $context );
		if ( null === $tag || ! in_array( $tag->slug, self::SERVICE_TAGS, true ) ) {
			return $robots;
		}
		return array( 'noindex', in_array( 'nofollow', (array) $robots, true ) ? 'nofollow' : 'follow' );
	}

	/**
	 * Tag of an IndexPilot term context, or null for any other page.
	 *
	 * @param mixed $context IndexPilot\Resolver\Context.
	 */
	public static function tag( $context ): ?WP_Term {
		if ( ! is_object( $context ) || 'term' !== ( $context->type ?? '' ) || 'post_tag' !== ( $context->subtype ?? '' ) ) {
			return null;
		}
		$tag = get_term( (int) ( $context->object_id ?? 0 ), 'post_tag' );
		return $tag instanceof WP_Term && 'post_tag' === $tag->taxonomy ? $tag : null;
	}

	/**
	 * Search description of a tag page from what the page shows: the counters and the rubrics.
	 *
	 * Empty when the tag has a description in WordPress (IndexPilot then uses it) or no posts.
	 *
	 * @param WP_Term $tag Tag.
	 */
	public static function summary( WP_Term $tag ): string {
		if ( '' !== trim( wp_strip_all_tags( (string) $tag->description ) ) ) {
			return '';
		}
		$stats = HS_Category_Archive_Data::stats( $tag );
		if ( $stats['total'] < 1 ) {
			return '';
		}
		$topics = self::topics_text( HS_Category_Archive_Data::tag_topics( $tag ) );
		$text   = HS_Category_Archive_Data::heading_name( $tag ) . ': ' . $stats['total'] . ' '
			. HS_Category_Archive_View::plural( $stats['total'], 'материал', 'материала', 'материалов' ) . ' на Манакосте'
			. ( '' !== $topics ? ' — ' . $topics : '' ) . '.';
		// IndexPilot cuts a long description by sentences, so the date goes last.
		if ( $stats['latest'] > 0 ) {
			$text .= ' Последнее обновление — ' . wp_date( 'j F Y', $stats['latest'] ) . '.';
		}
		return $text;
	}

	/**
	 * Visible text under the title of a tag page without a description in WordPress.
	 *
	 * @param WP_Term $tag Tag.
	 */
	public static function intro( WP_Term $tag ): string {
		$name   = html_entity_decode( $tag->name, ENT_QUOTES, 'UTF-8' );
		$topics = self::topics_text( HS_Category_Archive_Data::tag_topics( $tag ) );
		if ( '' === $topics ) {
			return 'Все материалы Манакоста по теме «' . $name . '».';
		}
		return mb_strtoupper( mb_substr( $topics, 0, 1 ) ) . mb_substr( $topics, 1 ) . ' по теме «' . $name . '» — все материалы Манакоста с этим тегом.';
	}

	/**
	 * «гайды», «гайды и новости», «гайды, колоды и новости».
	 *
	 * @param string[] $topics Topic words.
	 */
	public static function topics_text( array $topics ): string {
		$topics = array_values( $topics );
		$last   = array_pop( $topics );
		if ( null === $last ) {
			return '';
		}
		return array() === $topics ? $last : implode( ', ', $topics ) . ' и ' . $last;
	}
}
