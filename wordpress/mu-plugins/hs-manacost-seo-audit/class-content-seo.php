<?php
/**
 * On-page SEO, Schema.org freshness, content image alt enrichment, and AdSense CLS reservation.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles post-level schema/title hygiene, card/content image alt enrichment, and AdSense CLS guard.
 */
final class HS_Manacost_SEO_Content {

	/**
	 * Maximum age in days for a post to keep schema.org NewsArticle instead of Article.
	 */
	public const NEWS_MAX_AGE_DAYS = 30;

	/**
	 * Minimum UTF-8 length below which a singular post title without game/brand gets the suffix.
	 */
	public const SHORT_TITLE_LIMIT = 40;

	/**
	 * Additional global query parameters Yandex should strip via Clean-param in robots.txt.
	 *
	 * @var array<int, string>
	 */
	public const YANDEX_EXTRA_CLEAN_PARAMS = array(
		'__cf_chl_captcha_tk__',
		'__cf_chl_tk',
		'__cf_chl_rt_tk',
		'__cf_chl_f_tk',
		'__cf_chl_jschl_tk__',
		'__cf_chl_managed_tk__',
		'replytocom',
		'fb_comment_id',
		'hs_final',
		'v',
		'pagination',
		'incident_browser_check',
		'mbstx',
		'w3tc_note',
		'preview',
	);

	/**
	 * Non-indexable filter parameters on /hearthstone-top-decks/ that Yandex should collapse.
	 * Intentionally excludes hs_page, hs_mode, hs_class, and hero so canonical pagination,
	 * archetype mode variants, and BG hero URLs remain indexable.
	 *
	 * @var array<int, string>
	 */
	public const YANDEX_DECKS_CLEAN_PARAMS = array(
		'hs_sort',
		'hs_tags_mode',
		'hs_period',
		'hs_dust_max',
		'hs_search',
		'hs_games_min',
		'hs_winrate_min',
		'hs_rank',
		'hs_streamer',
		'hs_source',
		'hs_tags',
		'hs_archetype',
		'tag_top_deck_legend',
	);

	/**
	 * Brand alternate names published on WebSite and Organization Schema.org entities.
	 *
	 * @var array<int, string>
	 */
	public const BRAND_ALTERNATE_NAMES = array( 'Манакост', 'Manacost', 'HS Manacost', 'ХС Манакост' );

	/**
	 * Official brand profiles merged into Organization.sameAs.
	 *
	 * @var array<int, string>
	 */
	public const BRAND_SAME_AS = array( 'https://vk.com/manacost', 'https://t.me/manacost_ru' );

	/**
	 * Curated fallback titles for bare-titled hub pages when no custom SEO title is configured.
	 *
	 * @var array<string, string>
	 */
	private const CURATED_PAGE_TITLES = array(
		'volnyj'    => 'Вольный режим Hearthstone — топ колоды и мета | Манакост',
		'viprazdel' => 'VIP раздел — гайды, колоды и аналитика Hearthstone | Манакост',
	);

	/**
	 * Curated fallback descriptions for shortcode/template-only pages whose body yields no excerpt.
	 *
	 * @var array<string, string>
	 */
	private const CURATED_PAGE_DESCRIPTIONS = array(
		'volnyj'                  => 'Актуальные топ колоды Вольного режима Hearthstone (Wild), гайды, мета-отчёты и подборки архетипов на Манакост.',
		'viprazdel'               => 'VIP-раздел Манакост: расширенные гайды по Hearthstone, разборы колод, мета-отчёты и аналитика для подписчиков.',
		'feedback'                => 'Обратная связь с редакцией Манакост: вопросы по сайту, сотрудничество и предложения по материалам о Hearthstone.',
		'jobs'                    => 'Актуальные вакансии в команде Манакост: набор авторов, редакторов, переводчиков и помощников по игре Hearthstone.',
		'reklama-na-sajte'        => 'Размещение рекламы и партнёрских интеграций на сайте Манакост — крупнейшем русскоязычном портале по Hearthstone.',
		'strimy'                  => 'Трансляции и стримы по Hearthstone на Манакост: прямые эфиры игроков, турниры, разборы колод и актуальной меты.',
		'dopolneniya-hearthstone' => 'Все дополнения и приключения Hearthstone на Манакост: обзоры сетов, карты, механики и история обновлений.',
	);

