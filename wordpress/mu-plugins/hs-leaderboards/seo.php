<?php
/**
 * Canonical metadata for the public ladder.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/head.php';

/** Only the unfiltered primary page with a snapshot belongs in search. */
final class HS_Leaderboards_Seo {
	use HS_Virtual_Head_Buffer;

	public const TITLE        = 'Таблицы лидеров Hearthstone';
	public const TRAIL        = array( array( 'Главная', '/' ), array( 'Таблицы лидеров', '/leaderboards/' ) );
	private const TITLE_TAG   = 'Таблицы лидеров Hearthstone по сезонам и регионам | Манакост';
	private const DESCRIPTION = 'Рейтинг игроков Hearthstone в Европе, Америке и Азии. Выберите режим и сезон, найдите игрока по нику и сравните его места в таблице за разные сезоны.';
	private const URL         = 'https://hs-manacost.ru/leaderboards/';

	/** The virtual page is known before IndexPilot starts its own buffer. */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'metadata' ), 2 );
	}

	/** Register only on the leaderboard. */
	public static function metadata(): void {
		if ( ! HS_Leaderboards_Page::current() ) {
			return;
		}
		$table = HS_Leaderboards_Page::$decks ? 'Колоды игроков из таблицы лидеров Hearthstone | Манакост' : self::TITLE_TAG;
		$title = '' === HS_Leaderboards_Page::$player ? $table : HS_Leaderboards_Page::$player . ': место в таблице лидеров и колоды | Манакост';
		add_filter( 'pre_get_document_title', static fn() => esc_html( $title ), 1000 );
		add_filter( 'indexpilot_title', static fn() => $title, 20 );
		add_filter( 'indexpilot_description', static fn() => self::DESCRIPTION, 20 );
		add_filter( 'indexpilot_canonical', static fn() => self::URL, 20 );
		add_filter( 'indexpilot_own_url', static fn() => self::URL, 20 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'graph' ), 20 );
		self::register_head_buffer();
		$filtered = ! empty( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence only.
		if ( ( $filtered || ! HS_Leaderboards_Page::$view ) && '0' !== (string) get_option( 'blog_public', '1' ) ) {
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

	/** Capture social metadata inside the IndexPilot buffer. */
	public static function head_start(): void {
		self::buffer_head( true );
	}

	/**
	 * Replace home page social tags.
	 *
	 * @param string $html WordPress head.
	 */
	public static function social_head( string $html ): string {
		$tags = array(
			'title'            => self::TITLE_TAG,
			'description'      => self::DESCRIPTION,
			'url'              => self::URL,
			'image'            => HS_Archetypes_Render::category_base() . 'heads/leaderboards-1680.webp',
			'image:secure_url' => HS_Archetypes_Render::category_base() . 'heads/leaderboards-1680.webp',
			'image:width'      => '1680',
			'image:height'     => '455',
			'image:alt'        => self::TITLE,
		);
		$html = (string) preg_replace_callback(
			'/(<meta\s+(?:property|name)="(?:og|twitter):([a-z_:]+)"\s+content=")[^"]*(")/i',
			static fn( array $tag ): string => isset( $tags[ $tag[2] ] ) ? $tag[1] . esc_attr( $tags[ $tag[2] ] ) . $tag[3] : $tag[0],
			$html
		);
		if ( ! str_contains( $html, 'property="og:image"' ) ) {
			$html .= '<meta property="og:image" content="' . esc_url( $tags['image'] ) . '">' . "\n";
		}
		return $html;
	}

	/**
	 * Connect the collection to its breadcrumb trail.
	 *
	 * @param mixed $graph IndexPilot graph.
	 */
	public static function graph( $graph ): void {
		if ( ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$trail = self::TRAIL;
		foreach ( $trail as $i => $entry ) {
			$trail[ $i ][1] = 'https://hs-manacost.ru' . $entry[1];
		}
		$graph->add( HS_Archetypes_Seo::breadcrumbs( self::URL . '#breadcrumb', $trail ) );
		$items = array();
		foreach ( array_slice( HS_Leaderboards_Page::$view['rows'] ?? array(), 0, 10 ) as $row ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $row['rank'],
				'name'     => $row['name'],
			);
		}
		foreach ( (array) $graph->nodes() as $node ) {
			if ( ! str_ends_with( (string) ( $node['@id'] ?? '' ), '#webpage' ) ) {
				continue;
			}
			$node['@type']      = 'CollectionPage';
			$node['url']        = self::URL;
			$node['name']       = self::TITLE_TAG;
			$node['breadcrumb'] = array( '@id' => self::URL . '#breadcrumb' );
			if ( $items ) {
				$node['dateModified'] = HS_Leaderboards_Page::$view['snapshot']['captured_at'];
				$node['mainEntity']   = array(
					'@type'           => 'ItemList',
					'itemListElement' => $items,
				);
			}
			$graph->add( $node );
		}
	}
}
