<?php
/**
 * Clean class deck URLs (/hearthstone-top-decks/{class}/), single-hop 301 consolidation,
 * and class-level IndexPilot SEO metadata.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles clean class deck routes, legacy 301 redirects and class SEO metadata.
 */
final class HS_Manacost_SEO_Decks_Routes {

	/**
	 * Query variable carrying the clean deck class slug on /hearthstone-top-decks/{slug}/.
	 */
	public const CLASS_QUERY_VAR = 'hs_deck_class';

	/**
	 * Canonical class definitions keyed by deck_class taxonomy slug.
	 *
	 * Format: slug => [name, genitive, guide_rubric, legacy_top_path, legacy_rating_slug].
	 *
	 * @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
	 */
	public const CLASSES = array(
		'death-knight'       => array( 'Рыцарь смерти', 'Рыцаря смерти', 'deathknight-hearthstone', 'top-kolody-rycarya-smerti', '' ),
		'oxotnik-na-demonov' => array( 'Охотник на демонов', 'Охотника на демонов', 'oxotnik-na-demonov', 'top-kolody/top-kolody-oxotnik-na-demonov', '' ),
		'druid'              => array( 'Друид', 'Друида', 'druid-hearthstone', 'top-kolody/top-koloda-druida', 'druida' ),
		'oxotnik'            => array( 'Охотник', 'Охотника', 'hunter-hearthstone', 'top-kolody/top-kolody-oxotnika', 'oxotnika' ),
		'mag'                => array( 'Маг', 'Мага', 'mage-hearthstone', 'top-kolody/top-kolody-maga', 'maga' ),
		'paladin'            => array( 'Паладин', 'Паладина', 'paladin-hearthstone', 'top-kolody/top-kolody-paladina', 'paladina' ),
		'zhrec'              => array( 'Жрец', 'Жреца', 'zhrec', 'top-kolody/top-kolody-zhreca', 'zhreca' ),
		'razbojnik'          => array( 'Разбойник', 'Разбойника', 'rogue-hearthstone', 'top-kolody/top-kolody-razbojnika', 'razbojnika' ),
		'shaman'             => array( 'Шаман', 'Шамана', 'shaman-hearthstone', 'top-kolody/top-kolody-shamana', 'shamana' ),
		'chernoknizhnik'     => array( 'Чернокнижник', 'Чернокнижника', 'lock-hearthstone', 'top-kolody/top-kolody-chernoknizhnika', 'chernoknizhnika' ),
		'voin'               => array( 'Воин', 'Воина', 'warrior-hearthstone', 'top-kolody/top-kolody-voina', 'voina' ),
	);

	/**
	 * English class slug aliases that must 301-redirect to canonical Russian class URLs
	 * before WordPress falls through to attachment rewrites (e.g. /hearthstone-top-decks/mage/ -> mage.jpg).
	 *
	 * @var array<string, string>
	 */
	public const CLASS_ALIASES = array(
		'mage'               => 'mag',
		'warrior'            => 'voin',
		'hunter'             => 'oxotnik',
		'ohotnik'            => 'oxotnik',
		'priest'             => 'zhrec',
		'rogue'              => 'razbojnik',
		'warlock'            => 'chernoknizhnik',
		'demon-hunter'       => 'oxotnik-na-demonov',
		'dh'                 => 'oxotnik-na-demonov',
		'ohotnik-na-demonov' => 'oxotnik-na-demonov',
		'dk'                 => 'death-knight',
		'rycar-smerti'       => 'death-knight',
		'rycarya-smerti'     => 'death-knight',
	);

	/**
	 * Exact single-hop 301 legacy page redirects.
	 *
	 * @var array<string, string>
	 */
	public const EXACT_REDIRECTS = array(
		'arena-tir-list'                            => '/arena/class-tier-list/',
		'shaman-decks'                              => '/hearthstone-top-decks/shaman/',
		'battlegrounds'                             => '/battleground-meta/',
		'strategii-bg'                              => '/battleground/strategies/',
		'archetypes'                                => '/hearthstone-top-decks/',
		'top-kolody/top-kolody-rycarya-smerti'      => '/hearthstone-top-decks/death-knight/',
		'top-kolody/top-kolody-oxotnika-na-demonov' => '/hearthstone-top-decks/oxotnik-na-demonov/',
		'top-kolody/top-kolody-druida'              => '/hearthstone-top-decks/druid/',
	);

