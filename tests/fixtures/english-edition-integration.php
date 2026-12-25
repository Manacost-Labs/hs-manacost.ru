<?php
/** Real WordPress check of the English edition links; disposable localhost only. */
declare(strict_types=1);

if ( 'local' !== wp_get_environment_type() || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	throw new RuntimeException( 'Local English edition fixture only.' );
}

( static function (): void {
	global $post, $wp_query, $wp_the_query, $wpdb;

	$english = 'https://manacost.net/articles/blood-dk-ghuun/';
	$text    = '<p>Гайд на Рыцаря смерти крови.</p>';
	$ids     = array();
	$body    = '';
	$asked   = array();
	$user    = get_current_user_id();
	$server  = $_SERVER;
	$before  = array( $post, $wp_query, $wp_the_query );
	$home    = static fn (): string => 'https://hs-manacost.ru';
	$remote  = static function ( $response, array $args, string $url ) use ( &$asked, &$body ) {
		$asked[] = $url;
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	};
	// Opens a page exactly as the main request does and returns its head and article.
	$open = static function ( array $query ): array {
		global $post, $wp_query, $wp_the_query;
		$wp_the_query = new WP_Query( $query );
		$wp_query     = $wp_the_query;
		ob_start();
		do_action( 'wp_head' );
		$head    = (string) ob_get_clean();
		$content = '';
		while ( have_posts() ) {
			the_post();
			$content .= apply_filters( 'the_content', get_the_content() );
		}
		return array( $head, $content );
	};
	// The same page with the head of IndexPilot, the SEO plugin of production, built as its Plugin class does.
	$open_with_seo = static function ( array $query ) use ( $open ): array {
		global $wp_filter;
		$hooks = array();
		foreach ( array( 'pre_get_document_title', 'wp_title', 'wp_robots', 'wp_head' ) as $name ) {
			$hooks[ $name ] = isset( $wp_filter[ $name ] ) ? clone $wp_filter[ $name ] : null;
		}
		$settings = \IndexPilot\Settings\Settings::from_option( array() );
		$resolver = new \IndexPilot\Resolver\MetaResolver(
			$settings,
			new \IndexPilot\Variables\Renderer( new \IndexPilot\Variables\VariableRegistry() ),
			new \IndexPilot\Resolver\WpDataSource(),
			'page %d',
			static fn ( string $hook, $value, $context ) => apply_filters( $hook, $value, $context )
		);
		( new \IndexPilot\Frontend\Head( $resolver, $settings ) )->register();
		try {
			return $open( $query );
		} finally {
			foreach ( $hooks as $name => $hook ) {
				if ( null === $hook ) {
					unset( $wp_filter[ $name ] );
				} else {
					$wp_filter[ $name ] = $hook;
				}
			}
		}
	};
	$create = static function ( array $fields ) use ( &$ids, $text ): int {
		$id    = (int) wp_insert_post( $fields + array( 'post_title' => 'English edition fixture', 'post_content' => $text, 'post_status' => 'publish' ) );
		$ids[] = $id;
		hs_integration_assert( $id > 0, 'English edition fixture post was not created' );
		return $id;
	};

	$classes = static function ( string $name ): void {
		$file = __DIR__ . '/indexpilot-src/' . str_replace( '\\', '/', substr( $name, strlen( 'IndexPilot\\' ) ) ) . '.php';
		if ( str_starts_with( $name, 'IndexPilot\\' ) && is_readable( $file ) ) {
			require_once $file;
		}
	};
	spl_autoload_register( $classes );
	add_filter( 'pre_option_home', $home );
	add_filter( 'pre_http_request', $remote, 10, 3 );
	wp_set_current_user( 0 );
	$_SERVER['SERVER_NAME'] = '127.0.0.1'; // wp_head expects a web request.

	try {
		hs_integration_assert( 'hs_english_edition_quarter' === wp_get_schedule( 'hs_english_edition_sync' ), 'the list of translations is not read on schedule' );

		$pair      = $create( array( 'post_name' => 'english-edition-pair', 'post_excerpt' => '' ) );
		$plain     = $create( array( 'post_name' => 'english-edition-none' ) );
		$parts     = $create( array( 'post_name' => 'english-edition-parts', 'post_content' => $text . '<!--nextpage-->' . $text ) );
		$password  = $create( array( 'post_name' => 'english-edition-password', 'post_password' => 'fixture' ) );
		$locked    = $create( array( 'post_name' => 'english-edition-locked', 'post_content' => $text . '[vip_locker]секрет[/vip_locker]' ) );
		$draft     = $create( array( 'post_name' => 'english-edition-draft', 'post_status' => 'draft' ) );
		$noindex   = $create( array( 'post_name' => 'english-edition-noindex' ) );
		$by_link   = $create( array( 'post_name' => 'english-edition-by-link' ) );
		update_post_meta( $noindex, '_indexpilot_noindex', '1' );
		HS_Link_Only_Posts::set( $by_link, true );
		$permalink = (string) get_permalink( $pair );
		hs_integration_assert( 'https://hs-manacost.ru/english-edition-pair/' === $permalink, 'the fixture must look like the canonical host: ' . $permalink );

		$articles = array();
		foreach ( array( $pair, $parts, $password, $locked, $draft, $noindex, $by_link ) as $id ) {
			$articles[ $id ] = array(
				'url'   => $english,
				'title' => 'Blood DK with Ghuun',
			);
		}
		// One bad entry must not take the good ones away.
		$articles[ $plain ] = array( 'url' => 'https://manacost.net.example/articles/blood-dk-ghuun/' );
		$list               = (string) wp_json_encode( array( 'version' => 1, 'articles' => (object) $articles ) );
		$body               = $list;
		do_action( 'hs_english_edition_sync' );
		$state = get_option( 'hs_english_edition' );
		hs_integration_assert( 1 === $state['skipped'] && '' === $state['error'] && 7 === count( $state['articles'] ), 'a bad entry was not skipped: ' . wp_json_encode( $state ) );
		hs_integration_assert( array( 'https://manacost.net/originals.json' ) === $asked, 'cron must send exactly one request' );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'hs_english_edition' ) );
		hs_integration_assert( in_array( $autoload, array( 'no', 'off' ), true ), 'the list must not be autoloaded: ' . $autoload );

		list( $head, $content ) = $open( array( 'p' => $pair ) );
		hs_integration_assert( 1 === preg_match( '/<link rel="canonical" href="([^"]+)"/', $head, $canonical ), 'the page lost its canonical' );
		preg_match_all( '/<link rel="alternate" hreflang="([^"]+)" href="([^"]+)">/', $head, $found );
		hs_integration_assert(
			array( 'ru', 'en', 'x-default' ) === $found[1] && array( $canonical[1], $english, $english ) === $found[2] && $canonical[1] === $permalink,
			'wrong hreflang tags: ' . wp_json_encode( $found )
		);
		$link = '<p class="hs-english-edition"><a href="' . $english . '" hreflang="en" lang="en">Read in English</a></p>';
		hs_integration_assert( str_ends_with( trim( $content ), $link ) && 1 === substr_count( $content, 'Read in English' ), 'the link must close the article: ' . $content );

		$silent = array(
			'article without a translation' => array( 'p' => $plain ),
			'second part'                   => array( 'p' => $parts, 'page' => 2 ),
			'password article'              => array( 'p' => $password ),
			'VIP article'                   => array( 'p' => $locked ),
			'preview'                       => array( 'p' => $pair, 'preview' => true ),
			'feed'                          => array( 'p' => $pair, 'feed' => 'rss2' ),
			'article by link only'          => array( 'p' => $by_link ),
			'list of posts'                 => array( 'post__in' => array( $pair ), 'ignore_sticky_posts' => true ),
		);
		foreach ( $silent as $case => $query ) {
			$page = implode( '', $open( $query ) );
			hs_integration_assert( ! str_contains( $page, 'hreflang' ) && ! str_contains( $page, 'Read in English' ), "$case must not mention the translation" );
		}

		// The page cache keeps one copy for everybody, so what a client accepts must not change the page.
		$usual                  = $open( array( 'p' => $pair ) )[0];
		$_SERVER['HTTP_ACCEPT'] = 'application/json, text/plain, */*';
		list( $head, $content ) = $open( array( 'p' => $pair ) );
		hs_integration_assert( $usual === $head && 3 === substr_count( $head, ' hreflang="' ) && str_ends_with( trim( $content ), $link ), 'the Accept header changed the page' );
		unset( $_SERVER['HTTP_ACCEPT'] );

		$_SERVER['HTTP_HOST'] = 'direct.hs-manacost.ru';
		list( $head )         = $open( array( 'p' => $pair ) );
		$_SERVER              = array( 'SERVER_NAME' => '127.0.0.1' ) + $server;
		hs_integration_assert( ! str_contains( $head, 'hreflang' ), 'the technical host must not print hreflang' );

		// What feeds, excerpts, the REST API and the translation export read.
		$open( array( 'p' => $pair ) );
		hs_integration_assert( ! str_contains( get_the_excerpt( $pair ), 'English' ), 'the excerpt took the link' );
		hs_integration_assert( get_post( $pair )->post_content === $text, 'the stored article changed' );
		$rest = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $pair ) );
		hs_integration_assert( 200 === $rest->get_status() && ! str_contains( (string) wp_json_encode( $rest->get_data() ), 'Read in English' ), 'the REST API returned the link' );

		// Nothing above reads the list again, and a withdrawn translation leaves the page.
		hs_integration_assert( 1 === count( $asked ), 'a page view asked manacost.net' );
		$body = '{"version":1,"articles":{}}';
		foreach ( array( 1, 2, 3 ) as $time ) {
			do_action( 'hs_english_edition_sync' );
			hs_integration_assert( str_contains( $open( array( 'p' => $pair ) )[1], $link ), "a suddenly empty list was trusted after reading $time" );
		}
		do_action( 'hs_english_edition_sync' );
		$page = implode( '', $open( array( 'p' => $pair ) ) );
		hs_integration_assert( ! str_contains( $page, 'hreflang' ) && ! str_contains( $page, 'Read in English' ), 'a withdrawn translation is still linked' );

		// With IndexPilot, as on production: robots decide on hreflang, link-only articles stay silent.
		$body = $list;
		do_action( 'hs_english_edition_sync' );
		$cases = array(
			'open article'         => array( $pair, 'index, follow', 3, 1 ),
			'article with noindex' => array( $noindex, 'noindex, follow', 0, 1 ),
			'article by link only' => array( $by_link, 'noindex, follow', 0, 0 ),
		);
		foreach ( $cases as $case => list( $id, $robots, $tags, $links ) ) {
			list( $head, $content ) = $open_with_seo( array( 'p' => $id ) );
			hs_integration_assert( str_contains( $head, '<link rel="canonical" href="' . get_permalink( $id ) . '">' ) && 1 === substr_count( $head, 'rel="canonical"' ), "IndexPilot, $case: no canonical of its own" );
			hs_integration_assert( 1 === preg_match( "/<meta name='robots' content='([^']+)'/", $head, $printed ) && str_starts_with( $printed[1], $robots ), "IndexPilot, $case: robots " . wp_json_encode( $printed ) );
			hs_integration_assert( $tags === substr_count( $head, ' hreflang="' ), "IndexPilot, $case: wrong number of hreflang tags" );
			hs_integration_assert( $links === substr_count( $content, 'Read in English' ), "IndexPilot, $case: wrong link for the reader" );
		}
	} finally {
		spl_autoload_unregister( $classes );
		remove_filter( 'pre_http_request', $remote, 10 );
		remove_filter( 'pre_option_home', $home );
		delete_option( 'hs_english_edition' );
		foreach ( $ids as $id ) {
			wp_delete_post( $id, true );
		}
		$_SERVER = $server;
		list( $post, $wp_query, $wp_the_query ) = $before;
		wp_set_current_user( $user );
	}
} )();
