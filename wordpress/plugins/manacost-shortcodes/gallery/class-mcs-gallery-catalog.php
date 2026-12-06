<?php
/**
 * Shortcode gallery: every registered shortcode with its description, attributes and example.
 *
 * @package Manacost_Shortcodes
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds gallery cards from the live $shortcode_tags registry, so a shortcode added by any
 * plugin later appears without changes here. Hand-written data lives in catalog.json; the
 * [su_*] cards come from the generator definitions.
 *
 * A card is `live` (rendered in a preview) or `static` (described only): shortcodes that
 * count ad impressions, record events, fetch external URLs or need a page context they
 * cannot get in a preview are never executed by the gallery.
 *
 * Fail closed: only a reviewed shortcode runs — one with its own catalog entry, an [su_*]
 * shortcode with generator data, one from a source marked `reviewed` or one matching a pattern
 * marked `reviewed`. Any other tag, for example from a newly installed plugin, is described
 * without running until someone reviews it.
 *
 * A card: tag, name, group, source, kind, desc, atts (name/desc/default), example, mode, reason,
 * animated, deprecated, note and real (example taken from a published article).
 */
final class MCS_Gallery_Catalog {

	public const MODE_LIVE   = 'live';
	public const MODE_STATIC = 'static';

	/** Reason of a card that nobody has reviewed yet. */
	public const UNREVIEWED = 'Ещё не проверен — показан без запуска. Галерея запускает только проверенные шорткоды: этот появился на сайте недавно или пришёл из плагина, который ещё не проверяли. Чтобы включить предпросмотр, опишите его в gallery/catalog.json.';

