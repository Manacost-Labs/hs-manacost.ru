<?php
/**
 * Advertising slots: the main admin screen with every place at a glance.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Header slides and the article banner are shown at full width, the way the
 * site shows them; the wallpaper as a small picture; other places as cards.
 *
 * @phpstan-import-type Creative from HS_Ad_Slots_Model
 * @phpstan-import-type SlotDef from HS_Ad_Slots_Catalog
 */
final class HS_Ad_Slots_Admin_Board {

	/** Banner places at the top of the screen and their short names. */
	public const BANNERS = array(
		'header_1'    => 'Слайд 1',
		'header_2'    => 'Слайд 2',
		'header'      => 'Слайд 3',
		'article_top' => 'Баннер над текстом статьи',
	);

	/** Header carousel slides in the order the site shows them. */
	private const SLIDES = array( 'header_1', 'header_2', 'header' );

	/** Groups of the other places. */
	private const GROUPS = array(
		'articles'   => 'В статьях',
		'decks'      => 'В колодах',
		'sections'   => 'В рубриках, ленте сайта и Арене',
		'everywhere' => 'На всех страницах',
	);

	/**
	 * The whole screen.
	 *
	 * @param string $state Status flag.
	 */
	public static function overview( string $state ): void {
		$store = HS_Ad_Slots_Model::store();
		$ids   = array_map( static fn( array $c ): int => $c['id'], array_values( $store['slots'] ) );
		$month = HS_Ad_Slots_Stats::totals( $ids, 30 );
		echo '<h1>Рекламные места</h1>';
		HS_Ad_Slots_Admin_View::notice( $state );
		printf(
			'<p class="hs-ad-board__intro">Здесь вся реклама сайта. Чтобы поменять картинку или ссылку, нажмите «Изменить». <a href="%s" target="_blank" rel="noopener">Пробная страница со всеми местами ↗</a></p>',
			esc_url( HS_Ad_Slots_Route::trial_url() )
		);

		self::header( $store['slots'] );
		foreach ( self::SLIDES as $slot ) {
			self::banner( $slot, $store['slots'][ $slot ] ?? null, $month );
		}
		echo '<h2 class="hs-ad-board__title">Начало статьи</h2><p class="hs-ad-board__hint">Баннер над текстом каждой статьи.</p>';
		self::banner( 'article_top', $store['slots']['article_top'] ?? null, $month );
		echo '<h2 class="hs-ad-board__title">Фон сайта</h2><p class="hs-ad-board__hint">Картинка по бокам страницы на компьютере. Клик по полям открывает ссылку.</p>';
		self::banner( 'branding', $store['slots']['branding'] ?? null, $month );

		echo '<h2 class="hs-ad-board__title">Другие места</h2><p class="hs-ad-board__hint">Пока место свободно, на сайте его не видно.</p>';
		foreach ( self::GROUPS as $group => $label ) {
			echo '<h3 class="hs-ad-board__group">' . esc_html( $label ) . '</h3><div class="hs-ad-board__cards">';
			foreach ( HS_Ad_Slots_Catalog::all() as $slot => $def ) {
				if ( $def['group'] === $group && ! isset( self::BANNERS[ $slot ] ) && 'branding' !== $slot ) {
					self::card( $slot, $def, $store['slots'][ $slot ] ?? null, $month );
				}
			}
			echo '</div>';
		}
	}

