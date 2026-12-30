<?php
/**
 * Canonical, indexing and structured data for the meta lists.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/list-seo.php';

/**
 * Search metadata for the active view.
 *
 * @phpstan-import-type View from HS_Meta_Data
 */
final class HS_Meta_Seo {
	use HS_Virtual_List_Seo;

	/** Format => array( heading, search title, what the description is about, banner art ). */
	public const TEXTS = array(
		'standard' => array( 'Мета Hearthstone', 'Мета Hearthstone — лучшие колоды Стандарта', 'Стандарта', 'brann' ),
		'wild'     => array( 'Мета Вольного формата', 'Мета Вольного формата Hearthstone — лучшие колоды', 'Вольного формата', 'elise' ),
		'brawl'    => array( 'Мета Потасовки', 'Мета Потасовки Hearthstone — лучшие колоды недели', 'Потасовки', 'brawl' ),
	);

	/**
	 * Use the same breadcrumb path on screen and in the graph.
	 *
	 * @param string $format Format.
	 * @return list<array{0:string,1:string}>
	 */
	public static function trail( string $format ): array {
		$trail = array(
			array( 'Главная', '/' ),
			array( 'Колоды', '/hearthstone-top-decks/' ),
			array( 'Мета', '/meta/' ),
		);
		if ( 'standard' !== $format ) {
			$trail[] = array( 'wild' === $format ? 'Вольный формат' : HS_Meta_Source::FORMATS[ $format ][1], HS_Meta_Page::PATHS[ $format ] );
		}
		return $trail;
	}

	/**
	 * Hook only the current meta request, after routing but before IndexPilot.
	 *
	 * @param array<string,mixed> $view     Shared view.
	 * @param bool                $filtered Request carries a query.
	 * @phpstan-param View $view
	 */
	public static function register( array $view, bool $filtered ): void {
		$canonical = 'https://hs-manacost.ru' . HS_Meta_Page::PATHS[ $view['format'] ];

		list( , $name, $about, $art ) = self::TEXTS[ $view['format'] ];

		$title       = $name . ' | Манакост';
		$description = 'Мета ' . $about . ' Hearthstone по рангам и классам. Винрейт, популярность, длительность партий и набор звёзд за час по каждому архетипу.';
		self::list_meta( $title, $description, $canonical, HS_Archetypes_Render::category_base() . 'art/' . $art . '-1400.webp', $filtered || ! $view['rows'] );
		self::schema( $view, $canonical, $title );
	}

	/**
	 * Describe the visible rows in the IndexPilot graph.
	 *
	 * @param array<string,mixed> $view Selected snapshot.
	 * @param string              $canonical Public URL.
	 * @param string              $title Page title.
	 * @phpstan-param View $view
	 */
	private static function schema( array $view, string $canonical, string $title ): void {
		$trail = self::trail( $view['format'] );
		foreach ( $trail as $i => $step ) {
			$trail[ $i ][1] = 'https://hs-manacost.ru' . $step[1];
		}
		$crumb  = HS_Archetypes_Seo::breadcrumbs( $canonical . '#breadcrumb', $trail );
		$page   = array(
			'@id'        => $canonical . '#webpage',
			'@type'      => 'CollectionPage',
			'url'        => $canonical,
			'name'       => $title,
			'breadcrumb' => array( '@id' => $crumb['@id'] ),
		);
		$items  = array();
		$linked = array_values( array_filter( $view['rows'], static fn( array $row ): bool => '' !== $row['path'] ) );
		foreach ( array_slice( $linked, 0, 10 ) as $i => $row ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => $row['name'],
				'url'      => 'https://hs-manacost.ru' . $row['path'],
			);
		}
		if ( $items ) {
			$page['dateModified'] = gmdate( 'c', $view['fetched'] );
			$page['mainEntity']   = array(
				'@type'           => 'ItemList',
				'itemListElement' => $items,
			);
		}
		add_action(
			'indexpilot_schema_graph',
			static function ( $graph ) use ( $page, $crumb ): void {
				$graph->add( $crumb );
				foreach ( $graph->nodes() as $node ) {
					if ( in_array( $node['url'] ?? '', array( $page['url'], home_url( '/' ) ), true ) && str_ends_with( $node['@id'] ?? '', '#webpage' ) ) {
						$page['@id'] = $node['@id'];
						$graph->add( $page + $node );
						return;
					}
				}
				$graph->add( $page );
			},
			20
		);
	}
}
