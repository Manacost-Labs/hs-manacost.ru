<?php
/**
 * Reader profiles at /account/id<number>/.
 *
 * A virtual page: no WordPress post backs it and no reader data is read here.
 * Its former address /user/<number>/ is redirected.
 * The shell is the same for everybody and names nobody; the profile arrives from the Reader API.
 * WP Rocket skips every /account address, so PHP prints it on each request.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

const HS_READER_USER_QUERY_VAR = 'hs_reader_user';

/** Register the route hooks; called only on Reader application hosts. */
function hs_reader_user_route_register(): void {
	add_filter( 'request', 'hs_reader_user_route_request' );
	add_action( 'parse_query', 'hs_reader_user_route_parse_query' );
	add_filter( 'posts_pre_query', 'hs_reader_user_route_posts', 10, 2 );
	// After Newspaper's tagdiv_pre_handle_404 (10), which 404s any URL url_to_postid() resolves.
	add_filter( 'pre_handle_404', 'hs_reader_user_route_pre_404', 20, 2 );
	add_action( 'template_redirect', 'hs_reader_user_route_prepare', 1 );
	// After tdc_template_include (99).
	add_filter( 'template_include', 'hs_reader_user_route_template', 100 );
	add_filter( 'wp_robots', 'hs_reader_user_route_robots', 100 );
	add_filter( 'document_title_parts', 'hs_reader_user_route_title', 100 );
	add_filter( 'body_class', 'hs_reader_user_route_body_class' );
	// SEO plugins resolve the virtual page as the home page: point title,
	// description and canonical (and IndexPilot's og:url) at the profile itself.
	add_filter( 'indexpilot_title', 'hs_reader_user_route_seo_title', 20 );
	add_filter( 'indexpilot_description', 'hs_reader_user_route_seo_description', 20 );
	add_filter( 'indexpilot_canonical', 'hs_reader_user_route_canonical', 20 );
	add_filter( 'aioseo_title', 'hs_reader_user_route_seo_title', 1000 );
	add_filter( 'aioseo_description', 'hs_reader_user_route_seo_description', 1000 );
	// Before the mirror filter (1000), which maps the mirror host back to the primary one.
	add_filter( 'aioseo_canonical_url', 'hs_reader_user_route_canonical', 20 );
	// SEO plugins describe a virtual page as the home page in their social tags.
	// Buffer the whole head of a profile page and swap those tags for the profile card.
	// The close is registered when the buffer opens, so at PHP_INT_MAX it runs after
	// plugins that wrap wp_head the same way (IndexPilot's HeadDedupe).
	add_action( 'wp_head', 'hs_reader_user_route_head_open', PHP_INT_MIN );
}

/** Request path without the query string. */
function hs_reader_user_route_path(): string {
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Matched only against a strict numeric pattern below.
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	$path = wp_parse_url( $uri, PHP_URL_PATH );
	return is_string( $path ) ? $path : '';
}

/**
 * Profile number in an /account/id<number>/ or former /user/<number>/ path, or 0.
 * Any letter case: the page itself writes "ID 12"; the redirect below keeps one address.
 *
 * @param string $path Request path.
 */
function hs_reader_user_route_number_from_path( string $path ): int {
	return 1 === preg_match( '#\A/(?:account/id|user/)([1-9][0-9]{0,9})/?\z#i', $path, $match ) ? (int) $match[1] : 0;
}

/**
 * Address of a profile page inside the site.
 *
 * @param int $number Public profile number.
 */
function hs_reader_user_route_url( int $number ): string {
	return '/account/id' . $number . '/';
}

/** Number of the profile the main query shows, or 0. */
function hs_reader_user_route_number(): int {
	global $wp_query;
	if ( ! $wp_query instanceof WP_Query || ! $wp_query->is_main_query() ) {
		return 0;
	}
	$number = $wp_query->get( HS_READER_USER_QUERY_VAR );
	return is_numeric( $number ) && (int) $number > 0 ? (int) $number : 0;
}

/**
 * Replace whatever the rewrite rules matched for a profile path.
 *
 * @param mixed $query_vars Parsed request.
 * @return mixed
 */
