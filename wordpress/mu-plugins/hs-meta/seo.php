<?php
/**
 * Canonical, indexing and structured data for the two meta lists.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Search metadata for the active view.
 *
 * @phpstan-import-type View from HS_Meta_Data
 */
final class HS_Meta_Seo {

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
		if ( 'wild' === $format ) {
			$trail[] = array( 'Вольный формат', '/meta/wild/' );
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
		$format      = $view['format'];
		$wild        = 'wild' === $format;
		$canonical   = 'https://hs-manacost.ru' . HS_Meta_Page::PATHS[ $format ];
		$title       = $wild ? 'Мета Вольного формата Hearthstone — лучшие колоды | Манакост' : 'Мета Hearthstone — лучшие колоды Стандарта | Манакост';
		$description = 'Мета ' . ( $wild ? 'Вольного формата' : 'Стандарта' ) . ' Hearthstone по рангам и классам. Винрейт, популярность, длительность партий и набор звёзд за час по каждому архетипу.';
		foreach ( array( 'indexpilot_title', 'aioseo_title', 'pre_get_document_title' ) as $hook ) {
			add_filter( $hook, static fn(): string => $title, 1000 );
		}
		foreach ( array( 'indexpilot_description', 'aioseo_description' ) as $hook ) {
			add_filter( $hook, static fn(): string => $description, 1000 );
		}
		foreach ( array( 'indexpilot_canonical', 'indexpilot_own_url', 'aioseo_canonical_url' ) as $hook ) {
			add_filter( $hook, static fn(): string => $canonical, 20 );
		}
		self::robots( $filtered || ! $view['rows'] );
		self::social( $title, $description, $canonical, $wild ? 'elise' : 'brann' );
		self::schema( $view, $canonical, $title );
	}

	/**
	 * Preserve the staging and mirror restrictions.
	 *
	 * @param bool $noindex Empty or filtered list.
	 */
	private static function robots( bool $noindex ): void {
		$host   = wp_parse_url( home_url(), PHP_URL_HOST );
		$hidden = '0' === (string) get_option( 'blog_public', '1' ) || 'test.hs-manacost.ru' === $host;
		if ( ! $hidden && ! $noindex && 'hs-manacost.com' !== $host ) {
			return;
		}
		$words = $hidden ? array( 'noindex', 'nofollow', 'noarchive' ) : array( 'noindex', 'follow' );
		add_filter( 'indexpilot_robots', static fn(): array => $words, 1000 );
		add_filter( 'wp_robots', static fn(): array => array_fill_keys( $words, true ), 1000 );
		add_filter( 'aioseo_robots_meta', static fn(): array => array_combine( $words, $words ), 1000 );
	}

	/**
	 * IndexPilot uses home page social tags on virtual lists. Replace only those tags.
	 *
	 * @param string $title Page title.
	 * @param string $description Search description.
	 * @param string $canonical Public URL.
	 * @param string $art Banner name.
	 */
	private static function social( string $title, string $description, string $canonical, string $art ): void {
		$image = HS_Archetypes_Render::category_base() . 'art/' . $art . '-1400.webp';
		$tags  = array(
			'og:title'            => $title,
			'og:description'      => $description,
			'og:url'              => $canonical,
			'og:type'             => 'website',
			'og:image'            => $image,
			'og:image:secure_url' => $image,
			'og:image:width'      => '1200',
			'og:image:height'     => '400',
			'og:image:alt'        => 'Мета Hearthstone',
			'twitter:title'       => $title,
			'twitter:description' => $description,
			'twitter:image'       => $image,
			'twitter:card'        => 'summary_large_image',
		);
		add_action(
			'wp_head',
			static function (): void {
				ob_start();
			},
			PHP_INT_MIN + 1
		);
		add_action(
			'wp_head',
			static function () use ( $tags ): void {
				$html = (string) ob_get_clean();
				$html = preg_replace( '/<meta\s+(?:property|name)=["\'](?:' . implode( '|', array_keys( $tags ) ) . ')["\'][^>]*>/i', '', $html );
				echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- original WordPress head with replaced tags removed.
				foreach ( $tags as $key => $value ) {
					$attribute = str_starts_with( $key, 'og:' ) ? 'property' : 'name';
					printf( '<meta %s="%s" content="%s">' . "\n", esc_attr( $attribute ), esc_attr( $key ), esc_attr( $value ) );
				}
			},
			PHP_INT_MAX - 1
		);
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
		$crumb = HS_Archetypes_Seo::breadcrumbs( $canonical . '#breadcrumb', $trail );
		$page  = array(
			'@id'        => $canonical . '#webpage',
			'@type'      => 'CollectionPage',
			'url'        => $canonical,
			'name'       => $title,
			'breadcrumb' => array( '@id' => $crumb['@id'] ),
		);
		$items = array();
		foreach ( array_slice( $view['rows'], 0, 10 ) as $i => $row ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => $row['name'],
				'url'      => 'https://hs-manacost.ru' . HS_Archetypes_Page::detail_path( $view['format'], $row['slug'] ),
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
