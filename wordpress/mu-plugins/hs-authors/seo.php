<?php
/**
 * Metadata and structured data of the authors page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/list-seo.php';

/**
 * Hooks the current request only.
 *
 * @phpstan-import-type AuthorsView from HS_Authors_Data
 */
final class HS_Authors_Seo {
	use HS_Virtual_List_Seo;

	public const TRAIL        = array( array( 'Главная', '/' ), array( 'Авторы', '/avtory/' ) );
	private const TITLE       = 'Авторы Манакоста — кто пишет гайды по Hearthstone | Манакост';
	private const DESCRIPTION = 'Стримеры, топ-игроки и редакция hs-manacost.ru: кто пишет гайды по Полям сражений, Арене, Стандарту и Вольному формату Hearthstone, их статьи и каналы.';
	private const SITE        = 'https://hs-manacost.ru';

	/**
	 * After routing, before IndexPilot.
	 *
	 * @param array<string, mixed> $view Authors.
	 * @phpstan-param AuthorsView $view
	 */
	public static function register( array $view ): void {
		$url = self::SITE . HS_Authors_Page::PATH;
		self::list_meta( self::TITLE, self::DESCRIPTION, $url, HS_Archetypes_Render::category_base() . 'heads/authors-1680.webp', ! $view['guests'] && ! $view['staff'] );
		add_action( 'indexpilot_schema_graph', static fn( $graph ) => self::graph( $graph, $view ), 20 );
	}

	/**
	 * The page as a list of people with their public channels.
	 *
	 * @param mixed                $graph IndexPilot graph.
	 * @param array<string, mixed> $view  Authors.
	 * @phpstan-param AuthorsView $view
	 */
	private static function graph( $graph, array $view ): void {
		if ( ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$url   = self::SITE . HS_Authors_Page::PATH;
		$crumb = HS_Archetypes_Seo::breadcrumbs( $url . '#breadcrumb', array_map( static fn( array $step ): array => array( $step[0], self::SITE . $step[1] ), self::TRAIL ) );
		$page  = array(
			'@id'        => $url . '#webpage',
			'@type'      => 'CollectionPage',
			'url'        => $url,
			'name'       => self::TITLE,
			'breadcrumb' => array( '@id' => $crumb['@id'] ),
			'mainEntity' => array(
				'@type'           => 'ItemList',
				'itemListElement' => self::people( $view ),
			),
		);
		$graph->add( $crumb );
		foreach ( (array) $graph->nodes() as $node ) {
			if ( in_array( $node['url'] ?? '', array( $url, home_url( '/' ) ), true ) && str_ends_with( (string) ( $node['@id'] ?? '' ), '#webpage' ) ) {
				$page = array( '@id' => $node['@id'] ) + $page + $node;
				break;
			}
		}
		$graph->add( $page );
	}

	/**
	 * Visible people in the order of the page.
	 *
	 * @param array<string, mixed> $view Authors.
	 * @phpstan-param AuthorsView $view
	 * @return list<array<string, mixed>>
	 */
	private static function people( array $view ): array {
		$items = array();
		foreach ( array_merge( $view['guests'], $view['staff'] ) as $index => $author ) {
			$person  = array(
				'@type'    => 'Person',
				'name'     => $author['name'],
				'url'      => $author['url'],
				'image'    => $author['photo'],
				'jobTitle' => $author['title'] ?? '',
				'sameAs'   => array_values( $author['links'] ?? array() ),
			);
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'item'     => array_filter( $person ),
			);
		}
		return $items;
	}
}