function hs_reader_user_route_request( $query_vars ) {
	$number = hs_reader_user_route_number_from_path( hs_reader_user_route_path() );
	if ( $number < 1 ) {
		if ( is_array( $query_vars ) ) {
			unset( $query_vars[ HS_READER_USER_QUERY_VAR ] );
		}
		return $query_vars;
	}
	return array( HS_READER_USER_QUERY_VAR => $number );
}

/**
 * The profile page is neither home, archive nor 404.
 *
 * @param WP_Query $query Query being parsed.
 */
function hs_reader_user_route_parse_query( WP_Query $query ): void {
	if ( ! $query->is_main_query() || ! $query->get( HS_READER_USER_QUERY_VAR ) ) {
		return;
	}
	$query->is_home     = false;
	$query->is_archive  = false;
	$query->is_404      = false;
	$query->is_singular = false;
	$query->is_page     = false;
}

/**
 * No database query for the profile page.
 *
 * @param mixed    $posts Short-circuit value.
 * @param WP_Query $query Query.
 * @return mixed
 */
function hs_reader_user_route_posts( $posts, WP_Query $query ) {
	return $query->is_main_query() && $query->get( HS_READER_USER_QUERY_VAR ) ? array() : $posts;
}

/**
 * The empty main query of the profile page is not a 404.
 *
 * @param mixed    $handled Short-circuit value.
 * @param WP_Query $query   Main query.
 * @return mixed
 */
function hs_reader_user_route_pre_404( $handled, WP_Query $query ) {
	return $query->is_main_query() && $query->get( HS_READER_USER_QUERY_VAR ) ? true : $handled;
}

/** Send /account/id12 and /user/12/ to /account/id12/ and answer 200 for the shell. */
function hs_reader_user_route_prepare(): void {
	$number = hs_reader_user_route_number();
	if ( $number < 1 ) {
		return;
	}
	$canonical = hs_reader_user_route_url( $number );
	if ( hs_reader_user_route_path() !== $canonical ) {
		// Browsers keep a bare 301 for good; an hour leaves room for a rollback.
		header( 'Cache-Control: max-age=3600' );
		wp_safe_redirect( $canonical, 301 );
		exit;
	}
	add_filter( 'redirect_canonical', '__return_false', PHP_INT_MAX );
	// Favourite cards open in the site's viewer.
	add_filter( 'hs_manacost_lightbox_should_enqueue', '__return_true' );
	status_header( 200 );
}

/**
 * Theme frame around the profile shell.
 *
 * @param string $template Template chosen by WordPress and the theme.
 */
function hs_reader_user_route_template( string $template ): string {
	return hs_reader_user_route_number() > 0 ? __DIR__ . '/reader-user-page.php' : $template;
}

/**
 * Reader profiles are user content: keep them out of search results.
 *
 * @param array<string, bool|string> $robots Robots directives.
 * @return array<string, bool|string>
 */
function hs_reader_user_route_robots( array $robots ): array {
	if ( hs_reader_user_route_number() < 1 ) {
		return $robots;
	}
	unset( $robots['index'], $robots['max-image-preview'] );
	$robots['noindex'] = true;
	$robots['follow']  = true;
	return $robots;
}

/**
 * Generic title; the reader's name is filled in by the page script.
 *
 * @param array<string, string> $parts Title parts.
 * @return array<string, string>
 */
function hs_reader_user_route_title( array $parts ): array {
	if ( hs_reader_user_route_number() > 0 ) {
		$parts['title'] = 'Профиль читателя';
	}
	return $parts;
}

/**
 * Full title for SEO plugins that replace the document title.
 *
 * @param mixed $title Resolved title.
 * @return mixed
 */
function hs_reader_user_route_seo_title( $title ) {
	$number = hs_reader_user_route_number();
	return $number > 0 ? 'Профиль читателя ID ' . $number . ' — ' . get_bloginfo( 'name' ) : $title;
}

/**
 * Description instead of the home page one.
 *
 * @param mixed $description Resolved description.
 * @return mixed
 */
