<?php
/**
 * Read-only editorial boundary for Reader discussions and saved articles.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Enable reader features on staging, or on production behind its separate explicit gate. */
function hs_reader_comments_enabled(): bool {
	if ( ! defined( 'HS_MANACOST_READER_COMMENTS_ENABLED' ) || true !== HS_MANACOST_READER_COMMENTS_ENABLED ) {
		return false;
	}
	$staging    = 'staging' === wp_get_environment_type() && 'https://test.hs-manacost.ru' === home_url();
	$production = defined( 'HS_MANACOST_READER_ALLOW_PRODUCTION_COMMUNITY' )
		&& true === HS_MANACOST_READER_ALLOW_PRODUCTION_COMMUNITY
		&& 'production' === wp_get_environment_type() && 'https://hs-manacost.ru' === home_url();
	return $staging || $production;
}

/**
 * Block VIP markup and check every bracket pair, including inside embeds.
 *
 * @param string $content Stored article content.
 * @param int    $post_id Published post whose FAQ can be checked.
 */
function hs_reader_comment_content_is_safe( string $content, int $post_id = 0 ): bool {
	$locked = 0 !== preg_match( '~wp:svl/|svl-locker~i', $content );
	if ( $locked || false === strpbrk( $content, '[]' ) ) {
		return ! $locked;
	}
	$presentation = array_flip(
		array(
			'su_note',
			'su_spoiler',
			'su_panel',
			'su_quote',
			'su_pullquote',
			'su_box',
			'su_tabs',
			'su_tab',
			'su_accordion',
			'su_divider',
			'su_row',
			'su_column',
			'su_table',
			'su_list',
			'su_heading',
			'su_highlight',
			'su_button',
			'su_icon',
			'su_icon_panel',
			'su_icon_text',
			'su_progress_bar',
			'su_frame',
			'su_youtube',
			'su_youtube_advanced',
			'su_custom_gallery',
			'su_slider',
			'su_carousel',
			'su_content_slider',
			'su_content_slide',
			'gallery',
			'caption',
			'embed',
			'video',
			'vc_row',
			'vc_column',
			'vc_column_text',
			'vc_empty_space',
			'hs_bg',
			'hs_bg_game',
			'hs_bg_strategy',
			'hs_card',
			'hs_deck',
			'hs_deck_group',
			'hs_deck_link',
			'spoiler',
		)
	);
	$remaining    = preg_replace_callback(
		hs_reader_bracket_pattern( $content, $post_id ),
		static fn( array $pair ): string => ! isset( $pair[1] ) || hs_reader_is_public_bracket( $pair[1], $presentation ) ? '' : $pair[0],
		$content
	);
	return is_string( $remaining ) && false === strpbrk( $remaining, '[]' );
}

/**
 * Whether an editor excluded this one article from the Reader discussion shell.
 *
 * @param int $post_id Editorial post identifier.
 */
function hs_reader_comment_article_is_disabled( int $post_id ): bool {
	return function_exists( 'get_post_meta' ) && '1' === get_post_meta( $post_id, '_hs_reader_comments_disabled', true );
}

/**
 * Recheck published public article metadata once per request; no visitor/WP-admin role grants access.
 *
 * A single page can ask for the same article through the discussion template,
 * favorite control and asset loader. This intentionally stays request-local:
 * it avoids duplicate WordPress lookups without retaining visibility metadata
 * between visitors or requests.
 *
 * @param int  $post_id Editorial identifier.
 * @param bool $allow_shortcodes Whether the caller is the independent discussion shell.
 * @return array<string, bool|int|string>
 */
