<?php
/**
 * IndexPilot schema, own-URL and breadcrumb integration for clean class deck routes
 * (/hearthstone-top-decks/{class}/), plus legacy CPT/mode archive redirect mapping.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps IndexPilot JSON-LD WebPage, BreadcrumbList and own_url aligned with virtual class routes.
 */
final class HS_Manacost_SEO_Decks_Schema {

	/**
	 * Registers IndexPilot filters and schema graph enrichment for virtual class routes.
	 */
	public static function register(): void {
		add_filter( 'indexpilot_own_url', array( self::class, 'filter_indexpilot_own_url' ), 20, 2 );
		add_filter( 'indexpilot_og_title', array( self::class, 'filter_indexpilot_og_title' ), 20, 2 );
		add_filter( 'indexpilot_og_description', array( self::class, 'filter_indexpilot_og_description' ), 20, 2 );
		add_filter( 'indexpilot_breadcrumbs', array( self::class, 'filter_indexpilot_breadcrumbs' ), 20, 2 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'filter_class_schema_graph' ), 15, 2 );
	}

	/**
	 * Keeps og:title aligned with the class SEO title even if custom OG meta exists on page 77308.
	 *
	 * @param mixed $title   Resolved Open Graph title.
	 * @param mixed $context IndexPilot context object.
	 * @return string
	 */
	public static function filter_indexpilot_og_title( $title, $context = null ): string {
		unset( $context );
		$slug = HS_Manacost_SEO_Decks_Routes::current_class_slug();
		if ( '' !== $slug ) {
			$feed_page = HS_Manacost_SEO_Decks_Routes::feed_page_state();
			$page      = null !== $feed_page && $feed_page['clean'] ? $feed_page['page'] : 1;
			return HS_Manacost_SEO_Decks_Routes::class_title( $slug, $page );
		}

		return is_string( $title ) ? $title : '';
	}

	/**
	 * Keeps og:description aligned with the class SEO description even if custom OG meta exists on page 77308.
	 *
	 * @param mixed $description Resolved Open Graph description.
	 * @param mixed $context     IndexPilot context object.
	 * @return string
	 */
	public static function filter_indexpilot_og_description( $description, $context = null ): string {
		unset( $context );
		$slug = HS_Manacost_SEO_Decks_Routes::current_class_slug();
		if ( '' !== $slug ) {
			return HS_Manacost_SEO_Decks_Routes::class_description( $slug );
		}

		return is_string( $description ) ? $description : '';
	}

	/**
	 * Exposes the virtual route's own canonical URL to IndexPilot PageData so class deck routes
	 * are treated as self-canonical pages rather than foreign-canonical copies of /hearthstone-top-decks/.
	 *
	 * @param mixed $own_url Default object permalink.
	 * @param mixed $context IndexPilot context object.
	 * @return string
	 */
	public static function filter_indexpilot_own_url( $own_url, $context = null ): string {
		if ( self::archetype( $context ) ) {
			// The deck manager resolves the requested or default mode against this term's data.
			return (string) apply_filters( 'indexpilot_canonical', $own_url, $context );
		}
		$feed_page = HS_Manacost_SEO_Decks_Routes::feed_page_state();
		if ( null !== $feed_page && $feed_page['clean'] ) {
			return $feed_page['canonical'];
		}
		$slug = HS_Manacost_SEO_Decks_Routes::current_class_slug();
		if ( '' !== $slug ) {
			return home_url( '/hearthstone-top-decks/' . $slug . '/' );
		}

		return is_string( $own_url ) ? $own_url : '';
	}

	/**
	 * Builds accurate 3-level breadcrumbs (Home -> Top Decks -> Class) on virtual class deck routes.
	 *
	 * @param mixed $crumbs  Default breadcrumbs list.
	 * @param mixed $context IndexPilot context object.
	 * @return array<int, array{name: string, url: string}>
	 */
	public static function filter_indexpilot_breadcrumbs( $crumbs, $context = null ): array {
		$list = is_array( $crumbs ) ? $crumbs : array();
		if ( self::archetype( $context ) ) {
			$last = array_key_last( $list );
			if ( count( $list ) > 1 && ! empty( $list[ $last ]['url'] ) ) {
				$list[ $last ]['url'] = self::filter_indexpilot_own_url( $list[ $last ]['url'], $context );
				if ( 2 === count( $list ) ) {
					$catalog = array(
						'name' => 'Топ колоды Hearthstone',
						'url'  => home_url( '/hearthstone-top-decks/' ),
					);
					array_splice( $list, 1, 0, array( $catalog ) );
				}
			}
			return $list;
		}
		$slug = HS_Manacost_SEO_Decks_Routes::current_class_slug();
		if ( '' === $slug || ! isset( HS_Manacost_SEO_Decks_Routes::CLASSES[ $slug ] ) ) {
			return $list;
		}

		$feed_page = HS_Manacost_SEO_Decks_Routes::feed_page_state();
		$class_url = null !== $feed_page && $feed_page['clean']
			? $feed_page['canonical']
			: home_url( '/hearthstone-top-decks/' . $slug . '/' );
		return array(
			array(
				'name' => 'Главная',
				'url'  => home_url( '/' ),
			),
			array(
				'name' => 'Топ колоды Hearthstone',
				'url'  => home_url( '/hearthstone-top-decks/' ),
			),
			array(
				'name' => 'Топ колоды ' . HS_Manacost_SEO_Decks_Routes::CLASSES[ $slug ][1],
				'url'  => $class_url,
			),
		);
	}

	/**
	 * Only the public term page has a mode-specific identity.
	 *
	 * @param mixed $context IndexPilot context.
	 */
	private static function archetype( $context ): bool {
		return 'term' === ( $context->type ?? '' ) && 'deck_archetype' === ( $context->subtype ?? '' )
			&& 1 === ( $context->page ?? 1 ) && is_tax( 'deck_archetype' )
			&& get_queried_object_id() === ( $context->object_id ?? 0 );
	}

	/**
	 * IndexPilot first adds the latest versions across the entire term. Use
	 * just the public cards selected for this archive, preserving version policy.
	 *
	 * @param object $graph   IndexPilot schema graph.
	 * @param int    $term_id Active archive.
	 */
	private static function archive_list( object $graph, int $term_id ): void {
		if ( ! method_exists( $graph, 'first' ) || ! method_exists( $graph, 'add' ) || ! method_exists( $graph, 'node' ) ) {
			return;
		}
		$page  = $graph->first( 'CollectionPage' );
		$url   = (string) ( $page['url'] ?? '' );
		$items = apply_filters( 'hs_decks_archetype_schema_items', null, $term_id );
		if ( '' === $url || ! is_array( $items ) ) {
			return;
		}

		$factory = array( 'IndexPilot\Plugin', 'instance' );
		$game    = is_callable( $factory ) ? $factory()->game() : null;
		$visible = array();
		foreach ( $items as $item ) {
			$id = (int) ( $item['id'] ?? 0 );
			if ( null === $game || $game->current_version( $id ) === $id ) {
				$visible[] = $item;
			}
		}

		$list_id = $url . '#decks';
		$add     = array( 'IndexPilot\Game\DeckSchema', 'add_deck_list' );
		if ( $visible && is_callable( $add ) ) {
			$add( $graph, $url, $visible );
		} elseif ( null !== $graph->node( $list_id ) ) {
			// add_deck_list() ignores an empty array, which would retain the mixed list.
			$graph->add(
				array(
					'@id'           => $list_id,
					'@type'         => 'ItemList',
					'numberOfItems' => 0,
				)
			);
		}
	}

	/**
	 * Ensures WebPage.url and BreadcrumbList on /hearthstone-top-decks/{class}/ reflect the
	 * class URL even on IndexPilot versions prior to the indexpilot_own_url/indexpilot_breadcrumbs filters.
	 *
	 * @param mixed $graph   IndexPilot schema graph instance.
	 * @param mixed $context IndexPilot context object.
	 */
	public static function filter_class_schema_graph( $graph, $context = null ): void {
		if ( ! is_object( $graph ) || ! method_exists( $graph, 'first' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}

		if ( self::archetype( $context ) ) {
			self::archive_list( $graph, (int) $context->object_id );
			return;
		}

		$slug = HS_Manacost_SEO_Decks_Routes::current_class_slug();
		if ( '' === $slug || ! isset( HS_Manacost_SEO_Decks_Routes::CLASSES[ $slug ] ) ) {
			return;
		}

		$feed_page = HS_Manacost_SEO_Decks_Routes::feed_page_state();
		$page      = null !== $feed_page && $feed_page['clean'] ? $feed_page['page'] : 1;
		$class_url = null !== $feed_page && $feed_page['clean']
			? $feed_page['canonical']
			: home_url( '/hearthstone-top-decks/' . $slug . '/' );

		$webpage = $graph->first( 'WebPage' );
		if ( is_array( $webpage ) ) {
			$webpage['url']         = $class_url;
			$webpage['name']        = HS_Manacost_SEO_Decks_Routes::class_title( $slug, $page );
			$webpage['description'] = HS_Manacost_SEO_Decks_Routes::class_description( $slug );
			$graph->add( $webpage );
		}

		$breadcrumb = $graph->first( 'BreadcrumbList' );
		if ( is_array( $breadcrumb ) ) {
			$breadcrumb['itemListElement'] = array(
				array(
					'@type'    => 'ListItem',
					'position' => 1,
					'name'     => 'Главная',
					'item'     => home_url( '/' ),
				),
				array(
					'@type'    => 'ListItem',
					'position' => 2,
					'name'     => 'Топ колоды Hearthstone',
					'item'     => home_url( '/hearthstone-top-decks/' ),
				),
				array(
					'@type'    => 'ListItem',
					'position' => 3,
					'name'     => 'Топ колоды ' . HS_Manacost_SEO_Decks_Routes::CLASSES[ $slug ][1],
					'item'     => $class_url,
				),
			);
			$graph->add( $breadcrumb );
		}
	}

	/**
	 * Redirects unstyled CPT /deck/ and /deck_mode/* taxonomy archives (including /page/N/)
	 * to the canonical deck feed while leaving individual /deck/{slug}/ cards untouched.
	 *
	 * @param array<int, string> $parts Lowercased path segments.
	 * @return string
	 */
	public static function legacy_deck_archive_redirect( array $parts ): string {
		$count = count( $parts );
		if ( 0 === $count ) {
			return '';
		}

		if ( 'deck' === $parts[0] && ( 1 === $count || ( 3 === $count && 'page' === $parts[1] && ctype_digit( $parts[2] ) ) ) ) {
			return '/hearthstone-top-decks/';
		}

		$mode_targets = array(
			'standart'      => '/hearthstone-top-decks/',
			'volnyj'        => '/hearthstone-top-decks/?hs_mode=volnyj',
			'tavern'        => '/hearthstone-top-decks/?hs_mode=tavern',
			'klassicheskij' => '/hearthstone-top-decks/',
		);

		if ( 'deck_mode' === $parts[0] && isset( $parts[1], $mode_targets[ $parts[1] ] )
			&& ( 2 === $count || ( 4 === $count && 'page' === $parts[2] && ctype_digit( $parts[3] ) ) ) ) {
			return $mode_targets[ $parts[1] ];
		}

		return '';
	}
}
