<?php
/**
 * Image sets: the four built-in sections and the sections an administrator adds.
 *
 * @package SPQI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Storage for every section.
 *
 * Built-in sections keep their own non-autoloaded options (one ID list each).
 * Custom sections live together, in order, in the non-autoloaded `spqi_sections`
 * option: key, label, description and attachment IDs. A missing option means
 * there are no custom sections. Sections store attachment IDs only, so removing
 * an image or a whole section never touches the media library.
 */
class SPQI_Store {

	const OPT_SEPARATORS   = 'spqi_separators';
	const OPT_PLACEHOLDERS = 'spqi_placeholders';
	const OPT_MISC         = 'spqi_misc';
	const OPT_PREVIEW      = 'spqi_preview';
	const OPT_DESCRIPTIONS = 'spqi_descriptions';
	const OPT_SECTIONS     = 'spqi_sections';

	/** Capability that manages sections and their images (the settings screen and the lightbox button). */
	const CAPABILITY = 'manage_options';

	/** Post meta key that records the normalized remote URL an attachment was imported from. */
	const META_SOURCE_URL = '_spqi_source_url';

	/** Safety bounds for importing an external image into the media library. */
	const MAX_IMPORT_BYTES     = 5242880;
	const MAX_IMPORT_DIMENSION = 12000;
	const MAX_IMPORT_PIXELS    = 40000000;
	const IMPORT_TIMEOUT       = 15;
	const IMPORT_MAX_REDIRECTS = 3;

	/** Upper bounds that keep the option small and the editor tabs usable. */
	const MAX_CUSTOM_SECTIONS = 40;
	const MAX_LABEL_LENGTH    = 60;

	/**
	 * Built-in section keys, in their fixed order.
	 *
	 * @return string[]
	 */
	public static function types() {
		return array( 'separators', 'placeholders', 'misc', 'preview' );
	}

	/**
	 * Russian labels of the built-in sections.
	 *
	 * @return array<string, string>
	 */
	public static function builtin_labels() {
		return array(
			'separators'   => __( 'Разделители', 'spqi' ),
			'placeholders' => __( 'Заглушки', 'spqi' ),
			'misc'         => __( 'Разное', 'spqi' ),
			'preview'      => __( 'Превью', 'spqi' ),
		);
	}

	/**
	 * Option that holds a built-in section; unknown keys fall back to separators (legacy behaviour).
	 *
	 * @param string $type Built-in section key.
	 * @return string
	 */
	public static function option_name( $type ) {
		switch ( $type ) {
			case 'placeholders':
				return self::OPT_PLACEHOLDERS;
			case 'misc':
				return self::OPT_MISC;
			case 'preview':
				return self::OPT_PREVIEW;
			default:
				return self::OPT_SEPARATORS;
		}
	}

	/**
	 * Whether the key names a built-in section.
	 *
	 * @param string $key Section key.
	 * @return bool
	 */
	public static function is_builtin( $key ) {
		return in_array( $key, self::types(), true );
	}

