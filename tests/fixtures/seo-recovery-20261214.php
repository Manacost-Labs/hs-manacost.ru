<?php
/**
 * Isolated PHP fixture testing HS_Seo_Recovery_20261214 dry_run, apply, idempotency,
 * selective rollback, and front-page safety guard without touching a live database.
 */
define( 'ABSPATH', '/' );
define( 'ARRAY_A', 'ARRAY_A' );

function check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

class WP_Post {
	public int $ID;
	public string $post_status = 'publish';
	public function __construct( int $id ) {
		$this->ID = $id;
	}
}

class WP_CLI {
	public static array $lines = array();
	public static function line( string $msg ): void {
		self::$lines[] = $msg;
	}
	public static function error( string $msg ): void {
		throw new RuntimeException( 'WP_CLI::error: ' . $msg );
	}
}

$GLOBALS['options'] = array(
	'show_on_front'       => 'page',
	'page_on_front'       => 168224,
	'indexpilot_settings' => array(
		'general' => array( 'separator' => '|' ),
	),
);
$GLOBALS['posts']   = array(
	112850 => new WP_Post( 112850 ),
	298505 => new WP_Post( 298505 ),
);
$GLOBALS['meta']    = array(
	112850 => array( '_indexpilot_title' => '' ),
	298505 => array( '_indexpilot_title' => '' ),
);

class FakeWpdb {
	public string $prefix = 'wp_ksoo_';
	/** @var array<int, array{id: int, url: string, action_data: string, action_code: int, status: string}> */
	public array $rows = array();

	public function prepare( string $query, ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			static function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ] ?? '';
				return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
			},
			$query
		);
	}
	public function get_var( string $query ): ?string {
		return str_contains( $query, 'redirection_items' ) ? $this->prefix . 'redirection_items' : null;
	}
	public function get_row( string $query, string $output = ARRAY_A ): ?array {
		unset( $output );
		if ( 1 === preg_match( '/WHERE id = (\d+)/', $query, $m ) ) {
			return $this->rows[ (int) $m[1] ] ?? null;
		}
		return null;
	}
	public function update( string $table, array $data, array $where ): int {
		unset( $table );
		$id = (int) ( $where['id'] ?? 0 );
		if ( ! isset( $this->rows[ $id ] ) ) {
			return 0;
		}
		$this->rows[ $id ] = array_merge( $this->rows[ $id ], $data );
		return 1;
	}
}

