<?php
/**
 * Plugin Name: HS Article Image Frame
 * Description: Полноценные картинки, GIF и видео в тексте статьи (арт, скриншоты, фото, ролики) получают скруглённые углы, тень и подпись поверх картинки внизу. Ассеты на прозрачном фоне (карты, портреты, иконки) остаются как были.
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Text Domain: manacost
 *
 * Nothing is stored in the article: the classes are added while the content is rendered, so
 * revisions, the «Код» tab and old articles are untouched and a revert removes the look.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-article-image-frame/class-hs-image-opacity.php';

/** Frame for full pictures in the article body. */
final class HS_Article_Image_Frame {

	/** Attachment meta: HS_Image_Opacity::OPAQUE or ::TRANSPARENT, written at upload or by the WP-CLI backfill. */
	public const META = '_hs_image_opacity';

	/** The picture gets the frame. */
	public const FULL_CLASS = 'hs-img-full';

	/** Not known yet: frame.js reads the loaded picture and adds FULL_CLASS when it is opaque. */
	public const PROBE_CLASS = 'hs-img-probe';

	/** On the caption box: the caption is written over the bottom of the picture. */
	public const CAPTION_CLASS = 'hs-caption-over';

	/** An author can keep any picture unframed with this class. */
	public const OPT_OUT_CLASS = 'hs-img-noframe';

	/** A video player embedded in the article text (frame.css frames it like a picture). */
	public const VIDEO_CLASS = 'hs-video-frame';

	/**
	 * Hosts that send `Access-Control-Allow-Origin: *` for their pictures (checked 2026-12-06), so
	 * the browser probe may read them: Blizzard's news CDN, where the animated patch-note GIFs live.
	 * frame.js reloads a picture without CORS if such a request ever fails.
	 */
	private const CORS_HOSTS = array( 'bnetcmsus-a.akamaihd.net' );

	/** Video player embeds (host => path) in the article text that get the frame; other iframes, such as VK widgets, do not. */
	private const VIDEO_PLAYERS = array(
		'youtube.com'          => '#^/embed/#',
		'youtube-nocookie.com' => '#^/embed/#',
		'vk.com'               => '#^/video_ext\.php#',
		'vk.ru'                => '#^/video_ext\.php#',
		'vkvideo.ru'           => '#^/video_ext\.php#',
		'rutube.ru'            => '#^/(?:play|video)/embed/#',
	);

	/**
	 * Classes authors' pictures carry in article text: alignment, size, the media-library ID, the
	 * image panel's share and phone choices (hs-article-images), Newspaper's td-modal-image (and its
	 * td-animation-stack-type* that old articles saved from copied page HTML) and the picture
	 * layouts of archived guides (hs-old-guide-layout). A picture with any other class is a
	 * component stored as HTML in the text (article cards, inline images, page promos, guide icons
	 * and separators, pasted embeds, emoji) or opted out (no-shadow, no-border) and is never framed.
	 * Measured on 38 280 pictures of 1 500 published articles (2026-12-06).
	 */
	private const EDITOR_CLASSES = '/^(?:align(?:left|right|center|none)|size-[\w-]+|wp-image-\d+|hs-img-(?:w\d+|m-(?:keep|stack))|td-modal-image|td-animation-stack-type\d+-\d+|hsog-(?:center-img|banner|subbanner|float-left|float-right|matchup|deck-img|hint-img|clear))$/';

	/** Formats that can carry transparency; JPEG cannot, so it is always a full picture. */
	public const ALPHA_MIMES = array( 'image/png', 'image/webp', 'image/gif', 'image/avif' );

	/** Smaller pictures (icons, separators, inline marks) never get a frame. */
	private const MIN_WIDTH  = 120;
	private const MIN_HEIGHT = 80;