	/**
	 * Custom sections in their saved order, normalized.
	 *
	 * @return array<int, array{key: string, label: string, description: string, ids: int[]}>
	 */
	public static function custom_sections() {
		$raw = get_option( self::OPT_SECTIONS, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out  = array();
		$seen = array();
		foreach ( $raw as $section ) {
			if ( ! is_array( $section ) || empty( $section['key'] ) || ! is_string( $section['key'] ) ) {
				continue;
			}
			$key = sanitize_key( $section['key'] );
			if ( '' === $key || self::is_builtin( $key ) || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$ids          = isset( $section['ids'] ) && is_array( $section['ids'] ) ? $section['ids'] : array();
			$out[]        = array(
				'key'         => $key,
				'label'       => isset( $section['label'] ) ? (string) $section['label'] : $key,
				'description' => isset( $section['description'] ) ? (string) $section['description'] : '',
				'ids'         => array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ),
			);
		}
		return $out;
	}

	/**
	 * Persist the custom section list (non-autoloaded).
	 *
	 * @param array<int, array{key: string, label: string, description: string, ids: int[]}> $sections Normalized sections.
	 * @return void
	 */
	private static function save_custom_sections( array $sections ) {
		update_option( self::OPT_SECTIONS, array_values( $sections ), false );
	}

	/**
	 * Position of a custom section in the saved list, or -1.
	 *
	 * @param array<int, array{key: string}> $sections Sections.
	 * @param string                         $key      Section key.
	 * @return int
	 */
	private static function custom_index( array $sections, $key ) {
		foreach ( $sections as $index => $section ) {
			if ( $section['key'] === $key ) {
				return (int) $index;
			}
		}
		return -1;
	}

	/**
	 * Whether a section with this key exists (built-in or custom).
	 *
	 * @param string $key Section key.
	 * @return bool
	 */
	public static function is_section( $key ) {
		if ( ! is_string( $key ) || '' === $key ) {
			return false;
		}
		return self::is_builtin( $key ) || -1 !== self::custom_index( self::custom_sections(), $key );
	}

	/**
	 * Every section in display order: built-ins first, then custom sections.
	 *
	 * @return array<int, array{key: string, label: string, builtin: bool, description: string, count: int}>
	 */
	public static function sections() {
		$out          = array();
		$descriptions = self::get_descriptions();
		foreach ( self::builtin_labels() as $key => $label ) {
			$out[] = array(
				'key'         => $key,
				'label'       => $label,
				'builtin'     => true,
				'description' => $descriptions[ $key ],
				'count'       => count( self::get_ids( $key ) ),
			);
		}
		foreach ( self::custom_sections() as $section ) {
			$out[] = array(
				'key'         => $section['key'],
				'label'       => $section['label'],
				'builtin'     => false,
				'description' => $section['description'],
				'count'       => count( $section['ids'] ),
			);
		}
		return $out;
	}

	/**
	 * One section's public record, or null.
	 *
	 * @param string $key Section key.
	 * @return array{key: string, label: string, builtin: bool, description: string, count: int}|null
	 */
	public static function section( $key ) {
		foreach ( self::sections() as $section ) {
			if ( $section['key'] === $key ) {
				return $section;
			}
		}
		return null;
	}

	/**
	 * Clean a section name: one line, no markup, bounded length.
	 *
	 * @param string $label Raw label.
	 * @return string Empty when nothing usable remains.
	 */
	public static function sanitize_label( $label ) {
		$label = trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( (string) $label ) ) );
		if ( function_exists( 'mb_substr' ) ) {
			return trim( mb_substr( $label, 0, self::MAX_LABEL_LENGTH ) );
		}
		return trim( substr( $label, 0, self::MAX_LABEL_LENGTH ) );
	}

	/**
	 * Add a custom section at the end.
	 *
	 * @param string $label Section name.
	 * @return string|WP_Error New stable key.
	 */
	public static function create_section( $label ) {
		$label = self::sanitize_label( $label );
		if ( '' === $label ) {
			return new WP_Error( 'spqi_empty_label', __( 'Введите название секции.', 'spqi' ), array( 'status' => 400 ) );
		}
		$sections = self::custom_sections();
		if ( count( $sections ) >= self::MAX_CUSTOM_SECTIONS ) {
			return new WP_Error( 'spqi_too_many_sections', __( 'Достигнут предел числа секций.', 'spqi' ), array( 'status' => 400 ) );
		}
		do {
			$key = 's' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 10 );
		} while ( -1 !== self::custom_index( $sections, $key ) );

		$sections[] = array(
			'key'         => $key,
			'label'       => $label,
			'description' => '',
			'ids'         => array(),
		);
		self::save_custom_sections( $sections );
		return $key;
	}

	/**
	 * Rename a custom section; built-in names are fixed.
	 *
	 * @param string $key   Section key.
	 * @param string $label New name.
	 * @return true|WP_Error
	 */
	public static function rename_section( $key, $label ) {
		$label    = self::sanitize_label( $label );
		$sections = self::custom_sections();
		$index    = self::custom_index( $sections, $key );
		if ( -1 === $index ) {
			return new WP_Error( 'spqi_unknown_section', __( 'Секция не найдена.', 'spqi' ), array( 'status' => 404 ) );
		}
		if ( '' === $label ) {
			return new WP_Error( 'spqi_empty_label', __( 'Введите название секции.', 'spqi' ), array( 'status' => 400 ) );
		}
		$sections[ $index ]['label'] = $label;
		self::save_custom_sections( $sections );
		return true;
	}

	/**
	 * Delete a custom section. Its images stay in the media library.
	 *
	 * @param string $key Section key.
	 * @return true|WP_Error
	 */
	public static function delete_section( $key ) {
		$sections = self::custom_sections();
		$index    = self::custom_index( $sections, $key );
		if ( -1 === $index ) {
			return new WP_Error( 'spqi_unknown_section', __( 'Секция не найдена.', 'spqi' ), array( 'status' => 404 ) );
		}
		array_splice( $sections, $index, 1 );
		self::save_custom_sections( $sections );
		return true;
	}

	/**
	 * Move a custom section one step up (-1) or down (+1) among custom sections.
	 *
	 * @param string $key       Section key.
	 * @param int    $direction -1 or 1.
	 * @return true|WP_Error
	 */
	public static function move_section( $key, $direction ) {
		$sections = self::custom_sections();
		$index    = self::custom_index( $sections, $key );
		if ( -1 === $index ) {
			return new WP_Error( 'spqi_unknown_section', __( 'Секция не найдена.', 'spqi' ), array( 'status' => 404 ) );
		}
		$target = $index + ( $direction < 0 ? -1 : 1 );
		if ( $target < 0 || $target >= count( $sections ) ) {
			return true;
		}
		$moving              = $sections[ $index ];
		$sections[ $index ]  = $sections[ $target ];
		$sections[ $target ] = $moving;
		self::save_custom_sections( $sections );
		return true;
	}

	/**
	 * Descriptions of the built-in sections.
	 *
	 * @return array<string, string>
	 */
	public static function get_descriptions() {
		$d = get_option( self::OPT_DESCRIPTIONS, array() );
		if ( ! is_array( $d ) ) {
			$d = array();
		}
		$out = array();
		foreach ( self::types() as $t ) {
			$out[ $t ] = isset( $d[ $t ] ) ? (string) $d[ $t ] : '';
		}
		return $out;
	}

	/**
	 * Description of any section.
	 *
	 * @param string $type Section key.
	 * @return string
	 */
	public static function get_description( $type ) {
		if ( self::is_builtin( $type ) ) {
			$all = self::get_descriptions();
			return isset( $all[ $type ] ) ? $all[ $type ] : '';
		}
		$sections = self::custom_sections();
		$index    = self::custom_index( $sections, $type );
		return -1 === $index ? '' : $sections[ $index ]['description'];
	}

	/**
	 * Save the description of any section.
	 *
	 * @param string $type Section key.
	 * @param string $text Description.
	 * @return void
	 */
	public static function set_description( $type, $text ) {
		$text = sanitize_textarea_field( (string) $text );
		if ( self::is_builtin( $type ) ) {
			$all          = self::get_descriptions();
			$all[ $type ] = $text;
			update_option( self::OPT_DESCRIPTIONS, $all, false );
			return;
		}
		$sections = self::custom_sections();
		$index    = self::custom_index( $sections, $type );
		if ( -1 === $index ) {
			return;
		}
		$sections[ $index ]['description'] = $text;
		self::save_custom_sections( $sections );
	}

	/**
	 * Attachment IDs of a section, in order; an unknown section is empty.
	 *
	 * @param string $type Section key.
	 * @return int[]
	 */
	public static function get_ids( $type ) {
		if ( self::is_builtin( $type ) ) {
			$ids = get_option( self::option_name( $type ), array() );
			if ( ! is_array( $ids ) ) {
				return array();
			}
			return array_values( array_filter( array_map( 'absint', $ids ) ) );
		}
		$sections = self::custom_sections();
		$index    = self::custom_index( $sections, (string) $type );
		return -1 === $index ? array() : $sections[ $index ]['ids'];
	}

	/**
	 * Whether the attachment exists and is an image.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public static function is_image_attachment( $id ) {
		$post = get_post( absint( $id ) );
		return $post && 'attachment' === $post->post_type && 0 === strpos( (string) get_post_mime_type( $post ), 'image/' );
	}

	/**
	 * Replace the ordered image list of a section; keeps only existing image attachments.
	 *
	 * @param string $type Section key.
	 * @param array  $ids  Attachment IDs.
	 * @return int[] Saved IDs.
	 */
	public static function set_ids( $type, array $ids ) {
		$clean = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		$clean = array_values( array_filter( $clean, array( __CLASS__, 'is_image_attachment' ) ) );
		if ( self::is_builtin( $type ) ) {
			update_option( self::option_name( $type ), $clean, false );
			return $clean;
		}
		$sections = self::custom_sections();
		$index    = self::custom_index( $sections, (string) $type );
		if ( -1 === $index ) {
			return array();
		}
		$sections[ $index ]['ids'] = $clean;
		self::save_custom_sections( $sections );
		return $clean;
	}

	/**
	 * Append one image to a section. Repeating the call changes nothing.
	 *
	 * @param string $type Section key.
	 * @param int    $id   Attachment ID.
	 * @return string|WP_Error 'added' or 'exists'.
	 */
	public static function add_id( $type, $id ) {
		$id = absint( $id );
		if ( ! self::is_section( $type ) ) {
			return new WP_Error( 'spqi_unknown_section', __( 'Секция не найдена.', 'spqi' ), array( 'status' => 404 ) );
		}
		if ( ! $id || ! self::is_image_attachment( $id ) ) {
			return new WP_Error( 'spqi_not_image', __( 'Это не изображение из медиатеки.', 'spqi' ), array( 'status' => 400 ) );
		}
		$ids = self::get_ids( $type );
		if ( in_array( $id, $ids, true ) ) {
			return 'exists';
		}
		$ids[] = $id;
		self::set_ids( $type, $ids );
		return 'added';
	}

	/**
	 * Find the media library image behind a public image URL.
	 *
	 * Accepts any host (site, mirror, staging or the S3 bucket all share the
	 * `/wp-content/uploads/<year>/<month>/<file>` layout), the legacy
	 * `uploads-webpc` copies, `.webp`/`.avif` sidecars named `<file>.<ext>.webp`,
	 * resized `-WxH` copies and `-scaled` originals.
	 *
	 * @param string $url Image URL.
	 * @return int Attachment ID or 0.
	 */
	public static function attachment_id_from_url( $url ) {
		$path = wp_parse_url( (string) $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			return 0;
		}
		$path = rawurldecode( $path );
		if ( ! preg_match( '#/wp-content/uploads(?:-webpc/uploads)?/(.+)$#', $path, $match ) ) {
			return 0;
		}
		$relative = $match[1];
		if ( false !== strpos( $relative, '..' ) ) {
			return 0;
		}
		// Sidecar copies keep the original name and add a second extension.
		$relative = (string) preg_replace( '/(\.(?:jpe?g|png|gif|webp))\.(?:webp|avif)$/i', '$1', $relative );
		if ( ! preg_match( '/\.(?:jpe?g|png|gif|webp|avif)$/i', $relative ) ) {
			return 0;
		}

		$candidates   = array( $relative );
		$unsized      = (string) preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $relative );
		$candidates[] = $unsized;
		$candidates[] = (string) preg_replace( '/(\.[a-z0-9]+)$/i', '-scaled$1', $unsized );

		$base = trailingslashit( (string) wp_get_upload_dir()['baseurl'] );
		foreach ( array_unique( $candidates ) as $candidate ) {
			$id = attachment_url_to_postid( $base . $candidate );
			if ( $id && self::is_image_attachment( $id ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * Normalize an external http(s) URL for deduplication and safe fetching.
	 *
	 * Strips fragments, lowercases scheme and host, omits default ports, and rejects
	 * non-http(s) schemes or embedded credentials.
	 *
	 * @param string $url Raw URL.
	 * @return string Normalized URL, or empty string when invalid.
	 */
	public static function normalize_source_url( $url ) {
		$raw = trim( (string) $url );
		if ( '' === $raw || strlen( $raw ) > 2048 || preg_match( '/[\x00-\x20\x7f\\\\]/', $raw ) ) {
			return '';
		}
		$hash = strpos( $raw, '#' );
		if ( false !== $hash ) {
			$raw = substr( $raw, 0, $hash );
		}
		$parts = wp_parse_url( $raw );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return '';
		}
		$host = strtolower( (string) $parts['host'] );
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) {
			$port = 0;
		}
		$authority = $port > 0 ? $host . ':' . $port : $host;
		$path      = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		$query     = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';
		return $scheme . '://' . $authority . $path . $query;
	}

	/**
	 * Whether a parsed URL host points to localhost, a private/reserved IP, or an obfuscated IP literal.
	 *
	 * @param string $host Lowercase host from wp_parse_url().
	 * @return bool
	 */
	private static function is_unsafe_host( $host ) {
		$bare = rtrim( trim( $host, '[]' ), '.' );
		if ( '' === $bare || false !== strpos( $bare, '@' ) ) {
			return true;
		}
		if ( 'localhost' === $bare || preg_match( '/\.(?:localhost|local|internal|localdomain)$/', $bare ) ) {
			return true;
		}
		if ( false !== filter_var( $bare, FILTER_VALIDATE_IP ) ) {
			return self::is_private_or_reserved_ip( $bare );
		}
		// Reject non-DNS characters (e.g. IPv6 zone IDs `%`, colons) and single-label/numeric-only hosts.
		if ( ! preg_match( '/^[a-z0-9.-]+$/', $bare ) || false === strpos( $bare, '.' ) ) {
			return true;
		}
		$labels = explode( '.', $bare );
		$all_nu = true;
		foreach ( $labels as $label ) {
			if ( '' === $label ) {
				return true;
			}
			if ( ! preg_match( '/^(?:0x[0-9a-f]+|\d+)$/i', $label ) ) {
				$all_nu = false;
			}
		}
		return $all_nu;
	}

	/**
	 * Whether a validated IPv4/IPv6 address belongs to a private, loopback, link-local, CGNAT, or reserved range.
	 *
	 * @param string $ip Valid IP literal.
	 * @return bool
	 */
	private static function is_private_or_reserved_ip( $ip ) {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return true;
		}
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return true;
		}
		if ( 16 === strlen( $packed ) ) {
			return self::is_private_or_reserved_ipv6( $packed );
		}
		// Block RFC 6598 CGNAT (100.64.0.0/10), which PHP's filter flags do not exclude.
		$long = ip2long( $ip );
		return false !== $long && 0x64400000 === ( $long & 0xffc00000 );
	}

	/**
	 * Extra IPv6 range checks beyond PHP's FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE.
	 *
	 * Blocks IPv6 multicast (ff00::/8), IPv4-compatible (::/96), IPv4-mapped (::ffff:0:0/96),
	 * and NAT64 well-known prefix (64:ff9b::/96) when the embedded IPv4 address is unsafe.
	 *
	 * @param string $packed 16-byte packed IPv6 address from inet_pton().
	 * @return bool
	 */
	private static function is_private_or_reserved_ipv6( $packed ) {
		if ( 0xff === ord( $packed[0] ) ) {
			return true;
		}
		$prefix = substr( $packed, 0, 12 );
		$zero12 = str_repeat( "\x00", 12 );
		$mapped = str_repeat( "\x00", 10 ) . "\xff\xff";
		$nat64  = "\x00\x64\xff\x9b" . str_repeat( "\x00", 8 );
		if ( $prefix === $zero12 || $prefix === $mapped || $prefix === $nat64 ) {
			$embedded = inet_ntop( substr( $packed, 12, 4 ) );
			return ! is_string( $embedded ) || self::is_private_or_reserved_ip( $embedded );
		}
		return false;
	}

	/**
	 * Resolve A and AAAA records for a URL host and verify every resolved IP is public.
	 *
	 * @param string $url Validated URL.
	 * @return true|WP_Error
	 */
	private static function validate_resolved_host( $url ) {
		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		$bare  = rtrim( trim( $host, '[]' ), '.' );
		if ( false !== filter_var( $bare, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		$ips = self::resolve_host_ips( $bare );
		if ( empty( $ips ) ) {
			return new WP_Error( 'spqi_unsafe_url', __( 'Не удалось безопасно проверить адрес сервера изображения.', 'spqi' ), array( 'status' => 400 ) );
		}
		foreach ( $ips as $ip ) {
			if ( self::is_private_or_reserved_ip( $ip ) ) {
				return new WP_Error( 'spqi_unsafe_url', __( 'Загрузка изображений с этого адреса запрещена.', 'spqi' ), array( 'status' => 400 ) );
			}
		}
		return true;
	}

	/**
	 * Collect IPv4 (A) and IPv6 (AAAA) addresses for a hostname.
	 *
	 * @param string $host Normalized DNS hostname.
	 * @return string[]
	 */
	private static function resolve_host_ips( $host ) {
		/**
		 * Optional override for DNS resolution (primarily for deterministic offline tests).
		 *
		 * @param string[]|null $ips  List of IP addresses, or null to perform live DNS lookup.
		 * @param string        $host Normalized hostname.
		 */
		$override = apply_filters( 'spqi_resolve_host_ips', null, $host );
		if ( is_array( $override ) ) {
			return array_values( array_filter( $override, 'is_string' ) );
		}
		$ips     = array();
		$records = function_exists( 'dns_get_record' ) ? @dns_get_record( $host, DNS_A | DNS_AAAA ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- DNS failures on hostile/broken hosts must fail closed without emitting PHP warnings.
		if ( is_array( $records ) ) {
			foreach ( $records as $record ) {
				if ( isset( $record['ip'] ) && is_string( $record['ip'] ) ) {
					$ips[] = $record['ip'];
				} elseif ( isset( $record['ipv6'] ) && is_string( $record['ipv6'] ) ) {
					$ips[] = $record['ipv6'];
				}
			}
		}
		if ( empty( $ips ) ) {
			$ipv4 = gethostbynamel( $host );
			if ( is_array( $ipv4 ) ) {
				$ips = $ipv4;
			}
		}
		return array_values( array_unique( $ips ) );
	}

	/**
	 * Validate an external image URL before fetching.
	 *
	 * @param string $url Raw URL.
	 * @return string|WP_Error Normalized safe URL or error.
	 */
	public static function validate_external_url( $url ) {
		$normalized = self::normalize_source_url( $url );
		if ( '' === $normalized ) {
			return new WP_Error( 'spqi_unsafe_url', __( 'Недопустимый адрес изображения.', 'spqi' ), array( 'status' => 400 ) );
		}
		$parts = wp_parse_url( $normalized );
		$host  = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		$port  = is_array( $parts ) && isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( ( 0 !== $port && 80 !== $port && 443 !== $port ) || self::is_unsafe_host( $host ) ) {
			return new WP_Error( 'spqi_unsafe_url', __( 'Загрузка изображений с этого адреса запрещена.', 'spqi' ), array( 'status' => 400 ) );
		}
		return $normalized;
	}

	/**
	 * Find an existing media library attachment previously imported from the same source URL.
	 *
	 * @param string $url External image URL.
	 * @return int Attachment ID or 0.
	 */
	public static function attachment_id_from_source_url( $url ) {
		$normalized = self::normalize_source_url( $url );
		if ( '' === $normalized ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'posts_per_page'         => 5,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Admin-only deduplication lookup for imported external images.
				'meta_key'               => self::META_SOURCE_URL,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Paired with META_SOURCE_URL above.
				'meta_value'             => $normalized,
			)
		);
		foreach ( $ids as $id ) {
			if ( self::is_image_attachment( (int) $id ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * Verify real image bytes (magic header and image structure) for PNG, JPEG, WebP, or GIF.
	 *
	 * Never trusts HTTP Content-Type or URL extensions; rejects SVG, HTML, and malformed payloads.
	 *
	 * @param string $bytes Raw image bytes.
	 * @return array{mime: string, ext: string}|null
	 */
	public static function detect_image_format( $bytes ) {
		if ( strlen( $bytes ) < 12 ) {
			return null;
		}
		$candidate = null;
		if ( 0 === strncmp( $bytes, "\x89PNG\r\n\x1a\n", 8 ) ) {
			$candidate = array(
				'mime' => 'image/png',
				'ext'  => 'png',
				'type' => IMAGETYPE_PNG,
			);
		} elseif ( 0 === strncmp( $bytes, "\xff\xd8\xff", 3 ) ) {
			$candidate = array(
				'mime' => 'image/jpeg',
				'ext'  => 'jpg',
				'type' => IMAGETYPE_JPEG,
			);
		} elseif ( 0 === strncmp( $bytes, 'RIFF', 4 ) && 0 === substr_compare( $bytes, 'WEBP', 8, 4 ) ) {
			$candidate = array(
				'mime' => 'image/webp',
				'ext'  => 'webp',
				'type' => IMAGETYPE_WEBP,
			);
		} elseif ( 0 === strncmp( $bytes, 'GIF87a', 6 ) || 0 === strncmp( $bytes, 'GIF89a', 6 ) ) {
			$candidate = array(
				'mime' => 'image/gif',
				'ext'  => 'gif',
				'type' => IMAGETYPE_GIF,
			);
		}
		if ( null === $candidate ) {
			return null;
		}
		$info = getimagesizefromstring( $bytes );
		if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) ) {
			return null;
		}
		if ( (int) $info[2] !== $candidate['type'] ) {
			return null;
		}
		if ( (int) $info[0] > self::MAX_IMPORT_DIMENSION || (int) $info[1] > self::MAX_IMPORT_DIMENSION ) {
			return null;
		}
		if ( ( (int) $info[0] * (int) $info[1] ) > self::MAX_IMPORT_PIXELS ) {
			return null;
		}
		return array(
			'mime' => $candidate['mime'],
			'ext'  => $candidate['ext'],
		);
	}

	/**
	 * Build a safe upload filename (with verified extension) and clean title from a source URL.
	 *
	 * @param string $url Normalized URL.
	 * @param string $ext Verified extension (png, jpg, webp, gif).
	 * @return array{filename: string, title: string}
	 */
	private static function build_import_names( $url, $ext ) {
		$path     = (string) wp_parse_url( $url, PHP_URL_PATH );
		$decoded  = rawurldecode( $path );
		$basename = '' !== $decoded ? wp_basename( $decoded ) : '';
		$raw_stem = '' !== $basename ? (string) pathinfo( $basename, PATHINFO_FILENAME ) : '';
		$title    = sanitize_text_field( (string) preg_replace( '/[-_]+/', ' ', $raw_stem ) );
		$stem     = str_replace( '.', '-', sanitize_file_name( $raw_stem ) );
		$stem     = trim( (string) preg_replace( '/-+/', '-', $stem ), '-' );
		if ( function_exists( 'mb_substr' ) ) {
			$stem = trim( mb_substr( $stem, 0, 80 ), '-' );
		} else {
			$stem = trim( substr( $stem, 0, 80 ), '-' );
		}
		if ( '' === $stem ) {
			$stem = 'spqi-import-' . substr( md5( $url ), 0, 10 );
		}
		return array(
			'filename' => $stem . '.' . $ext,
			'title'    => '' !== $title ? $title : $stem,
		);
	}

	/**
	 * Extract the declared Content-Length header in bytes, or 0 when absent/unusable.
	 *
	 * @param array|WP_Error $response HTTP response.
	 * @return int
	 */
	private static function response_content_length( $response ) {
		$header = wp_remote_retrieve_header( $response, 'content-length' );
		if ( is_array( $header ) ) {
			$header = end( $header );
		}
		return is_string( $header ) && ctype_digit( trim( $header ) ) ? (int) trim( $header ) : 0;
	}

	/**
	 * Resolve a redirect Location header against the current hop URL.
	 *
	 * @param string $base_url Current hop URL.
	 * @param string $location Raw Location header.
	 * @return string
	 */
	private static function resolve_redirect_url( $base_url, $location ) {
		$location = trim( $location );
		if ( '' === $location ) {
			return '';
		}
		if ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $location ) ) {
			return $location;
		}
		$parts = wp_parse_url( $base_url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 0 === strpos( $location, '//' ) ) {
			return $scheme . ':' . $location;
		}
		$port   = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$origin = $scheme . '://' . $parts['host'] . $port;
		if ( '/' === $location[0] ) {
			return $origin . $location;
		}
		$base_path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$dir       = substr( $base_path, 0, (int) strrpos( $base_path, '/' ) + 1 );
		return $origin . $dir . $location;
	}

	/**
	 * Fetch a validated external image URL, manually validating every redirect hop against SSRF rules.
	 *
	 * @param string $url Initial validated URL.
	 * @return array|WP_Error Final HTTP response or error.
	 */
	private static function fetch_external_image_response( $url ) {
		$current = $url;
		for ( $hop = 0; $hop <= self::IMPORT_MAX_REDIRECTS; $hop++ ) {
			$checked = self::validate_external_url( $current );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
			$dns_ok = self::validate_resolved_host( $checked );
			if ( is_wp_error( $dns_ok ) ) {
				return $dns_ok;
			}
			$response = wp_safe_remote_get(
				$checked,
				array(
					'timeout'             => self::IMPORT_TIMEOUT,
					'redirection'         => 0,
					'limit_response_size' => self::MAX_IMPORT_BYTES + 1,
					'reject_unsafe_urls'  => true,
					'headers'             => array(
						'Accept' => 'image/png,image/jpeg,image/webp,image/gif;q=0.9,*/*;q=0.1',
					),
				)
			);
			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'spqi_import_failed', __( 'Не удалось загрузить изображение по внешней ссылке.', 'spqi' ), array( 'status' => 400 ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( ! in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				return $response;
			}
			if ( $hop >= self::IMPORT_MAX_REDIRECTS ) {
				return new WP_Error( 'spqi_import_failed', __( 'Слишком много перенаправлений при загрузке изображения.', 'spqi' ), array( 'status' => 400 ) );
			}
			$location = wp_remote_retrieve_header( $response, 'location' );
			if ( is_array( $location ) ) {
				$location = end( $location );
			}
			$current = is_string( $location ) ? self::resolve_redirect_url( $checked, $location ) : '';
		}
		return new WP_Error( 'spqi_import_failed', __( 'Не удалось загрузить изображение по внешней ссылке.', 'spqi' ), array( 'status' => 400 ) );
	}

	/**
	 * Safely fetch an external image URL and import it into the WordPress Media Library.
	 *
	 * Deduplicates against existing local uploads and previously imported `_spqi_source_url`
	 * attachments before making any outbound HTTP request.
	 *
	 * @param string $url External image URL.
	 * @return int|WP_Error Attachment ID or error.
	 */
	public static function import_external_image( $url ) {
		$normalized = self::validate_external_url( $url );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}
		$existing = self::attachment_id_from_url( $normalized );
		if ( $existing ) {
			return $existing;
		}
		$existing = self::attachment_id_from_source_url( $normalized );
		if ( $existing ) {
			return $existing;
		}

		$response = self::fetch_external_image_response( $normalized );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'spqi_import_failed', __( 'Удалённый сервер не вернул изображение.', 'spqi' ), array( 'status' => 400 ) );
		}
		if ( self::response_content_length( $response ) > self::MAX_IMPORT_BYTES ) {
			return new WP_Error( 'spqi_image_too_large', __( 'Изображение слишком большое (максимум 5 МБ).', 'spqi' ), array( 'status' => 413 ) );
		}

		$body = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > self::MAX_IMPORT_BYTES ) {
			return new WP_Error( 'spqi_image_too_large', __( 'Изображение слишком большое (максимум 5 МБ).', 'spqi' ), array( 'status' => 413 ) );
		}
		$detected = self::detect_image_format( $body );
		if ( null === $detected ) {
			return new WP_Error( 'spqi_invalid_image', __( 'Удалённый файл не является поддерживаемым изображением (PNG, JPEG, WebP или GIF).', 'spqi' ), array( 'status' => 400 ) );
		}

		$names  = self::build_import_names( $normalized, $detected['ext'] );
		$upload = wp_upload_bits( $names['filename'], null, $body );
		if ( ! empty( $upload['error'] ) || empty( $upload['file'] ) ) {
			return new WP_Error( 'spqi_upload_failed', __( 'Не удалось сохранить изображение в медиатеку.', 'spqi' ), array( 'status' => 500 ) );
		}

		$attachment_id = wp_insert_attachment(
			array(
				'guid'           => (string) $upload['url'],
				'post_mime_type' => $detected['mime'],
				'post_title'     => $names['title'],
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$upload['file'],
			0,
			true
		);
		if ( is_wp_error( $attachment_id ) ) {
			if ( function_exists( 'wp_delete_file' ) ) {
				wp_delete_file( $upload['file'] );
			}
			return new WP_Error( 'spqi_upload_failed', __( 'Не удалось зарегистрировать изображение в медиатеке.', 'spqi' ), array( 'status' => 500 ) );
		}

		$attachment_id = (int) $attachment_id;
		update_post_meta( $attachment_id, self::META_SOURCE_URL, $normalized );

		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$metadata = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
		if ( ! empty( $metadata ) ) {
			wp_update_attachment_metadata( $attachment_id, $metadata );
		}

		return $attachment_id;
	}

	/**
	 * Image records of a section for the pickers.
	 *
	 * @param string $type Section key.
	 * @return array<int, array{id: int, url: string, thumb: string, alt: string, title: string}>
	 */
	public static function get_items( $type ) {
		$items = array();
		foreach ( self::get_ids( $type ) as $id ) {
			$url = wp_get_attachment_url( $id );
			if ( ! $url ) {
				continue;
			}
			$thumb   = wp_get_attachment_image_url( $id, 'medium' );
			$items[] = array(
				'id'    => (int) $id,
				'url'   => $url,
				'thumb' => $thumb ? $thumb : $url,
				'alt'   => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
				'title' => get_the_title( $id ),
			);
		}
		return $items;
	}
}
