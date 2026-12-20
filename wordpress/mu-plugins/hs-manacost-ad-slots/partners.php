<?php
/**
 * Advertising slots: admin control over the partners built into the site code —
 * the Playerok and Sirus header slides, the banner that opens every article and
 * the site wallpaper.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Without a creative in its place the built-in partner stays exactly as before.
 * A live creative replaces its link, picture and label; a scheduled one keeps
 * the partner until it starts; a creative that is switched off or has ended
 * hides the partner (the wallpaper keeps its artwork).
 *
 * @phpstan-import-type Creative from HS_Ad_Slots_Model
 */
final class HS_Ad_Slots_Partners {

	/** Partner placement keys and their admin places. */
	public const ITEMS = array(
		'primary'   => 'header_1',
		'secondary' => 'header_2',
		'opening'   => 'article_top',
	);

	/** Stable counter ids outside the nine-digit managed click route range. */
	public const BUILTIN_IDS = array(
		'header_1'    => 1000000001,
		'header_2'    => 1000000002,
		'article_top' => 1000000003,
		'branding'    => 1000000004,
	);

	/** First-party picture route of managed partner creatives. */
	public const MEDIA_BASE = 'site-media/mark';

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'manacost_partner_item', array( self::class, 'item' ), 10, 2 );
		add_filter( 'manacost_partner_wallpaper', array( self::class, 'wallpaper' ) );
	}

	/**
	 * Header slide or article opening banner.
	 *
	 * @param mixed $item Built-in values.
	 * @param mixed $key  primary, secondary or opening.
	 * @return mixed
	 */
	public static function item( $item, $key = '' ) {
		$slot = is_string( $key ) ? ( self::ITEMS[ $key ] ?? '' ) : '';
		if ( '' === $slot || ! is_array( $item ) ) {
			return $item;
		}
		$creative = self::creative( $slot );
		if ( false === $creative ) {
			if ( ! HS_Ad_Slots_Preview::active() ) {
				$item['id']   = self::BUILTIN_IDS[ $slot ];
				$item['href'] = '/' . HS_Ad_Slots_Route::CLICK_BASE . '/' . $item['id'] . '/';
			}
			return $item;
		}
		if ( null === $creative ) {
			return null;
		}
		$item['name']  = '' !== $creative['advertiser'] ? $creative['advertiser'] : $item['name'];
		$item['link']  = $creative['link'];
		$item['href']  = HS_Ad_Slots_Render::click_url( $creative );
		$item['alt']   = '' !== $creative['alt'] ? $creative['alt'] : $item['name'];
		$item['label'] = '';
		$item['id']    = $creative['id'];
		$src           = self::picture( $creative );
		if ( '' !== $src ) {
			$item['src'] = $src;
			if ( self::has_mobile_artwork() ) {
				$webp = self::webp( $creative );
				if ( '' !== $webp ) {
					$version      = implode( '-', array( $creative['updated'], $creative['image_id'], filemtime( $webp ), filesize( $webp ) ) );
					$item['webp'] = home_url( '/' . self::MEDIA_BASE . '/' . $creative['id'] . '/webp/?v=' . $version );
				}
			}
		}
		return $item;
	}

	/** Pages with a responsive partner artwork and the unchanged original fallback. */
	private static function has_mobile_artwork(): bool {
		return is_front_page() || is_singular( 'post' ) || is_singular( 'hs_deck' ) || is_category() || is_page( 'hearthstone-top-decks' )
			|| ( class_exists( 'HS_Card_Library_Page' ) && 'list' === ( HS_Card_Library_Page::route()['view'] ?? '' ) )
			|| ( class_exists( 'HS_Meta_Page' ) && '' !== HS_Meta_Page::body() )
			|| ( class_exists( 'HS_BG_Games_Page' ) && 1 === HS_BG_Games_Page::current() );
	}

	/**
	 * Use an existing local optimizer file only for a matching, unchanged partner artwork.
	 *
	 * @param array<string,mixed> $creative Managed slide.
	 * @phpstan-param Creative $creative
	 */
	public static function webp( array $creative ): string {
		if ( $creative['id'] < 1 || $creative['image_id'] < 1 || ! in_array( $creative['slot'], self::ITEMS, true ) ) {
			return '';
		}
		$file = get_attached_file( $creative['image_id'] );
		if ( ! is_string( $file ) || ! str_starts_with( $file, '/' ) || is_link( $file ) || ! is_file( $file ) || ! is_readable( $file ) ) {
			return '';
		}
		$webp = $file . '.webp';
		if ( is_link( $webp ) || ! is_file( $webp ) || ! is_readable( $webp )
			|| filemtime( $webp ) < filemtime( $file ) || filesize( $webp ) >= filesize( $file ) ) {
			return '';
		}

		$original  = wp_getimagesize( $file );
		$optimized = wp_getimagesize( $webp );
		return is_array( $original ) && is_array( $optimized )
			&& in_array( $original['mime'], array( 'image/jpeg', 'image/png' ), true )
			&& 'image/webp' === $optimized['mime']
			&& $original[0] === $optimized[0] && $original[1] === $optimized[1] ? $webp : '';
	}

	/**
	 * Built-in counter for a place when no saved campaign is showing in its stead.
	 *
	 * @param string $slot Placement key.
	 */
	public static function builtin_counter( string $slot ): int {
		$id = self::BUILTIN_IDS[ $slot ] ?? 0;
		if ( 0 === $id || '' === self::builtin_link( $slot ) ) {
			return 0;
		}
		$saved = HS_Ad_Slots_Model::current( $slot );
		return null === $saved || 'scheduled' === HS_Ad_Slots_Model::state( $saved ) ? $id : 0;
	}

	/**
	 * Destination of a built-in counter, including links on older cached pages.
	 *
	 * @param string $slot Placement key.
	 */
	public static function builtin_link( string $slot ): string {
		if ( 'branding' === $slot ) {
			return function_exists( 'hs_manacost_partner_wallpaper_defaults' ) ? hs_manacost_partner_wallpaper_defaults()['link'] : '';
		}
		$key = array_search( $slot, self::ITEMS, true );
		return false !== $key && class_exists( 'Manacost_Partner_Placements' )
			? Manacost_Partner_Placements::defaults()[ $key ]['link']
			: '';
	}

	/**
	 * Wallpaper artwork and the link of the page side fields.
	 *
	 * @param mixed $wallpaper Built-in values.
	 * @return mixed
	 */
	public static function wallpaper( $wallpaper ) {
		if ( ! is_array( $wallpaper ) ) {
			return $wallpaper;
		}
		$creative = self::creative( 'branding' );
		if ( false === $creative ) {
			if ( ! HS_Ad_Slots_Preview::active() && ! empty( $wallpaper['link'] ) ) {
				$wallpaper['id']   = self::BUILTIN_IDS['branding'];
				$wallpaper['link'] = '/' . HS_Ad_Slots_Route::CLICK_BASE . '/' . $wallpaper['id'] . '/';
			}
			return $wallpaper;
		}
		if ( null === $creative ) {
			return null;
		}
		$image = HS_Ad_Slots_Render::image_url( $creative );
		return array(
			'link'    => HS_Ad_Slots_Render::click_url( $creative ),
			'label'   => 'Реклама — откроется в новой вкладке',
			'image'   => $image,
			'compact' => $creative['image_id'] > 0 ? HS_Ad_Slots_Render::image_url( $creative, 'medium_large' ) : ( $creative['src_compact'] ?? $image ),
			'id'      => $creative['id'],
		);
	}

	/**
	 * Built-in partner of a place, for the admin screens.
	 *
	 * @param string $slot Slot key.
	 * @return array{advertiser: string, link: string, image: string}|null
	 */
	public static function builtin( string $slot ): ?array {
		if ( 'branding' === $slot ) {
			if ( ! function_exists( 'hs_manacost_partner_wallpaper_defaults' ) ) {
				return null;
			}
			$wallpaper = hs_manacost_partner_wallpaper_defaults();
			return array(
				'advertiser' => 'Sirus',
				'link'       => $wallpaper['link'],
				'image'      => self::theme_wallpaper(),
			);
		}
		$key = array_search( $slot, self::ITEMS, true );
		if ( false === $key || ! class_exists( 'Manacost_Partner_Placements' ) ) {
			return null;
		}
		$item = Manacost_Partner_Placements::defaults()[ $key ];
		return array(
			'advertiser' => $item['name'],
			'link'       => $item['link'],
			'image'      => home_url( $item['src'] ),
		);
	}

	/**
	 * Preview of the wallpaper set in the theme options, for the admin screens.
	 */
	private static function theme_wallpaper(): string {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'name'           => 'neverest_manacost_wallpaper_2400x1500',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$id  = isset( $ids[0] ) ? (int) $ids[0] : 0;
		if ( $id > 0 ) {
			return (string) wp_get_attachment_image_url( $id, 'medium_large' );
		}
		// Otherwise the background picked in the Newspaper options, which the site shows.
		$theme = get_option( 'td_011' );
		$image = is_array( $theme ) && isset( $theme['tds_site_background_image'] ) && is_string( $theme['tds_site_background_image'] ) ? $theme['tds_site_background_image'] : '';
		return '' !== $image ? (string) esc_url_raw( $image ) : '';
	}

	/**
	 * First-party picture URL of a managed creative, versioned by its last change.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	public static function picture( array $creative ): string {
		if ( $creative['image_id'] < 1 ) {
			return $creative['src'] ?? '';
		}
		$file = get_attached_file( $creative['image_id'] );
		if ( $creative['id'] < 1 || ! is_string( $file ) || ! is_readable( $file ) ) {
			// Offloaded media has no local file: link the attachment itself instead of a redirect.
			return HS_Ad_Slots_Render::image_url( $creative );
		}
		return home_url( '/' . self::MEDIA_BASE . '/' . $creative['id'] . '/?v=' . $creative['updated'] );
	}

	/**
	 * Creative for a built-in place: false keeps the partner, null hides it.
	 *
	 * @param string $slot Slot key.
	 * @return Creative|false|null
	 */
	private static function creative( string $slot ) {
		$creative = HS_Ad_Slots_Render::creative( $slot );
		if ( null !== $creative ) {
			return $creative;
		}
		$stored = HS_Ad_Slots_Model::current( $slot );
		// A replacement scheduled for later keeps the current partner until it starts.
		if ( HS_Ad_Slots_Preview::active() || null === $stored || 'scheduled' === HS_Ad_Slots_Model::state( $stored ) ) {
			return false;
		}
		return null;
	}
}