function hs_reader_public_article( int $post_id, bool $allow_shortcodes = false ): array {
	static $articles      = array();
	static $favorite_safe = array();
	$denied               = array(
		'postId'  => $post_id,
		'allowed' => false,
	);
	if ( isset( $articles[ $post_id ] ) ) {
		return ! $allow_shortcodes && empty( $favorite_safe[ $post_id ] ) ? $denied : $articles[ $post_id ];
	}
	if ( ! hs_reader_comments_enabled() ) {
		$articles[ $post_id ] = $denied;
		return $articles[ $post_id ];
	}
	$post = get_post( $post_id );
	if ( ! $post || 'post' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
		$articles[ $post_id ] = $denied;
		return $articles[ $post_id ];
	}
	$favorite_safe[ $post_id ] = hs_reader_comment_content_is_safe( $post->post_content, $post_id );
	$url                       = filter_var( get_permalink( $post ), FILTER_VALIDATE_URL );
	if ( ! is_string( $url ) ) {
		$articles[ $post_id ] = $denied;
		return $articles[ $post_id ];
	}
	$path = wp_parse_url( $url, PHP_URL_PATH );
	if ( ! is_string( $path ) || home_url() . $path !== $url || ! hs_reader_public_article_path_is_valid( $path ) ) {
		$articles[ $post_id ] = $denied;
		return $articles[ $post_id ];
	}
	$articles[ $post_id ] = array(
		'postId'  => $post_id,
		'allowed' => true,
		'title'   => wp_strip_all_tags( $post->post_title ),
		'path'    => $path,
	);
	return ! $allow_shortcodes && ! $favorite_safe[ $post_id ] ? $denied : $articles[ $post_id ];
}

/**
 * Reader discussion is available on every safe published article by default.
 * An editor can exclude an individual article with the dedicated metabox.
 *
 * @param int $post_id Editorial post identifier.
 * @return array<string, bool|int|string>
 */
function hs_reader_comment_article( int $post_id ): array {
	static $articles = array();
	if ( isset( $articles[ $post_id ] ) ) {
		return $articles[ $post_id ];
	}

	$denied  = array(
		'postId'  => $post_id,
		'allowed' => false,
	);
	$article = hs_reader_public_article( $post_id, true );
	if ( ! $article['allowed'] || hs_reader_comment_article_is_disabled( $post_id ) ) {
		$articles[ $post_id ] = $denied;
		return $articles[ $post_id ];
	}

	$articles[ $post_id ] = $article;
	return $articles[ $post_id ];
}

/**
 * Favorites are useful on every safe, published public article; they do not enable comments.
 *
 * @param int $post_id Editorial post identifier.
 * @return array<string, bool|int|string>
 */
function hs_reader_favorite_article( int $post_id ): array {
	return hs_reader_public_article( $post_id );
}

/**
 * Authenticate only the BFF; no WP user/cookie or public reader token is accepted.
 *
 * @param WP_REST_Request $request Signed read-only batch.
 */
function hs_reader_editorial_permission( WP_REST_Request $request ): bool|WP_Error {
	$key       = defined( 'HS_MANACOST_READER_EDITORIAL_KEY' ) ? HS_MANACOST_READER_EDITORIAL_KEY : '';
	$timestamp = $request->get_header( 'x-reader-time' ) ?? '';
	$signature = $request->get_header( 'x-reader-signature' ) ?? '';
	if ( ! hs_reader_comments_enabled() || ! is_string( $key ) || strlen( $key ) < 43
		|| '' !== ( $request->get_header( 'origin' ) ?? '' ) || 'cross-site' === $request->get_header( 'sec-fetch-site' )
		|| ! preg_match( '/^[0-9]{10}$/D', $timestamp ) || abs( time() - (int) $timestamp ) > 60
		|| ! preg_match( '/^[a-f0-9]{64}$/D', $signature ) || strlen( $request->get_body() ) > 1024 ) {
		return new WP_Error( 'reader_forbidden', __( 'Нет доступа.', 'hs-manacost-reader' ), array( 'status' => 403 ) );
	}
	$payload = $request->get_method() . "\n" . $request->get_route() . "\n" . $timestamp . "\n" . $request->get_body();
	return hash_equals( hash_hmac( 'sha256', $payload, $key ), $signature )
		? true : new WP_Error( 'reader_forbidden', __( 'Нет доступа.', 'hs-manacost-reader' ), array( 'status' => 403 ) );
}

/**
 * Validate a short signed ID batch before returning public metadata.
 *
 * @param WP_REST_Request $request Editorial IDs only, never a browser-supplied URL.
 * @return list<int>|WP_Error
 */
