<?php
/**
 * Advertising slots: the admin block of the header carousel, the article
 * opening banner and the site wallpaper.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shows which partner and link sit in each of these places right now, whether
 * it comes from the site code or from a creative saved in the admin.
 *
 * @phpstan-import-type Creative from HS_Ad_Slots_Model
 */
final class HS_Ad_Slots_Admin_Partners {

	/** Places in this block, in display order. */
	public const SLOTS = array( 'header_1', 'header_2', 'header', 'article_top', 'branding' );

	/** Picture help for places with a special shape. */
	private const IMAGE_HELP = array(
		'branding' => ' Картинка 2400×1500: по 720 px слева и справа — боковые поля, верхние 168 px — полоса над шапкой; середину шириной 960 px закрывает сайт.',
	);

	/**
	 * Cards with the current partner, link and numbers of each place.
	 *
	 * @param array<string, array<string, mixed>>        $slots Saved creatives by slot.
	 * @phpstan-param array<string, Creative> $slots
	 * @param array<int, array{views: int, clicks: int}> $month 30-day totals.
	 */
	public static function section( array $slots, array $month ): void {
		echo '<h2>Шапка, начало статьи и фон</h2><p class="hs-ad-slots-admin__muted">Слайды карусели под шапкой меняются каждые 6 секунд. Пока в месте нет своего креатива, там остаётся партнёр из кода сайта. Чтобы поменять ссылку или картинку, нажмите «Изменить»; чтобы убрать партнёра, сохраните креатив без галочки «Показывать на сайте».</p>';
		echo '<div class="hs-ad-slots-admin__partners">';
		foreach ( self::SLOTS as $slot ) {
			$def = HS_Ad_Slots_Catalog::get( $slot );
			if ( null !== $def ) {
				self::card( $slot, $def['title'], $slots[ $slot ] ?? null, $month );
			}
		}
		echo '</div>';
	}

	/**
	 * What the place shows now, above the edit form.
	 *
	 * @param string                     $slot     Slot key.
	 * @param array<string, mixed>|null  $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 * @param array<string, string>|null $builtin  Built-in partner.
	 */
	public static function about( string $slot, ?array $creative, ?array $builtin ): void {
		if ( null !== $creative || null === $builtin ) {
			return;
		}
		printf(
			'<p><strong>Сейчас на сайте:</strong> %s, ссылка <a href="%s" target="_blank" rel="noopener noreferrer">%s</a>. Форма ниже уже заполнена этими данными: поменяйте нужное и сохраните.</p>',
			esc_html( $builtin['advertiser'] ),
			esc_url( $builtin['link'] ),
			esc_html( $builtin['link'] )
		);
		if ( '' !== $builtin['image'] ) {
			printf( '<p><img class="hs-ad-slots-admin__current" src="%s" alt="%s" width="364" height="45"></p>', esc_url( $builtin['image'] ), esc_attr( 'Текущая картинка: ' . $builtin['advertiser'] ) );
		}
		if ( 'branding' === $slot ) {
			echo '<p>Сейчас фон задан в настройках темы. Если оставить картинку пустой, фон останется прежним, а поменяется только ссылка боковых полей.</p>';
		}
	}

	/**
	 * Extra picture help of a place.
	 *
	 * @param string $slot Slot key.
	 */
	public static function image_help( string $slot ): string {
		return self::IMAGE_HELP[ $slot ] ?? '';
	}

	/**
	 * One place card.
	 *
	 * @param string                                     $slot     Slot key.
	 * @param string                                     $title    Place name.
	 * @param array<string, mixed>|null                  $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 * @param array<int, array{views: int, clicks: int}> $month    30-day totals.
	 */
	private static function card( string $slot, string $title, ?array $creative, array $month ): void {
		$builtin = HS_Ad_Slots_Partners::builtin( $slot );
		if ( null !== $creative ) {
			$state      = HS_Ad_Slots_Model::state( $creative );
			$pill       = '<span class="hs-ad-slots-admin__pill is-' . esc_attr( $state ) . '">' . esc_html( self::state_label( $state, null !== $builtin ) ) . '</span>';
			$advertiser = $creative['advertiser'];
			$link       = $creative['link'];
			$image      = $creative['image_id'] > 0 ? (string) wp_get_attachment_image_url( $creative['image_id'], 'medium' ) : ( $builtin['image'] ?? '' );
			$numbers    = $month[ $creative['id'] ] ?? array(
				'views'  => 0,
				'clicks' => 0,
			);
		} elseif ( null !== $builtin ) {
			$pill       = '<span class="hs-ad-slots-admin__pill is-builtin">Партнёр из кода сайта</span>';
			$advertiser = $builtin['advertiser'];
			$link       = $builtin['link'];
			$image      = $builtin['image'];
			$numbers    = null;
		} else {
			$pill       = '<span class="hs-ad-slots-admin__pill">Пусто</span>';
			$advertiser = '';
			$link       = '';
			$image      = '';
			$numbers    = null;
		}
		echo '<div class="hs-ad-slots-admin__partner">';
		echo '' !== $image ? '<img class="hs-ad-slots-admin__partner-img" src="' . esc_url( $image ) . '" alt="" loading="lazy">' : '<span class="hs-ad-slots-admin__partner-img is-empty"></span>';
		echo '<div class="hs-ad-slots-admin__partner-body"><strong>' . esc_html( $title ) . '</strong><span>' . $pill . ' ' . esc_html( $advertiser ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while building.
		if ( '' !== $link ) {
			echo '<a class="hs-ad-slots-admin__link" href="' . esc_url( $link ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $link ) . '</a>';
		}
		if ( null !== $numbers ) {
			if ( 'branding' === $slot ) {
				// The wallpaper is behind every desktop page, so only its clicks are counted.
				printf( '<span class="hs-ad-slots-admin__muted">%s кликов за 30 дней. Показы фона не считаются: он виден на каждой странице на компьютере.</span>', esc_html( number_format_i18n( $numbers['clicks'] ) ) );
			} else {
				printf(
					'<span class="hs-ad-slots-admin__muted">%s показов · %s кликов · CTR %s за 30 дней</span>',
					esc_html( number_format_i18n( $numbers['views'] ) ),
					esc_html( number_format_i18n( $numbers['clicks'] ) ),
					esc_html( HS_Ad_Slots_Stats::ctr( $numbers['views'], $numbers['clicks'] ) )
				);
			}
		} elseif ( null !== $builtin ) {
			echo '<span class="hs-ad-slots-admin__muted">Статистика начнётся, когда вы сохраните креатив в этом месте.</span>';
		}
		printf( '<a class="button" href="%s">%s</a></div></div>', esc_url( HS_Ad_Slots_Admin::url( $slot ) ), esc_html( null === $creative && null === $builtin ? 'Добавить рекламу' : 'Изменить' ) );
	}

	/**
	 * Human label of a scheduling state.
	 *
	 * @param string $state   State.
	 * @param bool   $builtin Whether a built-in partner is hidden meanwhile.
	 */
	private static function state_label( string $state, bool $builtin ): string {
		$labels = array(
			'live'      => 'Показывается',
			'scheduled' => 'Запланирован',
			'ended'     => 'Закончился',
			'off'       => 'Выключен',
		);
		$label  = $labels[ $state ] ?? $state;
		if ( ! $builtin ) {
			return $label;
		}
		return 'scheduled' === $state ? $label . ' — до начала остаётся партнёр' : ( in_array( $state, array( 'ended', 'off' ), true ) ? $label . ' — партнёр скрыт' : $label );
	}
}
