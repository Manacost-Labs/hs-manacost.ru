<?php
/**
 * Marks the end of the first screen, so that a page changes into a finished one.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Gives one link of the page an id and prints the script that waits for it. */
final class HS_First_Screen {

	/** The id the script waits for. */
	public const ID = 'hs-first-screen';

	/** The same menu opens every page; the content starts after it. */
	private const MENU = ' id="hs-hdr"';

	/**
	 * Elements after the menu that cover the first screen: up to 310 on a phone and 340 on a desktop, January 2027.
	 * The lists of decks and the leaderboards hold more on a desktop, there the first rows are enough.
	 */
	private const ELEMENTS = 340;

	/** Elements whose content is not a part of the page for the parser or for the eye. */
	private const INERT = array( 'NOSCRIPT', 'SVG', 'TEMPLATE' );

	/** Register hooks. */
	public static function register(): void {
		// As late as possible: the script stays out of the delayed ones. What is added to the page later does no harm.
		add_filter( 'rocket_buffer', array( self::class, 'mark' ), PHP_INT_MAX );
	}

	/**
	 * Mark the page that WP Rocket is about to store.
	 *
	 * @param mixed $html Whole page.
	 * @return mixed
	 */
	public static function mark( $html ) {
		if ( ! is_string( $html ) || str_contains( $html, self::ID ) || 1 !== preg_match( '~<meta charset=[^>]*>~i', $html, $charset, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$menu = strpos( $html, self::MENU );
		$from = false === $menu ? false : strpos( $html, '</nav>', $menu );
		if ( false === $from ) {
			return $html;
		}
		$content = self::mark_link( substr( $html, $from ) );
		if ( null === $content ) {
			return $html;
		}
		$head = $charset[0][1] + strlen( $charset[0][0] );
		return substr( $html, 0, $head ) . '<script>' . HS_Smooth_Loading::asset( 'first-screen.js' ) . '</script>' . substr( $html, $head, $from - $head ) . $content;
	}

	/**
	 * Give the id to the first link after the first screen, or to the last one of a shorter page.
	 *
	 * A link is on every page, closes at once and keeps its place among its neighbours: a new element would shift
	 * the :nth-child rules of a list.
	 *
	 * @param string $html Page after the menu.
	 * @return string|null Null when there is no link to mark.
	 */
	private static function mark_link( string $html ): ?string {
		$tags  = new WP_HTML_Tag_Processor( $html );
		$count = 0;
		$found = false;
		while ( $tags->next_tag() ) {
			$tag = $tags->get_tag();
			if ( in_array( $tag, self::INERT, true ) ) {
				if ( ! self::skip( $tags, $tag ) ) {
					break;
				}
				continue;
			}
			++$count;
			if ( 'A' === $tag && null === $tags->get_attribute( 'id' ) ) {
				$found = $tags->set_bookmark( 'link' );
				if ( $count >= self::ELEMENTS ) {
					break;
				}
			}
		}
		if ( ! $found || ! $tags->seek( 'link' ) ) {
			return null;
		}
		$tags->set_attribute( 'id', self::ID );
		return $tags->get_updated_html();
	}

	/**
	 * Go to the end of an element.
	 *
	 * @param WP_HTML_Tag_Processor $tags Reader standing at the opening tag.
	 * @param string                $name Its name.
	 */
	private static function skip( WP_HTML_Tag_Processor $tags, string $name ): bool {
		while ( $tags->next_tag(
			array(
				'tag_name'    => $name,
				'tag_closers' => 'visit',
			)
		) ) {
			if ( $tags->is_tag_closer() ) {
				return true;
			}
		}
		return false;
	}
}
