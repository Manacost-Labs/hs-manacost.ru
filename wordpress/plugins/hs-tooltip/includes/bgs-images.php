<?php
/**
 * Battlegrounds tooltip image resolution and MIME verification.
 *
 * HearthstoneJSON's /v1/bgs/ endpoint does not serve HERO portraits, golden
 * (_G / TB_BaconUps_) copies or a handful of older anomalies. Playable BG
 * heroes come from Blizzard's public Russian catalog (CloudFront PNGs), hero
 * skins fall back to HearthstoneJSON square art (/v1/256x/*.webp), legacy
 * golden cards use /v1/render/, and _G cards reuse their base card image.
 *
 * @package HS_Smart_Tooltip
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HS_TOOLTIP_BLIZZARD_BG_HEROES_URL = 'https://hearthstone.blizzard.com/ru-ru/api/cards';
const HS_TOOLTIP_HSJSON_SQUARE_ART_BASE = 'https://art.hearthstonejson.com/v1/256x/';

/**
 * Accept only Blizzard CloudFront card/hero PNG URLs on the fixed CDN host.
 *
 * @param string $url Candidate image URL.
 * @return string Validated URL or empty string.
 */
function hs_smart_tooltip_cloudfront_image_url( string $url ): string {
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts )
		|| ( $parts['scheme'] ?? '' ) !== 'https'
		|| ( $parts['host'] ?? '' ) !== 'd15f34w2p8l1cc.cloudfront.net'
		|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] )
		|| isset( $parts['query'] ) || isset( $parts['fragment'] )
		|| strlen( $url ) > 256 || preg_match( '/[\x00-\x20\x7f]/', $url )
		|| ! preg_match( '#^/hearthstone/[a-f0-9]{64}\.(?:png|webp|jpe?g)$#D', $parts['path'] ?? '' )
	) {
		return '';
	}
	return $url;
}

/**
 * Identify an allowed image MIME type from raw file magic bytes.
 *
 * Blizzard's CloudFront distribution serves Battlegrounds hero PNGs as
 * application/octet-stream, so the proxy verifies actual image signatures
 * rather than trusting Content-Type alone.
 *
 * @param string $body Raw image bytes.
 * @return string One of HS_TOOLTIP_PROXY_ALLOWED_MIME, or empty string.
 */
function hs_smart_tooltip_detect_image_mime( string $body ): string {
	if ( strlen( $body ) < 12 ) {
		return '';
	}
	if ( str_starts_with( $body, "\x89PNG\r\n\x1a\n" ) ) {
		return 'image/png';
	}
	if ( str_starts_with( $body, "\xFF\xD8\xFF" ) ) {
		return 'image/jpeg';
	}
	if ( substr( $body, 0, 4 ) === 'RIFF' && substr( $body, 8, 4 ) === 'WEBP' ) {
		return 'image/webp';
	}
	if ( str_starts_with( $body, 'GIF87a' ) || str_starts_with( $body, 'GIF89a' ) ) {
		return 'image/gif';
	}
	return '';
}

/**
 * Fetch playable Battlegrounds hero portraits from Blizzard's public Russian API.
 *
 * Best-effort helper called only during manual/cron BG dictionary rebuilds:
 * returns an empty map on any upstream error so previous CloudFront URLs can be
 * preserved without failing the rebuild.
 *
 * @return array<int, string> Map of card dbfId => validated CloudFront PNG URL.
 */
function hs_smart_tooltip_fetch_blizzard_bg_hero_images(): array {
	$heroes    = array();
	$max_pages = 10;

	for ( $page = 1; $page <= $max_pages; $page++ ) {
		$url      = add_query_arg(
			array(
				'locale'   => 'ru_RU',
				'gameMode' => 'battlegrounds',
				'type'     => 'hero',
				'pageSize' => 100,
				'page'     => $page,
			),
			HS_TOOLTIP_BLIZZARD_BG_HEROES_URL
		);
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => 2097152,
				'user-agent'          => 'HS-Smart-Tooltip/' . HS_SMART_TOOLTIP_VERSION,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! isset( $data['cards'] ) || ! is_array( $data['cards'] ) ) {
			return array();
		}
		foreach ( $data['cards'] as $card ) {
			if ( ! is_array( $card ) ) {
				continue;
			}
			$dbf = isset( $card['id'] ) && is_int( $card['id'] ) ? $card['id'] : 0;
			if ( $dbf < 1 ) {
				continue;
			}
			$bg_img = is_array( $card['battlegrounds'] ?? null ) && is_string( $card['battlegrounds']['image'] ?? null )
				? $card['battlegrounds']['image']
				: '';
			$fallback_img = is_string( $card['image'] ?? null ) ? $card['image'] : '';
			$candidate    = '' !== $bg_img ? $bg_img : $fallback_img;
			$validated    = hs_smart_tooltip_cloudfront_image_url( $candidate );
			if ( '' !== $validated ) {
				$heroes[ $dbf ] = $validated;
			}
		}
		$page_count = isset( $data['pageCount'] ) && is_int( $data['pageCount'] ) ? $data['pageCount'] : 1;
		if ( $page >= $page_count ) {
			break;
		}
	}

	return $heroes;
}

