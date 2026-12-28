<?php
/**
 * Sections of the new home page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Order and markup of the sections; a section without data is left out whole. */
final class HS_New_Home_Render extends HS_New_Home_Parts {

	private const DECKS_PATH = '/hearthstone-top-decks/';
	private const FEED_PATH  = '/lenta-sajta-hearthstone/';

	/** Cover widths of a three-column, four-column and list section. */
	private const THREE = '(max-width: 767px) 100vw, 350px';
	private const FOUR  = '(max-width: 767px) 50vw, 260px';
	private const ROW   = '130px';

	/** Whole page. */
	public static function page(): string {
		$posts = HS_New_Home_Posts::sections();
		$deck  = HS_New_Home_Today::deck();
		return '<main class="hs-home td-container-wrap" id="hs-home" data-copies="' . esc_attr( wp_create_nonce( 'hs_decks_nonce' ) ) . '" style="--hsh-sprite:url(' . esc_url( HS_New_Home_Page::asset( 'img/icons.webp' ) ) . ')">' . self::symbols()
			. self::intro()
			. self::front( $posts['front'] )
			. self::now()
			. self::today( $deck )
			. self::club( $posts['vip'] )
			. self::popular( $deck )
			. self::shelf( 'missed', array( 'history', 'Вы могли пропустить' ), array( 'Вся лента', self::FEED_PATH ), self::missed( $posts['missed'] ) )
			. self::seasons()
			. '<section class="hsh-shelf hsh-related" data-hsh-related aria-label="Ещё по теме" hidden>' . self::heading( array( 'std', 'Ещё по теме' ), '<button type="button" class="hsh-more" data-hsh-forget>Скрыть</button>' ) . '<p class="hsh-note" data-hsh-related-note></p><div class="hsh-grid hsh-grid--four"></div></section>'
			. '<template data-hsh-pool>' . self::cards( $posts['pool'], 'mode', self::FOUR ) . '</template>'
			. self::shelf( 'bg', array( 'bg', 'Поля сражений' ), array( 'Все гайды', '/category/polya-srazhenij/' ), self::grid( 'three', $posts['bg'], 'topic' ) )
			. self::shelf( 'std', array( 'std', 'Стандарт' ), array( 'Все статьи', '/category/gajdy-hearthstone/' ), self::grid( 'four', $posts['std'], 'topic' ) )
			. '<div class="hsh-two">'
			. self::shelf( 'news', array( 'news', 'Новости и патчи' ), array( 'Все новости', '/category/novosti/' ), self::rows( $posts['news'] ) )
			. self::shelf( 'wild', array( 'wild', 'Вольный режим' ), array( 'Все статьи', '/volnyj/' ), self::rows( $posts['wild'] ) )
			. '</div>'
			. self::shelf( 'starter', array( 'plant', 'С чего начать' ), array( 'Для новичков', '/category/gajdy-hearthstone/new-player-hearthstone/' ), self::grid( 'three', $posts['starter'], 'mode' ) )
			. self::picks( $posts['picks'] )
			. self::finish()
			. self::dialogs()
			. '<div class="hsh-toast" role="status" data-hsh-toast></div></main>';
	}

	/** Title line. */
	private static function intro(): string {
		return '<header class="hsh-intro"><h1>Hearthstone</h1><p>Колоды, гайды и новости</p>'
			. '<a class="hsh-intro__all" href="' . esc_url( home_url( self::FEED_PATH ) ) . '">Вся лента</a>'
			. '<a class="hsh-intro__saved" href="' . esc_url( home_url( '/account/' ) ) . '" rel="nofollow" data-hsh-saved aria-label="Закладки">' . self::icon( 'bookmark' ) . '<span>Закладки</span><b data-hsh-count hidden></b></a></header>';
	}

	/**
	 * Six newest articles.
	 *
	 * @param list<array<string, mixed>> $items Articles.
	 */
	private static function front( array $items ): string {
		$html = '';
		foreach ( $items as $index => $item ) {
			$html .= self::lead( $item, $index );
		}
		return '' === $html ? '' : '<section class="hsh-front" aria-label="Последние статьи">' . $html . '</section>';
	}