function hs_reader_user_route_seo_description( $description ) {
	return hs_reader_user_route_number() > 0 ? 'Публичный профиль читателя Манакоста: аватар, любимый класс, ссылки и комментарии.' : $description;
}

/**
 * Self-referencing canonical instead of the home page.
 *
 * @param mixed $canonical Resolved canonical.
 * @return mixed
 */
function hs_reader_user_route_canonical( $canonical ) {
	$number = hs_reader_user_route_number();
	return $number > 0 ? home_url( hs_reader_user_route_url( $number ) ) : $canonical;
}

/**
 * Start buffering the document head of a profile page.
 *
 * The buffer rewrites its content when it is flushed, so the profile tags are
 * applied even if another plugin leaves a nested buffer open past wp_head.
 */
function hs_reader_user_route_head_open(): void {
	$number = hs_reader_user_route_number();
	if ( $number < 1 || ! empty( $GLOBALS['hs_reader_user_route_head_buffer'] ) ) {
		return;
	}
	if ( ob_start( static fn( string $html ): string => hs_reader_user_route_social_head( $html, $number ) ) ) {
		$GLOBALS['hs_reader_user_route_head_buffer'] = ob_get_level();
		add_action( 'wp_head', 'hs_reader_user_route_head_close', PHP_INT_MAX );
	}
}

/**
 * Flush the head buffer when it is the innermost one; otherwise PHP flushes it later.
 */
function hs_reader_user_route_head_close(): void {
	$level = (int) ( $GLOBALS['hs_reader_user_route_head_buffer'] ?? 0 );

	$GLOBALS['hs_reader_user_route_head_buffer'] = 0;
	if ( $level > 0 && ob_get_level() === $level ) {
		ob_end_flush();
	}
}

/**
 * Replace Open Graph and Twitter tags with the profile card.
 *
 * @param string $head   Head markup.
 * @param int    $number Public profile ID.
 */
function hs_reader_user_route_social_head( string $head, int $number ): string {
	if ( $number < 1 ) {
		return $head;
	}
	$head   = (string) preg_replace( '~<meta\b[^>]*?\s(?:property|name)\s*=\s*(["\'])(?:og:(?:type|title|description|image[a-z:_]*)|twitter:(?:card|title|description|image[a-z:_]*))\1[^>]*>\s*~i', '', $head );
	$title  = 'Профиль читателя ID ' . $number;
	$tags   = array(
		array( 'property', 'og:type', 'profile' ),
		array( 'property', 'og:title', $title ),
		array( 'property', 'og:description', hs_reader_user_route_seo_description( '' ) ),
		array( 'property', 'og:image', home_url( '/reader-api/v1/readers/' . $number . '/card.jpg' ) ),
		array( 'property', 'og:image:type', 'image/jpeg' ),
		array( 'property', 'og:image:width', '1200' ),
		array( 'property', 'og:image:height', '630' ),
		array( 'property', 'og:image:alt', 'Карточка профиля читателя Манакоста ID ' . $number ),
		array( 'name', 'twitter:card', 'summary_large_image' ),
		array( 'name', 'twitter:title', $title ),
		array( 'name', 'twitter:description', hs_reader_user_route_seo_description( '' ) ),
		array( 'name', 'twitter:image', home_url( '/reader-api/v1/readers/' . $number . '/card.jpg' ) ),
	);
	$markup = '';
	foreach ( $tags as list( $attribute, $key, $value ) ) {
		$markup .= '<meta ' . $attribute . '="' . esc_attr( $key ) . '" content="' . esc_attr( $value ) . '">' . "\n";
	}
	// A buffer flushed late may hold the rest of the page: keep the tags in the head.
	$end = stripos( $head, '</head>' );
	return false === $end ? $head . $markup : substr( $head, 0, $end ) . $markup . substr( $head, $end );
}

/**
 * Mark the profile page for theme-level styles.
 *
 * @param mixed $classes Body classes.
 * @return mixed
 */
function hs_reader_user_route_body_class( $classes ) {
	if ( is_array( $classes ) && hs_reader_user_route_number() > 0 ) {
		$classes[] = 'mc-reader-user-page';
	}
	return $classes;
}