function hs_reader_editorial_ids( WP_REST_Request $request ): array|WP_Error {
	$input = json_decode( $request->get_body(), true );
	if ( ! is_array( $input ) || array( 'ids' ) !== array_keys( $input ) || ! is_array( $input['ids'] )
		|| ! array_is_list( $input['ids'] ) || count( $input['ids'] ) < 1 || count( $input['ids'] ) > 20 ) {
		return new WP_Error( 'reader_invalid_request', __( 'Неверный запрос.', 'hs-manacost-reader' ), array( 'status' => 400 ) );
	}
	$seen = array();
	foreach ( $input['ids'] as $post_id ) {
		if ( ! is_int( $post_id ) || $post_id < 1 || $post_id > 9007199254740991 || isset( $seen[ $post_id ] ) ) {
			return new WP_Error( 'reader_invalid_request', __( 'Неверный запрос.', 'hs-manacost-reader' ), array( 'status' => 400 ) );
		}
		$seen[ $post_id ] = true;
	}
	return $input['ids'];
}

/**
 * Return only public metadata or an indistinguishable denial for each requested ID.
 *
 * @param WP_REST_Request $request Signed ID batch.
 * @param callable        $article Article eligibility resolver.
 */
function hs_reader_editorial_response( WP_REST_Request $request, callable $article ): WP_REST_Response|WP_Error {
	$ids = hs_reader_editorial_ids( $request );
	if ( is_wp_error( $ids ) ) {
		return $ids;
	}
	return hs_reader_editorial_answer( 'threads', array_map( $article, $ids ) );
}

/**
 * One private answer bound to this site.
 *
 * @param string            $field Name of the list.
 * @param array<int, mixed> $items Its items.
 */
function hs_reader_editorial_answer( string $field, array $items ): WP_REST_Response {
	return new WP_REST_Response(
		array(
			'site' => wp_parse_url( home_url(), PHP_URL_HOST ),
			$field => $items,
		),
		200,
		array(
			'Cache-Control' => 'private, no-store',
			'X-Robots-Tag'  => 'noindex, nofollow',
		)
	);
}

/**
 * Signed discussion metadata, or the profile numbers of site authors for the body {"authors":true}.
 *
 * Both use one route: the loopback listener of nginx lets only the reviewed paths through.
 *
 * @param WP_REST_Request $request Signed discussion batch.
 * @return WP_REST_Response|WP_Error
 */
function hs_reader_editorial_threads( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	if ( '{"authors":true}' === $request->get_body() && function_exists( 'hs_reader_site_author_numbers' ) ) {
		return hs_reader_editorial_answer( 'authors', hs_reader_site_author_numbers() );
	}
	return hs_reader_editorial_response( $request, 'hs_reader_comment_article' );
}

/**
 * Signed favorite metadata for every safe public post.
 *
 * @param WP_REST_Request $request Signed favorite metadata batch.
 * @return WP_REST_Response|WP_Error
 */
function hs_reader_editorial_favorites( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	return hs_reader_editorial_response( $request, 'hs_reader_favorite_article' );
}

/** Register an opt-in server-to-server read; no native comments route is changed. */
function hs_reader_editorial_routes(): void {
	if ( ! hs_reader_comments_enabled() ) {
		return;
	}
	register_rest_route(
		'manacost-reader/v1',
		'/threads',
		array(
			'methods'             => 'POST',
			'callback'            => 'hs_reader_editorial_threads',
			'permission_callback' => 'hs_reader_editorial_permission',
		)
	);
	register_rest_route(
		'manacost-reader/v1',
		'/favorites',
		array(
			'methods'             => 'POST',
			'callback'            => 'hs_reader_editorial_favorites',
			'permission_callback' => 'hs_reader_editorial_permission',
		)
	);
}

/**
 * Validate decoded UTF-8 without changing the permalink sent to Reader.
 *
 * @param string $path WordPress permalink path without an origin.
 */
