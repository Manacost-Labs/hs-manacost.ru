<?php
/**
 * Canonical strategy URLs, including the virtual pages unknown to IndexPilot.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Discovery and structured data for the strategy catalog. */
final class HS_BG_Strategies_SEO {
	private const HOST = 'https://hs-manacost.ru';
	private const MAP  = '/sitemap-bg-strategies.xml';

	/** Only the primary, public site can advertise or serve this sitemap. */
	private static function enabled(): bool {
		return self::HOST . '/' === home_url( '/' )
			&& ( ! class_exists( 'Manacost_Domain_Mirror' ) || ! Manacost_Domain_Mirror::is_mirror() )
			&& '1' === (string) get_option( 'blog_public', '1' )
			&& ! empty( HS_BG_Strategies::catalog()['rows'] );
	}

	/**
	 * Use the publication month of the default tier list, even if an import fails.
	 *
	 * @param array<string|int, int> $dates Validated provider timestamps.
	 */
	public static function listing_title( array $dates ): string {
		$months = array( 'январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь' );
		$date   = isset( $dates['hs'] ) ? $months[ (int) wp_date( 'n', $dates['hs'] ) - 1 ] . ' ' . wp_date( 'Y', $dates['hs'] ) : 'декабрь 2026';
		return 'Сборки Полей сражений Hearthstone — тир-лист, ' . $date;
	}

	/**
	 * Append one sitemap directive without touching the crawl policy.
	 *
	 * @param string $output Robots file.
	 * @param mixed  $is_public WordPress visibility flag.
	 */
	public static function robots( string $output, $is_public ): string {
		$line = 'Sitemap: ' . self::HOST . self::MAP;
		if ( ! $is_public || ! self::enabled() || str_contains( $output, $line ) ) {
			return $output;
		}
		return rtrim( $output ) . "\n" . $line . "\n";
	}

	/** The mirror redirect runs first. Do not load the catalog on unrelated requests. */
	public static function serve(): void {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( self::MAP !== explode( '?', $uri, 2 )[0] || ! self::enabled() ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo self::sitemap_xml(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URLs escaped when building XML.
		exit;
	}

	/** A stats refresh is not an edit of every guide, so omit lastmod. */
	public static function sitemap_xml(): string {
		$root = self::HOST . HS_BG_Strategies::PATH;
		$xml  = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
		$xml .= '<url><loc>' . esc_url( $root ) . '</loc></url>';
		foreach ( array_keys( HS_BG_Strategies::catalog()['rows'] ) as $slug ) {
			$xml .= '<url><loc>' . esc_url( $root . $slug . '.html' ) . '</loc></url>';
		}
		return $xml . '</urlset>';
	}

	/**
	 * IndexPilot keys its graph by ID. Correct the home fallback after serialization so
	 * each guide gets its own ID without retaining a second, conflicting WebPage.
	 *
	 * @param WP_HTML_Tag_Processor $head Current JSON-LD script.
	 */
	public static function schema( WP_HTML_Tag_Processor $head ): void {
		$data = json_decode( $head->get_modifiable_text(), true );
		if ( ! is_array( $data['@graph'] ?? null ) ) {
			return;
		}
		$nodes = self::graph( $data['@graph'] );
		if ( $nodes !== $data['@graph'] ) {
			$data['@graph'] = $nodes;
			$json           = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG );
			if ( false !== $json ) {
				// Preserve canonical IDs through the mirror's final whole-document URL rewrite.
				if ( class_exists( 'Manacost_Domain_Mirror' ) && Manacost_Domain_Mirror::is_mirror() ) {
					$json = str_replace( array( self::HOST . '/', 'https://hs-manacost.com/' ), 'https:\u002f\u002fhs-manacost.ru/', $json );
				}
				$head->set_modifiable_text( $json );
			}
		}
	}

	/**
	 * Keep the site's Organization, WebSite and logo nodes untouched.
	 *
	 * @param array<mixed> $nodes IndexPilot nodes.
	 * @return array<mixed>
	 */
	public static function graph( array $nodes ): array {
		$ids   = array_column( $nodes, '@id' );
		$home  = in_array( self::HOST . '/#webpage', $ids, true ) ? self::HOST . '/' : home_url( '/' );
		$url   = HS_BG_Strategies::canonical();
		$root  = self::HOST . HS_BG_Strategies::PATH;
		$slug  = HS_BG_Strategies::slug();
		$rows  = HS_BG_Strategies::catalog()['rows'];
		$image = self::HOST . '/wp-content/mu-plugins/hs-bg-strategies/' . HS_BG_Strategies::BANNER;
		if ( ! in_array( $home . '#webpage', $ids, true ) || in_array( $url . '#webpage', $ids, true ) ) {
			return $nodes;
		}
		$trail = array(
			self::HOST . '/'                          => 'Главная',
			self::HOST . '/category/polya-srazhenij/' => 'Поля сражений',
			$root                                     => 'Тир-лист стратегий',
		);
		if ( '' !== $slug ) {
			$trail[ $url ] = $rows[ $slug ]['title'];
		}
		$crumbs = array();
		foreach ( $trail as $link => $name ) {
			$crumbs[] = array(
				'@type'    => 'ListItem',
				'position' => count( $crumbs ) + 1,
				'name'     => $name,
				'item'     => $link,
			);
		}
		foreach ( $nodes as $key => $node ) {
			if ( ( $node['@id'] ?? '' ) === $home . '#primaryimage' ) {
				unset( $nodes[ $key ] );
			} elseif ( ( $node['@id'] ?? '' ) === $home . '#webpage' ) {
				$node['@type']              = '' === $slug ? 'CollectionPage' : 'WebPage';
				$node['@id']                = $url . '#webpage';
				$node['url']                = $url;
				$node['breadcrumb']         = array( '@id' => $url . '#breadcrumb' );
				$node['primaryImageOfPage'] = array( '@id' => $url . '#primaryimage' );
				if ( '' === $slug ) {
					$node['mainEntity'] = self::tier_list( $rows );
				}
				$nodes[ $key ] = $node;
			}
		}
		$nodes[] = array(
			'@type'      => 'ImageObject',
			'@id'        => $url . '#primaryimage',
			'url'        => $image,
			'contentUrl' => $image,
			'width'      => 1520,
			'height'     => 540,
		);
		$nodes[] = array(
			'@type'           => 'BreadcrumbList',
			'@id'             => $url . '#breadcrumb',
			'itemListElement' => $crumbs,
		);
		return array_values( $nodes );
	}

	/**
	 * The server-rendered, default view. Firestone uses a different ranking.
	 *
	 * @param array<string, mixed> $rows Editorial catalog.
	 * @return array<string, mixed>
	 */
	private static function tier_list( array $rows ): array {
		require_once __DIR__ . '/components.php';
		$items = array();
		foreach ( Manacost\BGStrategies\tiers( $rows, 'hs' ) as $group ) {
			foreach ( $group as $slug => $row ) {
				$items[] = array(
					'@type'    => 'ListItem',
					'position' => count( $items ) + 1,
					'name'     => $row['title'],
					'url'      => self::HOST . HS_BG_Strategies::PATH . $slug . '.html',
				);
			}
		}
		return array(
			'@type'           => 'ItemList',
			'name'            => 'Тир-лист стратегий HSReplay',
			'numberOfItems'   => count( $items ),
			'itemListElement' => $items,
		);
	}
}

add_action( 'parse_request', array( HS_BG_Strategies_SEO::class, 'serve' ) );
add_filter( 'robots_txt', array( HS_BG_Strategies_SEO::class, 'robots' ), 10010, 2 );