	/**
	 * A caption goes over the picture only when it fits there on a computer and on the narrowest
	 * phone: the picture is at least CAPTION_MIN_WIDTH wide and, on the phone, CAPTION_MIN_HEIGHT
	 * tall; the caption is at most CAPTION_MAX_CHARS long, takes at most CAPTION_MAX_LINES lines
	 * and leaves CAPTION_CLEARANCE px of picture above it. Otherwise it stays under the picture.
	 */
	private const CAPTION_MIN_WIDTH  = 240;
	private const CAPTION_MIN_HEIGHT = 120;
	private const CAPTION_MAX_CHARS  = 80;
	private const CAPTION_MAX_LINES  = 3;
	private const CAPTION_CLEARANCE  = 40;

	/**
	 * Caption layouts from frame.css: text column, average width of a bold character, line height,
	 * side and bottom padding (px). Character widths are generous for Cyrillic in the site font and
	 * cover the space lost at the end of lines wrapped by words.
	 */
	private const CAPTION_LAYOUTS = array(
		'computer' => array( 696, 9.4, 20, 24, 23 ),
		'phone'    => array( 280, 7.8, 17, 16, 14 ),
	);

	/** Smallest uncropped copy worth reading, instead of decoding the original. */
	private const MIN_SAMPLE_WIDTH = 64;

	/** Register hooks. */
	public static function register(): void {
		// Before shortcodes (11): only pictures and players the author put in the text, never the
		// markup of card tooltips, decks, promos and other components rendered by shortcodes.
		add_filter( 'the_content', array( self::class, 'mark_author_media' ), 9 );
		add_filter( 'wp_content_img_tag', array( self::class, 'mark_image' ), 20, 3 );
		add_filter( 'svl_inner_content', array( self::class, 'mark_vip_images' ) );
		add_filter( 'do_shortcode_tag', array( self::class, 'mark_caption' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
		add_filter( 'wp_generate_attachment_metadata', array( self::class, 'classify_upload' ), 20, 2 );
		// FULL_CLASS is added in the browser for pictures not classified yet, so «remove unused CSS»
		// must keep the stylesheet, and «delay JavaScript» must not hold the probe until a click.
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'keep_stylesheet' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'keep_stylesheet' ) );
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'keep_script' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'keep_script' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			require_once __DIR__ . '/hs-article-image-frame/class-hs-image-frame-cli.php';
			WP_CLI::add_command( 'hs-image-frame', 'HS_Image_Frame_CLI' );
		}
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
		if ( $tag->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			self::mark_attachment_image( $tag, (int) $attachment_id );
		}