	/** Bar with running events; the whole list opens in a dialog. */
	private static function now(): string {
		$events = array_filter( HS_New_Home_Promo::events( current_datetime()->format( 'Y-m-d' ) ), static fn( array $event ): bool => '' !== $event['bar'] );
		if ( ! $events ) {
			return '';
		}
		$html = '';
		foreach ( array_slice( $events, 0, 3 ) as $event ) {
			$html .= '<span class="hsh-now__event">' . self::icon( 'bg' === $event['icon'] ? 'bg-teal' : $event['icon'] ) . esc_html( $event['bar'] ) . ( '' === $event['short'] ? '' : ' <small>' . esc_html( $event['short'] ) . '</small>' ) . '</span>';
		}
		return '<button type="button" class="hsh-now" data-hsh-open="events" aria-haspopup="dialog"><strong>Прямо сейчас</strong>' . $html . '<b>Все события</b>' . self::icon( 'right' ) . '</button>';
	}

	/**
	 * Deck of the day, meta changes and Battlegrounds leaders.
	 *
	 * @param array<string, mixed>|null $deck Deck of the day.
	 */
	private static function today( ?array $deck ): string {
		$moved  = HS_New_Home_Today::meta();
		$best   = HS_New_Home_Today::heroes();
		$meta   = array_map(
			static fn( array $row ): array => array(
				'url'   => home_url( $row['url'] ),
				'image' => $row['image'],
				'name'  => $row['name'],
				'value' => ( $row['change'] > 0 ? '+' : '−' ) . number_format( abs( $row['change'] ), 1, ',', '' ) . ' п.п.',
				'tone'  => $row['change'] > 0 ? 'up' : 'down',
			),
			$moved['rows']
		);
		$heroes = array_map(
			static fn( array $row ): array => array(
				'url'   => home_url( '/battleground/heroes/' ),
				'image' => $row['image'],
				'name'  => $row['name'],
				'value' => $row['place'],
				'tone'  => 'place',
			),
			$best['rows']
		);
		if ( null === $deck && ! $meta && ! $heroes ) {
			return '';
		}
		return '<section class="hsh-today" aria-labelledby="hsh-today">'
			. self::heading( array( 'spark', 'Сегодня в Hearthstone' ), '<time datetime="' . esc_attr( current_datetime()->format( 'Y-m-d' ) ) . '">' . self::icon( 'calendar' ) . esc_html( date_i18n( 'j F' ) ) . '</time>', 'hsh-today' )
			. '<div class="hsh-today__in">' . ( null === $deck ? '' : self::daily( $deck ) )
			. self::stats( 'meta', array( 'trend', 'Что изменилось в мете', 'В мете' ), array( 'Доля игр за сутки и за патч' . self::dated( $moved['at'] ), '/meta/' ), $meta )
			. self::stats( 'heroes', array( 'bg-teal', 'Лидеры Полей сражений', 'Топ БГ' ), array( 'Среднее место за 7 дней · топ-50%' . self::dated( $best['at'] ), '/battleground/heroes/' ), $heroes )
			. '</div></section>';
	}

	/**
	 * Date of numbers that are not fresh.
	 *
	 * @param int $at Unix time, 0 for fresh ones.
	 */
	private static function dated( int $at ): string {
		return $at > 0 ? ' · данные на ' . wp_date( 'j F', $at ) : '';
	}

