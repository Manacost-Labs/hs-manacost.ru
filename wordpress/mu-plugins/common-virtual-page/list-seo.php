<?php
/**
 * Metadata for public lists with a category banner.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Install filters only after the current virtual route has been resolved. */
trait HS_Virtual_List_Seo {
	/**
	 * Register page metadata, preserving site indexing restrictions.
	 *
	 * @param string                $title Title.
	 * @param string                $description Search description.
	 * @param string                $canonical Absolute canonical URL.
	 * @param string                $image Absolute banner URL.
	 * @param bool                  $noindex Empty or filtered.
	 * @param array{0: int, 1: int} $size Width and height of the banner file.
	 */
	private static function list_meta( string $title, string $description, string $canonical, string $image, bool $noindex, array $size = array( 1680, 455 ) ): void {
		foreach ( array( 'indexpilot_title', 'aioseo_title', 'pre_get_document_title' ) as $hook ) {
			add_filter( $hook, static fn(): string => $title, 1000 );
		}
		foreach ( array( 'indexpilot_description', 'aioseo_description' ) as $hook ) {
			add_filter( $hook, static fn(): string => $description, 1000 );
		}
		foreach ( array( 'indexpilot_canonical', 'indexpilot_own_url', 'aioseo_canonical_url' ) as $hook ) {
			add_filter( $hook, static fn(): string => $canonical, 20 );
		}
		self::robots( $noindex );
		self::social( $title, $description, $canonical, $image, $size );
	}

	/**
	 * Preserve the staging and mirror restrictions.
	 *
	 * @param bool $noindex Empty or filtered list.
	 */
	private static function robots( bool $noindex ): void {
		$host   = wp_parse_url( home_url(), PHP_URL_HOST );
		$hidden = '0' === (string) get_option( 'blog_public', '1' ) || 'test.hs-manacost.ru' === $host;
		if ( ! $hidden && ! $noindex && 'hs-manacost.com' !== $host ) {
			return;
		}
		$words = $hidden ? array( 'noindex', 'nofollow', 'noarchive' ) : array( 'noindex', 'follow' );
		add_filter( 'indexpilot_robots', static fn(): array => $words, 1000 );
		add_filter( 'wp_robots', static fn(): array => array_fill_keys( $words, true ), 1000 );
		add_filter( 'aioseo_robots_meta', static fn(): array => array_combine( $words, $words ), 1000 );
	}

	/**
	 * IndexPilot uses home page social tags on virtual lists. Replace only those tags.
	 *
	 * @param string                $title Page title.
	 * @param string                $description Search description.
	 * @param string                $canonical Public URL.
	 * @param string                $image Absolute banner URL.
	 * @param array{0: int, 1: int} $size Width and height of the banner file.
	 */
	private static function social( string $title, string $description, string $canonical, string $image, array $size ): void {
		$tags = array(
			'og:title'            => $title,
			'og:description'      => $description,
			'og:url'              => $canonical,
			'og:type'             => 'website',
			'og:image'            => $image,
			'og:image:secure_url' => $image,
			'og:image:width'      => (string) $size[0],
			'og:image:height'     => (string) $size[1],
			'og:image:alt'        => $title,
			'twitter:title'       => $title,
			'twitter:description' => $description,
			'twitter:image'       => $image,
			'twitter:card'        => 'summary_large_image',
		);
		add_action(
			'wp_head',
			static function (): void {
				ob_start();
			},
			PHP_INT_MIN + 1
		);
		add_action(
			'wp_head',
			static function () use ( $tags ): void {
				$html = (string) ob_get_clean();
				$html = preg_replace( '/<meta\s+(?:property|name)=["\'](?:' . implode( '|', array_keys( $tags ) ) . ')["\'][^>]*>/i', '', $html );
				echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- original WordPress head with replaced tags removed.
				foreach ( $tags as $key => $value ) {
					$attribute = str_starts_with( $key, 'og:' ) ? 'property' : 'name';
					printf( '<meta %s="%s" content="%s">' . "\n", esc_attr( $attribute ), esc_attr( $key ), esc_attr( $value ) );
				}
			},
			PHP_INT_MAX - 1
		);
	}
}
