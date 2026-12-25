<?php
/** Scheduled index check: real module and Google client, fake WordPress, network and clock. */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$clock   = 1798150000;
$options = array();
$hooks   = array();
$events  = array();
$pages   = 50;
$closed  = array();
$hidden  = array();
$starred = array();
$classes = array();
$wpdb    = new class() {
	public string $prefix = 'wp_';
};

function check( bool $ok, string $case ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $case );
	}
}
function __( $text ) { return $text; }
function add_action( $hook, $callback ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function add_filter() {}
function do_action() {}
/** The site closes link-only articles through this filter. */
function apply_filters( $hook, $value, $context = null ) {
	return 'indexpilot_robots' === $hook && in_array( $context->object_id, $GLOBALS['hidden'], true ) ? array( 'noindex', 'follow' ) : $value;
}
function is_admin() { return false; }
function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][ $key ] = $value; return true; }
function get_post_types() { return array( 'post', 'hs_deck' ); }
function get_post_meta( $id, $key ) { return '_indexpilot_noindex' === $key && in_array( $id, $GLOBALS['closed'], true ) ? '1' : ''; }
function is_post_type_viewable() { return true; }
function get_post_type( $id ) { return 1000 < $id ? 'hs_deck' : 'post'; }
function get_post( $id ) { return null; }
function taxonomy_exists( $name ) { return 'deck_class' === $name && array() !== $GLOBALS['classes']; }
function get_terms() { return $GLOBALS['classes']; }
function get_term_link( $term ) { return "https://example.test/class-$term/"; }
/** Newest first, as in WordPress: single decks appear far more often than articles. */
function get_posts( $args ) {
	if ( isset( $args['meta_key'] ) ) {
		return $GLOBALS['starred'];
	}
	$decks = in_array( 'hs_deck', (array) $args['post_type'], true ) ? range( 1001, 1090 ) : array();
	return array_slice( array_merge( $decks, range( 1, $GLOBALS['pages'] ) ), 0, $args['numberposts'] );
}
function get_permalink( $id ) { return "https://example.test/post-$id/"; }
function wp_next_scheduled( $hook ) { return $GLOBALS['events'][ $hook ] ?? false; }
function wp_schedule_single_event( $time, $hook ) { $GLOBALS['events'][ $hook ] = $time; return true; }