	/**
	 * Query parameters that count as arbitrary deck feed filters (non-indexable combinations).
	 *
	 * @var array<int, string>
	 */
	private const FEED_FILTER_PARAMS = array(
		'hs_search',
		'hs_period',
		'hs_mode',
		'hs_archetype',
		'hs_streamer',
		'hs_source',
		'hs_tags',
		'hs_dust_max',
		'hs_games_min',
		'hs_winrate_min',
		'hs_rank',
	);

	/**
	 * Query parameters ignored when checking whether a feed URL is clean.
	 *
	 * @var array<int, string>
	 */
	private const TRACKING_PARAMS = array( 'yclid', 'ysclid', 'gclid', 'fbclid', 'ref' );

	/**
	 * Resolved feed pagination state for the current request, or null when not a deck feed page.
	 *
	 * @var array{page: int, class: string, clean: bool, canonical: string}|null
	 */
	private static ?array $feed_page = null;

	/**
	 * Registers rewrite, redirect and metadata hooks.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_rewrite_rules' ), 5 );
		add_filter( 'query_vars', array( self::class, 'register_query_vars' ) );
		add_filter( 'request', array( self::class, 'resolve_class_request' ) );
		add_action( 'template_redirect', array( self::class, 'redirect_legacy_class_urls' ), 0 );
		add_action( 'template_redirect', array( self::class, 'resolve_feed_pagination' ), 1 );

		add_filter( 'indexpilot_title', array( self::class, 'filter_indexpilot_title' ), 20, 2 );
		add_filter( 'indexpilot_description', array( self::class, 'filter_indexpilot_description' ), 20, 2 );
		add_filter( 'indexpilot_canonical', array( self::class, 'filter_indexpilot_canonical' ), 20, 2 );
		add_filter( 'indexpilot_robots', array( self::class, 'filter_indexpilot_robots' ), 30, 2 );
		add_filter( 'pre_get_document_title', array( self::class, 'filter_document_title' ), 25 );
		add_filter( 'get_canonical_url', array( self::class, 'filter_wp_canonical' ), 20 );
		add_filter( 'aioseo_canonical_url', array( self::class, 'filter_wp_canonical' ), 20 );
		add_filter( 'wp_robots', array( self::class, 'filter_wp_robots' ), 1000 );
		add_filter( 'rocket_cache_query_strings', array( self::class, 'filter_rocket_query_strings' ) );
		add_filter( 'term_link', array( self::class, 'filter_term_link' ), 20, 3 );

		add_filter( 'hs_decks_feed_built_url', array( self::class, 'filter_decks_feed_url' ), 10, 3 );
		add_filter( 'hs_decks_route_class', array( self::class, 'filter_decks_route_class' ) );
		add_filter( 'hs_decks_class_info', array( self::class, 'filter_class_info' ), 10, 2 );
		add_action( 'hs_decks_feed_before', array( self::class, 'render_class_header' ), 10, 2 );
		add_action( 'hs_decks_feed_after', array( self::class, 'render_class_nav' ), 10, 2 );
	}

	/**
	 * Registers clean rewrite rules for /hearthstone-top-decks/{class_slug}/.
	 */
	public static function register_rewrite_rules(): void {
		$pattern = implode( '|', array_map( 'preg_quote', array_keys( self::CLASSES ) ) );
		add_rewrite_rule(
			'^hearthstone-top-decks/(' . $pattern . ')/?$',
			'index.php?pagename=hearthstone-top-decks&' . self::CLASS_QUERY_VAR . '=$matches[1]',
			'top'
		);
	}

	/**
	 * Registers the deck class query var.
	 *
	 * @param array<int, string> $vars Public query vars.
	 * @return array<int, string>
	 */
	public static function register_query_vars( array $vars ): array {
		$vars[] = self::CLASS_QUERY_VAR;
		return $vars;
	}

	/**
	 * Fallback route resolution when rewrite rules have not yet been flushed.
	 *
	 * @param array<string, mixed> $query_vars Parsed WordPress request vars.
	 * @return array<string, mixed>
	 */
	public static function resolve_class_request( array $query_vars ): array {
		if ( ! empty( $query_vars[ self::CLASS_QUERY_VAR ] ) ) {
			return $query_vars;
		}

		$slug = self::class_slug_from_path( self::current_request_path() );
		if ( '' === $slug ) {
			return $query_vars;
		}

		$query_vars['pagename']              = 'hearthstone-top-decks';
		$query_vars[ self::CLASS_QUERY_VAR ] = $slug;
		unset( $query_vars['error'], $query_vars['name'], $query_vars['attachment'] );

		return $query_vars;
	}