function hs_reader_public_article_path_is_valid( string $path ): bool {
	if ( strlen( $path ) > 2000 || 1 !== preg_match( '/\A\/(?!\/)[a-z0-9._~!$&\'()*+,;=:@%\/-]+\z/i', $path )
		|| preg_match( '/%(?![0-9a-f]{2})|%2f/i', $path ) ) {
		return false;
	}
	$decoded = rawurldecode( $path );
	// A malformed UTF-8 sequence fails the Unicode check as well.
	return 0 === preg_match( '/[\\\\\s?#%\p{Cc}\x{feff}]/u', $decoded )
		&& ! preg_match( '/\/\.{1,2}(?:\/|$)/', $decoded )
		&& ! preg_match( '/^\/(?:wp-|reader-|account(?:\/|$))/i', $decoded );
}

/**
 * Match complete, reviewed forms before the fallback that captures each other
 * bracket's text. A single pass cannot join fragments into a new approved tag.
 *
 * @param string $content Stored article content.
 * @param int    $post_id Published post identifier.
 */
function hs_reader_bracket_pattern( string $content, int $post_id ): string {
	global $shortcode_tags;
	$forms = array();
	if ( str_contains( $content, '<li>[Hearthstone]' ) && ! shortcode_exists( 'Hearthstone' ) ) {
		$forms[] = '<li>\[Hearthstone\]';
	}
	if ( str_contains( $content, '[indexpilot_faq]' ) && hs_reader_public_faq( $post_id ) ) {
		$forms[] = '\[indexpilot_faq\]';
	}
	// KHSH_Tables splits escaped text on [row]. Never allow a standalone
	// separator, a different handler, nested brackets or an unfinished table.
	$table = $shortcode_tags['table'] ?? null;
	if ( str_contains( $content, '[table' ) && is_array( $table ) && 'KHSH_Tables' === get_debug_type( $table[0] ?? null )
		&& 'render_table' === ( $table[1] ?? null ) && ! shortcode_exists( 'row' ) ) {
		$forms[] = '\[table(?: color="(?:default|blue|green|red|purple|orange|yellow|brown)")?\][^\[\]]++(?:\[row\][^\[\]]++)*\[/table\]';
	}
	$forms[] = '\[([^\[\]]*+)\]';
	return '~' . implode( '|', $forms ) . '~';
}

/**
 * IndexPilot can run shortcodes inside both questions and answers. Read the
 * registered block's visible pairs without rendering the post or the FAQ.
 *
 * @param int $post_id Published post identifier.
 */
function hs_reader_public_faq( int $post_id ): bool {
	global $shortcode_tags;
	$handler = $shortcode_tags['indexpilot_faq'] ?? null;
	if ( $post_id < 1 || ! $handler instanceof Closure ) {
		return false;
	}
	$block = ( new ReflectionFunction( $handler ) )->getClosureThis();
	if ( 'IndexPilot\Frontend\FaqBlock' !== get_debug_type( $block ) || ! is_callable( array( $block, 'visible_items' ) ) ) {
		return false;
	}
	$items = $block->visible_items( $post_id );
	foreach ( $items as $item ) {
		if ( 0 !== preg_match( '~[\[\]]|wp:svl/|svl-locker~i', $item['question'] . "\n" . $item['answer'] ) ) {
			return false;
		}
	}
	return ! empty( $items );
}

/**
 * Allow only reviewed tags or literal editorial notes, references and card stats.
 * WordPress also accepts numeric and Cyrillic tag names, so check the registry
 * without invoking any handler. Unknown Latin shortcode names stay blocked.
 *
 * @param string             $text Text between one pair of brackets.
 * @param array<string, int> $presentation Reviewed presentation tags.
 */
function hs_reader_is_public_bracket( string $text, array $presentation ): bool {
	if ( preg_match( '~\A/?([a-z][a-z0-9_-]*)(?:\s.*)?/?\z~s', $text, $tag ) ) {
		return isset( $presentation[ $tag[1] ] );
	}
	if ( ! preg_match( '~\A(?!/)[\p{Cyrillic}0-9 +.,:;!?…%()/«»–—-]*\z~u', $text )
		&& ! preg_match( '~\A(?:Tier [1-7?]|[0-9] Cost(?:\. Tier [1-7])?|No Minion Type|Elemental)\z~', $text ) ) {
		return false;
	}
	$name = substr( $text, 0, strcspn( $text, ' /' ) );
	return ! shortcode_exists( $name );
}
