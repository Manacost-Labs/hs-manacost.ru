<?php
/**
 * Localized voice lines.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Group dialogue without loading any sound file until playback. */
final class HS_Cosmetics_Sounds {
	private const LABELS = array(
		'Start'                         => 'Начало матча',
		'Running out of time'           => 'Время заканчивается',
		'Almost out of cards'           => 'Карты на исходе',
		'Out of cards'                  => 'Нет карт',
		'Selection in Choose Your Hero' => 'Выбор героя',
		'Hero Power'                    => 'Сила героя',
		'Minion exhausted'              => 'Существо уже атаковало',
		'Minion not ready'              => 'Существо ещё не готово',
		'Hero already attacked'         => 'Герой уже атаковал',
		'Hand already full'             => 'Рука заполнена',
		'Too many minions'              => 'Нет места для существа',
		"Can't target stealthed minion" => 'Цель замаскирована',
		"Can't play that card"          => 'Нельзя разыграть эту карту',
		'Not a valid target'            => 'Недопустимая цель',
		'Must attack taunt minion'      => 'Нужно атаковать провокатора',
		'Mirror'                        => 'Зеркальный матч',
		'Holidays'                      => 'Зимний Покров',
		'Happy New Year'                => 'Новый год',
		'Pirate Day'                    => 'День пирата',
		'Happy Halloween'               => 'Тыквовин',
		'Noblegarden'                   => 'Сад чудес',
		'Brewfest'                      => 'Хмельной фестиваль',
		'Greetings'                     => 'Приветствие',
		'Greeting'                      => 'Приветствие',
		'Thanks'                        => 'Благодарность',
		'Well Played'                   => 'Хорошая игра',
		'Wow'                           => 'Восхищение',
		'Oops'                          => 'Ошибка',
		'Threaten'                      => 'Угроза',
		'Sorry'                         => 'Извинение',
		'Attack'                        => 'Атака',
		'Defeat'                        => 'Поражение',
		'Victory'                       => 'Победа',
		'Concede'                       => 'Сдача',
		'Thinking'                      => 'Раздумья',
		'Intro'                         => 'Начало матча',
		'Death'                         => 'Гибель',
		'Need a weapon'                 => 'Нужно оружие',
		'Not enough mana'               => 'Недостаточно маны',
		'Hand is full'                  => 'Рука заполнена',
		'Lunar New Year'                => 'Лунный фестиваль',
		'Winter Veil'                   => 'Зимний Покров',
		'Hallow\'s End'                 => 'Тыквовин',
		'Fire Festival'                 => 'Огненный фестиваль',
		'Attack underlay'               => 'Атака (подложка)',
		'Death underlay'                => 'Гибель (подложка)',
		'Generic'                       => 'Общая реплика',
		'Selection'                     => 'Выбор героя',
		'Mulligan'                      => 'Выбор карт',
		'Start of Game'                 => 'Начало матча',
		'Time'                          => 'Время заканчивается',
	);

	/**
	 * Build localized transcript groups.
	 *
	 * @param array<int,mixed> $sounds Provider voice lines.
	 */
	public static function render( array $sounds ): string {
		$groups = array(
			'Эмоции'                     => array(),
			'В матче'                    => array(),
			'Праздники и особые встречи' => array(),
			'Реакции на карты'           => array(),
			'Ошибки'                     => array(),
			'Неиспользованные реплики'   => array(),
		);
		foreach ( $sounds as $sound ) {
			$url = HS_Cosmetics_Data::media( $sound['file_url'] ?? null );
			if ( ! $url ) {
				continue;
			}
			$type               = HS_Cosmetics_Data::text( $sound['type'] ?? 'Реплика' );
			$group              = self::group( $type );
			$label              = (string) preg_replace( '/^(Emote|Trigger|Error|Unused|Special|Event):\s*/i', '', $type );
			$label              = self::label( $label );
			$raw                = $sound['transcript'] ?? '';
			$line               = HS_Cosmetics_Data::text( is_string( $raw ) ? str_replace( array( '<_', '_>' ), '', $raw ) : '' );
			$transcript         = '' !== $line ? ' <i lang="en">' . esc_html( $line ) . '</i>' : '';
			$groups[ $group ][] = '<div><button type="button" data-hsc-sound="' . esc_url( $url ) . '" aria-pressed="false">' . esc_html( $label ) . '</button>' . $transcript . '</div>';
		}
		$html = '';
		foreach ( array_filter( $groups ) as $group => $lines ) {
			$open  = 'Неиспользованные реплики' === $group ? '' : ' open';
			$html .= '<details' . $open . '><summary>' . esc_html( $group ) . '</summary>' . implode( '', $lines ) . '</details>';
		}
		return $html ? '<h2 class="hs-article-component hs-v-section">Реплики героя</h2><p data-hsc-status role="status"></p>' . $html : '';
	}

	/**
	 * Translate a full line or event name, preserving unknown proper names.
	 *
	 * @param string $type Unprefixed sound type.
	 */
	private static function label( string $type ): string {
		$parts  = explode( '[', rtrim( $type, ']' ), 2 );
		$labels = array_change_key_case( self::LABELS );
		$name   = trim( $parts[0] );
		$title  = $labels[ strtolower( $name ) ] ?? $name;
		return isset( $parts[1] ) ? $title . ' (' . ( $labels[ strtolower( $parts[1] ) ] ?? $parts[1] ) . ')' : $title;
	}

	/**
	 * Keep special event greetings together.
	 *
	 * @param string $type Original sound category.
	 */
	private static function group( string $type ): string {
		return match ( true ) {
				str_starts_with( $type, 'Unused' ) => 'Неиспользованные реплики',
				str_contains( $type, '[' ), str_contains( $type, ' vs ' ) => 'Праздники и особые встречи',
				str_starts_with( $type, 'Emote:' ) => 'Эмоции',
				str_starts_with( $type, 'Trigger:' ) => 'Реакции на карты',
				str_starts_with( $type, 'Error:' ) => 'Ошибки',
				default => 'В матче',
		};
	}
}
