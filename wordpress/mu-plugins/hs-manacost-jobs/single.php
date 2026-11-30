<?php
/**
 * Single vacancy markup.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Vacancy page: header, conditions, sections, application form and similar vacancies.
 */
final class HS_Jobs_Single {

	/** Section field => heading. */
	public const SECTIONS = array(
		'tasks'        => 'Чем предстоит заниматься',
		'requirements' => 'Что мы ждём',
		'bonus'        => 'Будет плюсом',
		'offer'        => 'Что мы предлагаем',
	);

	/**
	 * Full vacancy page.
	 *
	 * @param array<string, mixed>       $vacancy Vacancy.
	 * @param list<array<string, mixed>> $similar Other open vacancies.
	 */
	public static function html( array $vacancy, array $similar ): string {
		$cat   = $vacancy['category'];
		$views = 'publish' === $vacancy['status'] ? ' data-views="' . esc_attr( (string) $vacancy['id'] ) . '"' : '';
		return '<div id="mc-jobs" class="mcj-single" data-view="detail"' . $views . '>'
			. '<a class="mcj-back" href="' . esc_url( HS_Jobs_Render::list_url() ) . '">' . HS_Jobs_Render::icon( 'arrow' ) . 'Все вакансии</a>'
			. self::head( $vacancy )
			. '<div class="mcj-cols" style="--c:' . esc_attr( (string) $cat['color'] ) . '">'
			. '<div class="mcj-body">' . self::body( $vacancy ) . '</div>'
			. ( $vacancy['open'] ? HS_Jobs_Render::form( (string) $vacancy['id'], (string) $vacancy['title'], (string) $vacancy['until'] ) : self::closed() )
			. '</div>'
			. self::similar( $similar )
			. '<div class="mcj-toast" role="status" aria-live="polite"></div></div>';
	}

	/**
	 * Similar vacancies: same category first, then the newest.
	 *
	 * @param array<string, mixed>       $vacancy Current vacancy.
	 * @param list<array<string, mixed>> $open    Open vacancies.
	 * @return list<array<string, mixed>>
	 */
	public static function pick_similar( array $vacancy, array $open ): array {
		$others = array_values(
			array_filter(
				$open,
				static function ( array $item ) use ( $vacancy ): bool {
					return $item['id'] !== $vacancy['id'];
				}
			)
		);
		$slug   = $vacancy['category']['slug'];
		usort(
			$others,
			static function ( array $a, array $b ) use ( $slug ): int {
				return (int) ( $b['category']['slug'] === $slug ) <=> (int) ( $a['category']['slug'] === $slug );
			}
		);
		return array_slice( $others, 0, 2 );
	}

	/**
	 * Dark header with title, tags, pay and actions.
	 *
	 * @param array<string, mixed> $vacancy Vacancy.
	 */
	private static function head( array $vacancy ): string {
		$cat      = $vacancy['category'];
		$age      = HS_Jobs_Render::age( (int) $vacancy['time'] );
		$actions  = $vacancy['open']
			? '<a class="mcj-btn" href="#mcj-form-' . esc_attr( (string) $vacancy['id'] ) . '" data-act="to-form">Откликнуться</a>'
			: '';
		$actions .= '<button type="button" class="mcj-btn is-line" data-act="copy">' . HS_Jobs_Render::icon( 'link' ) . 'Ссылка</button>';
		$label    = $vacancy['open'] ? '' : '<span class="mcj-hot is-closed">Вакансия закрыта</span>';
		if ( 'private' === $vacancy['status'] ) {
			$label .= '<span class="mcj-private">Скрыта от посетителей</span>';
		}
		return '<header class="mcj-dhero" style="--c:' . esc_attr( (string) $cat['color'] ) . '">'
			. '<span class="mcj-big">' . HS_Jobs_Render::icon( (string) $cat['icon'] ) . '</span>'
			. '<span class="mcj-badge">' . HS_Jobs_Render::icon( (string) $cat['icon'] ) . esc_html( (string) $cat['name'] ) . '</span>' . $label
			. '<h1>' . esc_html( (string) $vacancy['title'] ) . '</h1>'
			. HS_Jobs_Render::tags( $vacancy['tags'], '' !== $age ? 'Опубликовано ' . $age : '' )
			. '<div class="mcj-dbar"><div><b>' . esc_html( HS_Jobs_Render::pay( $vacancy ) ) . '</b><small>' . esc_html( (string) $vacancy['pay_unit'] ) . '</small></div>'
			. '<div class="mcj-btns">' . $actions . '</div></div></header>';
	}