$wpdb = new FakeWpdb();
function esc_sql( string $s ): string { return $s; }
function get_option( string $k, $default = false ) { return $GLOBALS['options'][ $k ] ?? $default; }
function update_option( string $k, $v ): bool { $GLOBALS['options'][ $k ] = $v; return true; }
function get_post( int $id ): ?WP_Post { return $GLOBALS['posts'][ $id ] ?? null; }
function get_post_meta( int $id, string $k, bool $single = false ) { unset( $single ); return $GLOBALS['meta'][ $id ][ $k ] ?? ''; }
function update_post_meta( int $id, string $k, $v ): bool { $GLOBALS['meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( int $id, string $k ): bool { unset( $GLOBALS['meta'][ $id ][ $k ] ); return true; }
function clean_post_cache( int $id ): void { unset( $id ); }
function wp_cache_delete( string $k, string $g = '' ): bool { unset( $k, $g ); return true; }
function home_url( string $p = '' ): string { return 'https://hs-manacost.ru' . $p; }
function wp_json_encode( $data, int $flags = 0 ): string { return (string) json_encode( $data, $flags ); }
function wp_mkdir_p( string $dir ): bool { return is_dir( $dir ) || mkdir( $dir, 0777, true ); }

require __DIR__ . '/../../ops/seo/seo-recovery-20261214.php';

foreach ( HS_Seo_Recovery_20261214::REDIRECTION_CHAIN_FIXES as $id => $spec ) {
	$wpdb->rows[ $id ] = array(
		'id'          => $id,
		'url'         => $spec['source'],
		'action_data' => $spec['old_target'],
		'action_code' => 301,
		'status'      => 'enabled',
	);
}

$backup = sys_get_temp_dir() . '/seo-recovery-20261214-test-' . getmypid() . '.json';
@unlink( $backup );

try {
	// 1. Dry-run mutates nothing and plans all expected changes.
	HS_Seo_Recovery_20261214::main( array( 'mode=dry_run' ) );
	$dry = json_decode( end( WP_CLI::$lines ), true );
	check( false === $dry['changes']['index_paged_archives']['to'], 'dry_run plans index_paged_archives=false' );
	check( 2 === count( $dry['changes']['hub_titles'] ), 'dry_run plans 2 hub titles' );
	check( 17 === count( $dry['changes']['redirections'] ), 'dry_run plans 17 redirection chain fixes' );
	check( ! array_key_exists( 'index_paged_archives', $GLOBALS['options']['indexpilot_settings']['general'] ), 'dry_run does not mutate options' );

	// 2. Apply writes backup and updates DB cleanly.
	HS_Seo_Recovery_20261214::main( array( 'mode=apply', 'backup=' . $backup ) );
	check( file_exists( $backup ), 'backup created' );
	check( false === $GLOBALS['options']['indexpilot_settings']['general']['index_paged_archives'], 'paged archives disabled' );
	check( HS_Seo_Recovery_20261214::HUB_TITLES[112850] === $GLOBALS['meta'][112850]['_indexpilot_title'], 'viprazdel title set' );
	check( HS_Seo_Recovery_20261214::HUB_TITLES[298505] === $GLOBALS['meta'][298505]['_indexpilot_title'], 'volnyj title set' );
	check( 'https://hs-manacost.ru/fan-koloda-hearthstone-4/' === $wpdb->rows[9]['action_data'], 'RD#9 collapsed to 1 hop' );
	check( 'disabled' === $wpdb->rows[143]['status'], 'RD#143 disabled (410 owned by IndexPilot)' );

	// 3. Re-running dry_run after apply is a complete no-op (idempotency).
	HS_Seo_Recovery_20261214::main( array( 'mode=dry_run' ) );
	$noop = json_decode( end( WP_CLI::$lines ), true );
	check( null === $noop['changes']['index_paged_archives'], 'idempotent option' );
	check( array() === $noop['changes']['hub_titles'], 'idempotent hub titles' );
	check( array() === $noop['changes']['redirections'], 'idempotent redirections' );

	// 4. Simulate later editorial edit on /volnyj/ title; selective rollback preserves it while rolling back everything else.
	$GLOBALS['meta'][298505]['_indexpilot_title'] = 'Ручной заголовок редакции';
	HS_Seo_Recovery_20261214::main( array( 'mode=rollback', 'backup=' . $backup ) );
	$rb = json_decode( end( WP_CLI::$lines ), true );
	check( in_array( 'hub_titles:298505', $rb['skipped'], true ), 'selective rollback skipped edited volnyj title' );
	check( 'Ручной заголовок редакции' === $GLOBALS['meta'][298505]['_indexpilot_title'], 'editorial title preserved' );
	check( ! isset( $GLOBALS['meta'][112850]['_indexpilot_title'] ), 'viprazdel title rolled back' );
	check( ! array_key_exists( 'index_paged_archives', $GLOBALS['options']['indexpilot_settings']['general'] ), 'option key restored to absent' );
	check( 'https://hs-manacost.ru/fan-koloda-hearthstone/' === $wpdb->rows[9]['action_data'], 'RD#9 rolled back' );

	// 5. Front-page safety guard refuses wrong site.
	$GLOBALS['options']['page_on_front'] = 999999;
	$refused                             = false;
	try {
		HS_Seo_Recovery_20261214::main( array( 'mode=dry_run' ) );
	} catch ( RuntimeException $e ) {
		$refused = str_contains( $e->getMessage(), 'Refusing to run' );
	}
	check( $refused, 'refuses to run on wrong front page' );

	echo "PASS\n";
} finally {
	@unlink( $backup );
}