	/**
	 * Decoded catalog.json.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $data = null;

	/**
	 * Curated catalog data.
	 *
	 * @return array<string,mixed>
	 */
	public static function data(): array {
		if ( null === self::$data ) {
			$json       = file_get_contents( __DIR__ . '/catalog.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file.
			$decoded    = is_string( $json ) ? json_decode( $json, true ) : null;
			self::$data = is_array( $decoded ) ? $decoded : array();
		}
		return self::$data;
	}

	/**
	 * Gallery groups in display order: key => title, description.
	 *
	 * @return array<string,array{title:string,desc:string}>
	 */
	public static function groups(): array {
		$groups = array();
		foreach ( (array) ( self::data()['groups'] ?? array() ) as $key => $group ) {
			$groups[ (string) $key ] = array(
				'title' => (string) ( $group['title'] ?? $key ),
				'desc'  => (string) ( $group['desc'] ?? '' ),
			);
		}
		return $groups;
	}

	/**
	 * Cards of all registered shortcodes, by group in display order.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function entries(): array {
		global $shortcode_tags;

		$fixtures = self::fixtures();
		$entries  = array();
		$order    = array_flip( array_keys( self::groups() ) );
		foreach ( array_keys( (array) $shortcode_tags ) as $index => $tag ) {
			$entry          = self::build( (string) $tag, $fixtures );
			$entry['index'] = $index;
			$entries[]      = $entry;
		}
		usort(
			$entries,
			static function ( array $left, array $right ) use ( $order ): int {
				$by_group = ( $order[ $left['group'] ] ?? PHP_INT_MAX ) <=> ( $order[ $right['group'] ] ?? PHP_INT_MAX );
				if ( 0 !== $by_group ) {
					return $by_group;
				}
				// The [su_*] cards keep the generator order; the rest go alphabetically.
				return 'su' === $left['group'] ? $left['index'] <=> $right['index'] : strcasecmp( $left['tag'], $right['tag'] );
			}
		);
		return array_map(
			static function ( array $entry ): array {
				unset( $entry['index'] );
				return $entry;
			},
			$entries
		);
	}

	/**
	 * Card of one registered shortcode, or null when no such shortcode exists.
	 *
	 * @param string $tag Shortcode tag.
	 * @return array<string,mixed>|null
	 */
	public static function entry( string $tag ): ?array {
		return shortcode_exists( $tag ) ? self::build( $tag, self::fixtures() ) : null;
	}

	/** Site data for the placeholders of every example. */
	private static function fixtures(): MCS_Gallery_Fixtures {
		$data = self::data();
		$real = array();
		foreach ( (array) ( $data['tags'] ?? array() ) as $tag => $spec ) {
			if ( ! empty( $spec['real'] ) ) {
				$real[] = (string) $tag;
			}
		}
		foreach ( (array) ( $data['su'] ?? array() ) as $id => $spec ) {
			if ( ! empty( $spec['real'] ) && function_exists( 'su_get_shortcode_prefix' ) ) {
				$real[] = su_get_shortcode_prefix() . $id;
			}
		}
		return MCS_Gallery_Fixtures::load( $real );
	}

	/**
	 * Card for a registered tag.
	 *
	 * @param string               $tag      Shortcode tag.
	 * @param MCS_Gallery_Fixtures $fixtures Site data.
	 * @return array<string,mixed>
	 */
	private static function build( string $tag, MCS_Gallery_Fixtures $fixtures ): array {
		global $shortcode_tags;

		$sources = (array) ( self::data()['sources'] ?? array() );
		$key     = MCS_Gallery_Sources::key_of( $shortcode_tags[ $tag ] ?? null );
		$source  = (array) ( $sources[ $key ] ?? array() );
		$spec    = self::fail_closed( self::spec( $tag, $key ), ! empty( $source['reviewed'] ) );
		$entry   = array(
			'tag'        => $tag,
			'name'       => (string) ( $spec['name'] ?? '' ),
			'group'      => self::group_of( $spec, $source ),
			'source'     => MCS_Gallery_Sources::label( $key, $sources ),
			'kind'       => (string) ( $spec['kind'] ?? '' ),
			'desc'       => (string) ( $spec['desc'] ?? '' ),
			'atts'       => self::atts( $spec['atts'] ?? array() ),
			'example'    => (string) ( $spec['example'] ?? '[' . $tag . ']' ),
			'mode'       => self::MODE_STATIC === ( $spec['mode'] ?? '' ) ? self::MODE_STATIC : self::MODE_LIVE,
			'reason'     => (string) ( $spec['reason'] ?? '' ),
			'animated'   => ! empty( $spec['animated'] ),
			'deprecated' => ! empty( $spec['deprecated'] ),
			'note'       => (string) ( $spec['note'] ?? '' ),
			'real'       => false,
		);
		if ( '' === $entry['desc'] ) {
			$entry['desc'] = sprintf( 'Шорткод из «%s». Описания пока нет: пример собран автоматически.', $entry['source'] );
		}
		return self::resolve_example( $entry, (array) ( $spec['requires'] ?? array() ), ! empty( $spec['real'] ), ! empty( $spec['real_only'] ), $fixtures );
	}

	/**
	 * A tag nobody has reviewed is described, never run.
	 *
	 * @param array{0:array<string,mixed>,1:bool} $found           Hand-written data and whether it marks the tag as reviewed.
	 * @param bool                                $source_reviewed Whether the tag's whole source is reviewed.
	 * @return array<string,mixed>
	 */
	private static function fail_closed( array $found, bool $source_reviewed ): array {
		list( $spec, $reviewed ) = $found;
		if ( ! $reviewed && ! $source_reviewed ) {
			$spec['mode']   = self::MODE_STATIC;
			$spec['reason'] = self::UNREVIEWED;
		}
		return $spec;
	}

	/**
	 * Gallery group of a card: its own, its source's, or «Другие плагины».
	 *
	 * @param array<string,mixed> $spec   Hand-written data.
	 * @param array<string,mixed> $source Catalog entry of the source.
	 */
	private static function group_of( array $spec, array $source ): string {
		$group = (string) ( $spec['group'] ?? $source['group'] ?? 'other' );
		return isset( self::groups()[ $group ] ) ? $group : 'other';
	}

	/**
	 * Hand-written data for a tag — exact entry, [su_*] generator data or a tag family pattern —
	 * and whether that data marks the tag as reviewed.
	 *
	 * @param string $tag Shortcode tag.
	 * @param string $key Source key.
	 * @return array{0:array<string,mixed>,1:bool}
	 */
	private static function spec( string $tag, string $key ): array {
		$data = self::data();
		if ( isset( $data['tags'][ $tag ] ) && is_array( $data['tags'][ $tag ] ) ) {
			return array( $data['tags'][ $tag ], true );
		}
		$su = 'manacost-shortcodes' === $key ? MCS_Gallery_Su::shortcode( $tag ) : null;
		if ( null !== $su ) {
			$override = (array) ( $data['su'][ (string) ( $su['id'] ?? '' ) ] ?? array() );
			return array( MCS_Gallery_Su::spec( $tag, $su, $override ), true );
		}
		foreach ( (array) ( $data['patterns'] ?? array() ) as $pattern ) {
			if ( isset( $pattern['match'] ) && preg_match( '/' . str_replace( '/', '\/', (string) $pattern['match'] ) . '/', $tag ) ) {
				$reviewed           = ! empty( $pattern['reviewed'] );
				$pattern['example'] = str_replace( '{tag}', $tag, (string) ( $pattern['example'] ?? '[{tag}]' ) );
				unset( $pattern['match'], $pattern['reviewed'] );
				return array( $pattern, $reviewed );
			}
		}
		return array( array(), false );
	}

	/**
	 * Attributes as a list of name, description and default.
	 *
	 * @param mixed $atts Curated map (name => description) or SU list.
	 * @return list<array{name:string,desc:string,default:string}>
	 */
	private static function atts( $atts ): array {
		$list = array();
		foreach ( is_array( $atts ) ? $atts : array() as $name => $att ) {
			$list[] = is_array( $att )
				? array(
					'name'    => (string) ( $att['name'] ?? '' ),
					'desc'    => (string) ( $att['desc'] ?? '' ),
					'default' => (string) ( $att['default'] ?? '' ),
				)
				: array(
					'name'    => (string) $name,
					'desc'    => (string) $att,
					'default' => '',
				);
		}
		return $list;
	}

	/**
	 * Example with real site data: a real usage when one exists, placeholders filled otherwise.
	 * A missing value, or a missing site state the catalog `requires` for a read-only preview,
	 * makes the card static with the reason.
	 *
	 * @param array<string,mixed>  $entry       Card.
	 * @param mixed[]              $requires    Site data the preview needs besides placeholders.
	 * @param bool                 $prefer_real Whether a real usage is preferred.
	 * @param bool                 $real_only   Whether only a real usage makes a working example.
	 * @param MCS_Gallery_Fixtures $fixtures    Site data.
	 * @return array<string,mixed>
	 */
	private static function resolve_example( array $entry, array $requires, bool $prefer_real, bool $real_only, MCS_Gallery_Fixtures $fixtures ): array {
		$texts = (array) ( self::data()['missing'] ?? array() );
		foreach ( $requires as $name ) {
			if ( self::MODE_LIVE === $entry['mode'] && null === $fixtures->value( (string) $name ) ) {
				$entry['mode']   = self::MODE_STATIC;
				$entry['reason'] = 'Без предпросмотра: ' . (string) ( $texts[ $name ] ?? $name ) . '.';
			}
		}

		$real = $prefer_real ? $fixtures->real( $entry['tag'] ) : null;
		if ( null !== $real ) {
			$entry['example'] = $real;
			$entry['real']    = true;
			return $entry;
		}
		if ( $real_only && self::MODE_LIVE === $entry['mode'] ) {
			$entry['mode']   = self::MODE_STATIC;
			$entry['reason'] = 'Нет данных для примера: шорткод нужен с настоящими значениями, а в опубликованных статьях его пока нет.';
			return $entry;
		}

		$missing          = array();
		$entry['example'] = (string) preg_replace_callback(
			'/\{(b64:[^}]*|[a-z_]+)\}/u',
			static function ( array $found ) use ( $fixtures, &$missing ): string {
				if ( 0 === strpos( $found[1], 'b64:' ) ) {
					// tagDiv keeps texts of its blocks as base64 of the URL-encoded text.
					return base64_encode( rawurlencode( substr( $found[1], 4 ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- tagDiv attribute format.
				}
				$value = $fixtures->value( $found[1] );
				if ( null === $value ) {
					$missing[] = $found[1];
					return $found[0];
				}
				return $value;
			},
			$entry['example']
		);

		if ( $missing && self::MODE_LIVE === $entry['mode'] ) {
			$entry['mode']   = self::MODE_STATIC;
			$entry['reason'] = 'Нет данных для примера: ' . (string) ( $texts[ $missing[0] ] ?? $missing[0] ) . '.';
		}
		return $entry;
	}
}