	/**
	 * Deck of the day over the hero of its class.
	 *
	 * @param array<string, mixed> $deck Deck.
	 */
	private static function daily( array $deck ): string {
		$art = '' === $deck['class'] ? '' : ' style="--hsh-art:url(' . esc_url( HS_New_Home_Today::class_art( $deck['class'] ) ) . ')"';
		return '<article class="hsh-daily"' . $art . '>'
			. '<h3>' . self::icon( 'std' ) . 'Колода дня</h3>'
			. '<a class="hsh-daily__deck" href="' . esc_url( $deck['url'] ) . '"><strong>' . esc_html( $deck['title'] ) . '</strong>'
			. '<span><b>' . esc_html( number_format( $deck['winrate'], 1, ',', '' ) ) . '%</b> побед · ' . esc_html( number_format_i18n( $deck['games'] ) ) . ' ' . esc_html( HS_Archetypes_Render_Parts::plural( $deck['games'], 'игра', 'игры', 'игр' ) )
			. ( $deck['dust'] > 0 ? self::dust( $deck['dust'] ) : '' ) . '</span></a>' . self::copy( $deck, 'Копировать код' ) . '</article>';
	}

	/**
	 * Three rows; on phones the first one is the button that opens the rest.
	 *
	 * @param string                                 $key  Block.
	 * @param array{0: string, 1: string, 2: string} $head Icon, heading, short name.
	 * @param array{0: string, 1: string}            $note What the number is, address of the full list.
	 * @param list<array<string, string>>            $rows url, image, name, value and tone (up, down or place).
	 */
	private static function stats( string $key, array $head, array $note, array $rows ): string {
		if ( ! $rows ) {
			return '';
		}
		$html = '';
		foreach ( $rows as $row ) {
			$html .= '<a class="hsh-stat" href="' . esc_url( $row['url'] ) . '">' . self::stat( $row ) . '</a>';
		}
		return '<article class="hsh-stats hsh-stats--' . $key . '"><button type="button" class="hsh-stat hsh-stats__toggle" aria-expanded="false" aria-controls="hsh-stats-' . $key . '" data-hsh-toggle><span class="hsh-stats__key">' . self::icon( $head[0] ) . esc_html( $head[2] ) . '</span>' . self::stat( $rows[0] ) . self::icon( 'chev' ) . '</button>'
			. '<div class="hsh-stats__body" id="hsh-stats-' . $key . '"><h3><a href="' . esc_url( home_url( $note[1] ) ) . '">' . self::icon( $head[0] ) . esc_html( $head[1] ) . '</a></h3><p class="hsh-note">' . esc_html( $note[0] ) . '</p>' . $html . '</div></article>';
	}

	/**
	 * Name with a number.
	 *
	 * @param array<string, string> $row See stats().
	 */
	private static function stat( array $row ): string {
		return '<span class="hsh-stat__img">' . ( '' === $row['image'] ? '' : '<img src="' . esc_url( $row['image'] ) . '" alt="" width="30" height="30" loading="lazy" decoding="async">' ) . '</span>'
			. '<span class="hsh-stat__name">' . esc_html( $row['name'] ) . '</span><b class="hsh-stat__value is-' . $row['tone'] . '">' . esc_html( $row['value'] ) . '</b>';
	}

