<?php
/**
 * Markup of the authors page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cards of guests and a compact list of the staff; covers, avatars and section titles are the common ones.
 *
 * @phpstan-import-type AuthorsView from HS_Authors_Data
 * @phpstan-import-type AuthorPost from HS_Authors_Data
 * @phpstan-import-type Guest from HS_Authors_Data
 * @phpstan-import-type Staff from HS_Authors_Data
 */
final class HS_Authors_Render {

	private const ICONS = array(
		'telegram' => array( 'Telegram', '<path d="M21.4 3.6 2.9 10.7c-1.3.5-1.3 1.2-.2 1.6l4.7 1.5 1.8 5.6c.2.6.1.9.8.9.5 0 .8-.2 1.1-.6l2.6-2.5 5.4 4c1 .5 1.7.3 1.9-.9l3.5-16.4c.4-1.4-.5-2-1.5-1.5Z"/>' ),
		'twitch'   => array( 'Twitch', '<path fill-rule="evenodd" d="M4.3 2 2 5.4v14.1h5.1V22h3l2.5-2.5h3.9L22 14V2H4.3Zm15.7 11-3.1 3.1h-4.7l-2.6 2.6v-2.6H5.5V4H20v9Zm-4.5-6.2h-2V12h2V6.8Zm-5 0h-2V12h2V6.8Z"/>' ),
		'youtube'  => array( 'YouTube', '<path fill-rule="evenodd" d="M22.5 6.7a2.8 2.8 0 0 0-2-2C18.8 4.3 12 4.3 12 4.3s-6.8 0-8.5.4a2.8 2.8 0 0 0-2 2C1 8.4 1 12 1 12s0 3.6.5 5.3a2.8 2.8 0 0 0 2 2c1.7.4 8.5.4 8.5.4s6.8 0 8.5-.4a2.8 2.8 0 0 0 2-2c.5-1.7.5-5.3.5-5.3s0-3.6-.5-5.3ZM9.8 15.4V8.6l5.8 3.4-5.8 3.4Z"/>' ),
		'vk'       => array( 'VK', '<path d="M12.9 18.3C5.9 18.3 1.9 13.5 1.7 5.6h3.5c.1 5.8 2.7 8.3 4.7 8.8V5.6h3.3v5c2-.2 4.1-2.5 4.8-5h3.3c-.5 3-2.8 5.3-4.4 6.3 1.6.8 4.2 2.8 5.2 6.4h-3.6c-.8-2.4-2.7-4.3-5.3-4.6v4.6h-.3Z"/>' ),
	);

	/**
	 * Page body between the site header and footer.
	 *
	 * @param array<string, mixed> $view Authors.
	 * @phpstan-param AuthorsView $view
	 */
	public static function page( array $view ): string {
		$html = HS_Archetypes_Render::section_head( 'Авторы Манакоста', 'authors', HS_Authors_Seo::TRAIL, 'Стримеры и топ-игроки, которые пишут гайды для сайта' )
			. '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<div id="hs-authors">';
		if ( $view['guests'] ) {
			$html .= '<ul class="hs-au-guests">';
			foreach ( $view['guests'] as $index => $guest ) {
				$html .= self::guest( $guest, $index < 3 );
			}
			$html .= '</ul>';
		}
		if ( $view['staff'] ) {
			$html .= HS_Tool_Controls::section( 'Редакция' ) . '<ul class="hs-au-staff">' . implode( '', array_map( array( self::class, 'member' ), $view['staff'] ) ) . '</ul>';
		}
		if ( ! $view['guests'] && ! $view['staff'] ) {
			$html .= '<p>Авторов пока нет.</p>';
		}
		return $html . '</div></div></div></div></div>';
	}

	/**
	 * Card of a guest.
	 *
	 * @param array<string, mixed> $guest Guest.
	 * @param bool                 $eager First row.
	 * @phpstan-param Guest $guest
	 */
	private static function guest( array $guest, bool $eager ): string {
		$art   = HS_Category_Archive::shared_art( $guest['art'], HS_Archetypes_Render::category_base() );
		$text  = HS_Card_Image::avatar( $guest['photo'], $guest['name'], 76 )
			. '<div class="hs-au-name"><h2>' . esc_html( $guest['name'] ) . '</h2>' . ( '' === $guest['title'] ? '' : '<small>' . esc_html( $guest['title'] ) . '</small>' ) . '</div>';
		$links = '';
		foreach ( self::ICONS as $network => list( $label, $path ) ) {
			if ( isset( $guest['links'][ $network ] ) ) {
				$links .= '<a href="' . esc_url( $guest['links'][ $network ] ) . '" target="_blank" rel="nofollow noopener" aria-label="' . esc_attr( $guest['name'] . ' — ' . $label ) . '" title="' . esc_attr( $label ) . '">'
					. '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true" focusable="false">' . $path . '</svg></a>';
			}
		}
		return '<li>' . HS_Tool_Controls::cover( (string) $art['src'], $text, $guest['url'], '', $eager )
			. ( '' === $guest['bio'] ? '' : '<p class="hs-au-bio">' . esc_html( $guest['bio'] ) . '</p>' )
			. self::latest( $guest['post'] )
			. '<div class="hs-au-more"><a href="' . esc_url( $guest['url'] ) . '">' . esc_html( ( 1 === $guest['total'] ? '' : 'Все ' ) . self::count( $guest['total'] ) ) . '</a>' . $links . '</div></li>';
	}

	/**
	 * Latest article with its small cover.
	 *
	 * @param array{id: int, title: string, url: string, image: string, time: int} $post Article.
	 */
	private static function latest( array $post ): string {
		$image = '' === $post['image'] ? '' : '<img src="' . esc_url( $post['image'] ) . '" width="104" height="56" alt="" loading="lazy" decoding="async">';
		return '<a class="hs-au-post" href="' . esc_url( $post['url'] ) . '">' . $image . '<span><b>' . esc_html( $post['title'] ) . '</b>'
			. '<time datetime="' . esc_attr( gmdate( 'Y-m-d', $post['time'] ) ) . '">' . esc_html( self::date( $post['time'] ) ) . '</time></span></a>';
	}

	/**
	 * Editor or staff writer.
	 *
	 * @param array<string, mixed> $member Member.
	 * @phpstan-param Staff $member
	 */
	private static function member( array $member ): string {
		return '<li>' . HS_Card_Image::avatar( $member['photo'], $member['name'], 56 )
			. '<div><h3><a href="' . esc_url( $member['url'] ) . '">' . esc_html( $member['name'] ) . '</a></h3><small>' . esc_html( self::count( $member['total'] ) ) . '</small>'
			. '<a href="' . esc_url( $member['post']['url'] ) . '">' . esc_html( $member['post']['title'] ) . '</a></div></li>';
	}

	/**
	 * Article count in words.
	 *
	 * @param int $total Articles.
	 */
	private static function count( int $total ): string {
		return HS_Archetypes_Render::number( $total ) . ' ' . HS_Archetypes_Render::plural( $total, 'статья', 'статьи', 'статей' );
	}

	/**
	 * Date of an article; the year only when it is not the current one.
	 *
	 * @param int $time Unix time.
	 */
	private static function date( int $time ): string {
		return (string) wp_date( wp_date( 'Y', $time ) === wp_date( 'Y' ) ? 'j F' : 'j F Y', $time );
	}
}
