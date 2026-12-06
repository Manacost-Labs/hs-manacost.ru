<?php
/**
 * Whether a picture fills its whole rectangle or has a transparent background.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads a local image file and tells a full picture (every pixel opaque: art, a screenshot,
 * a photo) from an asset cut out on a transparent background (a card, a portrait, an icon).
 *
 * The browser probe in frame.js applies the same rule, so a picture is framed the same way
 * whether it was classified at upload or in the reader's browser.
 */
final class HS_Image_Opacity {

	/** Every pixel is (nearly) opaque. */
	public const OPAQUE = 'opaque';

	/** Some pixels are see-through: a cut-out asset. */
	public const TRANSPARENT = 'transparent';

	/**
	 * GD alpha (0 opaque … 127 clear) above which a pixel counts as see-through: 2 of 127 is
	 * about the 250 of 255 the browser probe uses, which absorbs encoder rounding.
	 */
	private const ALPHA_TOLERANCE = 2;

	/** Points per side of the sampling grid; the four edges are read pixel by pixel. */
	private const GRID = 64;

	/** Larger files are not decoded at upload; the browser probe decides for them. */
	private const MAX_PIXELS = 12000000;

	/**
	 * Classify an image file.
	 *
	 * @param string $path Local file.
	 * @return string|null self::OPAQUE, self::TRANSPARENT, or null when the file cannot be read.
	 */
	public static function of_file( string $path ): ?string {
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		$size = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A damaged upload is a normal "unknown" result, not a warning.
		if ( ! is_array( $size ) || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS ) {
			return null;
		}
		if ( IMAGETYPE_JPEG === $size[2] ) {
			return self::OPAQUE;
		}
		if ( ! function_exists( 'imagecreatefromstring' ) ) {
			return null;
		}

		$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded local media file, decoded in memory.
		if ( false === $bytes ) {
			return null;
		}
		$image = @imagecreatefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unsupported codec is an "unknown" result.
		if ( false === $image ) {
			return null;
		}

		return self::of_image( $image );
	}

	/**
	 * Classify a decoded image (the first frame of an animation).
	 *
	 * @param GdImage $image Decoded image.
	 */
	public static function of_image( GdImage $image ): string {
		if ( ! imageistruecolor( $image ) ) {
			imagepalettetotruecolor( $image );
		}
		$width  = imagesx( $image );
		$height = imagesy( $image );

		foreach ( self::sample_points( $width, $height ) as $point ) {
			$alpha = ( imagecolorat( $image, $point[0], $point[1] ) >> 24 ) & 0x7F;
			if ( $alpha > self::ALPHA_TOLERANCE ) {
				return self::TRANSPARENT;
			}
		}

		return self::OPAQUE;
	}

	/**
	 * Every edge pixel (a transparent background touches the edges), then an even grid inside.
	 *
	 * @param int $width  Image width.
	 * @param int $height Image height.
	 * @return Generator<int, array{0: int, 1: int}>
	 */
	private static function sample_points( int $width, int $height ): Generator {
		$right  = $width - 1;
		$bottom = $height - 1;
		for ( $x = 0; $x < $width; $x++ ) {
			yield array( $x, 0 );
			yield array( $x, $bottom );
		}
		for ( $y = 0; $y < $height; $y++ ) {
			yield array( 0, $y );
			yield array( $right, $y );
		}

		$columns = min( self::GRID, $width );
		$rows    = min( self::GRID, $height );
		for ( $row = 0; $row < $rows; $row++ ) {
			$y = $rows > 1 ? intdiv( $row * $bottom, $rows - 1 ) : 0;
			for ( $column = 0; $column < $columns; $column++ ) {
				yield array( $columns > 1 ? intdiv( $column * $right, $columns - 1 ) : 0, $y );
			}
		}
	}
}
