<?php
/**
 * Search meta of tag pages under IndexPilot: template variables and the rule for service tags.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tag pages are indexable (IndexPilot → Настройки → Таксономии → Метки). This class adds what IndexPilot
 * cannot know about this site:
 *
 * - %hs_tag_topics%  — what the tag's posts are, by their rubrics: «гайды, колоды и новости»;
 * - %hs_tag_summary% — a factual description: number of posts, topics, date of the latest post;
 * - service tags (SERVICE_TAGS) stay out of the index and the sitemap;
 * - a tag with one or two posts is opened although IndexPilot closes such «thin» archives: every tag
 *   names a topic (owner decision 2026-12-06). An empty tag stays closed.
 *
 * Template settings and rollback: docs/runbooks/tag-pages-seo.md.
 */
final class HS_Category_Archive_Seo {

	/** Tags that pick posts for home page blocks rather than name a topic: their pages repeat the home feed. */
	public const SERVICE_TAGS = array( 'home' );

	/** Preview directives IndexPilot adds to every indexable page. */
	private const PREVIEW_LIMITS = array( 'max-image-preview:large', 'max-snippet:-1', 'max-video-preview:-1' );

	/** Hook registration; independent of the template kill switch, the meta does not depend on it. */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'battlegrounds_meta' ), 1 );
		add_action( 'indexpilot_register_variables', array( self::class, 'variables' ) );
		// IndexPilot passes the page context; the same filter decides the robots meta and the sitemap entry.
		add_filter( 'indexpilot_robots', array( self::class, 'robots' ), 20, 2 );
	}

	/** The mode archive covers updates and guides. The tier list ranks individual builds. */
	public static function battlegrounds_meta(): void {
		if ( ! is_category( 'polya-srazhenij' ) || is_feed() || is_paged() || 'new' !== HS_Category_Archive::sort() ) {
			return;
		}
		foreach ( array( 'pre_get_document_title', 'wp_title', 'indexpilot_title', 'aioseo_title' ) as $hook ) {
			add_filter( $hook, static fn() => 'Поля сражений Hearthstone — тир-лист героев и стратегии | Манакост', 100000 );
		}
		foreach ( array( 'indexpilot_description', 'aioseo_description' ) as $hook ) {
			add_filter( $hook, static fn() => 'Поля сражений Hearthstone: тир-лист героев, актуальные сборки и финальные столы, разборы патчей и гайды по стратегиям, а также рейтинг игроков.', 1000 );
		}
	}

	/**
	 * Top Battlegrounds hub block placed above the «Новые / Популярные» tabs on page 1 only.
	 *
	 * Shows current season and patch, direct navigation to core BG sections, top-3 heroes with
	 * average placement and real source date, and 3 example final boards. Numeric blocks hide
	 * cleanly when stats are unavailable or stale without breaking links or articles.
	 *
	 * @param WP_Term      $term  Current category or tag.
	 * @param int          $paged Archive page number.
	 * @param string       $sort  Current listing sort (new|popular).
	 * @param array<mixed> $rows  Article rows of the current page.
	 */
	public static function battlegrounds_hub( WP_Term $term, int $paged, string $sort = 'new', array $rows = array() ): string {
		if ( 1 !== $paged || 'new' !== $sort || 'category' !== $term->taxonomy || 'polya-srazhenij' !== $term->slug ) {
			return '';
		}

		$games  = class_exists( 'HS_BG_Games_Sync' ) ? HS_BG_Games_Sync::feed()['games'] : array();
		$season = self::bg_season_label();
		$patch  = array() !== $games && class_exists( 'HS_BG_Games_Meta' ) ? HS_BG_Games_Meta::patch( $games ) : '';
		$badge  = trim( implode( ' · ', array_filter( array( $season, '' !== $patch ? 'патч ' . $patch : '' ) ) ) );

		$patch_link = self::bg_patch_link( $rows );
		$nav_links  = array(
			array( home_url( '/battleground/heroes/' ), 'Тир-лист героев' ),
			array( home_url( '/battleground/games/' ), 'Финальные столы и сборки' ),
			array( home_url( '/category/polya-srazhenij/gajdy-po-strategijam-polej-srazhenij/' ), 'Гайды по стратегиям' ),
			$patch_link,
		);
		$links_html = '';
		foreach ( $nav_links as list( $href, $label ) ) {
			$links_html .= '<li><a class="hs-cat-bg-hub__pill" href="' . esc_url( $href ) . '">' . esc_html( $label ) . '</a></li>';
		}

		$heroes_block = self::bg_top_heroes_block( $games );
		$builds_block = self::bg_sample_builds_block( $games );
		$grid_html    = ( '' !== $heroes_block || '' !== $builds_block )
			? '<div class="hs-cat-bg-hub__grid">' . $heroes_block . $builds_block . '</div>'
			: '';

		return '<section class="hs-cat-bg-hub" aria-labelledby="hs-bg-hub-title">'
			. '<div class="hs-cat-bg-hub__top">'
			. '<h2 class="hs-cat-bg-hub__title" id="hs-bg-hub-title">Актуально на Полях сражений</h2>'
			. ( '' !== $badge ? '<p class="hs-cat-bg-hub__context">' . esc_html( $badge ) . '</p>' : '' )
			. '</div>'
			. '<nav class="hs-cat-bg-hub__nav" aria-label="Ключевые разделы Полей сражений"><ul>' . $links_html . '</ul></nav>'
			. $grid_html
			. '</section>';
	}

	/** Current Battlegrounds season label, e.g. «15-й сезон», or empty string. */
	private static function bg_season_label(): string {
		if ( ! class_exists( 'HS_Expansions_Seasons' ) ) {
			return '';
		}
		$sets = HS_Expansions_Seasons::sets();
		return isset( $sets[0] ) ? $sets[0]['name'] : '';
	}

	/**
	 * Link to the latest patch post from the current page rows, or to the seasons archive.
	 *
	 * @param array<mixed> $rows Current page rows.
	 * @return array{0: string, 1: string}
	 */
	private static function bg_patch_link( array $rows ): array {
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$title = is_string( $row['title'] ?? null ) ? $row['title'] : '';
			$url   = is_string( $row['url'] ?? null ) ? $row['url'] : '';
			if ( '' !== $url && 1 === preg_match( '/(?:патч|обновлен)/iu', $title ) ) {
				return array( $url, 'Последний патч' );
			}
		}
		return array( home_url( '/battleground/seasons/' ), 'Сезоны и патчи' );
	}

	/**
	 * Top-3 Battlegrounds heroes by average placement from the stored snapshot, or empty string on missing/stale data.
	 *
	 * @param list<array<string, mixed>> $games Stored BG final-board games for optional hero landing links.
	 */
	private static function bg_top_heroes_block( array $games ): string {
		if ( ! class_exists( 'HS_BG_Heroes_Data' ) ) {
			return '';
		}
		$slice = HS_BG_Heroes_Data::slice( HS_BG_Heroes_Data::DEFAULT_MMR, HS_BG_Heroes_Data::DEFAULT_PERIOD );
		if ( null === $slice || ! empty( $slice['stale'] ) || count( $slice['heroes'] ) < 3 ) {
			return '';
		}
		$links = class_exists( 'HS_BG_Games_Meta' ) ? HS_BG_Games_Meta::landing_links( $games )['heroes'] : array();
		$items = self::bg_hero_items( array_slice( HS_BG_Heroes_Data::sort( $slice['heroes'] ), 0, 3 ), $links );
		if ( '' === $items ) {
			return '';
		}
		$fetched = $slice['fetched'];
		$date    = $fetched > 0 ? wp_date( 'j F', $fetched ) : false;
		$meta    = '7 дней · Топ-50% MMR' . ( is_string( $date ) && '' !== $date ? ' · данные от ' . $date : '' );
		return '<div class="hs-cat-bg-hub__card">'
			. '<h3 class="hs-cat-bg-hub__sub">Топ-3 героя по среднему месту</h3>'
			. '<ol class="hs-cat-bg-hub__list">' . $items . '</ol>'
			. '<p class="hs-cat-bg-hub__meta">' . esc_html( $meta ) . '</p>'
			. '</div>';
	}

	/**
	 * Renders top hero list items for the Battlegrounds hub.
	 *
	 * @param list<array<string, mixed>> $heroes Top hero rows.
	 * @param array<string, string>      $links  Hero card id => landing URL map.
	 */
	private static function bg_hero_items( array $heroes, array $links ): string {
		$items = '';
		foreach ( $heroes as $hero ) {
			$name = is_string( $hero['name'] ?? null ) ? trim( $hero['name'] ) : '';
			$avg  = is_numeric( $hero['avg'] ?? null ) ? (float) $hero['avg'] : 0.0;
			if ( '' === $name || $avg <= 0.0 ) {
				continue;
			}
			$card   = is_string( $hero['card'] ?? null ) ? $hero['card'] : '';
			$href   = '' !== $card && isset( $links[ $card ] ) ? $links[ $card ] : home_url( '/battleground/heroes/' );
			$items .= '<li><a href="' . esc_url( $href ) . '"><span class="hs-cat-bg-hub__name">' . esc_html( $name ) . '</span>'
				. '<span class="hs-cat-bg-hub__metric">' . esc_html( number_format( $avg, 2, ',', '' ) ) . ' ср. место</span></a></li>';
		}
		return $items;
	}

	/**
	 * Up to 3 recent example final-board builds from stored Battlegrounds games, or empty string when unavailable.
	 *
	 * @param list<array<string, mixed>> $games Stored BG final-board games.
	 */
	private static function bg_sample_builds_block( array $games ): string {
		if ( array() === $games || ! class_exists( 'HS_BG_Games_Render' ) || ! class_exists( 'HS_BG_Games_Page' ) ) {
			return '';
		}
		$items = '';
		foreach ( self::bg_pick_sample_games( $games ) as $game ) {
			$id = (string) ( $game['id'] ?? '' );
			if ( '' === $id ) {
				continue;
			}
			$hero   = HS_BG_Games_Render::hero_name( $game );
			$tribe  = HS_BG_Games_Render::TRIBES[ (string) ( $game['tribe'] ?? '' ) ][0] ?? '';
			$rating = (int) ( $game['rating'] ?? 0 );
			$detail = trim( implode( ' · ', array_filter( array( $tribe, $rating > 0 ? number_format( $rating, 0, ',', "\u{00A0}" ) . ' MMR' : '' ) ) ) );
			$items .= '<li><a href="' . esc_url( HS_BG_Games_Page::game_url( $id ) ) . '"><span class="hs-cat-bg-hub__name">' . esc_html( $hero ) . '</span>'
				. ( '' !== $detail ? '<span class="hs-cat-bg-hub__metric">' . esc_html( $detail ) . '</span>' : '' ) . '</a></li>';
		}
		if ( '' === $items ) {
			return '';
		}
		return '<div class="hs-cat-bg-hub__card">'
			. '<h3 class="hs-cat-bg-hub__sub">Примеры сборок из финальных столов</h3>'
			. '<ul class="hs-cat-bg-hub__list">' . $items . '</ul>'
			. '<p class="hs-cat-bg-hub__meta"><a href="' . esc_url( HS_BG_Games_Page::url() ) . '">Все финальные столы →</a></p>'
			. '</div>';
	}

	/**
	 * Picks up to 3 example games preferring distinct minion tribes.
	 *
	 * @param list<array<string, mixed>> $games Stored BG games.
	 * @return list<array<string, mixed>>
	 */
	private static function bg_pick_sample_games( array $games ): array {
		$picked = array();
		$tribes = array();
		foreach ( $games as $game ) {
			$tribe = (string) ( $game['tribe'] ?? '' );
			if ( '' !== $tribe && ! isset( $tribes[ $tribe ] ) && isset( HS_BG_Games_Render::TRIBES[ $tribe ] ) ) {
				$picked[]         = $game;
				$tribes[ $tribe ] = true;
				if ( 3 === count( $picked ) ) {
					return $picked;
				}
			}
		}
		$seen = array_flip( array_map( 'strval', array_column( $picked, 'id' ) ) );
		foreach ( $games as $game ) {
			$id = (string) ( $game['id'] ?? '' );
			if ( '' !== $id && ! isset( $seen[ $id ] ) ) {
				$picked[]    = $game;
				$seen[ $id ] = true;
				if ( 3 === count( $picked ) ) {
					break;
				}
			}
		}
		return $picked;
	}

	/**
	 * Mode-specific help on the landing page only.
	 *
	 * @param WP_Term $term  Current category or tag.
	 * @param int     $paged Archive page.
	 */
	public static function battlegrounds_links( WP_Term $term, int $paged ): string {
		if ( 1 !== $paged || 'category' !== $term->taxonomy || 'polya-srazhenij' !== $term->slug ) {
			return '';
		}
		return '<section class="hs-cat-bg-help" aria-labelledby="hs-bg-help-title">'
			. '<h2 id="hs-bg-help-title">Как играть на Полях сражений</h2>'
			. '<p>В Hearthstone Battlegrounds вы собираете команду прямо в таверне. В начале партии выберите героя, покупайте существ за золото и улучшайте таверну. Перед автоматическим боем расставьте существ в порядке атаки слева направо.</p>'
			. '<p>Сравните <a href="/battleground/heroes/">героев по среднему месту</a>, подберите <a href="/battleground/strategies/">сборку по ключевым картам</a> и посмотрите, как выглядят <a href="/battleground/games/">финальные столы</a> в реальных партиях.</p>'
			. '<h3>Где посмотреть рейтинг игроков</h3>'
			. '<p>Откройте <a href="https://hearthstone.blizzard.com/ru-ru/community/leaderboards?region=EU&amp;leaderboardId=battlegrounds">таблицу лидеров Blizzard</a> и выберите свой регион и сезон. Рейтинг относится к игроку. Среднее место в тир-листе показывает результат героя или сборки за много партий.</p>'
			. '<h3>Что изменилось в новом сезоне</h3>'
			. '<p>В <a href="/battleground/seasons/">истории сезонов</a> собраны даты старта и разборы обновлений. Сверьте доступных существ и заклинания в <a href="https://hearthstone.blizzard.com/ru-ru/battlegrounds/">библиотеке карт Полей сражений</a>.</p>'
			. '</section>';
	}

	/**
	 * Register the template variables of tag pages.
	 *
	 * @param mixed $registry IndexPilot\Variables\VariableRegistry.
	 */
	public static function variables( $registry ): void {
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'register' ) ) {
			return;
		}
		$registry->register(
			'hs_tag_topics',
			static function ( $context ): string {
				$tag = self::tag( $context );
				return null === $tag ? '' : self::topics_text( HS_Category_Archive_Data::tag_topics( $tag ) );
			}
		);
		$registry->register(
			'hs_tag_summary',
			static function ( $context ): string {
				$tag = self::tag( $context );
				return null === $tag ? '' : self::summary( $tag );
			}
		);
	}

	/**
	 * Service tags stay out of the index; tags with posts are open even below IndexPilot's thin-archive
	 * threshold. The same filter decides the IndexPilot sitemap entry. Links stay followed.
	 *
	 * Runs at priority 20: a noindex added by another filter before it is lifted like the thin-archive one.
	 * Close a tag with the IndexPilot settings or its noindex box, or from a filter after priority 20.
	 *
	 * @param mixed $robots  Directives, e.g. array( 'index', 'follow', 'max-snippet:-1' ).
	 * @param mixed $context IndexPilot\Resolver\Context.
	 * @return mixed
	 */
	public static function robots( $robots, $context = null ) {
		$tag = self::tag( $context );
		if ( null === $tag ) {
			return $robots;
		}
		$list   = (array) $robots;
		$follow = in_array( 'nofollow', $list, true ) ? 'nofollow' : 'follow';
		if ( in_array( $tag->slug, self::SERVICE_TAGS, true ) ) {
			return array( 'noindex', $follow );
		}
		if ( in_array( 'noindex', $list, true ) && $tag->count > 0 && ! self::closed_on_purpose( $tag, $context ) ) {
			return array_merge( array( 'index', $follow ), self::PREVIEW_LIMITS );
		}
		return $robots;
	}

	/**
	 * Whether IndexPilot closes a tag page for a reason other than its post count: the tag settings, the
	 * «noindex» box of this tag, or a deeper page while paged archives are closed. Without IndexPilot's
	 * settings the page counts as closed on purpose.
	 *
	 * @param WP_Term $tag     Tag.
	 * @param mixed   $context IndexPilot\Resolver\Context.
	 */
	private static function closed_on_purpose( WP_Term $tag, $context ): bool {
		$factory = array( 'IndexPilot\\Plugin', 'instance' );
		if ( ! is_callable( $factory ) ) {
			return true;
		}
		$plugin = $factory();
		if ( ! is_object( $plugin ) || ! method_exists( $plugin, 'settings' ) ) {
			return true;
		}
		$settings = $plugin->settings();
		if ( ! is_object( $settings ) || ! method_exists( $settings, 'taxonomy' ) || ! method_exists( $settings, 'general' ) ) {
			return true;
		}
		// The same tag settings MetaResolver uses, including the indexpilot_term_config filter.
		$config = (array) apply_filters( 'indexpilot_term_config', $settings->taxonomy( 'post_tag' ), $context );
		$page   = is_object( $context ) ? (int) ( $context->page ?? 1 ) : 1;
		return ! empty( $config['noindex'] )
			|| ( $page > 1 && ! $settings->general( 'index_paged_archives' ) )
			|| filter_var( get_term_meta( $tag->term_id, '_indexpilot_noindex', true ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Tag of an IndexPilot term context, or null for any other page.
	 *
	 * @param mixed $context IndexPilot\Resolver\Context.
	 */
	public static function tag( $context ): ?WP_Term {
		if ( ! is_object( $context ) || 'term' !== ( $context->type ?? '' ) || 'post_tag' !== ( $context->subtype ?? '' ) ) {
			return null;
		}
		$tag = get_term( (int) ( $context->object_id ?? 0 ), 'post_tag' );
		return $tag instanceof WP_Term && 'post_tag' === $tag->taxonomy ? $tag : null;
	}

	/**
	 * Search description of a tag page from what the page shows: the counters and the rubrics.
	 *
	 * Empty when the tag has a description in WordPress (IndexPilot then uses it) or no posts.
	 *
	 * @param WP_Term $tag Tag.
	 */
	public static function summary( WP_Term $tag ): string {
		if ( '' !== trim( wp_strip_all_tags( (string) $tag->description ) ) ) {
			return '';
		}
		$stats = HS_Category_Archive_Data::stats( $tag );
		if ( $stats['total'] < 1 ) {
			return '';
		}
		$topics = self::topics_text( HS_Category_Archive_Data::tag_topics( $tag ) );
		$text   = HS_Category_Archive_Data::heading_name( $tag ) . ': ' . $stats['total'] . ' '
			. HS_Category_Archive_View::plural( $stats['total'], 'материал', 'материала', 'материалов' ) . ' на Манакосте'
			. ( '' !== $topics ? ' — ' . $topics : '' ) . '.';
		// IndexPilot cuts a long description by sentences, so the date goes last.
		if ( $stats['latest'] > 0 ) {
			$text .= ' Последнее обновление — ' . wp_date( 'j F Y', $stats['latest'] ) . '.';
		}
		return $text;
	}

	/**
	 * Visible text under the title of a tag page without a description in WordPress.
	 *
	 * @param WP_Term $tag Tag.
	 */
	public static function intro( WP_Term $tag ): string {
		$name   = html_entity_decode( $tag->name, ENT_QUOTES, 'UTF-8' );
		$topics = self::topics_text( HS_Category_Archive_Data::tag_topics( $tag ) );
		if ( '' === $topics ) {
			return 'Все материалы Манакоста по теме «' . $name . '».';
		}
		return mb_strtoupper( mb_substr( $topics, 0, 1 ) ) . mb_substr( $topics, 1 ) . ' по теме «' . $name . '» — все материалы Манакоста с этим тегом.';
	}

	/**
	 * «гайды», «гайды и новости», «гайды, колоды и новости».
	 *
	 * @param string[] $topics Topic words.
	 */
	public static function topics_text( array $topics ): string {
		$topics = array_values( $topics );
		$last   = array_pop( $topics );
		if ( null === $last ) {
			return '';
		}
		return array() === $topics ? $last : implode( ', ', $topics ) . ' и ' . $last;
	}
}