spl_autoload_register(
	static function ( string $name ): void {
		$file = dirname( __DIR__, 2 ) . '/wordpress/plugins/indexpilot/src/' . str_replace( '\\', '/', substr( $name, strlen( 'IndexPilot\\' ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

/** Google answers slowly, in the requested language, and can stop at a chosen request. */
final class FakeGoogle implements IndexPilot\SearchData\Http {
	public int $inspected = 0;
	public int $seconds   = 7;
	public int $stop_at   = 0;
	public string $stop   = '';
	/** Pages Google never answers about. */
	public array $silent  = array();
	public int $silence   = 20;
	public array $asked   = array();
	/** Google answers 503 at once from this request on. */
	public int $down_from = PHP_INT_MAX;

	public function request( string $method, string $url, array $headers, string $body ): array {
		if ( str_contains( $url, 'oauth2' ) ) {
			return array( 'code' => 200, 'body' => '{"access_token":"local","expires_in":3600}' );
		}
		++$this->inspected;
		$this->asked[] = json_decode( $body, true )['inspectionUrl'] ?? '';
		if ( $this->inspected >= $this->down_from ) {
			return array( 'code' => 503, 'body' => '' );
		}
		$GLOBALS['clock'] += $this->seconds;
		if ( in_array( json_decode( $body, true )['inspectionUrl'] ?? '', $this->silent, true ) ) {
			$GLOBALS['clock'] += $this->silence - $this->seconds;
			return array( 'code' => 0, 'body' => '' );
		}
		if ( $this->inspected === $this->stop_at ) {
			if ( 'killed' === $this->stop ) {
				throw new Error( 'process killed' );
			}
			return array( 'code' => 429, 'body' => '{}' );
		}
		$english = str_starts_with( json_decode( $body, true )['languageCode'] ?? 'en-US', 'en' );
		return array(
			'code' => 200,
			'body' => json_encode(
				array(
					'inspectionResult' => array(
						'indexStatusResult' => array(
							'verdict'       => 'NEUTRAL',
							'coverageState' => $english ? 'Crawled - currently not indexed' : 'Страница просканирована, но пока не проиндексирована',
						),
					),
				)
			),
		);
	}
}

openssl_pkey_export( openssl_pkey_new( array( 'private_key_bits' => 2048 ) ), $private );
$options['indexpilot_search_data'] = array(
	'google_key' => json_encode( array( 'type' => 'service_account', 'client_email' => 'local@example.test', 'private_key' => $private ) ),
);
$options['indexpilot_settings'] = array( 'post_types' => array( 'hs_deck' => array( 'noindex' => true ) ) );

$plugin_factory = static function (): IndexPilot\Plugin {
	$plugin = ( new ReflectionClass( IndexPilot\Plugin::class ) )->newInstanceWithoutConstructor();
	$runner = ( new ReflectionClass( IndexPilot\Audit\Runner::class ) )->newInstanceWithoutConstructor();
	( new ReflectionProperty( IndexPilot\Plugin::class, 'audit' ) )->setValue( $plugin, $runner );
	return $plugin;
};
$plugin         = $plugin_factory();

$google = new FakeGoogle();
$module = new IndexPilot\SearchData\Module( $plugin, $google, static fn(): int => $GLOBALS['clock'] );
$module->register();

$hook = 'indexpilot_search_inspect';
/** One scheduled run: the event leaves the queue before its handler starts. */
$run = static function () use ( $hook ): int {
	unset( $GLOBALS['events'][ $hook ] );
	$started = $GLOBALS['clock'];
	call_user_func_array( $GLOBALS['hooks'][ $hook ], array() );
	return $GLOBALS['clock'] - $started;
};
$saved = static fn(): array => $GLOBALS['options']['indexpilot_search_inspection'] ?? array();

switch ( $argv[1] ) {
	case 'killed':
		$google->stop    = 'killed';
		$google->stop_at = 5;
		try {
			$run();
			check( false, 'the process must die here' );
		} catch ( Error $error ) {
			check( 'process killed' === $error->getMessage(), $error->getMessage() );
		}
		check( 4 === count( $saved() ), 'finished checks are stored, got ' . count( $saved() ) );
		$run();
		check( 4 < count( $saved() ), 'the next run continues' );
		check( $google->inspected === count( $saved() ) + 1, 'a stored page is not checked again' );
		break;

	case 'slow':
		$runs = 0;
		do {
			$spent = $run();
			check( 90 > $spent, "one run took $spent s, the host kills it at 180 s" );
			check( 20 > ++$runs, 'the daily check must end' );
			$next   = $events[ $hook ] ?? 0;
			$clock  = max( $clock, $next );
		} while ( $next );
		check( 40 === count( $saved() ), 'the daily norm is done, got ' . count( $saved() ) );
		check( 40 === $google->inspected, 'the daily norm is not exceeded' );
		$run();
		check( 40 === $google->inspected, 'a repeated event on the same day adds nothing' );
		$clock += DAY_IN_SECONDS;
		$run();
		check( 50 === count( $saved() ) || isset( $events[ $hook ] ), 'the next day goes on' );
		break;

	case 'error':
		$google->stop_at = 3;
		$run();
		check( 2 === count( $saved() ), 'checks before the error are stored' );
		check( ! isset( $events[ $hook ] ), 'no retry loop against the limit' );
		break;

	case 'silent':
		$google->silent = array( 'https://example.test/post-2/' );
		$days           = array();
		foreach ( array( 1, 2 ) as $day ) {
			$runs = 0;
			do {
				check( 90 > $run() && 20 > ++$runs, 'short runs, no endless retries' );
				$next  = $events[ $hook ] ?? 0;
				$clock = max( $clock, $next );
			} while ( $next );
			$days[ $day ] = $google->inspected;
			$clock       += DAY_IN_SECONDS;
		}
		check( 40 === $days[1], 'one silent page does not stop the others, got ' . $days[1] );
		check( 50 === count( $saved() ), 'the next day finishes the list, got ' . count( $saved() ) );
		check( ! isset( $saved()['https://example.test/post-2/']['reason'] ), 'no answer is not a reason' );
		break;

	case 'outage':
		$pages   = 5;
		$reasons = static fn(): int => count( array_filter( array_column( $saved(), 'reason' ) ) );
		$run();
		check( 5 === $reasons(), 'all pages have a reason' );

		// The next day one page is answered, then Google is down.
		$clock            += DAY_IN_SECONDS - 60;
		$google->down_from = $google->inspected + 2;
		$run();
		check( 5 === $reasons(), 'an outage keeps known reasons, got ' . $reasons() );
		check( 9 === $google->inspected && ! isset( $events[ $hook ] ), 'three failures in a row end the day, got ' . $google->inspected );

		$clock            += DAY_IN_SECONDS;
		$google->down_from = PHP_INT_MAX;
		$google->inspected = 0;
		$run();
		check( 5 === $google->inspected, 'all pages are checked again the next day, got ' . $google->inspected );
		check( array() === array_column( $saved(), 'tried' ), 'an answer clears the failed attempt' );
		break;

	case 'stuck':
		// More pages without an answer than one run forgives.
		$pages          = 10;
		$google->silent = array_map( static fn( int $id ): string => "https://example.test/post-$id/", range( 1, 3 ) );
		foreach ( range( 1, 6 ) as $day ) {
			do {
				$run();
				$next  = $events[ $hook ] ?? 0;
				$clock = max( $clock, $next );
			} while ( $next );
			$clock += DAY_IN_SECONDS;
		}
		$checked = array_column( $saved(), 'checked' );
		check( 7 === count( $checked ), 'the other pages are checked, got ' . count( $checked ) );
		check( min( $checked ) > $clock - 3 * DAY_IN_SECONDS, 'and checked again later' );
		break;

	case 'scattered':
		$pages           = 9;
		$google->silent  = array_map( static fn( int $id ): string => "https://example.test/post-$id/", array( 1, 3, 5 ) );
		$google->silence = 1;
		do {
			$run();
			$next  = $events[ $hook ] ?? 0;
			$clock = max( $clock, $next );
		} while ( $next );
		check( 9 === $google->inspected, 'separate failures do not end the day, got ' . $google->inspected );
		break;

	case 'closed':
		$pages    = 5;
		$closed   = array( 2 );
		$hidden   = array( 4 );
		$starred  = array( 60, 2 );
		$classes  = array( 'mage', 'druid' );
		$expected = array( '/post-60/', '/class-mage/', '/class-druid/', '/post-1/', '/post-3/', '/post-5/' );
		$run();
		$paths = array_map( static fn( string $url ): string => (string) parse_url( $url, PHP_URL_PATH ), array_keys( $saved() ) );
		check( $expected === $paths, 'open pages, the important ones first: ' . implode( ' ', $paths ) );

		// With every post type closed only the class pages stay.
		$options['indexpilot_settings']['post_types']['post'] = array( 'noindex' => true );
		$module = new IndexPilot\SearchData\Module( $plugin_factory(), $google );
		check( 2 === count( $module->inspection_candidates() ), 'only class pages are left' );
		break;

	case 'encoded':
		$classes = array( '%e2%80%94%d0%BA-50%-abc' );
		$pages   = 1;
		$run();
		check( 'https://example.test/class-%E2%80%94%D0%BA-50%-abc/' === $google->asked[0], 'Google gets its own form of the address: ' . $google->asked[0] );
		check( isset( $saved()['https://example.test/class-%e2%80%94%d0%BA-50%-abc/'] ), 'the result keeps the address of the site' );
		break;

	case 'reason':
		$pages = 1;
		$run();
		$reason = $saved()['https://example.test/post-1/']['reason'] ?? '';
		check( str_contains( $reason, 'поставьте на неё ссылки' ), "reason: $reason" );
		check( ! isset( $events[ $hook ] ), 'nothing left to plan' );
		break;
}

echo "PASS\n";