		return $tag->get_updated_html();
	}

	/**
	 * The VIP locker renders its authorised fragment without the normal content filters.
	 * This fragment is inserted into the article page, where frame.js can classify marked pictures.
	 *
	 * @param string $content Rendered VIP HTML.
	 */
	public static function mark_vip_images( string $content ): string {
		if ( false === stripos( $content, '<img' ) ) {
			return $content;
		}

		$html = new WP_HTML_Tag_Processor( $content );
		while ( $html->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			$class = (string) $html->get_attribute( 'class' );
			if ( 1 === preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $class, $match ) ) {
				self::mark_attachment_image( $html, (int) $match[1] );
			} elseif ( self::is_linked_picture( $html ) ) {
				self::mark_linked_image( $html, true );
			}
		}

		return $html->get_updated_html();
	}

	/**
	 * Apply the shared attachment rules to one image.
	 *
	 * @param WP_HTML_Tag_Processor $tag           Current image tag.
	 * @param int                   $attachment_id Media-library attachment ID.
	 */
	private static function mark_attachment_image( WP_HTML_Tag_Processor $tag, int $attachment_id ): void {
		if ( $attachment_id <= 0 || ! self::is_candidate( $tag ) ) {
			return;
		}
		$opacity = self::opacity( $attachment_id );
		if ( HS_Image_Opacity::TRANSPARENT !== $opacity ) {
			$tag->add_class( HS_Image_Opacity::OPAQUE === $opacity ? self::FULL_CLASS : self::PROBE_CLASS );
		}
	}

	/**
	 * Mark what the author inserted by URL: pictures from other sites or pasted without the media
	 * library get the browser probe (Blizzard's CDN in CORS mode, so it can be read), and video
	 * players get the frame. Media-library pictures are handled per attachment in mark_image().
	 *
	 * @param mixed $content Post content before shortcodes run.
	 * @return mixed
	 */
	public static function mark_author_media( $content ) {
		if ( ! is_string( $content ) || ( false === stripos( $content, '<img' ) && false === stripos( $content, '<iframe' ) ) ) {
			return $content;
		}
		// A tag written inside a shortcode attribute is not markup; rewriting it would break the
		// shortcode. Such text keeps no frame rather than risk it.
		if ( self::has_tag_in_shortcode_attributes( $content ) ) {
			return $content;
		}
		// CORS is asked for only where frame.js can fall back if it fails (not in feeds, REST or PDFs).
		$cors    = function_exists( 'wp_script_is' ) && wp_script_is( 'hs-article-image-frame', 'enqueued' );
		$html    = new WP_HTML_Tag_Processor( $content );
		$changed = false;
		while ( $html->next_tag() ) {
			if ( 'IFRAME' === $html->get_tag() ) {
				if ( self::is_video_player( (string) $html->get_attribute( 'src' ) ) ) {
					$changed = $html->add_class( self::VIDEO_CLASS ) || $changed;
				}
				continue;
			}
			if ( 'IMG' !== $html->get_tag() || ! self::is_linked_picture( $html ) ) {
				continue;
			}
			self::mark_linked_image( $html, $cors );
			$changed = true;
		}

		return $changed ? $html->get_updated_html() : $content;
	}

	/**
	 * Mark a picture inserted by URL for browser classification.
	 *
	 * @param WP_HTML_Tag_Processor $tag  Current image tag.
	 * @param bool                  $cors Whether frame.js can retry an unsuccessful CORS request.
	 */
	private static function mark_linked_image( WP_HTML_Tag_Processor $tag, bool $cors ): void {
		$tag->add_class( self::PROBE_CLASS );
		if ( $cors && in_array( self::host( (string) $tag->get_attribute( 'src' ) ), self::CORS_HOSTS, true ) && null === $tag->get_attribute( 'crossorigin' ) ) {
			$tag->set_attribute( 'crossorigin', 'anonymous' );
		}
	}

	/**
	 * Put the caption over the picture when the server already knows the picture is opaque and
	 * the caption fits there. A picture the browser classifies later keeps its caption under it,
	 * so the probe never moves the page.
	 *
	 * @param mixed  $output Rendered [caption] shortcode.
	 * @param string $tag    Shortcode name.
	 * @return mixed
	 */
	public static function mark_caption( $output, $tag = '' ) {
		if ( ! is_string( $output ) || ! in_array( $tag, array( 'caption', 'wp_caption' ), true ) || ! str_contains( $output, 'wp-image-' ) ) {
			return $output;
		}

		$html = new WP_HTML_Tag_Processor( $output );
		if ( ! $html->next_tag( array( 'class_name' => 'wp-caption' ) ) || ! $html->set_bookmark( 'caption' ) ) {
			return $output;
		}
		// Newspaper narrows floated caption boxes to 220 px on tablets: their caption stays under the picture.
		if ( true === $html->has_class( 'alignleft' ) || true === $html->has_class( 'alignright' ) ) {
			return $output;
		}
		if ( ! $html->next_tag( array( 'tag_name' => 'IMG' ) ) || ! self::is_candidate( $html ) ) {
			return $output;
		}
		$class = (string) $html->get_attribute( 'class' );
		if ( 1 !== preg_match( '/\bwp-image-(\d+)\b/', $class, $match ) || HS_Image_Opacity::OPAQUE !== self::opacity( (int) $match[1] ) ) {
			return $output;
		}
		// A picture sized as a share of the text column (hs-img-w25 … w75 from hs-article-images)
		// is drawn smaller than its width attribute says: its caption stays under it.
		if ( 1 === preg_match( '/\bhs-img-w(25|33|50|75)\b/', $class ) ) {
			return $output;
		}
		if ( ! self::caption_fits( self::dimension( $html, 'width' ), self::dimension( $html, 'height' ), self::caption_text( $output ) ) ) {
			return $output;
		}

		$html->seek( 'caption' );
		$html->add_class( self::CAPTION_CLASS );

		return $html->get_updated_html();
	}

	/**
	 * Whether a caption fits over the picture on a computer and on the narrowest phone.
	 *
	 * @param int    $width   Picture width attribute.
	 * @param int    $height  Picture height attribute.
	 * @param string $caption Caption text.
	 */
	public static function caption_fits( int $width, int $height, string $caption ): bool {
		$length = mb_strlen( $caption );
		if ( $width < self::CAPTION_MIN_WIDTH || $length < 1 || $length > self::CAPTION_MAX_CHARS ) {
			return false;
		}
		foreach ( self::CAPTION_LAYOUTS as $name => $layout ) {
			list( $column, $character, $line, $padding, $bottom ) = $layout;
			$drawn_width  = min( $width, $column );
			$drawn_height = $height * $drawn_width / $width;
			$lines        = (int) ceil( $length / max( 1, floor( ( $drawn_width - $padding ) / $character ) ) );
			if ( $lines > self::CAPTION_MAX_LINES || $drawn_height < $lines * $line + $bottom + self::CAPTION_CLEARANCE ) {
				return false;
			}
			if ( 'phone' === $name && $drawn_height < self::CAPTION_MIN_HEIGHT ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Store whether a new picture is opaque, while its file is still on this server.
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

		$path = self::local_sample( $attachment_id, $metadata );
		if ( null !== $path ) {
			self::store( $attachment_id, $path );
		}

		return $metadata;
	}

	/**
	 * Classify one file for an attachment and store the answer; an unreadable file clears an
	 * old answer instead of keeping it.
	 *
	 * @param int    $attachment_id Attachment.
	 * @param string $path          Local copy of the picture.
	 * @return string|null Stored answer.
	 */
	public static function store( int $attachment_id, string $path ): ?string {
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

		return $opacity;
	}

	/** The frame stylesheet and the probe on an article or page (also its preview) with pictures or videos. */
	public static function enqueue(): void {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || ! self::has_media( (string) $post->post_content ) ) {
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
	 * Whether article text has anything the frame may apply to: a picture, a video or an embed.
	 *
	 * @param string $content Post content.
	 */
	public static function has_media( string $content ): bool {
		foreach ( array( '<img', '[video', '<video', '<iframe', 'youtube.com/', 'youtu.be/' ) as $marker ) {
			if ( false !== stripos( $content, $marker ) ) {
				return true;
			}
		}

		return false;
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
	 * Opacity of an attachment: JPEG by format, others by the stored answer.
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
	 * Files to classify, relative to the uploads folder, best first: uncropped copies from the
	 * smallest (a crop could cut off transparent corners), then the original.
	 *
	 * @param int                  $attachment_id Attachment.
	 * @param array<string, mixed> $metadata      Attachment metadata.
	 * @return list<string>
	 */
	public static function sample_files( int $attachment_id, array $metadata ): array {
		$original = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( ! is_string( $original ) || '' === $original ) {
			return array();
		}

		$directory  = dirname( $original );
		$registered = wp_get_registered_image_subsizes();
		$copies     = array();
		$sizes      = isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array();
		foreach ( $sizes as $name => $size ) {
			$width  = is_array( $size ) ? (int) ( $size['width'] ?? 0 ) : 0;
			$height = is_array( $size ) ? (int) ( $size['height'] ?? 0 ) : 0;
			$file   = is_array( $size ) ? (string) ( $size['file'] ?? '' ) : '';
			if ( '' !== $file && $width >= self::MIN_SAMPLE_WIDTH && self::is_uncropped( $metadata, (string) $name, $width, $height, $registered ) ) {
				$copies[ ( '.' === $directory ? '' : $directory . '/' ) . wp_basename( $file ) ] = $width;
			}
		}
		asort( $copies );
		$files   = array_keys( $copies );
		$files[] = $original;

		return array_values( array_unique( $files ) );
	}

	/**
	 * Whether a stored copy shows the whole picture. Its shape decides when the original's size is
	 * known (theme sizes switched off later are no longer registered, but their crops remain);
	 * otherwise only a registered size without crop counts.
	 *
	 * @param array<string, mixed>                $metadata   Attachment metadata.
	 * @param string                              $name       Size name.
	 * @param int                                 $width      Copy width.
	 * @param int                                 $height     Copy height.
	 * @param array<string, array<string, mixed>> $registered Registered sizes.
	 */
	private static function is_uncropped( array $metadata, string $name, int $width, int $height, array $registered ): bool {
		$original_width  = (int) ( $metadata['width'] ?? 0 );
		$original_height = (int) ( $metadata['height'] ?? 0 );
		if ( $original_width > 0 && $original_height > 0 && $height > 0 ) {
			// A proportional copy differs from the original's shape only by rounding to whole pixels.
			return abs( $width * $original_height - $height * $original_width ) <= max( $original_width, $original_height );
		}

		return isset( $registered[ $name ] ) && empty( $registered[ $name ]['crop'] );
	}

	/**
	 * First of sample_files() that exists on this server.
	 *
	 * @param int                  $attachment_id Attachment.
	 * @param array<string, mixed> $metadata      Attachment metadata.
	 */
	public static function local_sample( int $attachment_id, array $metadata ): ?string {
		$uploads = wp_get_upload_dir();
		$base    = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
		if ( '' === $base ) {
			return null;
		}
		foreach ( self::sample_files( $attachment_id, $metadata ) as $file ) {
			$path = path_join( $base, $file );
			if ( is_file( $path ) ) {
				return $path;
			}
		}

		return null;
	}

	/**
	 * Whether the picture may be framed at all: big enough, not an emoji, not opted out.
	 *
	 * @param WP_HTML_Tag_Processor $tag The <img> tag.
	 */
	private static function is_candidate( WP_HTML_Tag_Processor $tag ): bool {
		if ( ! self::has_editor_classes_only( $tag ) ) {
			return false;
		}

		return self::dimension( $tag, 'width' ) >= self::MIN_WIDTH && self::dimension( $tag, 'height' ) >= self::MIN_HEIGHT;
	}

	/**
	 * A picture inserted by URL (not from the media library) that may be framed: a web address,
	 * not an emoji or opted out, and not smaller than the minimum where its size is written down
	 * (frame.js checks the loaded size of the others).
	 *
	 * @param WP_HTML_Tag_Processor $tag The <img> tag.
	 */
	private static function is_linked_picture( WP_HTML_Tag_Processor $tag ): bool {
		$class = (string) $tag->get_attribute( 'class' );
		if ( 1 === preg_match( '/\bwp-image-\d+\b/', $class ) || '' === self::host( (string) $tag->get_attribute( 'src' ) ) || ! self::has_editor_classes_only( $tag ) ) {
			return false;
		}
		$width  = self::dimension( $tag, 'width' );
		$height = self::dimension( $tag, 'height' );

		return ( 0 === $width || $width >= self::MIN_WIDTH ) && ( 0 === $height || $height >= self::MIN_HEIGHT );
	}

	/**
	 * Whether a registered shortcode's opening tag carries an <img> or <iframe> in its attributes,
	 * read the way WordPress reads shortcodes (do_shortcode's name scan and get_shortcode_regex), at
	 * any nesting depth. Bracketed text that is not a shortcode («[UPD 2026: …») does not count.
	 *
	 * @param string $content Post content or a shortcode's enclosed content.
	 * @param int    $depth   Nesting level already searched.
	 */
	private static function has_tag_in_shortcode_attributes( string $content, int $depth = 0 ): bool {
		if ( ! str_contains( $content, '[' ) || ! function_exists( 'get_shortcode_regex' ) ) {
			return false;
		}
		// Deeper than any article nests, or a regex error: assume the worst and keep the text as is.
		if ( $depth > 8 ) {
			return 1 === preg_match( '/<(?:img|iframe)\b/i', $content );
		}
		if ( false === preg_match_all( '@\[([^<>&/\[\]\x00-\x20=]++)@', $content, $names ) ) {
			return true;
		}
		$tags = array_values( array_filter( array_unique( $names[1] ), 'shortcode_exists' ) );
		if ( array() === $tags ) {
			return false;
		}
		$count = preg_match_all( '/' . get_shortcode_regex( $tags ) . '/', $content, $found, PREG_SET_ORDER );
		if ( false === $count ) {
			return true;
		}
		foreach ( $found as $shortcode ) {
			// do_shortcode() first escapes «[ ]» inside HTML tags, so a «]» within a tag in an attribute
			// does not end it there; here such attributes end inside an unclosed tag and count too.
			if ( 1 === preg_match( '/<(?:img|iframe)\b|<[^>]*$/i', $shortcode[3] ) || ( isset( $shortcode[5] ) && self::has_tag_in_shortcode_attributes( $shortcode[5], $depth + 1 ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether every class on the picture is one the article editor sets, and it is not opted out
	 * or already decided. A picture without classes counts as the author's.
	 *
	 * @param WP_HTML_Tag_Processor $tag The <img> tag.
	 */
	private static function has_editor_classes_only( WP_HTML_Tag_Processor $tag ): bool {
		$classes = preg_split( '/\s+/', trim( (string) $tag->get_attribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY );
		foreach ( is_array( $classes ) ? $classes : array() as $class ) {
			if ( self::OPT_OUT_CLASS === $class || 1 !== preg_match( self::EDITOR_CLASSES, $class ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether an iframe address is a video player: a known host and its player path.
	 *
	 * @param string $url The iframe src.
	 */
	private static function is_video_player( string $url ): bool {
		$host = self::host( $url );
		if ( ! isset( self::VIDEO_PLAYERS[ $host ] ) ) {
			return false;
		}
		$path = wp_parse_url( str_starts_with( $url, '//' ) ? 'https:' . $url : $url, PHP_URL_PATH );

		return is_string( $path ) && 1 === preg_match( self::VIDEO_PLAYERS[ $host ], $path );
	}

	/**
	 * Lower-case host of an http(s) or protocol-relative URL without a leading «www.», '' otherwise.
	 *
	 * @param string $url URL from an attribute.
	 */
	private static function host( string $url ): string {
		if ( 1 !== preg_match( '#^(?:https?:)?//#i', $url ) ) {
			return '';
		}
		$host = wp_parse_url( str_starts_with( $url, '//' ) ? 'https:' . $url : $url, PHP_URL_HOST );

		return is_string( $host ) ? (string) preg_replace( '/^www\./', '', strtolower( $host ) ) : '';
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
	 * Plain caption text of a rendered caption box.
	 *
	 * @param string $html Rendered [caption] shortcode.
	 */
	private static function caption_text( string $html ): string {
		if ( 1 !== preg_match( '#<(figcaption|p)\b[^>]*\bwp-caption-text\b[^>]*>(.*?)</\1>#is', $html, $match ) ) {
			return '';
		}

		return trim( html_entity_decode( wp_strip_all_tags( $match[2] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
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