	/**
	 * Conditions tiles and description sections.
	 *
	 * @param array<string, mixed> $vacancy Vacancy.
	 */
	private static function body( array $vacancy ): string {
		$pay   = trim( HS_Jobs_Render::pay( $vacancy ) . ( '' !== $vacancy['pay'] ? ' ' . $vacancy['pay_unit'] : '' ) );
		$terms = array(
			array( 'wallet', 'Оплата', $pay ),
			array( 'globe', 'Формат', (string) $vacancy['format'] ),
			array( 'clock', 'Нагрузка', '' !== $vacancy['load'] ? (string) $vacancy['load'] : 'Обсуждается' ),
			array( 'flag', 'Старт', (string) $vacancy['start'] ),
		);
		$tiles = '';
		foreach ( $terms as $term ) {
			$tiles .= '<div class="mcj-term"><span class="mcj-ico">' . HS_Jobs_Render::icon( $term[0] ) . '</span><div><small>' . esc_html( $term[1] ) . '</small><b>' . esc_html( $term[2] ) . '</b></div></div>';
		}
		$html = '<h2>Условия</h2><div class="mcj-terms">' . $tiles . '</div>';
		foreach ( self::SECTIONS as $key => $heading ) {
			if ( $vacancy[ $key ] ) {
				$html .= '<h2>' . esc_html( $heading ) . '</h2>' . self::checks( $vacancy[ $key ], 'bonus' === $key );
			}
		}
		$html .= HS_Jobs_Examples::html( (array) $vacancy['examples'] );
		return $html . '<h2>Как проходит отбор</h2><div class="mcj-mini"><span><i>1</i>Отклик</span><em>→</em><span><i>2</i>Тестовое</span><em>→</em><span><i>3</i>Созвон 15 мин</span><em>→</em><span><i>4</i>Старт</span></div>';
	}

	/**
	 * Bulleted list with check or plus markers.
	 *
	 * @param string[] $items Items.
	 * @param bool     $plus  Use plus markers.
	 */
	private static function checks( array $items, bool $plus ): string {
		$marker = '<i>' . HS_Jobs_Render::icon( $plus ? 'plus' : 'check' ) . '</i>';
		$html   = '';
		foreach ( $items as $item ) {
			$html .= '<li>' . $marker . '<span>' . esc_html( $item ) . '</span></li>';
		}
		return '<ul class="mcj-checks' . ( $plus ? ' is-plus' : '' ) . '">' . $html . '</ul>';
	}

	/** Replacement for the form when a vacancy is closed. */
	private static function closed(): string {
		return '<aside class="mcj-form is-closed"><div class="mcj-ok"><div class="mcj-ring">' . HS_Jobs_Render::icon( 'lock' ) . '</div>'
			. '<b>Набор закрыт</b><p>Эта вакансия больше не принимает отклики. Посмотрите открытые или отправьте свободный отклик.</p>'
			. '<a class="mcj-btn is-soft" href="' . esc_url( HS_Jobs_Render::list_url() ) . '">Открытые вакансии</a></div></aside>';
	}

	/**
	 * Similar vacancies block.
	 *
	 * @param list<array<string, mixed>> $similar Vacancies.
	 */
	private static function similar( array $similar ): string {
		if ( ! $similar ) {
			return '';
		}
		$rows = '';
		foreach ( $similar as $vacancy ) {
			$rows .= HS_Jobs_List::row( $vacancy );
		}
		return '<div class="mcj-stitle" style="--c:var(--navy)"><h2>Похожие вакансии</h2></div><div class="mcj-rows">' . $rows . '</div>';
	}
}
