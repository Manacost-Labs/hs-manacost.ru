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
	$create = static function ( array $fields ) use ( &$ids, $text ): int {
		$id    = (int) wp_insert_post( $fields + array( 'post_title' => 'English edition fixture', 'post_content' => $text, 'post_status' => 'publish' ) );
		$ids[] = $id;
		hs_integration_assert( $id > 0, 'English edition fixture post was not created' );
		return $id;
	};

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
		$permalink = (string) get_permalink( $pair );
		hs_integration_assert( 'https://hs-manacost.ru/english-edition-pair/' === $permalink, 'the fixture must look like the canonical host: ' . $permalink );

		$articles = array();
		foreach ( array( $pair, $parts, $password, $locked, $draft ) as $id ) {
			$articles[ $id ] = array(
				'url'   => $english,
				'title' => 'Blood DK with Ghuun',
			);
		}
		$body = (string) wp_json_encode( array( 'version' => 1, 'articles' => (object) $articles ) );
		do_action( 'hs_english_edition_sync' );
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
			'list of posts'                 => array( 'post__in' => array( $pair ), 'ignore_sticky_posts' => true ),
		);
		foreach ( $silent as $case => $query ) {
			$page = implode( '', $open( $query ) );
			hs_integration_assert( ! str_contains( $page, 'hreflang' ) && ! str_contains( $page, 'Read in English' ), "$case must not mention the translation" );
		}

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
	} finally {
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
