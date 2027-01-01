<?php
/**
 * Metadata for the streamer directory and details.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/../common-virtual-page/head.php';

/** Install head filters only after a successful route match. */
final class HS_Streamers_Seo {
	use HS_Virtual_Head_Buffer;

	private const HOST = 'https://hs-manacost.ru';
	private const MAP  = '/sitemap-streamers.xml';

	/** Primary domain only. */
	public static function canonical(): string {
		return self::HOST . HS_Streamers_Page::path( HS_Streamers_Page::$slug );
	}

	/**
	 * Breadcrumbs shared with the visible masthead.
	 *
	 * @return list<array{0:string,1:string}>
	 */
	public static function trail(): array {
		$trail = array( array( 'Главная', '/' ), array( 'Колоды', '/hearthstone-top-decks/' ), array( 'Стримеры', HS_Streamers_Page::BASE ) );
		if ( HS_Streamers_Page::$view['profile'] ) {
			$trail[] = array( HS_Streamers_Page::$view['profile']['name'], HS_Streamers_Page::path( HS_Streamers_Page::$slug ) );
		}
		return $trail;
	}

	/** Search title. */
	public static function title(): string {
		$name = HS_Streamers_Page::$view['profile']['name'] ?? '';
		return $name ? 'Колоды ' . mb_substr( $name, 0, 24 ) . ' в Hearthstone | Манакост' : 'Стримеры Hearthstone — эфиры и колоды игроков | Манакост';
	}

	/** Search description. */
	public static function description(): string {
		$name = HS_Streamers_Page::$view['profile']['name'] ?? '';
		return $name ? 'Профиль и колоды ' . mb_substr( $name, 0, 24 ) . ' в Hearthstone. Графики рангов и винрейта, соцсети канала и записи трансляций. Скопируйте код сборки для игры.'
			: 'Стримеры Hearthstone, их профили, графики и последние колоды. Найдите канал по нику, классу или формату и скопируйте код колоды.';
	}

	/**
	 * Register metadata for the active page.
	 *
	 * @param bool $indexable Populated and unfiltered.
	 */
	public static function register( bool $indexable ): void {
		add_filter( 'pre_get_document_title', static fn() => esc_html( self::title() ), 1000 );
		add_filter( 'indexpilot_title', array( self::class, 'title' ), 20 );
		add_filter( 'indexpilot_description', array( self::class, 'description' ), 20 );
		add_filter( 'indexpilot_canonical', array( self::class, 'canonical' ), 20 );
		add_filter( 'indexpilot_own_url', array( self::class, 'canonical' ), 20 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'graph' ), 20 );
		self::register_head_buffer();
		if ( ! $indexable && '0' !== (string) get_option( 'blog_public' ) ) {
			add_filter( 'indexpilot_robots', static fn() => array( 'noindex', 'follow' ), 20 );
			add_filter(
				'wp_robots',
				static fn() => array(
					'noindex' => true,
					'follow'  => true,
				),
				1000
			);
		}
	}

	/** Start inside IndexPilot's buffer. */
	public static function head_start(): void {
		self::buffer_head( true );
	}

	/**
	 * Replace generic social tags inside the SEO buffer.
	 *
	 * @param string $html Buffered head.
	 */
	public static function social_head( string $html ): string {
		$tags                  = array(
			'og:title'            => self::title(),
			'twitter:title'       => self::title(),
			'og:description'      => self::description(),
			'twitter:description' => self::description(),
			'og:url'              => self::canonical(),
		);
		$tags['og:image']      = HS_Archetypes_Render::category_base() . 'heads/streamers-1680.webp';
		$tags['twitter:image'] = $tags['og:image'];
		if ( ! str_contains( $html, 'property="og:image"' ) ) {
			$html .= '<meta property="og:image" content="' . esc_url( $tags['og:image'] ) . '">';
		}
		return (string) preg_replace_callback(
			'/(<meta\s+(?:property|name)="([^"]+)"\s+content=")[^"]*(")/i',
			static fn( array $tag ): string => isset( $tags[ $tag[2] ] ) ? $tag[1] . esc_attr( $tags[ $tag[2] ] ) . $tag[3] : $tag[0],
			$html
		);
	}

	/**
	 * Attach the public breadcrumb and page entity.
	 *
	 * @param mixed $graph IndexPilot schema graph.
	 */
	public static function graph( $graph ): void {
		if ( ! is_object( $graph ) || ! method_exists( $graph, 'add' ) || ! method_exists( $graph, 'nodes' ) ) {
			return;
		}
		$id    = self::canonical() . '#breadcrumb';
		$trail = self::trail();
		foreach ( $trail as $i => $entry ) {
			$trail[ $i ][1] = self::HOST . $entry[1];
		}
		$graph->add( HS_Archetypes_Seo::breadcrumbs( $id, $trail ) );
		foreach ( $graph->nodes() as $node ) {
			if ( str_ends_with( (string) ( $node['@id'] ?? '' ), '#webpage' ) ) {
				$node['url']   = self::canonical();
				$node['name']  = self::title();
				$node['@type'] = HS_Streamers_Page::$slug ? 'ProfilePage' : 'CollectionPage';
				if ( HS_Streamers_Page::$slug && ! empty( HS_Streamers_Page::$view['profile'] ) ) {
					$profile = HS_Streamers_Page::$view['profile'];
					$entity  = array(
						'@type' => 'Person',
						'name'  => $profile['name'],
					);
					$same_as = array_values( HS_Streamers_Data::social_links( $profile ) );
					if ( $same_as ) {
						$entity['sameAs'] = $same_as;
					}
					if ( ! empty( $profile['avatar'] ) ) {
						$entity['image'] = (string) $profile['avatar'];
					}
					$node['mainEntity'] = $entity;
				}
				$node['breadcrumb'] = array( '@id' => $id );
				$graph->add( $node );
			}
		}
	}

	/**
	 * List profiles only on the indexable primary domain.
	 *
	 * @return array<mixed>
	 */
	private static function listed(): array {
		if ( 'hs-manacost.ru' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! get_option( 'blog_public' ) || HS_Streamers_Page::disabled() ) {
			return array();
		}
		if ( class_exists( 'Manacost_Domain_Mirror' ) && ( Manacost_Domain_Mirror::is_mirror() || Manacost_Domain_Mirror::is_direct_host() ) ) {
			return array();
		}
		return HS_Streamers_Data::index()['players'] ?? array();
	}

	/**
	 * Advertise the sitemap only for a populated index.
	 *
	 * @param string $text Existing directives.
	 */
	public static function robots( string $text ): string {
		return self::listed() ? rtrim( $text ) . "\nSitemap: " . self::HOST . self::MAP . "\n" : $text;
	}

	/**
	 * Publish canonical URLs from the local snapshot.
	 *
	 * @param WP $wp Current request.
	 */
	public static function sitemap( WP $wp ): void {
		if ( self::MAP !== '/' . $wp->request ) {
			return;
		}
		$players = self::listed();
		if ( ! $players ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
		foreach ( array_merge( array( '' ), array_keys( $players ) ) as $slug ) {
			echo '<url><loc>' . esc_url( self::HOST . HS_Streamers_Page::path( (string) $slug ) ) . '</loc></url>';
		}
		echo '</urlset>';
		exit;
	}
}

add_action( 'parse_request', array( HS_Streamers_Seo::class, 'sitemap' ) );
add_filter( 'robots_txt', array( HS_Streamers_Seo::class, 'robots' ), 10010 );
