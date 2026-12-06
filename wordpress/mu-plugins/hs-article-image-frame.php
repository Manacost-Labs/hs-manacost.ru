<?php
/**
 * Plugin Name: HS Article Image Frame
 * Description: Полноценные картинки в тексте статьи (арт, скриншоты, фото) получают скруглённые углы, тень и подпись поверх картинки внизу. Ассеты на прозрачном фоне (карты, портреты, иконки) остаются как были.
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Text Domain: manacost
 *
 * Nothing is stored in the article: the class is added while the content is rendered, so
 * revisions, the «Код» tab and old articles are untouched and a revert removes the look.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-article-image-frame/class-hs-image-opacity.php';

/** Frame for full pictures in the article body. */
final class HS_Article_Image_Frame {

	/** Attachment meta: HS_Image_Opacity::OPAQUE or ::TRANSPARENT, written when the file is uploaded. */
	public const META = '_hs_image_opacity';

	/** The picture gets the frame. */
	public const FULL_CLASS = 'hs-img-full';

	/** Not known yet: frame.js reads the loaded picture and adds FULL_CLASS when it is opaque. */
	public const PROBE_CLASS = 'hs-img-probe';

	/** An author can keep any picture unframed with this class. */
	public const OPT_OUT_CLASS = 'hs-img-noframe';

	/** Smaller pictures (icons, separators, inline marks) never get a frame. */
	private const MIN_WIDTH  = 120;
	private const MIN_HEIGHT = 80;

	/** Formats that can carry transparency; JPEG cannot, so it is always a full picture. */
	private const ALPHA_MIMES = array( 'image/png', 'image/webp', 'image/gif', 'image/avif' );

	/** Smallest uncropped copy worth reading at upload, instead of decoding the original. */
	private const MIN_SAMPLE_WIDTH = 64;