	/**
	 * Extracts a known deck class slug from /hearthstone-top-decks/{slug}/, or returns empty string.
	 *
	 * @param string $path URL path.
	 * @return string
	 */
	public static function class_slug_from_path( string $path ): string {
		$trimmed = trim( strtolower( $path ), '/' );
		if ( 1 !== preg_match( '#^hearthstone-top-decks/([a-z0-9-]+)$#', $trimmed, $matches ) ) {
			return '';
		}

		$slug = $matches[1];
		return isset( self::CLASSES[ $slug ] ) ? $slug : '';
	}

	/**
	 * Returns the active clean class slug for the current request, or empty string.
	 *
	 * @return string
	 */
	public static function current_class_slug(): string {
		$slug = function_exists( 'get_query_var' ) ? sanitize_title( (string) get_query_var( self::CLASS_QUERY_VAR, '' ) ) : '';
		if ( '' !== $slug && isset( self::CLASSES[ $slug ] ) ) {
			return $slug;
		}

		return self::class_slug_from_path( self::current_request_path() );
	}

	/**
	 * Returns metadata for a known class slug, or null.
	 *
	 * @param string $slug Deck class slug.
	 * @return array{slug: string, name: string, genitive: string, guide_rubric: string, url: string}|null
	 */
	public static function class_info( string $slug ): ?array {
		$slug = strtolower( trim( $slug ) );
		if ( ! isset( self::CLASSES[ $slug ] ) ) {
			return null;
		}

		$row = self::CLASSES[ $slug ];
		return array(
			'slug'         => $slug,
			'name'         => $row[0],
			'genitive'     => $row[1],
			'guide_rubric' => $row[2],
			'url'          => home_url( '/hearthstone-top-decks/' . $slug . '/' ),
		);
	}

	/**
	 * Computes a single-hop 301 target path for legacy class deck URLs, or empty string if none applies.
	 *
	 * @param string               $path  Request path.
	 * @param array<string, mixed> $query Parsed query parameters.
	 * @return string
	 */
	public static function legacy_redirect_target( string $path, array $query = array() ): string {
		$trimmed = trim( strtolower( $path ), '/' );

		// The archetype statistics section (hs-archetypes) owns /archetypes/ while it is switched on.
		$owned = 'archetypes' === $trimmed && class_exists( 'HS_Archetypes_Page' ) && ! HS_Archetypes_Page::disabled();
		if ( isset( self::EXACT_REDIRECTS[ $trimmed ] ) && ! $owned ) {
			return self::EXACT_REDIRECTS[ $trimmed ];
		}

		if ( 'top-kolody' === $trimmed ) {
			return '/hearthstone-top-decks/';
		}

		foreach ( self::CLASSES as $slug => $row ) {
			if ( $row[3] === $trimmed ) {
				return '/hearthstone-top-decks/' . $slug . '/';
			}
		}

		$parts = '' === $trimmed ? array() : explode( '/', $trimmed );

		if ( 'rejting-top-kolod' === ( $parts[0] ?? '' ) && count( $parts ) <= 2 ) {
			return self::legacy_rating_redirect( $parts );
		}

		$class_target = self::legacy_class_path_redirect( $parts );
		if ( '' !== $class_target ) {
			return $class_target;
		}

		$archive_target = HS_Manacost_SEO_Decks_Schema::legacy_deck_archive_redirect( $parts );
		if ( '' !== $archive_target ) {
			return $archive_target;
		}

		if ( 'hearthstone-top-decks' === $trimmed && isset( $query['hs_class'] ) && is_string( $query['hs_class'] ) ) {
			$slug = self::resolve_canonical_class_slug( strtolower( trim( $query['hs_class'] ) ) );
			if ( '' !== $slug && self::is_bare_class_query( $query ) ) {
				return '/hearthstone-top-decks/' . $slug . '/';
			}
		}

		return '';
	}

	/**
	 * Redirects /deck_class/{slug}[/page/N] and English /hearthstone-top-decks/{alias}[/page/N]
	 * paths to the canonical Russian class URL in a single 301 hop.
	 *
	 * @param array<int, string> $parts Lowercased path segments.
	 * @return string
	 */
	private static function legacy_class_path_redirect( array $parts ): string {
		$count = count( $parts );
		if ( ! ( 2 === $count || ( 4 === $count && 'page' === $parts[2] && ctype_digit( $parts[3] ) ) ) ) {
			return '';
		}

		if ( 'deck_class' === $parts[0] ) {
			$canonical = self::resolve_canonical_class_slug( $parts[1] );
			return '' !== $canonical ? '/hearthstone-top-decks/' . $canonical . '/' : '';
		}

		if ( 'hearthstone-top-decks' === $parts[0] && isset( self::CLASS_ALIASES[ $parts[1] ] ) ) {
			return '/hearthstone-top-decks/' . self::CLASS_ALIASES[ $parts[1] ] . '/';
		}

		return '';
	}

