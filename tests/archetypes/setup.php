<?php
/**
 * Integration fixture: the real hourly job and the real Data API client against copies of the answers.
 *
 * Runs through `wp eval-file` inside the disposable integration WordPress. The Data API is answered by
 * pre_http_request, so the client's path rules, JSON checks and caching are the real ones. The decks
 * plugin supplies the Russian names and the deck_archetype term the statistics page links to.
 *
 * @package HSManacost
 */

require_once ABSPATH . 'wp-admin/includes/plugin.php';
// The deck feed and the site card tooltip, whose portraits, lightbox and dictionary the pages reuse. Suites that
// share this importer without the tooltip (meta) leave it out; the archetypes suite installs it.
$plugins = array( 'wp-manacost-decks_old/unified-hs-plugins.php' );
if ( is_file( WP_PLUGIN_DIR . '/hs-tooltip/hs-smart-tooltip.php' ) ) {
	$plugins[] = 'hs-tooltip/hs-smart-tooltip.php';
}
foreach ( $plugins as $plugin ) {
	$activation = activate_plugin( $plugin );
	if ( is_wp_error( $activation ) ) {
		throw new RuntimeException( $activation->get_error_message() );
	}
}
require_once WP_PLUGIN_DIR . '/wp-manacost-decks_old/unified-hs-plugins.php';
if ( ! post_type_exists( 'hs_deck' ) ) {
	$hs_archetypes_manager = new HS_Decks_Manager();
	$hs_archetypes_manager->register_post_type();
	$hs_archetypes_manager->register_taxonomies();
}

$dir   = '/var/www/html/.integration/archetypes/';
$files = array();
$read  = static function ( string $name ) use ( $dir, &$files ): array {
	$files[ $name ] ??= (array) json_decode( (string) file_get_contents( $dir . $name . '.json' ), true );
	return $files[ $name ];
};

// The site dictionary: archetypes have Russian names, as on production; three keep their English ones.
$names = array(
	"C'Thun Druid"           => 'Друид К\'Туна',
	'Chef Druid'             => 'Друид-шеф',
	'Zee Shaman'             => 'Шаман Зи',
	'Quest Priest'           => 'Жрец с заданием',
	'Rafaamlock'             => 'Чернокнижник Рафаама',
	'Thief Priest'           => 'Жрец-вор',
	"Zee C'Thun Shaman"      => 'Шаман Зи и К\'Туна',
	'Harold Blood DK'        => 'Рыцарь смерти Крови с Гарольдом',
	'Mill Rogue'             => 'Разбойник на сжигание колоды',
	'Blood DK'               => 'Рыцарь смерти Крови',
	"Void C'Thun DH"         => 'Охотник на демонов Бездны с К\'Туном',
	'Burn Mage'              => 'Маг на прямом уроне',
	'Shadow Priest'          => 'Жрец Тьмы',
	'XL HL Igneous Warrior'  => 'Воин-хайлендер XL',
	'Boarlock'               => 'Чернокнижник с кабанами',
	'XL Highlander Warlock'  => 'Чернокнижник-хайлендер XL',
	'Miracle Rogue'          => 'Разбойник на чудесах',
	'Pirate Warrior'         => 'Воин-пират',
	'Lynessa Libram Paladin' => 'Паладин на манускриптах с Линессой',
);
$map   = array();
foreach ( $names as $en => $ru ) {
	$map[ Unified_HS_Archetype_Translations::key( $en ) ] = $ru;
}
update_option( Unified_HS_Archetype_Translations::OPTION, array( 'map' => $map ), false );

// A deck archetype term with one published deck of the most played build, as the site would have it.
$catalog = $read( 'catalog-standard' );
$code    = (string) $catalog['data'][0]['decks'][0]['deck_code'];
$term    = term_exists( 'druid-ktuna', 'deck_archetype' ) ?: wp_insert_term( 'Друид К\'Туна', 'deck_archetype', array( 'slug' => 'druid-ktuna' ) );
update_term_meta( (int) $term['term_id'], '_hs_archetype_key', Unified_HS_Archetype_Detector::normalize_title( 'Друид К\'Туна' ) );
$deck = get_page_by_path( 'druid-ktuna-integration', OBJECT, 'hs_deck' );
if ( ! $deck ) {
	$deck_id = wp_insert_post(
		array(
			'post_type'   => 'hs_deck',
			'post_title'  => 'Друид К\'Туна',
			'post_name'   => 'druid-ktuna-integration',
			'post_status' => 'publish',
		)
	);
	update_post_meta( $deck_id, '_deck_code', $code );
	wp_set_object_terms( $deck_id, array( (int) $term['term_id'] ), 'deck_archetype' );
	$deck = get_post( $deck_id );
}
// The decks plugin defaults new decks to hidden. This fixture represents a public feed entry.
update_post_meta( $deck->ID, '_hide_from_feed', '0' );
// Class and format terms, as the feed's deck form sets them.
foreach ( array( array( 'druid', 'Друид', 'deck_class' ), array( 'standart', 'Стандарт', 'deck_mode' ) ) as list( $slug, $label, $taxonomy ) ) {
	if ( ! term_exists( $slug, $taxonomy ) ) {
		wp_insert_term( $label, $taxonomy, array( 'slug' => $slug ) );
	}
	wp_set_object_terms( (int) $deck->ID, $slug, $taxonomy );
}
wp_update_term_count_now( array( (int) $term['term_id'] ), 'deck_archetype' );

// Card costs of the deck feed (its card database on the site), for the mana curve of the build rows.
$mana = array();
foreach ( $read( 'cards' ) as $card ) {
	$mana[ (int) $card['dbf'] ] = (int) $card['mana_cost'];
}
set_transient( 'hs_decks_card_mana_v1', $mana, DAY_IN_SECONDS );

