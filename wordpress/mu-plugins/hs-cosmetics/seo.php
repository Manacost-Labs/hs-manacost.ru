<?php
/**
 * IndexPilot metadata and public discovery.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/../common-virtual-page/head.php';

/** Only register page-specific filters after resolving the route. */
final class HS_Cosmetics_Seo {
	use HS_Virtual_Head_Buffer;

	private const MAP  = '/sitemap-cosmetics.xml';
	private const HOST = 'https://hs-manacost.ru';

	/** Discovery callbacks. */
	public static function register(): void {
		add_action( 'parse_request', array( self::class, 'sitemap' ) );
		add_filter( 'robots_txt', array( self::class, 'robots_txt' ), 10010, 2 );
	}

	/**
	 * Collect canonical paths with data.
	 *
	 * @return list<string>
	 */
	public static function paths(): array {
		if ( '1' !== (string) get_option( 'blog_public', '1' ) || self::HOST !== home_url() || HS_Cosmetics::disabled() ) {
			return array();
		}
		if ( class_exists( 'Manacost_Domain_Mirror' ) && ( Manacost_Domain_Mirror::is_mirror() || Manacost_Domain_Mirror::is_direct_host() ) ) {
			return array();
		}
		$paths = array();
		foreach ( array_keys( HS_Cosmetics_Data::KINDS ) as $kind ) {
			$rows = HS_Cosmetics_Data::snapshot( $kind )['items'] ?? array();
			if ( ! $rows ) {
				continue;
			}
			if ( 'heroes' === $kind ) {
				$paths[] = '/cosmetics/';
			}
			$base    = '/cosmetics/' . $kind . '/';
			$paths[] = $base;
			foreach ( array_keys( $rows ) as $id ) {
				$paths[] = $base . $id . '/';
			}
		}
		return $paths;
	}

	/**
	 * Advertise populated collections only.
	 *
	 * @param string $text Robots file.
	 * @param mixed  $is_public Site visibility.
	 */
	public static function robots_txt( string $text, $is_public ): string {
		return $is_public && self::paths() ? rtrim( $text ) . "\nSitemap: " . self::HOST . self::MAP . "\n" : $text;
	}

	/** Serve only populated primary URLs. */
	public static function sitemap(): void {
		global $wp;
		if ( ltrim( self::MAP, '/' ) !== $wp->request ) {
			return;
		}
		$paths = self::paths();
		if ( ! $paths ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
		foreach ( $paths as $path ) {
			echo '<url><loc>' . esc_url( self::HOST . $path ) . '</loc></url>';
		}
		echo '</urlset>';
		exit;
	}

	/**
	 * Use the same path hierarchy for readers and schema.
	 *
	 * @param array<string,mixed> $view Current page.
	 * @return list<array{0:string,1:string}>
	 */
	public static function trail( array $view ): array {
		$trail = array( array( 'Главная', '/' ), array( 'Косметика', '/cosmetics/' ) );
		if ( '/cosmetics/' !== $view['path'] ) {
			$kind    = $view['kind'];
			$trail[] = array( HS_Cosmetics_Data::KINDS[ $kind ], '/cosmetics/' . $kind . '/' );
		}
		if ( $view['id'] ) {
			$trail[] = array( $view['title'], $view['path'] );
		}
		return $trail;
	}

	/** Short, distinct document title. */
	public static function title(): string {
		$view   = HS_Cosmetics::$view;
		$name   = '/cosmetics/' === $view['path'] ? 'Косметика: облики, монеты и питомцы' : $view['title'];
		$suffix = mb_strlen( $name ) < 6 ? ' — косметика Hearthstone' : ' в Hearthstone';
		return mb_substr( $name, 0, 39 ) . $suffix . ' | Манакост';
	}

	/** Search snippet. */
	public static function description(): string {
		$view = HS_Cosmetics::$view;
		if ( '/cosmetics/' === $view['path'] ) {
			return 'Косметика Hearthstone на Манакосте. Выберите облик героя по классу и редкости, сравните монеты и расцветки питомцев.';
		}
		$text = match ( $view['kind'] ) {
			'coins' => 'Сравните оформление монет и узнайте, какие карты дают монетку и как используют её в игре.',
			'pets' => 'Посмотрите питомцев по семействам, сравните их расцветки и иллюстрации для экрана завершения матча.',
			default => 'Посмотрите портреты героев, найдите облик по классу, редкости или способу получения и послушайте реплики персонажей.',
		};
		return mb_substr( $view['title'], 0, 35 ) . ' — Hearthstone. ' . $text;
	}

	/** Primary host even on mirrors. */
	public static function canonical(): string {
		return self::HOST . HS_Cosmetics::$view['path'];
	}

	/** Connect the selected route to WordPress and IndexPilot. */
	public static function metadata(): void {
		add_filter( 'pre_get_document_title', static fn(): string => esc_html( self::title() ), 1000 );
		foreach ( array( 'title', 'description', 'canonical' ) as $key ) {
			add_filter( 'indexpilot_' . $key, array( self::class, $key ), 20 );
		}
		add_filter( 'indexpilot_own_url', array( self::class, 'canonical' ), 20 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'graph' ), 20 );
		self::register_head_buffer();
		$hidden = empty( HS_Cosmetics::$view['fetched'] ) || ! empty( $_GET ) || 503 === HS_Cosmetics::$view['status']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Query presence only.
		if ( $hidden && '1' === (string) get_option( 'blog_public', '1' ) ) {
			add_filter( 'indexpilot_robots', static fn(): array => array( 'noindex', 'follow' ), 20 );
			add_filter(
				'wp_robots',
				static fn(): array => array(
					'noindex' => true,
					'follow'  => true,
				),
				1000
			);
		}
	}