	/**
	 * Subscribers' articles.
	 *
	 * @param list<array<string, mixed>> $items Articles.
	 */
	private static function club( array $items ): string {
		if ( ! $items ) {
			return '';
		}
		$crest = '<svg class="hsh-crest" aria-hidden="true" focusable="false" viewBox="0 0 56 54" fill="none"><defs><linearGradient id="hsh-metal" x1="0" x2=".28" y1="0" y2="1"><stop stop-color="#fff5be"/><stop offset=".37" stop-color="#ffdc72"/><stop offset=".76" stop-color="#ee952d"/><stop offset="1" stop-color="#fff0a2"/></linearGradient></defs><path d="M28 4 38 21 51 12 45 39Q28 35 11 39L5 12 18 21Z" fill="url(#hsh-metal)" stroke="#ffe8a0" stroke-width="1.5" stroke-linejoin="round"/><path d="m6 14 12 9-6 13zm44 0-12 9 6 13z" fill="#ce731a"/><path d="M28 5v30l-9-13z" fill="#fff3a7"/><path d="m28 15 7 11-7 9-7-9z" fill="#a15623"/><path d="m28 18 4.7 8-4.7 6.5-4.7-6.5z" fill="#2c88cf"/><path d="m28 18 1 7-5.7 1Z" fill="#b4fbff"/><path d="M11 43q17-4 34 0l-1 5q-16-3.5-32 0z" fill="url(#hsh-metal)"/><g fill="#fff0a1"><circle cx="5" cy="12" r="3"/><circle cx="51" cy="12" r="3"/><circle cx="28" cy="5" r="3.5"/></g></svg>';
		return '<section class="hsh-club" aria-labelledby="hsh-club" style="--hsh-art:url(' . esc_url( HS_New_Home_Page::asset( 'img/vip.webp' ) ) . ')"><div class="hsh-club__head"><div class="hsh-club__brand">' . $crest
			. '<h2 id="hsh-club">Manacost <em>VIP</em></h2><p>Мета-отчёты и гайды от топ-игроков</p></div>'
			. '<a class="hsh-club__join" href="' . esc_url( HS_New_Home_Promo::BOOSTY ) . '" rel="noopener" target="_blank">Подписаться<span> на Boosty</span></a>'
			. '<a class="hsh-club__all" href="' . esc_url( home_url( '/viprazdel/' ) ) . '">Все VIP-статьи' . self::icon( 'right' ) . '</a></div>'
			. '<div class="hsh-club__feed">' . self::cards( $items, 'mode', '105px' ) . '</div></section>';
	}

	/**
	 * Most copied decks.
	 *
	 * @param array<string, mixed>|null $day Deck of the day.
	 */
	private static function popular( ?array $day ): string {
		$html = '';
		foreach ( HS_New_Home_Today::popular( $day ) as $deck ) {
			$art   = HS_New_Home_Today::deck_art( $deck );
			$html .= '<div class="hsh-build"><a href="' . esc_url( $deck['url'] ) . '">'
				. ( '' === $art ? '' : '<span class="hsh-build__img"><img src="' . esc_url( $art ) . '" alt="" width="43" height="43" loading="lazy" decoding="async"></span>' )
				. '<span class="hsh-build__text"><span class="hsh-build__name" role="heading" aria-level="3">' . esc_html( $deck['title'] ) . '</span>' . ( $deck['dust'] > 0 ? self::dust( $deck['dust'] ) : '' ) . '</span></a>'
				. self::copy( $deck, '' ) . '</div>';
		}
		return self::shelf( 'decks', array( 'flame', 'Популярные сборки' ), array( 'Все колоды', self::DECKS_PATH . '?hs_period=7&hs_sort=copies&hs_mode=standart' ), '' === $html ? '' : '<p class="hsh-note">Стандарт · по числу копирований за неделю</p><div class="hsh-rail">' . $html . '</div>' );
	}

	/**
	 * Price in dust.
	 *
	 * @param int $dust Amount.
	 */
	private static function dust( int $dust ): string {
		return '<span class="hsh-dust">' . self::icon( 'dust' ) . esc_html( number_format( $dust, 0, ',', "\u{202F}" ) ) . ' пыли</span>';
	}

	/**
	 * Copy button of a deck.
	 *
	 * @param array<string, mixed> $deck Deck.
	 * @param string               $text Visible text or ''.
	 */
	private static function copy( array $deck, string $text ): string {
		return '<button type="button" class="hsh-copy" data-hsh-copy="' . esc_attr( $deck['code'] ) . '" data-deck="' . (int) $deck['id'] . '" aria-label="' . esc_attr( 'Копировать код: ' . $deck['title'] ) . '">' . self::icon( 'copy' ) . ( '' === $text ? '' : '<span>' . esc_html( $text ) . '</span>' ) . '</button>';
	}

