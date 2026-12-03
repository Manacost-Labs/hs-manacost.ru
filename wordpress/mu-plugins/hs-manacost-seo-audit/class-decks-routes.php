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
	 * Registers rewrite, redirect and metadata hooks.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_rewrite_rules' ), 5 );
		add_filter( 'query_vars', array( self::class, 'register_query_vars' ) );
		add_filter( 'request', array( self::class, 'resolve_class_request' ) );
		add_action( 'template_redirect', array( self::class, 'redirect_legacy_class_urls' ), 0 );

		add_filter( 'indexpilot_title', array( self::class, 'filter_indexpilot_title' ), 20, 2 );
		add_filter( 'indexpilot_description', array( self::class, 'filter_indexpilot_description' ), 20, 2 );
		add_filter( 'indexpilot_canonical', array( self::class, 'filter_indexpilot_canonical' ), 20, 2 );
		add_filter( 'pre_get_document_title', array( self::class, 'filter_document_title' ), 25 );
		add_filter( 'get_canonical_url', array( self::class, 'filter_wp_canonical' ), 20 );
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

		if ( 'top-kolody' === $trimmed ) {
			return '/hearthstone-top-decks/';
		}

		foreach ( self::CLASSES as $slug => $row ) {
			if ( $row[3] === $trimmed ) {
				return '/hearthstone-top-decks/' . $slug . '/';
			}
		}

		$parts = '' === $trimmed ? array() : explode( '/', $trimmed );

		if ( isset( $parts[0] ) && 'rejting-top-kolod' === $parts[0] && count( $parts ) <= 2 ) {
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

		if ( 2 === count( $parts ) && 'deck_class' === $parts[0] && isset( self::CLASSES[ $parts[1] ] ) ) {
			return '/hearthstone-top-decks/' . $parts[1] . '/';
		}

		if ( 'hearthstone-top-decks' === $trimmed && isset( $query['hs_class'] ) && is_string( $query['hs_class'] ) ) {
			$slug = strtolower( trim( $query['hs_class'] ) );
			if ( isset( self::CLASSES[ $slug ] ) && self::is_bare_class_query( $query ) ) {
				return '/hearthstone-top-decks/' . $slug . '/';
			}
		}

		return '';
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
	 * Builds the SEO title for a clean class deck page.
	 *
	 * @param string $slug Deck class slug.
	 * @return string
	 */
	public static function class_title( string $slug ): string {
		if ( ! isset( self::CLASSES[ $slug ] ) ) {
			return '';
		}

		return 'Топ колоды ' . self::CLASSES[ $slug ][1] . ' — Hearthstone | Манакост';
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

		return 'Лучшие колоды ' . self::CLASSES[ $slug ][1] . ' в Hearthstone: актуальные сборки из легенды, турниров и от стримеров с кодами для копирования, винрейтом и стоимостью в пыли.';
	}

	/**
	 * Filters IndexPilot's resolved title for clean class deck pages and short singular posts.
	 *
	 * @param mixed $title   Resolved title.
	 * @param mixed $context IndexPilot context object.
	 * @return string
	 */
	public static function filter_indexpilot_title( $title, $context ): string {
		$value = is_string( $title ) ? $title : '';
		$slug  = self::current_class_slug();
		if ( '' !== $slug ) {
			return self::class_title( $slug );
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
	 * Filters IndexPilot's canonical URL on clean class deck pages.
	 *
	 * @param mixed $canonical Resolved canonical URL.
	 * @param mixed $context   IndexPilot context object.
	 * @return string
	 */
	public static function filter_indexpilot_canonical( $canonical, $context ): string {
		unset( $context );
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
		$slug = self::current_class_slug();
		if ( '' !== $slug ) {
			return self::class_title( $slug );
		}

		return is_string( $title ) ? $title : '';
	}

	/**
	 * Fallback WordPress canonical URL filter on clean class deck pages.
	 *
	 * @param mixed $canonical Current canonical URL.
	 * @return mixed
	 */
	public static function filter_wp_canonical( $canonical ) {
		$slug = self::current_class_slug();
		if ( '' !== $slug ) {
			return home_url( '/hearthstone-top-decks/' . $slug . '/' );
		}

		return $canonical;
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
			if ( str_starts_with( $name, 'utm_' ) || in_array( $name, array( 'yclid', 'gclid', 'fbclid', 'ref' ), true ) ) {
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
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed strictly via wp_parse_url( PHP_URL_PATH ).
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$path = wp_parse_url( $uri, PHP_URL_PATH );

		return is_string( $path ) ? $path : '';
	}
}