	/**
	 * Cached card-ID to Russian card-name map for the current request.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $card_names = null;

	/**
	 * Registers schema, content alt and AdSense CLS hooks.
	 */
	public static function register(): void {
		add_filter( 'indexpilot_robots', array( self::class, 'library_robots' ), 30, 2 );
		add_filter( 'indexpilot_title', array( self::class, 'filter_fallback_title' ), 90, 2 );
		add_filter( 'indexpilot_robots', array( self::class, 'demo_robots' ), 31, 2 );
		add_filter( 'indexpilot_description', array( self::class, 'filter_fallback_description' ), 90, 2 );
		add_filter( 'robots_txt', array( self::class, 'filter_robots_txt_clean_param' ), 900, 2 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'filter_schema_graph' ), 20, 2 );
		add_action( 'template_redirect', array( self::class, 'send_feed_robots_header' ), 20 );
		add_filter( 'feed_links_show_comments_feed', '__return_false' );
		add_action( 'rss2_ns', array( self::class, 'render_rss_media_namespace' ) );
		add_filter( 'the_excerpt_rss', array( self::class, 'filter_rss_excerpt' ), 20 );
		add_action( 'rss2_item', array( self::class, 'render_rss_media_item' ) );
		add_filter( 'the_content', array( self::class, 'fill_content_image_alts' ), 95 );
		add_action( 'wp_head', array( self::class, 'render_adsense_cls_css' ), 5 );
	}

	/**
	 * Adds Yandex Clean-param directives for Cloudflare challenge and junk query parameters
	 * on the primary indexable host only.
	 *
	 * @param string $output    Robots.txt content.
	 * @param bool   $is_public Whether search engines are allowed.
	 * @return string
	 */
	public static function filter_robots_txt_clean_param( string $output, $is_public ): string {
		if ( ! $is_public || ! self::should_send_feed_robots_header() ) {
			return $output;
		}
		return self::append_yandex_clean_param( $output );
	}

	/**
	 * Pure idempotent helper that appends missing Yandex Clean-param entries to robots.txt.
	 *
	 * @param string $output Robots.txt content.
	 * @return string
	 */
	public static function append_yandex_clean_param( string $output ): string {
		$lines = array_values(
			array_filter(
				array(
					self::build_clean_param_line( $output, self::YANDEX_EXTRA_CLEAN_PARAMS ),
					self::build_clean_param_line( $output, self::YANDEX_DECKS_CLEAN_PARAMS, '/hearthstone-top-decks/' ),
				),
				static fn( string $line ): bool => '' !== $line
			)
		);

		if ( array() === $lines ) {
			return $output;
		}

		$eol   = str_contains( $output, "\r\n" ) ? "\r\n" : "\n";
		$block = implode( $eol, $lines );

		if ( '' === trim( $output ) ) {
			return $block . $eol;
		}

		if ( preg_match_all( '/^Clean-param:[^\r\n]*/mi', $output, $matches, PREG_OFFSET_CAPTURE ) > 0 ) {
			$last = end( $matches[0] );
			if ( is_array( $last ) ) {
				$offset = (int) $last[1] + strlen( (string) $last[0] );
				return substr( $output, 0, $offset ) . $eol . $block . substr( $output, $offset );
			}
		}

		if ( 1 === preg_match( '/^Sitemap:/mi', $output, $sm_match, PREG_OFFSET_CAPTURE ) ) {
			$offset = (int) $sm_match[0][1];
			return substr( $output, 0, $offset ) . $block . $eol . $eol . substr( $output, $offset );
		}

		return rtrim( $output ) . $eol . $block . $eol;
	}

	/**
	 * Builds a single Clean-param directive for parameters not already covered in robots.txt.
	 *
	 * @param string             $output     Existing robots.txt content.
	 * @param array<int, string> $params     Parameter names.
	 * @param string             $path_scope Optional path scope (e.g. '/hearthstone-top-decks/').
	 * @return string
	 */
	private static function build_clean_param_line( string $output, array $params, string $path_scope = '' ): string {
		$missing = array();
		$suffix  = '' !== $path_scope
			? '(?:&[^\r\n \t]*)?[ \t]+' . preg_quote( $path_scope, '/' ) . '[ \t]*(?:\r|$)'
			: '(?:&[^\r\n \t]*)?[ \t]*(?:\r|$)';

		foreach ( $params as $param ) {
			$quoted = preg_quote( $param, '/' );
			if ( 1 !== preg_match( '/^Clean-param:[ \t]*(?:[^\r\n \t]*&)?' . $quoted . $suffix . '/mi', $output ) ) {
				$missing[] = $param;
			}
		}

		if ( array() === $missing ) {
			return '';
		}

		return 'Clean-param: ' . implode( '&', $missing ) . ( '' !== $path_scope ? ' ' . $path_scope : '' );
	}

	/**
	 * Replaces bare single-word titles on curated hub pages (/volnyj/, /viprazdel/) only when
	 * no custom SEO title has been set (resolved title still matches the raw post_title).
	 *
	 * @param mixed $title   Resolved SEO title.
	 * @param mixed $context IndexPilot resolver context.
	 * @return mixed
	 */
	public static function filter_fallback_title( $title, $context ) {
		if ( ! is_string( $title ) || ! is_object( $context ) || ! isset( $context->type, $context->object_id )
			|| 'post' !== $context->type || 'page' !== ( $context->subtype ?? '' ) || ! function_exists( 'get_post' ) ) {
			return $title;
		}
		$post = get_post( (int) $context->object_id );
		if ( ! $post instanceof WP_Post || 'page' !== $post->post_type || 'publish' !== $post->post_status
			|| 0 !== (int) $post->post_parent || '' !== (string) $post->post_password ) {
			return $title;
		}
		$slug = strtolower( trim( (string) $post->post_name ) );
		if ( ! isset( self::CURATED_PAGE_TITLES[ $slug ] ) ) {
			return $title;
		}
		$raw = trim( html_entity_decode( wp_strip_all_tags( (string) $post->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return '' === trim( $title ) || trim( $title ) === $raw ? self::CURATED_PAGE_TITLES[ $slug ] : $title;
	}

	/**
	 * Guarantees a non-empty meta description on indexable posts, pages and taxonomy archives
	 * when neither explicit SEO meta nor body excerpt produced one (e.g. shortcode/video-only pages).
	 *
	 * @param mixed $description Resolved description.
	 * @param mixed $context     IndexPilot resolver context.
	 * @return mixed
	 */
	public static function filter_fallback_description( $description, $context ) {
		if ( is_string( $description ) && '' !== trim( $description ) ) {
			return $description;
		}
		if ( ! is_object( $context ) || ! isset( $context->type, $context->object_id )
			|| ! is_string( $context->type ) || ! is_numeric( $context->object_id ) ) {
			return $description;
		}
		if ( isset( $context->subtype ) && ! is_string( $context->subtype ) ) {
			return $description;
		}

		$type      = $context->type;
		$subtype   = isset( $context->subtype ) ? $context->subtype : '';
		$object_id = (int) $context->object_id;
		if ( $object_id <= 0 ) {
			return $description;
		}

		if ( 'post' === $type && in_array( $subtype, array( 'post', 'page' ), true ) && function_exists( 'get_post' ) ) {
			$post = get_post( $object_id );
			if ( ! $post instanceof WP_Post || $post->post_type !== $subtype
				|| 'publish' !== $post->post_status || '' !== $post->post_password ) {
				return $description;
			}
			return self::build_fallback_description( (string) $post->post_title, $subtype, (string) $post->post_name );
		}

		if ( 'term' === $type && in_array( $subtype, array( 'category', 'post_tag' ), true ) && function_exists( 'get_term' ) ) {
			$term = get_term( $object_id, $subtype );
			if ( ! $term instanceof WP_Term || $term->taxonomy !== $subtype ) {
				return $description;
			}
			return self::build_fallback_description( (string) $term->name, $subtype, (string) $term->slug );
		}

		return $description;
	}

	/**
	 * Pure fallback meta description builder for empty-description posts, pages and terms.
	 *
	 * @param string $title   Object title or term name.
	 * @param string $subtype Post type or taxonomy slug.
	 * @param string $slug    Object slug.
	 * @return string
	 */
	public static function build_fallback_description( string $title, string $subtype, string $slug = '' ): string {
		$slug_key = strtolower( trim( $slug ) );
		if ( 'page' === $subtype && isset( self::CURATED_PAGE_DESCRIPTIONS[ $slug_key ] ) ) {
			return self::CURATED_PAGE_DESCRIPTIONS[ $slug_key ];
		}

		$decoded = html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$clean   = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $decoded ) ) );
		if ( '' === $clean ) {
			return '';
		}

		if ( in_array( $subtype, array( 'category', 'post_tag' ), true ) ) {
			$suffix = ' — материалы, гайды и свежие новости Hearthstone (Хартстоун) на сайте Манакост.';
		} elseif ( 1 === preg_match( '/hearthstone|хартстоун|манакост|manacost/iu', $clean ) ) {
			$suffix = ' — читайте и смотрите на портале Манакост: гайды, колоды и разборы меты.';
		} else {
			$suffix = ' — материалы, гайды и актуальные колоды Hearthstone (Хартстоун) на сайте Манакост.';
		}

		$suffix_len = function_exists( 'mb_strlen' ) ? mb_strlen( $suffix, 'UTF-8' ) : strlen( $suffix );
		$max_title  = max( 20, 160 - $suffix_len );
		$len        = function_exists( 'mb_strlen' ) ? mb_strlen( $clean, 'UTF-8' ) : strlen( $clean );
		if ( $len > $max_title ) {
			$slice   = function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, $max_title - 1, 'UTF-8' ) : substr( $clean, 0, $max_title - 1 );
			$cut     = preg_replace( '/\s+\S*$/u', '', $slice );
			$base    = is_string( $cut ) && '' !== trim( $cut ) ? $cut : $slice;
			$trimmed = preg_replace( '/[\s.,;:–—-]+$/u', '', $base );
			$clean   = ( is_string( $trimmed ) && '' !== $trimmed ? $trimmed : $base ) . '…';
		}

		return $clean . $suffix;
	}

	/**
	 * Sends X-Robots-Tag: noindex, follow on public RSS/Atom feeds so feed XML is not indexed.
	 * Preserves stricter staging/direct/mirror policies without overriding them.
	 */
	public static function send_feed_robots_header(): void {
		if ( ! is_feed() || headers_sent() || ! self::should_send_feed_robots_header() ) {
			return;
		}
		header( 'X-Robots-Tag: noindex, follow', true );
	}

	/**
	 * Determines whether the current primary site feed should emit X-Robots-Tag: noindex, follow.
	 *
	 * @return bool
	 */
	public static function should_send_feed_robots_header(): bool {
		if ( '0' === (string) get_option( 'blog_public', '1' ) ) {
			return false;
		}
		if ( class_exists( 'Manacost_Domain_Mirror' )
			&& ( Manacost_Domain_Mirror::is_mirror() || Manacost_Domain_Mirror::is_direct_host() ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Exclude the static mockup only while its original markup remains.
	 *
	 * @param mixed $robots  Existing robots directives.
	 * @param mixed $context IndexPilot resolver context.
	 * @return mixed
	 */
	public static function demo_robots( $robots, $context ) {
		if ( 299979 !== ( $context->object_id ?? null ) || 'post' !== ( $context->type ?? null )
			|| 'page' !== ( $context->subtype ?? null ) || ! is_array( $robots ) || in_array( 'noindex', $robots, true ) ) {
			return $robots;
		}
		$page = get_post( 299979 );
		if ( ! ( $page instanceof WP_Post ) || 'page' !== $page->post_type || 'svezhie-novosti' !== $page->post_name
			|| ! str_contains( $page->post_content, '<!DOCTYPE html>' ) || ! str_contains( $page->post_content, 'Hearthstone News' )
			|| ! str_contains( $page->post_content, 'статичной вёрстке' ) ) {
			return $robots;
		}
		$robots   = array_diff( $robots, array( 'index' ) );
		$robots[] = 'noindex';
		return array_values( $robots );
	}

	/**
	 * IndexPilot builds post and page sitemaps separately. Only the page owns
	 * this shared URL. Stop excluding the post if the permalinks diverge.
	 *
	 * @param mixed $robots  Existing robots directives.
	 * @param mixed $context IndexPilot resolver context.
	 * @return mixed
	 */
	public static function library_robots( $robots, $context ) {
		if ( 298279 !== ( $context->object_id ?? null ) || 'post' !== ( $context->type ?? null )
			|| 'post' !== ( $context->subtype ?? null ) || ! is_array( $robots ) || in_array( 'noindex', $robots, true ) ) {
			return $robots;
		}

		$page = get_post( 295404 );
		$post = get_post( 298279 );
		$url  = home_url( '/biblioteka-kart/' );
		if ( ! ( $page instanceof WP_Post ) || ! ( $post instanceof WP_Post )
			|| 'page' !== $page->post_type || 'post' !== $post->post_type
			|| 'publish' !== $page->post_status || '' !== $page->post_password
			|| get_permalink( $page ) !== $url || get_permalink( $post ) !== $url
			|| url_to_postid( $url ) !== $page->ID ) {
			return $robots;
		}

		$robots   = array_diff( $robots, array( 'index' ) );
		$robots[] = 'noindex';
		return array_values( $robots );
	}

	/**
	 * Enriches a short singular post title (< 40 UTF-8 chars without Hearthstone/Манакост).
	 *
	 * @param string $title Resolved title.
	 * @return string
	 */
	public static function enrich_short_title( string $title ): string {
		$clean = trim( $title );
		if ( '' === $clean ) {
			return $title;
		}

		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $clean, 'UTF-8' ) : strlen( $clean );
		if ( $length >= self::SHORT_TITLE_LIMIT ) {
			return $title;
		}

		if ( 1 === preg_match( '/hearthstone|манакост|manacost/iu', $clean ) ) {
			return $title;
		}

		return $clean . ' — Hearthstone | Манакост';
	}

	/**
	 * Enriches WebSite/Organization schema with brand alternateName and SearchAction, and
	 * downgrades NewsArticle to Article for posts published more than 30 days ago.
	 *
	 * @param mixed $graph   IndexPilot schema graph instance.
	 * @param mixed $context IndexPilot context object.
	 */
	public static function filter_schema_graph( $graph, $context ): void {
		if ( ! is_object( $graph ) || ! method_exists( $graph, 'first' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}

		$website = $graph->first( 'WebSite' );
		if ( is_array( $website ) ) {
			$changed = false;
			if ( empty( $website['alternateName'] ) ) {
				$website['alternateName'] = self::BRAND_ALTERNATE_NAMES;
				$changed                  = true;
			}
			if ( empty( $website['potentialAction'] ) ) {
				$website['potentialAction'] = array(
					'@type'       => 'SearchAction',
					'target'      => array(
						'@type'       => 'EntryPoint',
						'urlTemplate' => home_url( '/?s={search_term_string}' ),
					),
					'query-input' => 'required name=search_term_string',
				);
				$changed                    = true;
			}
			if ( $changed ) {
				$graph->add( $website );
			}
		}

		$org = $graph->first( 'Organization' );
		if ( is_array( $org ) ) {
			$updated_org = self::enrich_organization_schema( $org );
			if ( null !== $updated_org ) {
				$graph->add( $updated_org );
			}
		}

		$node = $graph->first( 'NewsArticle' );
		if ( ! is_array( $node ) ) {
			return;
		}

		$published_ts = 0;
		if ( ! empty( $node['datePublished'] ) && is_string( $node['datePublished'] ) ) {
			$parsed       = strtotime( $node['datePublished'] );
			$published_ts = false !== $parsed ? $parsed : 0;
		}

		if ( 0 === $published_ts && is_object( $context ) && ! empty( $context->object_id ) && function_exists( 'get_post_time' ) ) {
			$published_ts = (int) get_post_time( 'U', true, (int) $context->object_id );
		}

		if ( $published_ts > 0 && self::should_downgrade_news_article( $published_ts, time() ) ) {
			$node['@type'] = 'Article';
			$graph->add( $node );
		}
	}

	/**
	 * Enriches Organization schema with brand alternateName and official sameAs profiles.
	 *
	 * @param array<string, mixed> $org Organization schema node.
	 * @return array<string, mixed>|null Updated node, or null when already complete.
	 */
	private static function enrich_organization_schema( array $org ): ?array {
		$changed = false;
		if ( empty( $org['alternateName'] ) ) {
			$org['alternateName'] = self::BRAND_ALTERNATE_NAMES;
			$changed              = true;
		}
		$raw_same_as = $org['sameAs'] ?? array();
		if ( is_string( $raw_same_as ) ) {
			$raw_same_as = array( $raw_same_as );
		}
		$existing = is_array( $raw_same_as )
			? array_values( array_filter( array_map( 'strval', $raw_same_as ), static fn( string $u ): bool => '' !== trim( $u ) ) )
			: array();
		$seen     = array();
		$merged   = array();
		foreach ( array_merge( $existing, self::BRAND_SAME_AS ) as $profile_url ) {
			$key = rtrim( strtolower( trim( $profile_url ) ), '/' );
			if ( '' !== $key && ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$merged[]     = trim( $profile_url );
			}
		}
		if ( $merged !== $existing ) {
			$org['sameAs'] = $merged;
			$changed       = true;
		}
		return $changed ? $org : null;
	}

	/**
	 * Checks whether a NewsArticle timestamp is older than the allowed freshness window.
	 *
	 * @param int $published_ts Publish Unix timestamp.
	 * @param int $now          Current Unix timestamp.
	 * @return bool
	 */
	public static function should_downgrade_news_article( int $published_ts, int $now ): bool {
		return $published_ts > 0 && ( $now - $published_ts ) > ( self::NEWS_MAX_AGE_DAYS * DAY_IN_SECONDS );
	}

	/**
	 * Fills empty or missing alt attributes on content images using the HS card dictionary,
	 * attachment metadata, or the post title as a safe fallback.
	 *
	 * @param string $content Rendered post HTML.
	 * @return string
	 */
	public static function fill_content_image_alts( string $content ): string {
		if ( '' === $content || false === stripos( $content, '<img' ) || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $content;
		}

		$fallback_title = '';
		if ( function_exists( 'get_the_title' ) ) {
			$fallback_title = trim( html_entity_decode( wp_strip_all_tags( (string) get_the_title() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}

		return self::enrich_img_alts_in_html( $content, self::card_name_map(), $fallback_title );
	}

	/**
	 * Pure helper that populates missing/empty alt attributes in HTML img tags.
	 *
	 * @param string                $html           HTML fragment.
	 * @param array<string, string> $card_names     Uppercase card ID => Russian card name.
	 * @param string                $fallback_title Post title fallback.
	 * @return string
	 */
	public static function enrich_img_alts_in_html( string $html, array $card_names, string $fallback_title = '' ): string {
		if ( '' === $html || false === stripos( $html, '<img' ) || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $html;
		}

		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			$existing_alt = $processor->get_attribute( 'alt' );
			if ( is_string( $existing_alt ) && '' !== trim( $existing_alt ) ) {
				continue;
			}

			if ( 'true' === strtolower( (string) $processor->get_attribute( 'aria-hidden' ) ) ) {
				continue;
			}

			$classes = (string) $processor->get_attribute( 'class' );
			if ( 1 === preg_match( '/(?:^|\s)(?:deck-chip-icon|hs-chip-icon|deck-class-icon|hs-mi-deck-icon|deck-archetype-link-logo)(?:\s|$)/', $classes ) ) {
				continue;
			}

			$src      = (string) ( $processor->get_attribute( 'data-lazy-src' ) ?? $processor->get_attribute( 'src' ) ?? '' );
			$resolved = self::resolve_card_alt_from_src( $src, $card_names );

			if ( '' === $resolved && 1 === preg_match( '/\bwp-image-(\d+)\b/', $classes, $att_match ) ) {
				$resolved = self::resolve_attachment_alt( (int) $att_match[1] );
			}

			if ( '' === $resolved && '' !== $fallback_title ) {
				$resolved = $fallback_title;
			}

			if ( '' !== $resolved ) {
				$processor->set_attribute( 'alt', $resolved );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Attempts to resolve a Hearthstone card name from a card image URL.
	 *
	 * @param string                $src        Image URL.
	 * @param array<string, string> $card_names Uppercase card ID => Russian card name.
	 * @return string
	 */
	public static function resolve_card_alt_from_src( string $src, array $card_names ): string {
		if ( '' === $src || empty( $card_names ) ) {
			return '';
		}

		$decoded = rawurldecode( $src );
		if ( 1 !== preg_match( '#(?:/|=)([A-Z0-9]{2,12}_[A-Z0-9_]{2,24})\.(?:png|webp|jpe?g)(?:\?|$)#i', $decoded, $matches ) ) {
			return '';
		}

		$card_id = strtoupper( $matches[1] );
		return $card_names[ $card_id ] ?? '';
	}

	/**
	 * Declares the Media RSS namespace on RSS 2.0 feeds so Google Discover and feed readers parse cover images.
	 */
	public static function render_rss_media_namespace(): void {
		echo "xmlns:media=\"http://search.yahoo.com/mrss/\"\n";
	}

	/**
	 * Fills empty RSS item descriptions from IndexPilot meta description or the public lead without leaking locked VIP text.
	 *
	 * @param mixed $excerpt Existing RSS excerpt.
	 * @return mixed
	 */
	public static function filter_rss_excerpt( $excerpt ) {
		if ( is_string( $excerpt ) && '' !== trim( $excerpt ) ) {
			return $excerpt;
		}
		if ( ! function_exists( 'get_post' ) ) {
			return $excerpt;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
			return $excerpt;
		}
		$meta_desc = function_exists( 'get_post_meta' )
			? (string) get_post_meta( $post->ID, '_indexpilot_description', true )
			: '';
		$built     = self::build_rss_description(
			$meta_desc,
			(string) $post->post_content,
			(string) $post->post_title,
			(string) $post->post_type,
			(string) $post->post_name
		);
		return '' !== $built ? self::encode_rss_text( $built ) : $excerpt;
	}

	/**
	 * Encodes plain text safely for RSS2 CDATA and non-CDATA RSS descriptions, preventing ]]> breakout and XML control chars.
	 *
	 * @param string $text Plain description text.
	 * @return string
	 */
	public static function encode_rss_text( string $text ): string {
		$clean = self::strip_xml_control_chars( $text );
		return htmlspecialchars( $clean, ENT_XML1 | ENT_NOQUOTES, 'UTF-8' );
	}

	/**
	 * Strips characters disallowed in XML 1.0 documents.
	 *
	 * @param string $text Raw string.
	 * @return string
	 */
	private static function strip_xml_control_chars( string $text ): string {
		return (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $text );
	}

	/**
	 * Pure RSS description builder: prefers explicit SEO description, then unlocked body lead, then title fallback.
	 *
	 * @param string $meta_description Saved IndexPilot meta description.
	 * @param string $content          Raw post_content.
	 * @param string $title            Post title.
	 * @param string $post_type        Post type.
	 * @param string $slug             Post slug.
	 * @return string
	 */
	public static function build_rss_description(
		string $meta_description,
		string $content,
		string $title,
		string $post_type = 'post',
		string $slug = ''
	): string {
		$clean_meta = self::clean_rss_plain_text( $meta_description );
		if ( '' !== $clean_meta ) {
			return $clean_meta;
		}

		$public = self::strip_locked_blocks( $content );
		if ( function_exists( 'strip_shortcodes' ) ) {
			$public = strip_shortcodes( $public );
		}
		// Drop any unregistered shortcodes (including [tag=val]) so raw tags never leak into RSS.
		$public = (string) preg_replace( '/\[\/?[a-zA-Z][a-zA-Z0-9_\-]*(?:[^\]]*)?\]/', ' ', $public );
		$plain  = self::clean_rss_plain_text( $public );

		if ( '' !== $plain ) {
			return self::clip_rss_text( $plain, 220 );
		}

		return self::clean_rss_plain_text( self::build_fallback_description( $title, $post_type, $slug ) );
	}

	/**
	 * Normalizes HTML/entities/control characters into single-line plain text suitable for RSS.
	 *
	 * @param string $raw Raw HTML or text.
	 * @return string
	 */
	private static function clean_rss_plain_text( string $raw ): string {
		$decoded = html_entity_decode( wp_strip_all_tags( $raw ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$safe    = self::strip_xml_control_chars( $decoded );
		return trim( (string) preg_replace( '/\s+/u', ' ', $safe ) );
	}

	/**
	 * Clips plain RSS text on a word boundary to the requested character limit.
	 *
	 * @param string $plain Plain text.
	 * @param int    $limit Max UTF-8 length.
	 * @return string
	 */
	private static function clip_rss_text( string $plain, int $limit ): string {
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $plain, 'UTF-8' ) : strlen( $plain );
		if ( $len <= $limit ) {
			return $plain;
		}
		$slice   = function_exists( 'mb_substr' ) ? mb_substr( $plain, 0, $limit - 1, 'UTF-8' ) : substr( $plain, 0, $limit - 1 );
		$cut     = preg_replace( '/\s+\S*$/u', '', $slice );
		$base    = is_string( $cut ) && '' !== trim( $cut ) ? $cut : $slice;
		$trimmed = preg_replace( '/[\s.,;:–—-]+$/u', '', $base );
		return ( is_string( $trimmed ) && '' !== $trimmed ? $trimmed : $base ) . '…';
	}

	/**
	 * Strips VIP/paywall shortcode blocks before text extraction so locked content never leaks into RSS.
	 * Handles nested same-tag/mixed lockers, [tag=val] syntax, and unclosed lockers (fail-closed).
	 *
	 * @param string $content Raw post_content.
	 * @return string
	 */
	public static function strip_locked_blocks( string $content ): string {
		if ( ! str_contains( $content, '[' ) ) {
			return $content;
		}
		$tag_pattern = '(?:panelVIP|vip_locker|private|onp-sl|(?:[a-zA-Z0-9_-]*(?:lock|paywall|premium|restrict|members|boosty)[a-zA-Z0-9_-]*))';
		$regex       = '/\[\s*(\/?)\s*(' . $tag_pattern . ')(?![a-zA-Z0-9_-])([^\]]*)\]/i';
		if ( preg_match_all( $regex, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) <= 0 ) {
			return $content;
		}

		$result = '';
		$cursor = 0;
		$stack  = array();

		foreach ( $matches as $token ) {
			$tag = strtolower( (string) $token[2][0] );
			if ( str_contains( $tag, 'block' ) ) {
				continue;
			}
			$pos      = (int) $token[0][1];
			$len      = strlen( (string) $token[0][0] );
			$is_close = '/' === (string) $token[1][0];
			$is_self  = ! $is_close && str_ends_with( rtrim( (string) $token[3][0] ), '/' );

			if ( empty( $stack ) ) {
				$result .= substr( $content, $cursor, $pos - $cursor ) . ' ';
			}
			$cursor = $pos + $len;

			if ( $is_self ) {
				continue;
			}
			if ( ! $is_close ) {
				$stack[] = $tag;
			} elseif ( ! empty( $stack ) ) {
				$top_index = array_search( $tag, array_reverse( $stack, true ), true );
				if ( false !== $top_index ) {
					$stack = array_slice( $stack, 0, (int) $top_index );
				}
			}
		}

		if ( empty( $stack ) ) {
			$result .= substr( $content, $cursor );
		}
		return $result;
	}

	/**
	 * Emits a Media RSS <media:content> element for the post cover image using attachment metadata only (no disk I/O).
	 */
	public static function render_rss_media_item(): void {
		if ( ! function_exists( 'get_post' ) || ! function_exists( 'wp_get_attachment_image_src' ) ) {
			return;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
			return;
		}
		$image_id = function_exists( 'get_post_thumbnail_id' ) ? (int) get_post_thumbnail_id( $post ) : 0;
		if ( $image_id <= 0 && function_exists( 'get_post_meta' ) ) {
			$image_id = (int) get_post_meta( $post->ID, '_indexpilot_og_image_id', true );
		}
		if ( $image_id <= 0 ) {
			return;
		}
		$src = wp_get_attachment_image_src( $image_id, 'full' );
		if ( ! is_array( $src ) || '' === $src[0] ) {
			return;
		}
		$mime = function_exists( 'get_post_mime_type' ) ? (string) get_post_mime_type( $image_id ) : '';
		$tag  = self::format_rss_media_tag(
			$src[0],
			$mime,
			(int) $src[1],
			(int) $src[2]
		);
		if ( '' !== $tag ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- format_rss_media_tag escapes every attribute for XML context.
			echo $tag . "\n";
		}
	}

	/**
	 * Formats a safe <media:content /> XML element for a validated HTTP(S) image URL.
	 *
	 * @param string $url    Image URL.
	 * @param string $mime   Attachment MIME type.
	 * @param int    $width  Image width in pixels.
	 * @param int    $height Image height in pixels.
	 * @return string
	 */
	public static function format_rss_media_tag( string $url, string $mime = '', int $width = 0, int $height = 0 ): string {
		$clean = trim( self::strip_xml_control_chars( explode( '#', $url, 2 )[0] ) );
		if ( '' === $clean || 1 !== preg_match( '/^https?:\/\/\S+$/i', $clean ) ) {
			return '';
		}
		$esc_url = function_exists( 'esc_url' ) ? esc_url( $clean, array( 'http', 'https' ) ) : htmlspecialchars( $clean, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		if ( '' === $esc_url ) {
			return '';
		}
		$attrs = array(
			'url="' . $esc_url . '"',
			'medium="image"',
		);
		if ( 1 === preg_match( '/^image\/[a-z0-9.+-]+$/i', $mime ) ) {
			$attrs[] = 'type="' . strtolower( $mime ) . '"';
		}
		if ( $width > 0 ) {
			$attrs[] = 'width="' . $width . '"';
		}
		if ( $height > 0 ) {
			$attrs[] = 'height="' . $height . '"';
		}
		return "\t\t<media:content " . implode( ' ', $attrs ) . ' />';
	}

	/**
	 * Reserves minimal vertical space for filled AdSense blocks to reduce CLS.
	 */
	public static function render_adsense_cls_css(): void {
		if ( is_admin() ) {
			return;
		}

		echo "<style id=\"hs-adsense-cls-guard\">.code-block ins.adsbygoogle:not([data-ad-status=\"unfilled\"]){display:block;min-height:90px}</style>\n";
	}

	/**
	 * Resolves a meaningful attachment alt or title for wp-image-{ID} images.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return string
	 */
	private static function resolve_attachment_alt( int $attachment_id ): string {
		if ( $attachment_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return '';
		}

		$meta_alt = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
		if ( '' !== $meta_alt ) {
			return $meta_alt;
		}

		if ( ! function_exists( 'get_the_title' ) ) {
			return '';
		}

		$title = trim( html_entity_decode( wp_strip_all_tags( (string) get_the_title( $attachment_id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $title || 1 === preg_match( '/^(?:img|image|photo|unnamed|screenshot|deck-[a-f0-9]+|\d+[\d_\-x]*)$/i', $title ) ) {
			return '';
		}

		return $title;
	}

	/**
	 * Loads the card-ID to Russian display-name map from hs-tooltip if available.
	 *
	 * @return array<string, string>
	 */
	private static function card_name_map(): array {
		if ( null !== self::$card_names ) {
			return self::$card_names;
		}

		self::$card_names = array();
		if ( ! function_exists( 'hs_smart_tooltip_get_dictionary' ) ) {
			return self::$card_names;
		}

		$dict  = hs_smart_tooltip_get_dictionary();
		$by_id = is_array( $dict ) && isset( $dict['by_id'] ) && is_array( $dict['by_id'] ) ? $dict['by_id'] : array();
		foreach ( $by_id as $card_id => $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['name'] ) && is_string( $entry['name'] ) ) {
				self::$card_names[ strtoupper( (string) $card_id ) ] = trim( $entry['name'] );
			}
		}

		return self::$card_names;
	}
}
