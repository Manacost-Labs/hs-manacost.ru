<?php
/**
 * Verified card images in older guides.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Keep all replacements scoped to the article and exact historical uploads. */
final class HS_Manacost_Archive_Cards {
	private const PROXY = '~^http://nbzs23lbnzqwg33toqxhe5i\.cmle\.ru/wp-content/uploads/(2015/(?:02|05|08)/[^/?#\s]+)$~D';

	private const ICONS = array(
		'2015/05/Paladinicon.png' => 10615,
		'2015/05/hunter_4.png'    => 10611,
	);

	/** Full paths as linked in each article, with their WordPress attachment IDs. */
	public const LINKS = array(
		20501 => array(
			'2015/02/Доктор-Бум.png'           => 1116,
			'2015/02/Ноздорму.png'             => 243,
			'2015/02/Хранитель-истории-Чо.png' => 317,
			'2015/02/EX1_557.png'              => 337,
			'2015/08/fine.png'                 => 14312,
		),
		21867 => self::ICONS + array( '2015/08/fine.png' => 14312 ),
		22287 => self::ICONS,
	);

	/** Printed cards identified by their attachment names in the 2015 guide. */
	private const LIBRARY = array(
		317 => 'EX1_100',
		337 => 'EX1_557',
	);

	/** Remove failed WordPress candidates only on the confirmed proxy image. */
	private const SIZES = array(
		337   => array(
			'2015/02/EX1_557.png'         => '',
			'2015/02/EX1_557-198x300.png' => '',
			'2015/02/EX1_557-236x357.png' => '',
		),
		14312 => array( '2015/08/fine-198x61.png' => '' ),
		10615 => array(
			'2015/05/Paladinicon-198x198.png' => '',
			'2015/05/Paladinicon-210x210.png' => '',
		),
		10611 => array(
			'2015/05/hunter_4-198x198.png' => '',
			'2015/05/hunter_4-210x210.png' => '',
		),
	);

	/** The original PNGs of attachments 29718, 30552 and 32389 are still public. */
	public const MISSING = array(
		34363 => array(
			'2016/02/мастер-брони-198x300.png'    => '2016/02/мастер-брони.png',
			'2016/02/мастер-брони-277x420.png'    => '2016/02/мастер-брони.png',
			'2016/03/огненная-секира-198x300.png' => '2016/03/огненная-секира.png',
			'2016/03/огненная-секира-277x420.png' => '2016/03/огненная-секира.png',
			'2016/04/cthun-ru-ru-198x281.png'     => '2016/04/cthun-ru-ru.png',
			'2016/04/cthun-ru-ru-212x300.png'     => '2016/04/cthun-ru-ru.png',
		),
	);

	/**
	 * Accept raw and percent-encoded filenames under the exact former proxy.
	 *
	 * @param mixed $url HTML attribute value.
	 */
	private static function proxy_file( $url ): string {
		return is_string( $url ) && preg_match( self::PROXY, $url, $parts ) ? rawurldecode( $parts[1] ) : '';
	}

	/**
	 * Only replace a link when the enclosed image confirms the file and attachment.
	 * Return to the link so the normal pass still processes responsive sizes.
	 *
	 * @param WP_HTML_Tag_Processor $tags  Current anchor.
	 * @param array<string,int>     $links Confirmed files for this article.
	 * @return array<string,string> Unavailable candidates for the immediately following image.
	 */
	public static function repair_link( WP_HTML_Tag_Processor $tags, array $links ): array {
		$file = self::proxy_file( $tags->get_attribute( 'href' ) );
		$id   = $links[ $file ] ?? 0;
		if ( ! $id || ! $tags->set_bookmark( 'proxy_link' ) ) {
			return array();
		}

		$matched = $tags->next_tag( array( 'tag_closers' => 'visit' ) ) && 'IMG' === $tags->get_tag()
			&& $tags->has_class( 'wp-image-' . $id ) && self::repair_image( $tags, $file, $id );
		$back    = $tags->seek( 'proxy_link' );
		$tags->release_bookmark( 'proxy_link' );
		if ( ! $back || ! $matched ) {
			return array();
		}

		if ( 243 === $id ) {
			// Only the Nozdormu thumbnail survived.
			$tags->remove_attribute( 'href' );
		} else {
			$url = isset( self::LIBRARY[ $id ] ) ? HS_Card_Renders::url( self::LIBRARY[ $id ], 0 ) : '/wp-content/uploads/' . $file;
			$tags->set_attribute( 'href', $url );
		}
		return self::SIZES[ $id ] ?? array();
	}

	/**
	 * Keep lazy placeholders and editorial alt text. Identify library artwork separately.
	 *
	 * @param WP_HTML_Tag_Processor $tags Current image.
	 * @param string                $file Linked upload.
	 * @param int                   $id   Attachment ID.
	 */
	private static function repair_image( WP_HTML_Tag_Processor $tags, string $file, int $id ): bool {
		$card = self::LIBRARY[ $id ] ?? '';
		if ( $card || 243 === $id ) {
			$file = substr( $file, 0, -4 ) . '-198x300.png';
		}
		$target = $card ? HS_Card_Renders::url( $card, 512 ) : '/wp-content/uploads/' . $file;
		if ( '' === $target ) {
			return false;
		}
		$matched = false;
		foreach ( array( 'src', 'data-lazy-src', 'data-src' ) as $attribute ) {
			if ( self::proxy_file( $tags->get_attribute( $attribute ) ) === $file ) {
				$tags->set_attribute( $attribute, $target );
				$matched = true;
			}
		}
		if ( $card && $matched ) {
			$tags->set_attribute( 'title', 'Изображение из библиотеки карт' );
		}
		return $matched;
	}
}
