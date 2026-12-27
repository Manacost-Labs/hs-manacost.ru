<?php
/**
 * Plugin Name: HS Lost Images
 * Description: Many pictures of the 2014–2020 articles no longer exist in any storage. On public pages a lost cover gives way to the art of the sections, a lost thumbnail to a dark plate, and a lost picture in the text is hidden together with the wrapper it leaves empty.
 * Version: 1.0.0
 * Author: Manacost
 *
 * The server cannot tell which files are gone: after the upload to S3 a local copy is deleted on purpose, and no table
 * remembers what was lost before that. The browser checks our uploads for a 404. For an external picture in the
 * text only a 404 or 410 disclosed by the original image request counts. No probes or retries go to another host.
 * A picture that failed for another reason stays as it is. The article text in the database is never changed, and an
 * editor still sees every lost picture in the editor and in the preview.
 *
 * What lost-images.js does with a picture that is gone:
 * - for uploads first tries another file of the same picture: `src` instead of a lost `srcset` size, the original instead of a
 *   lost «-300x200» copy;
 * - the cover of an article becomes the art that rubrics without their own picture have, under the same shade for the
 *   white title and in the same box, so nothing moves; a thumbnail in a list becomes the navy plate of articles without
 *   a cover;
 * - in the text the picture is hidden with its caption and the link, paragraph, table row or note box around it, as long
 *   as nothing else is there; a caption that is a sentence, an address, a long text or the code of a deck stays, and
 *   so does the target of a link from the contents and a row beside a tall cell; a slider goes when all its pictures are
 *   lost; a spoiler, tab or slide with nothing else inside says «Картинка не сохранилась».
 *
 * Advertising is left to its own modules.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Prints the script and its few rules before the first picture of a public page. */
final class HS_Lost_Images {
	/** Mentioned in the first line of the script, so optimizers can recognise it. */
	private const MARKER = 'hs-lost-images';

	/** Optimizers that would postpone the script until the first pictures have already failed. */
	private const OPTIMIZER_HOOKS = array(
		'rocket_delay_js_exclusions',
		'rocket_excluded_inline_js_content',
		'rocket_exclude_defer_js',
		'perfmatters_delay_js_exclusions',
		'perfmatters_defer_js_exclusions',
		'perfmatters_minify_js_exclusions',
	);

	/** Register hooks. */
	public static function register(): void {
		// Inline and first: the browser reports a failed picture only once.
		add_action( 'wp_head', array( self::class, 'render' ), 2 );
		foreach ( self::OPTIMIZER_HOOKS as $hook ) {
			add_filter( $hook, array( self::class, 'exclude_from_optimizers' ) );
		}
	}

	/** Print the script and the rules on public pages; editors keep seeing lost pictures in the preview. */
	public static function render(): void {
		if ( is_admin() || is_feed() || is_preview() || is_robots() || is_trackback() || is_embed() ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Immutable local asset; a request for it would come after the first pictures.
		$script = file_get_contents( __DIR__ . '/hs-lost-images/lost-images.js' );
		if ( false === $script ) {
			return;
		}
		$art = wp_make_link_relative( plugin_dir_url( __FILE__ ) ) . 'hs-manacost-category-archive/art/heroes-';
		// A gallery of one column has its captions over the pictures: without a picture the caption gets a place of its own.
		// Another file may have taken the name of a lost cover: the header keeps the size the cover was registered with.
		?>
		<style id="hs-lost-images-css">
			.hs-lost { display: none !important; }
			.hs-lost-note { margin: 0; font-size: 14px; opacity: .75; }
			.gallery-item:has(.hs-lost) > .gallery-caption { position: static; }
			img.hs-lost-thumb { background: linear-gradient(135deg, #0d3c5b, #072035); }
			img.hs-lost-cover { background: linear-gradient(0deg, rgba(0, 20, 36, .85), rgba(0, 20, 36, .35) 50%, rgba(0, 20, 36, 0)), #072035 url("<?php echo esc_url( $art . '1676.webp' ); ?>") center / cover; }
			@media (max-width: 767px) { img.hs-lost-cover { background: #072035 url("<?php echo esc_url( $art . '838.webp' ); ?>") center / cover; } }
			@media (min-width: 768px) { .td-post-featured-image .entry-thumb { aspect-ratio: attr(width type(<number>)) / attr(height type(<number>)); object-fit: cover; } }
		</style>
		<?php
		wp_print_inline_script_tag( $script, array( 'id' => 'hs-lost-images-js' ) );
	}

	/**
	 * Keep the script where it is printed.
	 *
	 * @param mixed $exclusions Existing optimizer exclusions.
	 * @return string[]
	 */
	public static function exclude_from_optimizers( $exclusions ): array {
		$exclusions = is_array( $exclusions ) ? $exclusions : array();
		return array_values( array_unique( array_merge( $exclusions, array( self::MARKER ) ) ) );
	}
}

HS_Lost_Images::register();
