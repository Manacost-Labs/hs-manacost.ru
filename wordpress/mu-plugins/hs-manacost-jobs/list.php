<?php
/**
 * Vacancies list markup for the [hs_jobs] shortcode.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Server-rendered list; jobs.js only filters what is already in the HTML.
 */
final class HS_Jobs_List {

	/** Hearthstone tavern art inside the site's own uploads, so the mirror and staging serve it from their host. */
	private const BANNER = '/2025/09/wallpapersden.com_hearthstone-heroes-of-warcraft_3840x2034-scaled-e1757350913690.jpg';

	/**
	 * Full list page.
	 *
	 * @param list<array<string, mixed>> $vacancies Open vacancies.
	 * @param int                        $views_id  Published list page whose views are counted, or 0.
	 */
	public static function html( array $vacancies, int $views_id = 0 ): string {
		$groups  = HS_Jobs_Model::group( $vacancies );
		$all_hot = count( $vacancies ) > 1 && ! in_array( false, array_column( $vacancies, 'hot' ), true );
		return '<div id="mc-jobs" class="mcj-list" data-view="list"' . ( $views_id > 0 ? ' data-views="' . $views_id . '"' : '' ) . '>'
			. self::banner( count( $vacancies ), count( $groups ) )
			. self::perks()
			. '<h2 class="hs-article-component hs-v-section" id="mcj-list">Вакансии</h2>'
			. ( $vacancies ? self::toolbar( $groups, count( $vacancies ) ) . self::groups( $groups, $all_hot ) : self::none() )
			. self::steps()
			. self::faq()
			. self::cta()
			. '<div class="mcj-toast" role="status" aria-live="polite"></div></div>';
	}

	/**
	 * Russian plural form.
	 *
	 * @param int    $n    Number.
	 * @param string $one  Form for 1.
	 * @param string $few  Form for 2–4.
	 * @param string $many Form for 5+.
	 */
	public static function plural( int $n, string $one, string $few, string $many ): string {
		$m = $n % 10;
		$h = $n % 100;
		if ( 1 === $m && 11 !== $h ) {
			return $one;
		}
		return ( $m >= 2 && $m <= 4 && ( $h < 10 || $h >= 20 ) ) ? $few : $many;
	}

	/**
	 * Top banner and fact chips.
	 *
	 * @param int $jobs       Number of open vacancies.
	 * @param int $categories Number of categories with vacancies.
	 */
	private static function banner( int $jobs, int $categories ): string {
		$facts = '';
		if ( $jobs > 0 ) {
			$facts .= '<span><b>' . $jobs . '</b> ' . self::plural( $jobs, 'вакансия', 'вакансии', 'вакансий' ) . '</span>';
			$facts .= '<span><b>' . $categories . '</b> ' . self::plural( $categories, 'направление', 'направления', 'направлений' ) . '</span>';
		}
		$facts .= '<span>Удалённо</span><span>Ответ за <b>2–3 дня</b></span>';
		return '<div class="mcj-ban" style="--mcj-banner:url(' . esc_url( wp_get_upload_dir()['baseurl'] . self::BANNER ) . ')"><div>'
			. '<h1>Вакансии Манакоста</h1>'
			. '<p>Пишем, снимаем и рисуем про Hearthstone. Ищем людей в команду — удалённо.</p>'
			. '<div class="mcj-ban-btns"><a class="mcj-btn" href="#mcj-list">Смотреть вакансии</a>'
			. '<a class="mcj-btn is-glass" href="#mcj-open" data-act="open-form">Свободный отклик</a></div>'
			. '</div></div><div class="mcj-facts">' . $facts . '</div>';
	}

	/** Why-join tiles. */
	private static function perks(): string {
		$perks = array(
			array( 'globe', 'Полностью удалённо', 'Из любого города и часового пояса' ),
			array( 'wallet', 'Выплаты 2 раза в месяц', 'Сдельно или фиксированно' ),
			array( 'crown', 'VIP-доступ команде', 'Все закрытые материалы сайта' ),
			array( 'pen', 'Ваше имя на сайте', 'Подпись под каждым материалом' ),
		);
		$html  = '';
		foreach ( $perks as $perk ) {
			$html .= '<div class="mcj-perk"><span class="mcj-ico">' . HS_Jobs_Render::icon( $perk[0] ) . '</span><div><b>' . esc_html( $perk[1] ) . '</b><small>' . esc_html( $perk[2] ) . '</small></div></div>';
		}
		return '<div class="mcj-perks">' . $html . '</div>';
	}