	/**
	 * Resolves a canonical deck_class slug from either its canonical slug or an English alias.
	 *
	 * @param string $slug Lowercased class slug candidate.
	 * @return string
	 */
	public static function resolve_canonical_class_slug( string $slug ): string {
		if ( isset( self::CLASSES[ $slug ] ) ) {
			return $slug;
		}
		return self::CLASS_ALIASES[ $slug ] ?? '';
	}

	/**
	 * Resolves canonical term links for deck_class and deck_mode taxonomies so breadcrumbs,
	 * IndexPilot MentionIndex, and templates emit direct canonical URLs without 301 hops.
	 *
	 * @param mixed  $url      Default term link.
	 * @param mixed  $term     WP_Term object.
	 * @param string $taxonomy Taxonomy name.
	 * @return mixed
	 */
	public static function filter_term_link( $url, $term, string $taxonomy ) {
		if ( ! $term instanceof WP_Term ) {
			return $url;
		}
		if ( 'deck_class' === $taxonomy && isset( self::CLASSES[ $term->slug ] ) ) {
			return home_url( '/hearthstone-top-decks/' . $term->slug . '/' );
		}
		if ( 'deck_mode' === $taxonomy ) {
			$mode_map = array(
				'standart'      => '/hearthstone-top-decks/',
				'volnyj'        => '/hearthstone-top-decks/?hs_mode=volnyj',
				'tavern'        => '/hearthstone-top-decks/?hs_mode=tavern',
				'klassicheskij' => '/hearthstone-top-decks/',
			);
			if ( isset( $mode_map[ $term->slug ] ) ) {
				return home_url( $mode_map[ $term->slug ] );
			}
		}
		return $url;
	}

	/**
	 * Redirects legacy /rejting-top-kolod/* (including class subpages such as /sezon-21/).
	 *
	 * @param array<int, string> $parts Lowercased path segments.
	 * @return string
	 */
	private static function legacy_rating_redirect( array $parts ): string {
		if ( ! isset( $parts[1] ) || 'vse' === $parts[1] || 1 === preg_match( '/^page$|^\d+$/', $parts[1] ) ) {
			return '/hearthstone-top-decks/';
		}
		foreach ( self::CLASSES as $slug => $row ) {
			if ( '' !== $row[4] && $row[4] === $parts[1] ) {
				return '/hearthstone-top-decks/' . $slug . '/';
			}
		}
		return '';
	}

	/**
	 * Returns the resolved feed pagination state for sibling SEO schema helpers.
	 *
	 * @return array{page: int, class: string, clean: bool, canonical: string}|null
	 */
	public static function feed_page_state(): ?array {
		return self::$feed_page;
	}

	/**
	 * Redirects legacy /top-kolody/*, /rejting-top-kolod/*, /deck_class/* and bare ?hs_class= URLs.
	 */
	public static function redirect_legacy_class_urls(): void {
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only public URL canonicalization.
		$raw_query = wp_unslash( $_GET );
		$target    = self::legacy_redirect_target( self::current_request_path(), $raw_query );
		if ( '' !== $target && wp_safe_redirect( home_url( $target ), 301, 'HS Manacost SEO' ) ) {
			exit;
		}
	}

