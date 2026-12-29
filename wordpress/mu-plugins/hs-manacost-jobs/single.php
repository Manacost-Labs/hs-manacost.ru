<?php
/**
 * Single vacancy markup.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Vacancy page: conditions, sections, application form and similar vacancies.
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
	 * Shared masthead of the sections; a plain title when its renderer is unavailable.
	 *
	 * @param array<string, mixed> $vacancy Vacancy.
	 */
	public static function print_head( array $vacancy ): void {
		$title = (string) $vacancy['title'];
		if ( ! has_action( 'hs_render_section_head' ) ) {
			echo '<div class="td-container"><h1>' . esc_html( $title ) . '</h1></div>';
			return;
		}
		$trail = array(
			array( 'Главная', home_url( '/' ) ),
			array( 'Вакансии', HS_Jobs_Render::list_url() ),
			array( $title, '' ),
		);
		do_action( 'hs_render_section_head', $title, 'novice-engineer', $trail, (string) $vacancy['summary'], self::facts( $vacancy ) );
	}

	/**
	 * Facts of the masthead: state, category, tags and age.
	 *
	 * @param array<string, mixed> $vacancy Vacancy.
	 * @return list<string>
	 */
	public static function facts( array $vacancy ): array {
		$age = HS_Jobs_Render::age( (int) $vacancy['time'] );
		return array_values(
			array_filter(
				array_merge(
					array(
						$vacancy['open'] ? '' : 'вакансия закрыта',
						'private' === $vacancy['status'] ? 'скрыта от посетителей' : '',
						(string) $vacancy['category']['name'],
					),
					array_map( 'strval', $vacancy['tags'] ),
					array( '' !== $age ? 'опубликовано ' . $age : '' )
				)
			)
		);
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
		$html  = $vacancy['open'] ? '<a class="mcj-btn mcj-apply" href="#mcj-form-' . esc_attr( (string) $vacancy['id'] ) . '" data-act="to-form">Откликнуться</a>' : '';
		$html .= '<h2 class="hs-article-component hs-v-section">Условия</h2><div class="mcj-terms">' . $tiles . '</div>';
		foreach ( self::SECTIONS as $key => $heading ) {
			if ( $vacancy[ $key ] ) {
				$html .= '<h2 class="hs-article-component hs-v-section">' . esc_html( $heading ) . '</h2>' . self::checks( $vacancy[ $key ], 'bonus' === $key );
			}
		}
		$html .= HS_Jobs_Examples::html( (array) $vacancy['examples'] );
		$html .= '<h2 class="hs-article-component hs-v-section">Как проходит отбор</h2><div class="mcj-steps is-short"><div class="mcj-step"><b>Отклик</b></div><div class="mcj-step"><b>Тестовое</b></div><div class="mcj-step"><b>Созвон 15 мин</b></div><div class="mcj-step"><b>Старт</b></div></div>';
		return $html . '<button type="button" class="mcj-btn is-soft mcj-copy" data-act="copy">' . HS_Jobs_Render::icon( 'link' ) . 'Скопировать ссылку</button>';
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
		return '<h2 class="hs-article-component hs-v-section">Похожие вакансии</h2><div class="mcj-rows">' . $rows . '</div>';
	}
}
