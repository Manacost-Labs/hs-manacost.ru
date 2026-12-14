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
		add_action( 'template_redirect', array( self::class, 'category_meta' ), 1 );
		add_action( 'indexpilot_register_variables', array( self::class, 'variables' ) );
		// IndexPilot passes the page context; the same filter decides the robots meta and the sitemap entry.
		add_filter( 'indexpilot_robots', array( self::class, 'robots' ), 20, 2 );
	}

	/**
	 * Apply metadata only after the VIP listing query has confirmed the requested page exists.
	 *
	 * @param WP_Post $post    Hub page.
	 * @param int     $paged   Listing page number.
	 * @param bool    $variant A filtered or noncanonical request.
	 */
	public static function vip_meta( WP_Post $post, int $paged, bool $variant ): void {
		if ( is_preview() || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return;
		}
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		if ( 'hs-manacost.ru' === $host && empty( wp_robots_noindex( array() )['noindex'] ) && ( $variant || $paged > 1 ) ) {
			add_filter(
				'indexpilot_robots',
				static fn( $robots ): array => $variant
					? array( 'noindex', in_array( 'nofollow', (array) $robots, true ) ? 'nofollow' : 'follow' )
					: array_merge( array( 'index', 'follow' ), self::PREVIEW_LIMITS ),
				30
			);
		}
		if ( $variant || $paged < 2 ) {
			return;
		}

		$canonical = static fn(): string => 'https://hs-manacost.ru/viprazdel/page/' . $paged . '/';
		add_filter( 'indexpilot_canonical', $canonical, 20 );
		add_filter( 'aioseo_canonical_url', $canonical, 20 );
		add_filter(
			'get_canonical_url',
			static fn( string $url, WP_Post $subject ): string => $subject->ID === $post->ID ? $canonical() : $url,
			20,
			2
		);
		foreach ( array( 'pre_get_document_title', 'wp_title', 'indexpilot_title', 'aioseo_title' ) as $hook ) {
			add_filter( $hook, static fn(): string => 'VIP-раздел Hearthstone — страница ' . $paged . ' | Манакост', 100000 );
		}
		foreach ( array( 'indexpilot_description', 'aioseo_description' ) as $hook ) {
			add_filter( $hook, static fn(): string => 'Страница ' . $paged . ' VIP-раздела Манакост. Анонсы гайдов по Hearthstone, разборов меты и колод. Полные материалы доступны подписчикам.', 100000 );
		}
	}

	/** Distinguish editorial archives from the live deck, news and strategy feeds. */
	public static function category_meta(): void {
		$title = match ( true ) {
			is_category( 'polya-srazhenij' ) => 'Поля сражений Hearthstone — тир-лист героев и стратегии | Манакост',
			is_category( 'novosti' ) => 'Новости и патчи Hearthstone — изменения баланса | Манакост',
			is_category( 'meta-game' ) => 'Мета Hearthstone — отчёты недели и популярные колоды | Манакост',
			default => '',
		};
		if ( '' === $title || is_feed() || is_paged() || 'new' !== HS_Category_Archive::sort() ) {
			return;
		}
		foreach ( array( 'pre_get_document_title', 'wp_title', 'indexpilot_title', 'aioseo_title' ) as $hook ) {
			add_filter( $hook, static fn() => $title, 100000 );
		}
		if ( ! is_category( 'polya-srazhenij' ) ) {
			return;
		}
		foreach ( array( 'indexpilot_description', 'aioseo_description' ) as $hook ) {
			add_filter( $hook, static fn() => 'Поля сражений Hearthstone: тир-лист героев, актуальные сборки и финальные столы, разборы патчей и гайды по стратегиям, а также рейтинг игроков.', 1000 );
		}
	}

	/**
	 * Top Battlegrounds hub placed above the «Новые / Популярные» tabs on page 1 only.
	 *
	 * Four tiles advertise the key BG pages: hero tier list, final boards, strategy guides and the latest
	 * patch. Each tile carries one live hint (leader by average place, a fresh final board, the guide
	 * count, the patch title); a tile falls back to a static hint when its data is missing or stale,
	 * so links never disappear.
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

		$heroes = self::bg_heroes_tile();
		$tiles  = array(
			$heroes,
			self::bg_games_tile( $games, $heroes['card'] ),
			self::bg_guides_tile(),
			self::bg_patch_tile( $rows ),
		);
		$html   = '';
		foreach ( $tiles as $tile ) {
			$html .= self::bg_tile( $tile );
		}

		return '<section class="hs-cat-bg-hub" aria-labelledby="hs-bg-hub-title">'
			. '<div class="hs-cat-bg-hub__top">'
			. '<h2 class="hs-cat-bg-hub__title" id="hs-bg-hub-title">Актуально на Полях сражений</h2>'
			. ( '' !== $badge ? '<p class="hs-cat-bg-hub__context">' . esc_html( $badge ) . '</p>' : '' )
			. '</div>'
			. '<ul class="hs-cat-bg-hub__tiles">' . $html . '</ul>'
			. '</section>';
	}

	/**
	 * One hub tile: square art, page name, live hint and a quiet note, all inside one link.
	 *
	 * @param array<string, string> $tile Tile href, name, art, lead (safe HTML) and note.
	 */
	private static function bg_tile( array $tile ): string {
		$art  = '' !== $tile['art'] ? $tile['art'] : plugin_dir_url( __FILE__ ) . 'art/battlegrounds-820.webp';
		$zoom = '' !== $tile['art'] && ! empty( $tile['zoom'] ) ? ' hs-cat-bg-hub__art--zoom' : '';
		return '<li class="hs-cat-bg-hub__tile"><a href="' . esc_url( $tile['href'] ) . '">'
			. '<span class="hs-cat-bg-hub__art' . $zoom . '"><img src="' . esc_url( $art ) . '" alt="" width="64" height="64" loading="lazy" decoding="async"></span>'
			. '<span class="hs-cat-bg-hub__body">'
			. '<span class="hs-cat-bg-hub__name">' . esc_html( $tile['name'] ) . '</span>'
			. '<span class="hs-cat-bg-hub__lead">' . $tile['lead'] . '</span>'
			. ( '' !== $tile['note'] ? '<span class="hs-cat-bg-hub__note">' . esc_html( $tile['note'] ) . '</span>' : '' )
			. '</span></a></li>';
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
	 * Hero tier list tile: the leader by average place from the stored snapshot.
	 *
	 * @return array{href: string, name: string, art: string, lead: string, note: string, card: string}
	 */
	private static function bg_heroes_tile(): array {
		$tile  = array(
			'href' => home_url( '/battleground/heroes/' ),
			'name' => 'Тир-лист героев',
			'art'  => '',
			'lead' => 'Среднее место каждого героя',
			'note' => 'Обновляется каждый день',
			'card' => '',
		);
		$slice = class_exists( 'HS_BG_Heroes_Data' ) ? HS_BG_Heroes_Data::slice( HS_BG_Heroes_Data::DEFAULT_MMR, HS_BG_Heroes_Data::DEFAULT_PERIOD ) : null;
		if ( null === $slice || ! empty( $slice['stale'] ) || array() === $slice['heroes'] ) {
			return $tile;
		}
		$top  = HS_BG_Heroes_Data::sort( $slice['heroes'] )[0];
		$name = is_string( $top['name'] ?? null ) ? trim( $top['name'] ) : '';
		$avg  = is_numeric( $top['avg'] ?? null ) ? (float) $top['avg'] : 0.0;
		if ( '' === $name || $avg <= 0.0 ) {
			return $tile;
		}
		$card         = is_string( $top['id'] ?? null ) ? $top['id'] : '';
		$fetched      = (int) $slice['fetched'];
		$date         = $fetched > 0 ? wp_date( 'j F', $fetched ) : false;
		$tile['card'] = $card;
		$tile['art']  = '' !== $card && class_exists( 'HS_BG_Heroes_Render' ) ? HS_BG_Heroes_Render::art( $card, 256 ) : '';
		$tile['lead'] = 'Лидер: ' . esc_html( $name ) . ', ср. место <b>' . esc_html( number_format( $avg, 2, ',', '' ) ) . '</b>';
		$tile['note'] = '7 дней · Топ-50% MMR' . ( is_string( $date ) && '' !== $date ? ' · ' . $date : '' );
		return $tile;
	}

	/**
	 * Final boards tile: one fresh example board, preferring a known minion type and a hero other than the tier leader.
	 *
	 * @param list<array<string, mixed>> $games  Stored BG final-board games.
	 * @param string                     $leader Card id of the tier list leader, so two tiles do not repeat one portrait.
	 * @return array{href: string, name: string, art: string, lead: string, note: string}
	 */
	private static function bg_games_tile( array $games, string $leader ): array {
		$tile = array(
			'href' => home_url( '/battleground/games/' ),
			'name' => 'Финальные столы и сборки',
			'art'  => '',
			'lead' => 'Сборки из реальных партий',
			'note' => 'Столы игроков с высоким рейтингом',
		);
		if ( array() === $games || ! class_exists( 'HS_BG_Games_Render' ) || ! class_exists( 'HS_BG_Games_Filters' ) ) {
			return $tile;
		}
		$game   = self::bg_pick_game( $games, $leader );
		$hero   = class_exists( 'HS_BG_Games_Catalog' ) ? HS_BG_Games_Catalog::name( (string) ( $game['hero'] ?? '' ) ) : '';
		$tribe  = HS_BG_Games_Render::TRIBES[ (string) ( $game['tribe'] ?? '' ) ][0] ?? '';
		$rating = (int) ( $game['rating'] ?? 0 );
		if ( '' === $hero ) {
			return $tile;
		}
		$tile['art']  = HS_BG_Games_Render::art( HS_BG_Games_Filters::hero_of( $game ) );
		$tile['lead'] = 'Свежий стол: ' . esc_html( $hero );
		$tile['note'] = trim( implode( ' · ', array_filter( array( $tribe, $rating > 0 ? number_format( $rating, 0, ',', "\u{00A0}" ) . ' MMR' : '' ) ) ) );
		return $tile;
	}

	/**
	 * Strategy guides tile: number of guides in the rubric.
	 *
	 * @return array{href: string, name: string, art: string, lead: string, note: string}
	 */
	private static function bg_guides_tile(): array {
		$slug  = 'gajdy-po-strategijam-polej-srazhenij';
		$term  = function_exists( 'get_category_by_slug' ) ? get_category_by_slug( $slug ) : false;
		$count = $term instanceof WP_Term ? (int) $term->count : 0;
		$forms = array( 'гайд', 'гайда', 'гайдов' );
		$last  = $count % 10;
		$teen  = $count % 100 >= 11 && $count % 100 <= 14;
		$form  = $teen || 0 === $last || $last >= 5 ? $forms[2] : ( 1 === $last ? $forms[0] : $forms[1] );
		return array(
			'href' => home_url( '/category/polya-srazhenij/' . $slug . '/' ),
			'name' => 'Гайды по стратегиям',
			'art'  => self::bg_strategy_art(),
			'zoom' => '1',
			'lead' => $count > 0 ? '<b>' . esc_html( (string) $count ) . '</b> ' . $form . ' по сборкам' : 'Как собрать сильный стол',
			'note' => 'Что собирать под каждый тип существ',
		);
	}

	/** Cover art of the first strategy in the bundled editorial catalog (no live overlays needed for one image), or empty string. */
	private static function bg_strategy_art(): string {
		if ( ! class_exists( 'HS_BG_Strategies' ) || ! defined( 'WPMU_PLUGIN_DIR' ) ) {
			return '';
		}
		$data = HS_BG_Strategies::bundled();
		foreach ( (array) ( $data['rows'] ?? array() ) as $row ) {
			$art = is_array( $row ) && is_string( $row['cover'] ?? null ) ? $row['cover'] : '';
			if ( 1 === preg_match( '#^assets/[a-z0-9]+\.webp$#D', $art ) ) {
				return plugin_dir_url( WPMU_PLUGIN_DIR . '/hs-bg-strategies/embed.php' ) . $art;
			}
		}
		return '';
	}

	/**
	 * Latest patch tile from the current page rows, or the seasons archive.
	 *
	 * @param array<mixed> $rows Current page rows.
	 * @return array{href: string, name: string, art: string, lead: string, note: string}
	 */
	private static function bg_patch_tile( array $rows ): array {
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$title = is_string( $row['title'] ?? null ) ? $row['title'] : '';
			$url   = is_string( $row['url'] ?? null ) ? $row['url'] : '';
			if ( '' !== $url && 1 === preg_match( '/(?:патч|обновлен)/iu', $title ) ) {
				$id  = (int) ( $row['id'] ?? 0 );
				$art = $id > 0 && function_exists( 'get_the_post_thumbnail_url' ) ? get_the_post_thumbnail_url( $id, 'thumbnail' ) : '';
				return array(
					'href' => $url,
					'name' => 'Последний патч',
					'art'  => is_string( $art ) ? $art : '',
					'lead' => esc_html( $title ),
					'note' => '',
				);
			}
		}
		return array(
			'href' => home_url( '/battleground/seasons/' ),
			'name' => 'Сезоны и патчи',
			'art'  => '',
			'lead' => 'Что менялось в каждом сезоне',
			'note' => '',
		);
	}

	/**
	 * Example game for the final boards tile: the newest game with a known minion type and another hero
	 * than the tier leader, then the newest with a known type, then the newest.
	 *
	 * @param non-empty-list<array<string, mixed>> $games  Stored BG games, newest first.
	 * @param string                               $leader Card id of the tier list leader.
	 * @return array<string, mixed>
	 */
	private static function bg_pick_game( array $games, string $leader ): array {
		$typed = array_values( array_filter( $games, static fn( array $game ): bool => isset( HS_BG_Games_Render::TRIBES[ (string) ( $game['tribe'] ?? '' ) ] ) ) );
		foreach ( $typed as $game ) {
			if ( HS_BG_Games_Filters::hero_of( $game ) !== $leader ) {
				return $game;
			}
		}
		return $typed[0] ?? $games[0];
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