	/**
	 * Evaluates clean deck feed pagination and sets 404 when out of bounds.
	 *
	 * @param string               $path        Request path.
	 * @param array<string, mixed> $query       Parsed query parameters.
	 * @param int|null             $total_pages Optional total pages (injected in tests).
	 * @return array{page: int, class: string, clean: bool, canonical: string, not_found: bool}|null
	 */
	public static function inspect_feed_page( string $path, array $query, ?int $total_pages = null ): ?array {
		$trimmed = trim( strtolower( $path ), '/' );
		$slug    = '';
		if ( 'hearthstone-top-decks' !== $trimmed ) {
			$slug = self::class_slug_from_path( $path );
			if ( '' === $slug ) {
				return null;
			}
		}

		$page      = 1;
		$not_found = false;
		if ( array_key_exists( 'hs_page', $query ) ) {
			$raw_page = is_scalar( $query['hs_page'] ) ? trim( (string) $query['hs_page'] ) : '';
			if ( '' !== $raw_page ) {
				if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $raw_page ) ) {
					$not_found = true;
				} else {
					$page = (int) $raw_page;
				}
			}
		}

		$clean = self::is_clean_feed_query( $query, '' !== $slug );
		$base  = '' !== $slug ? '/hearthstone-top-decks/' . $slug . '/' : '/hearthstone-top-decks/';

		if ( ! $not_found && $page >= 2 && $clean ) {
			$pages = $total_pages ?? self::count_feed_pages( $slug );
			if ( $pages > 0 && $page > $pages ) {
				$not_found = true;
			}
		}

		$canonical = $clean && $page >= 2 && ! $not_found
			? home_url( $base . '?hs_page=' . $page )
			: home_url( $base );

		return array(
			'page'      => $page,
			'class'     => $slug,
			'clean'     => $clean,
			'canonical' => $canonical,
			'not_found' => $not_found,
		);
	}

	/**
	 * Filter callback exposing class routing metadata to the deck manager plugin without direct class coupling.
	 *
	 * @param mixed  $info       Existing class info or null.
	 * @param string $class_slug Deck class slug.
	 * @return array<string, string>|null
	 */
	public static function filter_class_info( $info, string $class_slug ): ?array {
		$resolved = self::class_info( $class_slug );
		return null !== $resolved ? $resolved : ( is_array( $info ) ? $info : null );
	}

	/**
	 * Resolves deck feed pagination state on template_redirect and emits 404 for out-of-range pages.
	 */
	public static function resolve_feed_pagination(): void {
		self::$feed_page = null;
		if ( is_admin() || wp_doing_ajax() || is_feed() || is_preview() ) {
			return;
		}
		if ( ! function_exists( 'is_page' ) || ! is_page( 'hearthstone-top-decks' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only public pagination check.
		$state = self::inspect_feed_page( self::current_request_path(), wp_unslash( $_GET ) );
		if ( null === $state ) {
			return;
		}
		if ( $state['not_found'] ) {
			HS_Manacost_SEO_Audit::not_found();
			return;
		}
		self::$feed_page = array(
			'page'      => $state['page'],
			'class'     => $state['class'],
			'clean'     => $state['clean'],
			'canonical' => $state['canonical'],
		);
	}

	/**
	 * Adds deck feed and arena pagination query strings to WP Rocket's cache key.
	 *
	 * @param mixed $params Existing WP Rocket query strings.
	 * @return array<int, string>
	 */
	public static function filter_rocket_query_strings( $params ): array {
		$list = is_array( $params ) ? array_map( 'strval', $params ) : array();
		foreach ( array( 'hs_page', 'hs_mode', 'arena_page' ) as $key ) {
			if ( ! in_array( $key, $list, true ) ) {
				$list[] = $key;
			}
		}
		return $list;
	}

	/**
	 * Keeps arbitrary deck feed filter combinations out of the search index.
	 *
	 * @param mixed $robots  Directives.
	 * @param mixed $context IndexPilot context.
	 * @return mixed
	 */
	public static function filter_indexpilot_robots( $robots, $context = null ) {
		unset( $context );
		if ( null === self::$feed_page || self::$feed_page['clean'] || ! is_array( $robots ) || '0' === (string) get_option( 'blog_public' ) ) {
			return $robots;
		}
		$follow = in_array( 'nofollow', $robots, true ) ? 'nofollow' : 'follow';
		$list   = array_values( array_diff( $robots, array( 'index', 'follow', 'nofollow', 'max-image-preview:large', 'max-snippet:-1', 'max-video-preview:-1' ) ) );
		$list[] = 'noindex';
		$list[] = $follow;
		return array_values( array_unique( $list ) );
	}

	/**
	 * Core wp_robots fallback for arbitrary deck feed filter combinations.
	 *
	 * @param mixed $robots Directives.
	 * @return mixed
	 */
	public static function filter_wp_robots( $robots ) {
		if ( null === self::$feed_page || self::$feed_page['clean'] || ! is_array( $robots ) || '0' === (string) get_option( 'blog_public' ) ) {
			return $robots;
		}
		$keep_nofollow = ! empty( $robots['nofollow'] );
		unset( $robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
		$robots['noindex'] = true;
		if ( ! $keep_nofollow ) {
			$robots['follow'] = true;
		}
		return $robots;
	}

	/**
	 * Builds the SEO title for the base deck feed (/hearthstone-top-decks/).
	 *
	 * @param int $page Current page number.
	 * @return string
	 */
	public static function feed_title( int $page = 1 ): string {
		$base = 'Топ колоды ХС сегодня — Стандарт и Вольный';
		return ( $page >= 2 ? $base . ' — страница ' . $page : $base ) . ' | Манакост';
	}

	/**
	 * Builds the SEO title for a clean class deck page.
	 *
	 * @param string $slug Deck class slug.
	 * @param int    $page Current page number.
	 * @return string
	 */
	public static function class_title( string $slug, int $page = 1 ): string {
		if ( ! isset( self::CLASSES[ $slug ] ) ) {
			return '';
		}

		$base = 'Колоды ' . self::CLASSES[ $slug ][1] . ' в Hearthstone — коды и винрейт';
		return ( $page >= 2 ? $base . ' (страница ' . $page . ')' : $base ) . ' | Манакост';
	}

	/**
	 * Builds the SEO meta description for a clean class deck page.
	 *
	 * @param string $slug Deck class slug.
	 * @return string
	 */
	public static function class_description( string $slug ): string {
		if ( ! isset( self::CLASSES[ $slug ] ) ) {
			return '';
		}

		return 'Колоды ' . self::CLASSES[ $slug ][1] . ' для Стандарта и Вольного формата Hearthstone. Выберите сборку по стилю игры и стоимости в пыли, посмотрите статистику и скопируйте код.';
	}

	/**
	 * Filters IndexPilot's resolved title for the base deck feed, clean class deck pages and short singular posts.
	 *
	 * @param mixed $title   Resolved title.
	 * @param mixed $context IndexPilot context object.
	 * @return string
	 */
	public static function filter_indexpilot_title( $title, $context ): string {
		$value = is_string( $title ) ? $title : '';
		$page  = null !== self::$feed_page && self::$feed_page['clean'] ? self::$feed_page['page'] : 1;
		$slug  = self::current_class_slug();
		if ( '' !== $slug ) {
			return self::class_title( $slug, $page );
		}
		if ( null !== self::$feed_page && '' === self::$feed_page['class'] ) {
			return self::feed_title( $page );
		}

		if ( is_object( $context ) && isset( $context->type, $context->subtype ) && 'post' === $context->type && 'post' === $context->subtype ) {
			return HS_Manacost_SEO_Content::enrich_short_title( $value );
		}

		return $value;
	}

	/**
	 * Filters IndexPilot's meta description on clean class deck pages.
	 *
	 * @param mixed $description Resolved description.
	 * @param mixed $context     IndexPilot context object.
	 * @return string
	 */
	public static function filter_indexpilot_description( $description, $context ): string {
		unset( $context );
		$slug = self::current_class_slug();
		if ( '' !== $slug ) {
			return self::class_description( $slug );
		}

		return is_string( $description ) ? $description : '';
	}

	/**
	 * Filters IndexPilot's canonical URL on the base deck feed and clean class deck pages.
	 *
	 * @param mixed $canonical Resolved canonical URL.
	 * @param mixed $context   IndexPilot context object.
	 * @return string
	 */
	public static function filter_indexpilot_canonical( $canonical, $context ): string {
		unset( $context );
		if ( null !== self::$feed_page ) {
			return self::$feed_page['canonical'];
		}
		$slug = self::current_class_slug();
		if ( '' !== $slug ) {
			return home_url( '/hearthstone-top-decks/' . $slug . '/' );
		}

		return is_string( $canonical ) ? $canonical : '';
	}

	/**
	 * Fallback document title filter when IndexPilot is inactive.
	 *
	 * @param mixed $title Current document title.
	 * @return string
	 */
	public static function filter_document_title( $title ): string {
		$page = null !== self::$feed_page && self::$feed_page['clean'] ? self::$feed_page['page'] : 1;
		$slug = self::current_class_slug();
		if ( '' !== $slug ) {
			return self::class_title( $slug, $page );
		}
		if ( null !== self::$feed_page && '' === self::$feed_page['class'] ) {
			return self::feed_title( $page );
		}

		return is_string( $title ) ? $title : '';
	}

	/**
	 * Fallback WordPress canonical URL filter on the base deck feed and clean class deck pages.
	 *
	 * @param mixed $canonical Current canonical URL.
	 * @return mixed
	 */
	public static function filter_wp_canonical( $canonical ) {
		if ( null !== self::$feed_page ) {
			return self::$feed_page['canonical'];
		}
		$slug = self::current_class_slug();
		if ( '' !== $slug ) {
			return home_url( '/hearthstone-top-decks/' . $slug . '/' );
		}

		return $canonical;
	}

	/**
	 * Rewrites single-class deck feed links to /hearthstone-top-decks/{class_slug}/.
	 *
	 * @param mixed                $built      Default built URL.
	 * @param mixed                $base_url   Base feed URL.
	 * @param array<string, mixed> $query_args Query arguments passed to get_decks_feed_url().
	 * @return string
	 */
	public static function filter_decks_feed_url( $built, $base_url, array $query_args ): string {
		$slug = isset( $query_args['hs_class'] ) && is_string( $query_args['hs_class'] ) ? strtolower( trim( $query_args['hs_class'] ) ) : '';
		if ( '' === $slug || ! isset( self::CLASSES[ $slug ] ) || ! is_string( $base_url ) ) {
			return is_string( $built ) ? $built : '';
		}

		unset( $query_args['hs_class'] );
		$clean = trailingslashit( $base_url ) . $slug . '/';
		return empty( $query_args ) ? $clean : add_query_arg( $query_args, $clean );
	}

	/**
	 * Supplies the active clean route class slug to the deck feed filter reader.
	 *
	 * @param mixed $current Current default class slug.
	 * @return string
	 */
	public static function filter_decks_route_class( $current ): string {
		$slug = self::current_class_slug();
		if ( '' !== $slug ) {
			return $slug;
		}

		return is_string( $current ) ? $current : '';
	}

	/**
	 * Map of canonical deck class slugs to page H1 headings for AJAX filter sync.
	 *
	 * @return array<string, string>
	 */
	public static function class_headings(): array {
		$headings = array();
		foreach ( self::CLASSES as $slug => $row ) {
			$headings[ $slug ] = HS_Manacost_SEO_Feed::heading( $row[1] );
		}
		return $headings;
	}

	/**
	 * Renders a class-specific H1 header and guide shortcut on /hearthstone-top-decks/{class}/.
	 *
	 * @param array<string, mixed> $filters Active deck feed filters.
	 * @param array<string, mixed> $atts    Shortcode attributes.
	 */
	public static function render_class_header( array $filters, array $atts ): void {
		if ( ! HS_Manacost_SEO_Feed::begin( $atts ) ) {
			return;
		}

		$class_slug = isset( $filters['class'] ) && is_string( $filters['class'] ) ? $filters['class'] : '';
		$info       = '' !== $class_slug ? self::class_info( $class_slug ) : null;
		if ( null === $info ) {
			HS_Manacost_SEO_Feed::intro( $filters );
			return;
		}

		HS_Manacost_SEO_Feed::intro( $filters, $info['genitive'] );
		$headings_json = (string) wp_json_encode( self::class_headings(), JSON_UNESCAPED_UNICODE );
		echo '<header class="hs-decks-class-header" data-class-headings="' . esc_attr( $headings_json ) . '" style="margin:0 0 18px;display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:8px 16px;">';
		echo '<p class="hs-decks-class-shortcuts" style="margin:0;font-size:14px;display:flex;flex-wrap:wrap;gap:12px;">'
			. '<a href="' . esc_url( home_url( '/hearthstone-top-decks/' ) ) . '">Все классы</a>'
			. '<a href="' . esc_url( home_url( '/category/gajdy-hearthstone/' . $info['guide_rubric'] . '/' ) ) . '">Гайды: ' . esc_html( $info['name'] ) . '</a>';
		HS_Manacost_SEO_Feed::meta_link( (string) ( $filters['mode'] ?? '' ) );
		if ( 1 === ( $filters['page'] ?? 1 ) && ! empty( $filters['updated'] ) ) {
			echo '<span class="hs-decks-context">';
			HS_Manacost_SEO_Feed::latest( (int) $filters['updated'] );
			echo '</span>';
		}
		echo '</p></header>';
	}

	/**
	 * Closes the primary deck feed hook after the grid without printing a bottom class link strip.
	 *
	 * @param array<string, mixed> $filters Active deck feed filters.
	 * @param array<string, mixed> $atts    Shortcode attributes.
	 */
	public static function render_class_nav( array $filters, array $atts ): void {
		if ( ! empty( $atts['class'] ) ) {
			return;
		}

		HS_Manacost_SEO_Feed::finish( $filters );
	}

	/**
	 * Checks whether the query string represents a clean, unfiltered feed or class page.
	 *
	 * @param array<string, mixed> $query         Parsed query parameters.
	 * @param bool                 $on_class_path Whether the path already fixes a class slug.
	 * @return bool
	 */
	private static function is_clean_feed_query( array $query, bool $on_class_path ): bool {
		foreach ( $query as $key => $value ) {
			$name = strtolower( (string) $key );
			if ( 'hs_page' === $name || str_starts_with( $name, 'utm_' ) || in_array( $name, self::TRACKING_PARAMS, true ) ) {
				continue;
			}
			$str = is_scalar( $value ) ? trim( (string) $value ) : '1';
			if ( '' === $str ) {
				continue;
			}
			if ( 'hs_sort' === $name && 'date' === strtolower( $str ) ) {
				continue;
			}
			if ( 'hs_tags_mode' === $name && 'any' === strtolower( $str ) ) {
				continue;
			}
			if ( 'hs_class' === $name && $on_class_path ) {
				return false;
			}
			if ( 'hs_class' === $name || in_array( $name, self::FEED_FILTER_PARAMS, true ) || 'hs_sort' === $name || 'hs_tags_mode' === $name ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Computes total pages for the base deck feed or a single clean class page.
	 *
	 * @param string $class_slug Class slug or empty for the full feed.
	 * @return int
	 */
	private static function count_feed_pages( string $class_slug ): int {
		if ( ! class_exists( 'WP_Query' ) ) {
			return 0;
		}
		$per_page = (int) get_option( 'hs_decks_per_page', 16 );
		if ( $per_page < 1 ) {
			$per_page = 16;
		}

		// Prefer the actual public feed. A plain post count cannot see game thresholds or duplicates.
		$pages = apply_filters( 'hs_decks_public_feed_pages', null, $class_slug, $per_page );
		if ( is_int( $pages ) && $pages > 0 ) {
			return $pages;
		}

		// A password or visibility change can add or remove the last page before the TTL ends.
		$version   = (int) get_option( 'hs_decks_cache_version', 1 );
		$cache_key = sprintf( 'hs_decks_max_pages_v2_%s_%d_%d', '' !== $class_slug ? $class_slug : 'all', $per_page, $version );
		if ( function_exists( 'get_transient' ) ) {
			$cached = get_transient( $cache_key );
			if ( is_int( $cached ) && $cached >= 1 ) {
				return $cached;
			}
		}

		$args = array(
			'post_type'      => 'hs_deck',
			'post_status'    => 'publish',
			'has_password'   => false,
			'fields'         => 'ids',
			'posts_per_page' => 1,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- single-row count query matching public feed visibility, cached 2 minutes.
				'relation' => 'AND',
				array(
					'relation' => 'OR',
					array(
						'key'     => '_hide_from_feed',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_hide_from_feed',
						'value'   => '1',
						'compare' => '!=',
					),
				),
				array(
					'relation' => 'OR',
					array(
						'key'     => '_hs_deck_archived',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_hs_deck_archived',
						'value'   => '1',
						'compare' => '!=',
					),
				),
			),
		);
		if ( '' !== $class_slug ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- single-row count query scoped to one deck class, cached 2 minutes.
				array(
					'taxonomy' => 'deck_class',
					'field'    => 'slug',
					'terms'    => $class_slug,
				),
			);
		}
		$query = new WP_Query( $args );
		$pages = max( 1, (int) ceil( (int) $query->found_posts / $per_page ) );
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $cache_key, $pages, 2 * MINUTE_IN_SECONDS );
		}
		return $pages;
	}

	/**
	 * Checks whether the query contains only hs_class (and optional tracking params).
	 *
	 * @param array<string, mixed> $query Parsed query parameters.
	 * @return bool
	 */
	private static function is_bare_class_query( array $query ): bool {
		foreach ( $query as $key => $value ) {
			$name = strtolower( (string) $key );
			if ( 'hs_class' === $name ) {
				continue;
			}
			if ( str_starts_with( $name, 'utm_' ) || in_array( $name, self::TRACKING_PARAMS, true ) ) {
				continue;
			}
			if ( '' !== trim( is_scalar( $value ) ? (string) $value : '1' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Returns the normalized URL path for the current request.
	 *
	 * @return string
	 */
	private static function current_request_path(): string {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || '' === $_SERVER['REQUEST_URI'] ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed strictly via wp_parse_url( PHP_URL_PATH ).
		$uri  = (string) wp_unslash( $_SERVER['REQUEST_URI'] );
		$path = wp_parse_url( $uri, PHP_URL_PATH );

		return is_string( $path ) ? $path : '';
	}
}