	/** Register hooks. */
	public static function register(): void {
		add_filter( 'wp_content_img_tag', array( self::class, 'mark_image' ), 20, 3 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
		add_filter( 'wp_generate_attachment_metadata', array( self::class, 'classify_upload' ), 20, 2 );
		// FULL_CLASS is added in the browser for pictures not classified yet, so «remove unused CSS»
		// must keep the stylesheet, and «delay JavaScript» must not hold the probe until a click.
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'keep_stylesheet' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'keep_stylesheet' ) );
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'keep_script' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'keep_script' ) );
	}

	/**
	 * Add the frame class to a media-library picture in the article body.
	 *
	 * @param mixed  $image         The <img> tag.
	 * @param string $context       Filter the tag came from.
	 * @param int    $attachment_id Attachment from the wp-image-{ID} class, 0 for other pictures.
	 * @return mixed
	 */
	public static function mark_image( $image, $context = '', $attachment_id = 0 ) {
		if ( ! is_string( $image ) || 'the_content' !== $context || (int) $attachment_id <= 0 ) {
			return $image;
		}

		$tag = new WP_HTML_Tag_Processor( $image );
		if ( ! $tag->next_tag( array( 'tag_name' => 'IMG' ) ) || ! self::is_candidate( $tag ) ) {
			return $image;
		}

		$opacity = self::opacity( (int) $attachment_id );
		if ( HS_Image_Opacity::TRANSPARENT === $opacity ) {
			return $image;
		}
		$tag->add_class( HS_Image_Opacity::OPAQUE === $opacity ? self::FULL_CLASS : self::PROBE_CLASS );

		return $tag->get_updated_html();
	}

	/**
	 * Store whether a new or edited picture is opaque, while its file is still on this server.
	 *
	 * @param mixed $metadata      Attachment metadata.
	 * @param mixed $attachment_id Attachment.
	 * @return mixed Metadata, unchanged.
	 */
	public static function classify_upload( $metadata, $attachment_id = 0 ) {
		$attachment_id = (int) $attachment_id;
		if ( ! is_array( $metadata ) || $attachment_id <= 0 || ! in_array( get_post_mime_type( $attachment_id ), self::ALPHA_MIMES, true ) ) {
			return $metadata;
		}

		$path = self::sample_file( $attachment_id, $metadata );
		if ( null === $path ) {
			return $metadata;
		}
		try {
			$opacity = HS_Image_Opacity::of_file( $path );
		} catch ( Throwable $error ) {
			// The upload must never fail because of the frame; frame.js decides instead.
			$opacity = null;
		}
		if ( null === $opacity ) {
			delete_post_meta( $attachment_id, self::META );
		} else {
			update_post_meta( $attachment_id, self::META, $opacity );
		}

		return $metadata;
	}

	/** The frame stylesheet and the probe on an article or page (also its preview) with media-library pictures. */
	public static function enqueue(): void {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || ! str_contains( (string) $post->post_content, 'wp-image-' ) ) {
			return;
		}

		wp_enqueue_style( 'hs-article-image-frame', self::asset_url( 'frame.css' ), array(), self::version( 'frame.css' ) );
		wp_enqueue_script(
			'hs-article-image-frame',
			self::asset_url( 'frame.js' ),
			array(),
			self::version( 'frame.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Keep frame.css whole in WP Rocket and Perfmatters «remove unused CSS».
	 *
	 * @param mixed $exclusions Stylesheet paths the optimizer leaves alone.
	 * @return mixed
	 */
	public static function keep_stylesheet( $exclusions ) {
		return self::exclude( $exclusions, 'frame.css' );
	}

	/**
	 * Run frame.js on load, not after the reader's first interaction.
	 *
	 * @param mixed $exclusions Script patterns the optimizer does not delay.
	 * @return mixed
	 */
	public static function keep_script( $exclusions ) {
		return self::exclude( $exclusions, 'frame.js' );
	}

	/**
	 * Opacity of an attachment: JPEG by format, others by what was stored at upload.
	 *
	 * @param int $attachment_id Attachment.
	 * @return string|null HS_Image_Opacity constant, or null when unknown.
	 */
	public static function opacity( int $attachment_id ): ?string {
		if ( 'image/jpeg' === get_post_mime_type( $attachment_id ) ) {
			return HS_Image_Opacity::OPAQUE;
		}
		$stored = get_post_meta( $attachment_id, self::META, true );

		return in_array( $stored, array( HS_Image_Opacity::OPAQUE, HS_Image_Opacity::TRANSPARENT ), true ) ? $stored : null;
	}

	/**
	 * Whether the picture may be framed at all: big enough, not an emoji, not opted out.
	 *
	 * @param WP_HTML_Tag_Processor $tag The <img> tag.
	 */
	private static function is_candidate( WP_HTML_Tag_Processor $tag ): bool {
		foreach ( array( self::OPT_OUT_CLASS, self::FULL_CLASS, self::PROBE_CLASS, 'wp-smiley', 'emoji' ) as $class ) {
			if ( true === $tag->has_class( $class ) ) {
				return false;
			}
		}

		return self::dimension( $tag, 'width' ) >= self::MIN_WIDTH && self::dimension( $tag, 'height' ) >= self::MIN_HEIGHT;
	}

	/**
	 * Numeric width or height attribute; 0 when missing (WordPress fills both for media-library pictures).
	 *
	 * @param WP_HTML_Tag_Processor $tag  The <img> tag.
	 * @param string                $name Attribute.
	 */
	private static function dimension( WP_HTML_Tag_Processor $tag, string $name ): int {
		$value = $tag->get_attribute( $name );

		return is_string( $value ) && is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Local file to classify: the smallest uncropped copy (a crop could cut off transparent
	 * corners), or the original when no copy exists yet.
	 *
	 * @param int                  $attachment_id Attachment.
	 * @param array<string, mixed> $metadata      Attachment metadata.
	 */
	private static function sample_file( int $attachment_id, array $metadata ): ?string {
		$original = get_attached_file( $attachment_id );
		if ( ! is_string( $original ) || '' === $original ) {
			return null;
		}

		$registered = wp_get_registered_image_subsizes();
		$best       = null;
		$best_width = PHP_INT_MAX;
		$sizes      = isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array();
		foreach ( $sizes as $name => $size ) {
			$width = is_array( $size ) ? (int) ( $size['width'] ?? 0 ) : 0;
			$file  = is_array( $size ) ? (string) ( $size['file'] ?? '' ) : '';
			if ( '' === $file || $width < self::MIN_SAMPLE_WIDTH || $width >= $best_width || ! empty( $registered[ $name ]['crop'] ) ) {
				continue;
			}
			$path = path_join( dirname( $original ), wp_basename( $file ) );
			if ( is_file( $path ) ) {
				$best       = $path;
				$best_width = $width;
			}
		}

		return $best ?? ( is_file( $original ) ? $original : null );
	}

	/**
	 * Add one of this plugin's files to an optimizer exclusion list.
	 *
	 * @param mixed  $exclusions Existing list.
	 * @param string $file       File in hs-article-image-frame/.
	 * @return mixed
	 */
	private static function exclude( $exclusions, string $file ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-article-image-frame/' . $file;

		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * URL of a file in hs-article-image-frame/.
	 *
	 * @param string $file File name.
	 */
	private static function asset_url( string $file ): string {
		return plugins_url( 'hs-article-image-frame/' . $file, __FILE__ );
	}

	/**
	 * Version that changes with the file, so browsers and the CDN pick up every edit.
	 *
	 * @param string $file File name in hs-article-image-frame/.
	 */
	private static function version( string $file ): string {
		$path = __DIR__ . '/hs-article-image-frame/' . $file;

		return (string) ( is_readable( $path ) ? filemtime( $path ) : '1.0.0' );
	}
}

HS_Article_Image_Frame::register();