	/** Expansion and Battlegrounds season; tabs on phones. */
	private static function seasons(): string {
		$tabs   = '';
		$panels = '';
		foreach ( HS_New_Home_Promo::SEASONS as $key => $season ) {
			$first = '' === $tabs;
			$tabs .= '<button type="button" role="tab" id="hsh-tab-' . $key . '" aria-controls="hsh-season-' . $key . '" aria-selected="' . ( $first ? 'true' : 'false' ) . '"' . ( $first ? '' : ' tabindex="-1"' ) . '>' . self::icon( $season['tab'][0] ) . esc_html( $season['tab'][1] ) . '</button>';
			$links = '';
			foreach ( $season['links'] as list( $icon, $name, $path ) ) {
				$links .= '<a href="' . esc_url( home_url( $path ) ) . '">' . self::icon( $icon ) . '<span>' . esc_html( $name ) . '</span>' . self::icon( 'right' ) . '</a>';
			}
			$panels .= '<section class="hsh-season hsh-season--' . $key . ( $first ? ' is-current' : '' ) . '" id="hsh-season-' . $key . '" aria-labelledby="hsh-season-name-' . $key . '"><div class="hsh-season__art"><img src="' . esc_url( HS_New_Home_Page::asset( $season['image'][0] ) ) . '" alt="" width="' . $season['image'][1] . '" height="' . $season['image'][2] . '" loading="lazy" decoding="async"></div>'
				. '<div class="hsh-season__name"><p>' . esc_html( $season['over'] ) . '</p><h2 id="hsh-season-name-' . $key . '">' . esc_html( $season['name'] ) . '</h2></div><div class="hsh-season__links">' . $links . '</div></section>';
		}
		return '<div class="hsh-seasons" data-hsh-tabs><div class="hsh-seasons__tabs" role="tablist" aria-label="Материалы по режиму">' . $tabs . '</div>' . $panels . '</div>';
	}

	/**
	 * Most read of the week in batches of four.
	 *
	 * @param list<array<string, mixed>> $items Articles.
	 */
	private static function picks( array $items ): string {
		$batches = array_filter( array_chunk( $items, 4 ), static fn( array $batch ): bool => 4 === count( $batch ) );
		$html    = '';
		foreach ( $batches as $batch ) {
			$html .= '<div class="hsh-grid hsh-grid--four"' . ( '' === $html ? '' : ' hidden' ) . '>' . self::cards( $batch, 'mode', self::FOUR ) . '</div>';
		}
		if ( '' === $html ) {
			return '';
		}
		$next = count( $batches ) > 1 ? '<button type="button" class="hsh-more" data-hsh-next>' . self::icon( 'refresh' ) . 'Другая подборка</button>' : '';
		return '<section class="hsh-shelf hsh-shelf--picks" aria-labelledby="hsh-picks">' . self::heading( array( 'star', 'Выбор недели' ), $next, 'hsh-picks' ) . $html . '</section>';
	}

	/** Two last buttons. */
	private static function finish(): string {
		$paths = HS_New_Home_Posts::random_paths();
		return '<div class="hsh-finish">' . ( $paths ? '<button type="button" class="hsh-button hsh-button--line" data-hsh-random="' . esc_attr( (string) wp_json_encode( $paths ) ) . '">' . self::icon( 'dice' ) . 'Случайная статья</button>' : '' )
			. '<a class="hsh-button" href="' . esc_url( home_url( self::FEED_PATH ) ) . '">Все публикации</a></div>';
	}

	/** Events and the guest's bookmarks. */
	private static function dialogs(): string {
		$list = '';
		foreach ( HS_New_Home_Promo::events( current_datetime()->format( 'Y-m-d' ) ) as $event ) {
			$list .= '<a class="hsh-event" href="' . esc_url( home_url( $event['path'] ) ) . '">' . self::icon( 'bg' === $event['icon'] ? 'bg-teal' : $event['icon'] )
				. '<span><strong>' . esc_html( $event['title'] ) . '</strong><span>' . esc_html( $event['text'] ) . '</span></span>' . ( '' === $event['when'] ? '' : '<small>' . esc_html( $event['when'] ) . '</small>' ) . '</a>';
		}
		$html = '' === $list ? '' : self::dialog( 'events', 'Прямо сейчас', $list );
		return $html . self::dialog( 'saved', 'Закладки', '<div data-hsh-list></div><a class="hsh-button" href="' . esc_url( home_url( '/account/' ) ) . '" rel="nofollow" data-hsh-account>Войти, чтобы закладки были на всех устройствах</a>' );
	}