$requests = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( $read, &$requests ) {
		$parts = wp_parse_url( $url );
		if ( 'art.hearthstonejson.com' === ( $parts['host'] ?? '' ) && preg_match( '~^/v1/512x/[A-Za-z0-9_]+\.jpg$~', (string) ( $parts['path'] ?? '' ) ) ) {
			// Signature card art: a generated JPEG, so the conversion to webp/avif is the real one.
			$requests[] = $url;
			$image      = imagecreatetruecolor( 512, 512 );
			imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 40 + crc32( $url ) % 160, 90, 140 ) );
			ob_start();
			imagejpeg( $image, null, 85 );
			return array(
				'headers'  => array( 'content-type' => 'image/jpeg' ),
				'body'     => (string) ob_get_clean(),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		if ( 'api.kolodahearthstone.com' !== ( $parts['host'] ?? '' ) ) {
			return new WP_Error( 'http_request_blocked', 'No network in the integration fixture.' );
		}
		$requests[] = $url;
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$path = (string) $parts['path'];
		$body = null;
		if ( '/v1/hsguru/archetypes' === $path ) {
			$body = $read( 'catalog-' . $query['format'] );
			if ( (int) $query['offset'] > 0 ) {
				$body['data'] = array();
			}
		} elseif ( '/v1/hsguru/meta' === $path ) {
			$body                   = $read( 'meta-' . $query['format'] );
			$body['data']['rank']   = $query['rank'];
			$body['data']['period'] = $query['period'];
			if ( 'top_legend' === $query['rank'] ) {
				// A thin top bracket: only the five most played archetypes.
				usort( $body['data']['items'], static fn( $a, $b ) => $b['games'] <=> $a['games'] );
				$body['data']['items'] = array_slice( $body['data']['items'], 0, 5 );
			}
			if ( 'past_day' === $query['period'] && 'wild' === $query['format'] ) {
				$body['data']['items'] = array();
			}
		} elseif ( '/v1/hsguru/archetypes/history' === $path ) {
			$body = $read( 'history' );
		} elseif ( '/v1/hsguru/archetypes/analysis' === $path && 'standard' === $query['format'] ) {
			$body = $read( 'analysis' );
		} elseif ( str_starts_with( $path, '/api/v1/constructed-cards/by-dbf/' ) ) {
			$card = $read( 'cards' )[ substr( $path, strlen( '/api/v1/constructed-cards/by-dbf/' ) ) ] ?? null;
			if ( null !== $card && 254 === (int) $card['dbf'] ) {
				// As on production: the API lacks the Russian name, the site card dictionary has it.
				$card['name']['ru'] = '';
			}
			$body = null === $card ? null : array( 'data' => $card );
		} elseif ( '/datasets/hsguru_matchups_legend' === $path ) {
			$body = $read( 'matchups-standard' );
		} elseif ( '/datasets/hsguru_matchups_wild_legend' === $path ) {
			$body = $read( 'matchups-wild' );
		}
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => null === $body ? '{"error":"not_found"}' : wp_json_encode( $body ),
			'response' => array(
				'code'    => null === $body ? 404 : 200,
				'message' => null === $body ? 'Not Found' : 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

delete_option( HS_Archetypes_Page::DISABLE_OPTION );
// Signature art is downloaded again on every fixture run, through the generated JPEG above.
delete_option( HS_Archetypes_Assets::ART_OPTION );
// The first run imports lists, slices and bounded batches; follow-up runs go on while work is left and each
// run still makes progress. A run that leaves work without doing any ends the loop (and fails the browser check).
$runs = array();
do {
	$stats  = HS_Archetypes_Sync::run( array() === $runs );
	$runs[] = $stats;
	$left   = $stats['backlog'] || $stats['art_left'];
	$moved  = $stats['updated'] + $stats['details'] + $stats['cards'] + $stats['art'] > 0;
} while ( $left && $moved && count( $runs ) < 40 );
$snapshot = HS_Archetypes_Data::snapshot();
$standard = HS_Archetypes_Data::items( 'standard' );
$wild     = HS_Archetypes_Data::items( 'wild' );
$top      = HS_Archetypes_Data::sort( array_values( $standard ), 'popularity' )[0];

// Three pages, with one build on the last page, for rapid paging and history.
$key   = HS_Archetypes_Data::extra_option( 'standard', $top['slug'] );
$extra = get_option( $key );
$extra['decks'] = array_slice( array_pad( $extra['decks'], 13, $extra['decks'][0] ), 0, 13 );
update_option( $key, $extra, false );

echo wp_json_encode(
	array(
		'runs'     => $runs,
		'standard' => count( $standard ),
		'wild'     => count( $wild ),
		'top'      => array(
			'slug' => $top['slug'],
			'name' => $top['name'],
		),
		'wildTop'  => HS_Archetypes_Data::sort( array_values( $wild ), 'popularity' )[0]['slug'],
		'term'     => get_term_link( (int) $term['term_id'], 'deck_archetype' ),
		'deck'     => get_permalink( $deck ),
		'requests' => count( $requests ),
		'art'      => count( (array) ( get_option( HS_Archetypes_Assets::ART_OPTION )['files'] ?? array() ) ),
		'avif'     => wp_image_editor_supports( array( 'mime_type' => 'image/avif' ) ),
		'updated'  => $snapshot['updated'] ?? 0,
		'public'   => '0' !== (string) get_option( 'blog_public' ),
		'locale'   => get_locale(),
	),
	JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);