	/**
	 * Header carousel as visitors see it: slides in turn, their links and the delay.
	 *
	 * @param array<string, mixed> $saved Saved creatives by slot.
	 * @phpstan-param array<string, Creative> $saved
	 */
	private static function header( array $saved ): void {
		$slides = array();
		foreach ( self::SLIDES as $index => $slot ) {
			$now = self::now( $slot, $saved[ $slot ] ?? null );
			if ( 'live' === $now['state'] && '' !== $now['image'] ) {
				$slides[] = array( 'number' => $index + 1 ) + $now;
			}
		}
		$seconds = HS_Ad_Slots_Model::rotation();
		echo '<h2 class="hs-ad-board__title">Шапка сайта</h2>';
		echo '<section class="hs-ad-board__carousel" data-hs-carousel data-interval="' . esc_attr( (string) ( $seconds * 1000 ) ) . '">';
		echo '<div class="hs-ad-board__row"><strong class="hs-ad-board__name">Так карусель рядом с логотипом крутится на сайте</strong></div>';
		if ( array() === $slides ) {
			echo '<div class="hs-ad-board__picture is-empty">Сейчас в шапке нет баннеров</div>';
		} else {
			echo '<div class="hs-ad-board__stage">';
			foreach ( $slides as $i => $slide ) {
				echo '<img class="hs-ad-board__slide' . ( 0 === $i ? ' is-active' : '' ) . '" src="' . esc_url( $slide['image'] ) . '" alt="' . esc_attr( 'Слайд ' . $slide['number'] ) . '">';
			}
			echo '</div><div class="hs-ad-board__progress" aria-hidden="true"><i></i></div><ol class="hs-ad-board__order">';
			foreach ( $slides as $i => $slide ) {
				printf(
					'<li class="%1$s"><button type="button" data-index="%2$d"><b>%3$d</b> %4$s</button> <span>%5$s</span></li>',
					0 === $i ? 'is-active' : '',
					(int) $i,
					(int) $slide['number'],
					esc_html( '' !== $slide['name'] ? $slide['name'] : 'Слайд ' . $slide['number'] ),
					esc_html( (string) preg_replace( '#^https?://(www\.)?#', '', $slide['link'] ) )
				);
			}
			echo '</ol>';
		}
		printf( '<form method="post" action="%s" class="hs-ad-board__speed">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="' . esc_attr( HS_Ad_Slots_Admin::ROTATION ) . '">';
		wp_nonce_field( HS_Ad_Slots_Admin::ROTATION );
		echo '<label for="hs-ad-seconds">Менять баннер каждые</label> <input type="number" id="hs-ad-seconds" name="seconds" min="3" max="30" step="1" required value="' . esc_attr( (string) $seconds ) . '"> <span>секунд</span> <button type="submit" class="button">Сохранить</button></form>';
		echo '<p class="hs-ad-board__hint">' . esc_html( self::rotation_text( count( $slides ), $seconds ) ) . '</p></section>';
		echo '<p class="hs-ad-board__hint">Слайды по порядку. Чтобы поменять картинку или ссылку, нажмите «Изменить». Пустой слайд на сайте не показывается.</p>';
	}

	/**
	 * Plain description of the rotation.
	 *
	 * @param int $count   Slides on the site.
	 * @param int $seconds Seconds per slide.
	 */
	private static function rotation_text( int $count, int $seconds ): string {
		if ( $count < 2 ) {
			return 'Пока в шапке один баннер или меньше, карусель стоит на месте.';
		}
		return sprintf(
			'%1$d баннера по кругу: каждый виден %2$d с, полный круг %3$d с. Смена плавная, около 0,7 с. Пока посетитель держит мышь над баннером, карусель стоит.',
			$count,
			$seconds,
			$count * $seconds
		);
	}

	/**
	 * What a place shows now: picture, link and state.
	 *
	 * @param string                    $slot     Slot key.
	 * @param array<string, mixed>|null $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 * @return array{state: string, image: string, link: string, name: string}
	 */
	public static function now( string $slot, ?array $creative ): array {
		$builtin = HS_Ad_Slots_Partners::builtin( $slot );
		$state   = null === $creative ? ( null === $builtin ? 'empty' : 'live' ) : HS_Ad_Slots_Model::state( $creative );
		$image   = null !== $creative && $creative['image_id'] > 0 ? (string) wp_get_attachment_image_url( $creative['image_id'], 'branding' === $slot ? 'medium_large' : 'full' ) : ( $builtin['image'] ?? '' );
		$link    = null !== $creative ? $creative['link'] : ( $builtin['link'] ?? '' );
		return array(
			'state' => $state,
			'image' => $image,
			'link'  => $link,
			'name'  => null !== $creative ? HS_Ad_Slots_Model::site_name( $link ) : ( $builtin['advertiser'] ?? '' ),
		);
	}

	/**
	 * Full-width banner place.
	 *
	 * @param string                                     $slot     Slot key.
	 * @param array<string, mixed>|null                  $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 * @param array<int, array{views: int, clicks: int}> $month    30-day totals.
	 */
	private static function banner( string $slot, ?array $creative, array $month ): void {
		$now   = self::now( $slot, $creative );
		$name  = implode( ' · ', array_filter( array( self::BANNERS[ $slot ] ?? '', $now['name'] ) ) );
		$class = 'branding' === $slot ? ' is-wallpaper' : '';
		echo '<section class="hs-ad-board__banner' . esc_attr( $class ) . '">';
		echo '<div class="hs-ad-board__row"><strong class="hs-ad-board__name">' . esc_html( $name ) . '</strong>' . self::pill( $now['state'], $creative ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in pill().
		if ( 'branding' === $slot ) {
			self::wallpaper( $now['image'] );
		} else {
			echo '' !== $now['image']
				? '<img class="hs-ad-board__picture" src="' . esc_url( $now['image'] ) . '" alt="" loading="lazy">'
				: '<div class="hs-ad-board__picture is-empty">Здесь пока ничего нет</div>';
		}
		echo '<div class="hs-ad-board__row">';
		self::link( $now['link'] );
		self::numbers( $slot, $creative, $month );
		$def = HS_Ad_Slots_Catalog::get( $slot );
		echo '<span class="hs-ad-board__actions hs-ad-board__edit">' . ( null !== $def ? self::copy_button( $def ) : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in copy_button().
		printf( '<a class="button button-primary" href="%s">%s</a></span>', esc_url( HS_Ad_Slots_Admin::url( $slot ) ), esc_html( 'empty' === $now['state'] ? 'Поставить рекламу' : 'Изменить' ) );
		echo '</div></section>';
	}

	/**
	 * Wallpaper as a small site: the art on the sides and the page in the middle.
	 *
	 * @param string $image Wallpaper picture.
	 */
	private static function wallpaper( string $image ): void {
		if ( '' === $image ) {
			echo '<div class="hs-ad-board__picture is-empty">Фон не найден: загрузите картинку в «Изменить»</div>';
			return;
		}
		echo '<div class="hs-ad-board__wall" style="background-image:url(&quot;' . esc_url( $image ) . '&quot;)" role="img" aria-label="Фон сайта">'
			. '<span class="hs-ad-board__page" aria-hidden="true"><i></i><i></i><i></i><i></i></span></div>';
	}

	/**
	 * Card of a place that is not a banner.
	 *
	 * @param string                                     $slot     Slot key.
	 * @param array<string, mixed>                       $def      Slot definition.
	 * @phpstan-param SlotDef $def
	 * @param array<string, mixed>|null                  $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 * @param array<int, array{views: int, clicks: int}> $month    30-day totals.
	 */
	private static function card( string $slot, array $def, ?array $creative, array $month ): void {
		$now   = self::now( $slot, $creative );
		$files = HS_Ad_Slots_Catalog::mockups( $def );
		$thumb = $files['mobile'] ?? reset( $files );
		echo '<section class="hs-ad-board__card">';
		if ( false !== $thumb ) {
			echo '<img class="hs-ad-board__thumb" src="' . esc_url( HS_Ad_Slots_Showcase::mockup_url( (string) $thumb ) ) . '" alt="" loading="lazy" width="96" height="96">';
		}
		echo '<div class="hs-ad-board__body"><strong>' . esc_html( $def['title'] ) . '</strong>' . self::pill( $now['state'], $creative ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in pill().
		if ( null !== $creative ) {
			self::link( $now['link'] );
			self::numbers( $slot, $creative, $month );
		}
		printf( '<div class="hs-ad-board__actions"><a class="button" href="%s">%s</a>', esc_url( HS_Ad_Slots_Admin::url( $slot ) ), esc_html( null === $creative ? 'Поставить рекламу' : 'Изменить' ) );
		echo self::copy_button( $def ) . '</div></div></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in copy_button().
	}

	/**
	 * Button that puts a short description of the place for an advertiser on the clipboard.
	 *
	 * @param array<string, mixed> $def Slot definition.
	 * @phpstan-param SlotDef $def
	 */
	private static function copy_button( array $def ): string {
		return '<button type="button" class="button hs-ad-board__copy" data-hs-copy-text="' . esc_attr( self::copy_text( $def ) ) . '" title="' . esc_attr( 'Скопировать описание места, чтобы отправить рекламодателю' ) . '">Скопировать</button>';
	}

	/**
	 * Plain description of a place: name, where it is shown, devices, picture size and the showcase link.
	 *
	 * @param array<string, mixed> $def Slot definition.
	 * @phpstan-param SlotDef $def
	 */
	public static function copy_text( array $def ): string {
		$devices = array(
			'mobile'  => 'телефон',
			'desktop' => 'компьютер',
		);
		$lines   = array(
			'Рекламное место на ' . wp_parse_url( home_url(), PHP_URL_HOST ) . ': ' . $def['title'],
			'Где: ' . $def['where'],
			'Устройства: ' . implode( ' и ', array_intersect_key( $devices, array_flip( $def['devices'] ) ) ),
		);
		if ( '' !== $def['size'] ) {
			$lines[] = 'Размер картинки: ' . $def['size'];
		}
		$lines[] = 'Как выглядит: ' . HS_Ad_Slots_Route::showcase_url() . '#mesto-' . $def['n'];
		return implode( "\n", $lines );
	}

	/**
	 * State badge.
	 *
	 * @param string                    $state    State or empty.
	 * @param array<string, mixed>|null $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 */
	private static function pill( string $state, ?array $creative ): string {
		$labels = array(
			'live'      => 'Показывается',
			'scheduled' => 'Запланировано',
			'ended'     => 'Закончилось',
			'off'       => 'Выключено',
			'empty'     => 'Свободно',
		);
		$text   = $labels[ $state ] ?? $state;
		if ( 'scheduled' === $state && null !== $creative ) {
			$text .= ' с ' . wp_date( 'j F, H:i', $creative['starts'] );
		}
		return '<span class="hs-ad-board__pill is-' . esc_attr( $state ) . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Where the place leads.
	 *
	 * @param string $link Link.
	 */
	private static function link( string $link ): void {
		if ( '' !== $link ) {
			printf( '<a class="hs-ad-board__link" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>', esc_url( $link ), esc_html( (string) preg_replace( '#^https?://(www\.)?#', '', $link ) ) );
		}
	}

	/**
	 * Views and clicks of the last 30 days.
	 *
	 * @param string                                     $slot     Slot key.
	 * @param array<string, mixed>|null                  $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 * @param array<int, array{views: int, clicks: int}> $month    30-day totals.
	 */
	private static function numbers( string $slot, ?array $creative, array $month ): void {
		if ( null === $creative ) {
			return;
		}
		$n = $month[ $creative['id'] ] ?? array(
			'views'  => 0,
			'clicks' => 0,
		);
		if ( 'branding' === $slot ) {
			printf( '<span class="hs-ad-board__numbers">%s кликов за 30 дней</span>', esc_html( number_format_i18n( $n['clicks'] ) ) );
			return;
		}
		printf(
			'<span class="hs-ad-board__numbers">За 30 дней: %s показов · %s кликов</span>',
			esc_html( number_format_i18n( $n['views'] ) ),
			esc_html( number_format_i18n( $n['clicks'] ) )
		);
	}
}