	/**
	 * Dialog window.
	 *
	 * @param string $key   Name.
	 * @param string $title Heading.
	 * @param string $body  Escaped content.
	 */
	private static function dialog( string $key, string $title, string $body ): string {
		return '<dialog class="hsh-dialog" data-hsh-dialog="' . $key . '" aria-labelledby="hsh-dialog-' . $key . '"><div class="hsh-dialog__top"><h2 id="hsh-dialog-' . $key . '">' . esc_html( $title ) . '</h2><button type="button" data-hsh-close aria-label="Закрыть">' . self::icon( 'close' ) . '</button></div>' . $body . '</dialog>';
	}

	/**
	 * Section with a heading; nothing without content.
	 *
	 * @param string                      $key     Section.
	 * @param array{0: string, 1: string} $head    Icon and title.
	 * @param array{0: string, 1: string} $more    Text and path of the link to everything.
	 * @param string                      $content Escaped content.
	 */
	private static function shelf( string $key, array $head, array $more, string $content ): string {
		if ( '' === $content ) {
			return '';
		}
		return '<section class="hsh-shelf hsh-shelf--' . $key . '" aria-labelledby="hsh-' . $key . '-title">' . self::heading( $head, '<a class="hsh-more" href="' . esc_url( home_url( $more[1] ) ) . '">' . esc_html( $more[0] ) . '</a>', 'hsh-' . $key . '-title' ) . $content . '</section>';
	}

	/**
	 * Heading line of a section.
	 *
	 * @param array{0: string, 1: string} $head Icon and title.
	 * @param string                      $side Escaped right side.
	 * @param string                      $id   Heading id or ''.
	 */
	private static function heading( array $head, string $side, string $id = '' ): string {
		return '<div class="hsh-heading"><h2' . ( '' === $id ? '' : ' id="' . esc_attr( $id ) . '"' ) . '>' . self::icon( $head[0] ) . esc_html( $head[1] ) . '</h2>' . $side . '</div>';
	}

	/**
	 * Cards in columns.
	 *
	 * @param string                     $columns three or four.
	 * @param list<array<string, mixed>> $items   Articles.
	 * @param string                     $caption See card().
	 */
	private static function grid( string $columns, array $items, string $caption ): string {
		return $items ? '<div class="hsh-grid hsh-grid--' . $columns . '">' . self::cards( $items, $caption, 'three' === $columns ? self::THREE : self::FOUR ) . '</div>' : '';
	}

	/**
	 * Cards one under another.
	 *
	 * @param list<array<string, mixed>> $items Articles.
	 */
	private static function rows( array $items ): string {
		return $items ? '<div class="hsh-rows">' . self::cards( $items, 'topic', self::ROW, array( 'date' => true ) ) . '</div>' : '';
	}

	/**
	 * Four newest of the rest; the others wait for the script.
	 *
	 * @param list<array<string, mixed>> $items Articles.
	 */
	private static function missed( array $items ): string {
		if ( ! $items ) {
			return '';
		}
		return '<div class="hsh-rows hsh-rows--two" data-hsh-missed>' . self::cards( array_slice( $items, 0, 4 ), 'mode', self::ROW, array( 'date' => true ) )
			. self::cards(
				array_slice( $items, 4 ),
				'mode',
				self::ROW,
				array(
					'date'   => true,
					'hidden' => true,
				)
			) . '</div>';
	}

	/**
	 * Cards of a list.
	 *
	 * @param list<array<string, mixed>> $items   Articles.
	 * @param string                     $caption See card().
	 * @param string                     $sizes   Displayed cover widths.
	 * @param array<string, mixed>       $options See card().
	 */
	private static function cards( array $items, string $caption, string $sizes, array $options = array() ): string {
		return implode( '', array_map( static fn( array $item ): string => self::card( $item, $caption, $sizes, $options ), $items ) );
	}
}