	/**
	 * Search and category filter.
	 *
	 * @param list<array{category: array<string, mixed>, items: list<array<string, mixed>>}> $groups Groups.
	 * @param int                                                                            $total  Number of vacancies.
	 */
	private static function toolbar( array $groups, int $total ): string {
		$search = '<label class="mcj-search">' . HS_Jobs_Render::icon( 'search' ) . '<input type="search" data-input="q" placeholder="Поиск: гайды, монтаж, WordPress…" autocomplete="off" aria-label="Поиск по вакансиям"></label>';
		if ( count( $groups ) < 2 ) {
			return '<div class="mcj-toolbar">' . $search . '</div>';
		}
		$chips = self::chip( 'all', 'Все', 'var(--navy)', 'all', $total, true );
		foreach ( $groups as $group ) {
			$cat    = $group['category'];
			$chips .= self::chip( (string) $cat['slug'], (string) $cat['name'], (string) $cat['color'], (string) $cat['icon'], count( $group['items'] ), false );
		}
		return '<div class="mcj-toolbar">' . $search
			. '<div class="mcj-cats" role="group" aria-label="Категории">' . $chips . '</div></div>';
	}

	/**
	 * One category filter button.
	 *
	 * @param string $slug    Category slug.
	 * @param string $name    Label.
	 * @param string $color   CSS color.
	 * @param string $icon    Icon key.
	 * @param int    $count   Vacancies in the category.
	 * @param bool   $pressed Initial state.
	 */
	private static function chip( string $slug, string $name, string $color, string $icon, int $count, bool $pressed ): string {
		return '<button type="button" class="mcj-chip" style="--c:' . esc_attr( $color ) . '" data-cat="' . esc_attr( $slug ) . '" aria-pressed="' . ( $pressed ? 'true' : 'false' ) . '">'
			. '<span class="mcj-dot">' . HS_Jobs_Render::icon( $icon ) . '</span>' . esc_html( $name ) . '<i>' . $count . '</i></button>';
	}

	/**
	 * Category groups with vacancy rows.
	 *
	 * @param list<array{category: array<string, mixed>, items: list<array<string, mixed>>}> $groups  Groups.
	 * @param bool                                                                           $all_hot Announce urgency once for the whole list.
	 */
	private static function groups( array $groups, bool $all_hot ): string {
		$html = $all_hot ? '<p class="mcj-priority">Все вакансии срочные</p>' : '';
		foreach ( $groups as $group ) {
			$cat   = $group['category'];
			$count = count( $group['items'] );
			$rows  = '';
			foreach ( $group['items'] as $vacancy ) {
				$rows .= self::row( $vacancy, ! $all_hot );
			}
			$html .= '<section class="mcj-group" style="--c:' . esc_attr( (string) $cat['color'] ) . '" data-group="' . esc_attr( (string) $cat['slug'] ) . '">'
				. '<div class="mcj-group-h"><span class="mcj-ico">' . HS_Jobs_Render::icon( (string) $cat['icon'] ) . '</span><h3>' . esc_html( (string) $cat['name'] ) . '</h3>'
				. '<span class="mcj-n">' . $count . ' ' . self::plural( $count, 'вакансия', 'вакансии', 'вакансий' ) . '</span></div>'
				. '<div class="mcj-rows">' . $rows . '</div></section>';
		}
		return '<div data-slot="groups">' . $html . '</div>'
			. '<div class="mcj-empty" data-slot="empty" hidden><b>Ничего не нашли</b><p>Попробуйте другой запрос или отправьте свободный отклик.</p>'
			. '<a class="mcj-btn" href="#mcj-open" data-act="open-form">Свободный отклик</a></div>';
	}