/**
 * Choose the working tooltip image URL for a HearthstoneJSON Battlegrounds card.
 *
 * @param string             $id              Card ID.
 * @param string             $type            Card type.
 * @param int                $dbf_id          Numeric dbfId (0 if absent).
 * @param array<int, string> $blizzard_heroes Playable BG hero portraits by dbfId.
 * @return string Image URL.
 */
function hs_smart_tooltip_bgs_card_image_url(
	string $id,
	string $type,
	int $dbf_id,
	array $blizzard_heroes
): string {
	if ( 'HERO' === $type ) {
		if ( $dbf_id > 0 && isset( $blizzard_heroes[ $dbf_id ] ) ) {
			return $blizzard_heroes[ $dbf_id ];
		}
		return HS_TOOLTIP_HSJSON_SQUARE_ART_BASE . rawurlencode( $id ) . '.webp';
	}
	if ( 0 === stripos( $id, 'TB_BaconUps_' ) ) {
		return HS_TOOLTIP_HSJSON_RENDER_BASE . $id . '.png';
	}
	return HS_TOOLTIP_BGS_ART_BASE . $id . '.png';
}

/**
 * Point golden (_G) non-hero copies to their base card's working BG render.
 *
 * HearthstoneJSON does not serve /v1/bgs/ renders for golden copies (_G), so
 * published shortcodes referencing a _G id would otherwise 404.
 *
 * @param array<string|int, array<string, mixed>> $by_id Built BG dictionary.
 * @return array<string|int, array<string, mixed>>
 */
function hs_smart_tooltip_resolve_bgs_golden_images( array $by_id ): array {
	foreach ( $by_id as $id => $entry ) {
		$id_str = (string) $id;
		if ( ! is_array( $entry ) || 'HERO' === ( $entry['type'] ?? '' ) ) {
			continue;
		}
		$base = '';
		if ( str_ends_with( $id_str, '_G' ) ) {
			$base = substr( $id_str, 0, -2 );
		}
		if ( '' !== $base && isset( $by_id[ $base ]['img'] ) && is_string( $by_id[ $base ]['img'] ) && '' !== $by_id[ $base ]['img'] ) {
			$by_id[ $id ]['img'] = $by_id[ $base ]['img'];
			continue;
		}
		$skin_pos = strpos( $id_str, '_SKIN_' );
		if ( false !== $skin_pos ) {
			$skin_base = substr( $id_str, 0, $skin_pos );
			if ( '' !== $skin_base && isset( $by_id[ $skin_base ]['img'] ) && is_string( $by_id[ $skin_base ]['img'] ) && '' !== $by_id[ $skin_base ]['img'] ) {
				$by_id[ $id ]['img'] = $by_id[ $skin_base ]['img'];
			}
		}
	}
	return $by_id;
}

/**
 * Whether a BG dictionary entry should be omitted from editor search catalogs.
 *
 * Golden duplicates and internal [DNT]/trigger spells remain in hs_bgs_dictionary.json
 * so historical shortcodes stay intact, but must not be suggested to authors when
 * their art is broken or redundant.
 *
 * @param string $id   Card ID.
 * @param string $name Localized card name.
 * @param string $type Card type.
 * @return bool True when the entry should be excluded from editor search.
 */
function hs_smart_tooltip_bgs_catalog_excluded( string $id, string $name, string $type ): bool {
	if ( str_contains( $name, '[DNT]' ) || 0 === stripos( $id, 'BGMinionAbilityTest' ) || str_contains( $id, '_No_Impact' ) ) {
		return true;
	}
	if ( 'HERO' !== $type && ( str_ends_with( $id, '_G' ) || 1 === preg_match( '/_G[ts][0-9]*$/i', $id ) || 0 === stripos( $id, 'TB_BaconUps_' ) || str_contains( $id, '_SKIN_' ) ) ) {
		return true;
	}
	if ( 'SPELL' === $type ) {
		if ( in_array(
			$id,
			array(
				'BG20_GEMt',
				'BG20_HERO_202pt',
				'BG22_BuddySpell',
				'BG22_BuddySpell_2',
				'BG23_018t',
				'BG24_Quest_Bob',
				'BG29_870t',
				'BG33_Anomaly_008_Discover',
				'BG33_Anomaly_008_Quest',
				'BG36_MagicItem_412t',
				'BG36_MagicItem_412t3',
				'TB_BaconShop_CheckTriples',
			),
			true
		) ) {
			return true;
		}
		if ( str_ends_with( $id, '_Teammate_Trigger' )
			|| 1 === preg_match( '/^BG22_HERO_001p_t[1-4]_s$/i', $id )
			|| 1 === preg_match( '/^BGDUO31_\d+(?:_G)?s$/i', $id )
			|| 1 === preg_match( '/^BGDUO33_150t2?$/i', $id )
		) {
			return true;
		}
	}
	return false;
}