	/** Capture only the resolved page. */
	public static function head_start(): void {
		self::buffer_head( true );
	}

	/**
	 * Replace home page metadata on virtual routes.
	 *
	 * @param string $html Buffered head.
	 */
	public static function social_head( string $html ): string {
		$image  = HS_Archetypes_Render_Parts::category_base() . 'heads/cosmetics-1680.webp';
		$values = array(
			'title'            => self::title(),
			'description'      => self::description(),
			'url'              => self::canonical(),
			'image'            => $image,
			'image:secure_url' => $image,
			'image:alt'        => self::title(),
			'image:width'      => '1680',
			'image:height'     => '455',
		);
		$html   = (string) preg_replace_callback( '/(<meta\s+(?:property|name)="(?:og|twitter):([^"]+)"\s+content=")[^"]*(")/i', static fn( array $m ): string => isset( $values[ $m[2] ] ) ? $m[1] . esc_attr( $values[ $m[2] ] ) . $m[3] : $m[0], $html );
		return str_contains( $html, 'property="og:image"' ) ? $html : $html . '<meta property="og:image" content="' . esc_url( $image ) . '">';
	}

	/**
	 * Add breadcrumbs and connect them to the current page.
	 *
	 * @param object $graph IndexPilot graph.
	 */
	public static function graph( object $graph ): void {
		if ( ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$view  = HS_Cosmetics::$view;
		$trail = self::trail( $view );
		foreach ( $trail as $i => $entry ) {
			$trail[ $i ][1] = self::HOST . $entry[1];
		}
		$crumb = self::canonical() . '#breadcrumb';
		$graph->add( HS_Archetypes_Seo::breadcrumbs( $crumb, $trail ) );
		foreach ( $graph->nodes() as $node ) {
			if ( ! str_ends_with( $node['@id'] ?? '', '#webpage' ) ) {
				continue;
			}
			$node['@type']      = $view['id'] ? 'WebPage' : 'CollectionPage';
			$node['url']        = self::canonical();
			$node['name']       = self::title();
			$node['breadcrumb'] = array( '@id' => $crumb );
			if ( isset( $view['detail'] ) ) {
				$node['mainEntity'] = array(
					'@type' => 'CreativeWork',
					'name'  => $view['title'],
					'url'   => self::canonical(),
				);
			}
			$graph->add( $node );
		}
	}
}