	/**
	 * One vacancy row; also used for «Похожие вакансии».
	 *
	 * @param array<string, mixed> $vacancy  Vacancy.
	 * @param bool                 $show_hot Include the per-vacancy urgency label.
	 */
	public static function row( array $vacancy, bool $show_hot = true ): string {
		$cat    = $vacancy['category'];
		$search = mb_strtolower( $vacancy['title'] . ' ' . $vacancy['summary'] . ' ' . implode( ' ', $vacancy['tags'] ) . ' ' . $cat['name'] );
		$pay    = HS_Jobs_Render::pay( $vacancy );
		$hot    = $show_hot && $vacancy['hot'] ? '<span class="mcj-hot">Срочно</span>' : '';
		$draft  = 'private' === $vacancy['status'] ? '<span class="mcj-private">Скрыта</span>' : '';
		return '<a class="mcj-row" style="--c:' . esc_attr( (string) $cat['color'] ) . '" href="' . esc_url( (string) $vacancy['url'] ) . '" data-cat="' . esc_attr( (string) $cat['slug'] ) . '" data-search="' . esc_attr( $search ) . '">'
			. '<span class="mcj-ico">' . HS_Jobs_Render::icon( (string) $cat['icon'] ) . '</span>'
			. '<span><span class="mcj-row-t"><b>' . esc_html( (string) $vacancy['title'] ) . '</b>' . $hot . $draft . '</span>'
			. ( '' !== $vacancy['summary'] ? '<span class="mcj-row-s">' . esc_html( (string) $vacancy['summary'] ) . '</span>' : '' )
			. HS_Jobs_Render::tags( $vacancy['tags'], '· ' . HS_Jobs_Render::age( (int) $vacancy['time'] ) ) . '</span>'
			. '<span class="mcj-row-pay"><b' . ( '' === $vacancy['pay'] ? ' class="is-tbd"' : '' ) . '>' . esc_html( $pay ) . '</b><small>' . esc_html( (string) $vacancy['pay_unit'] ) . '</small></span>'
			. '<span class="mcj-go">' . HS_Jobs_Render::icon( 'arrow' ) . '</span></a>';
	}

	/** Empty state when nothing is open. */
	private static function none(): string {
		return '<div class="mcj-empty"><b>Сейчас открытых вакансий нет</b><p>Но мы всегда рады людям, которые любят Hearthstone. Отправьте свободный отклик.</p>'
			. '<a class="mcj-btn" href="#mcj-open" data-act="open-form">Свободный отклик</a></div>';
	}

	/** Selection steps. */
	private static function steps(): string {
		$steps = array(
			array( 'Отклик', 'Форма на странице вакансии — около 3 минут' ),
			array( 'Тестовое', 'Небольшое задание по теме вакансии' ),
			array( 'Созвон', '15 минут: знакомимся и обсуждаем условия' ),
			array( 'Старт', 'Доступ в редакционный чат и первая задача' ),
		);
		$html  = '';
		foreach ( $steps as $step ) {
			$html .= '<div class="mcj-step"><b>' . esc_html( $step[0] ) . '</b><small>' . esc_html( $step[1] ) . '</small></div>';
		}
		return '<h2 class="hs-article-component hs-v-section">Как проходит отбор</h2><div class="mcj-steps">' . $html . '</div>';
	}

	/** Frequently asked questions. */
	private static function faq(): string {
		$items = array(
			array( 'Нужен ли опыт работы?', 'Не обязательно. Важнее знание игры и примеры того, что вы уже делали: посты, ролики, рисунки.' ),
			array( 'Как и когда вы платите?', 'Дважды в месяц. Способ выплаты обсуждаем на созвоне перед стартом.' ),
			array( 'Можно совмещать с работой или учёбой?', 'Да, почти все роли рассчитаны на частичную занятость и гибкий график.' ),
			array( 'Можно откликнуться на несколько вакансий?', 'Конечно. Отправьте отдельный отклик на каждую — так мы быстрее передадим его нужному редактору.' ),
		);
		$html  = '';
		foreach ( $items as $index => $item ) {
			$html .= '<details' . ( 0 === $index ? ' open' : '' ) . '><summary>' . esc_html( $item[0] ) . '</summary><p>' . esc_html( $item[1] ) . '</p></details>';
		}
		return '<h2 class="hs-article-component hs-v-section">Вопросы</h2><div class="mcj-faq">' . $html . '</div>';
	}

	/** Free application call to action with its form. */
	private static function cta(): string {
		return '<div class="mcj-cta"><div><h3>Не нашли подходящую роль?</h3><p>Расскажите, чем можете помочь проекту, — мы ответим.</p></div>'
			. '<a class="mcj-btn is-light" href="#mcj-open" data-act="open-form" aria-controls="mcj-open" aria-expanded="false">Свободный отклик ' . HS_Jobs_Render::icon( 'arrow' ) . '</a></div>'
			. '<div class="mcj-open" id="mcj-open" hidden>' . HS_Jobs_Render::form( 'open', 'Свободный отклик — любое направление' ) . '</div>';
	}
}
