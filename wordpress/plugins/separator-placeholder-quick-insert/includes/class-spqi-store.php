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
