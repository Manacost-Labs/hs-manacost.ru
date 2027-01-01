<?php
/**
 * Archetypes: shared markup pieces (masthead, frame, crests, links) and number formatting.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/links.php';
require_once __DIR__ . '/../common-virtual-page/masthead.php';

/**
 * Base of HS_Archetypes_Render. Every value is escaped while the markup is built.
 */
abstract class HS_Archetypes_Render_Parts {

	/** Hook available to other renderers once this version is loaded by PHP. */
	public const SECTION_HEAD_HOOK = 'hs_render_section_head';

	/** Head picture of the lists by format; every section overrides it with its own. */
	public const LIST_ART = array(
		'standard' => 'archetypes',
		'wild'     => 'archetypes-wild',
	);

	/** Data older than this is flagged. */
	protected const OUTDATED = 3 * DAY_IN_SECONDS;

	/** Rows of the class matchup and the mulligan «keep» lists. */
	protected const KEEP_CARDS = 6;

	// --- Shared pieces ----------------------------------------------------------------

	/**
	 * Shared section heading for pages outside the archetype renderer hierarchy.
	 *
	 * @param string                                                                            $title Page title.
	 * @param string                                                                            $key   Category artwork key.
	 * @param list<array{0: string, 1: string}>                                                 $trail Breadcrumbs.
	 * @param string                                                                            $desc  Optional summary.
	 * @param array<int, string|array{text: string, before?: string, url?: string, time?: int}> $facts Optional facts.
	 */
	public static function section_head( string $title, string $key, array $trail, string $desc = '', array $facts = array() ): string {
		$art = class_exists( 'HS_Category_Archive' ) ? HS_Category_Archive::art( $key, self::category_base() ) : self::no_art();
		return self::masthead( $title, $trail, $art, '', $desc, $facts );
	}

	/**
	 * Render an already routed tool page's masthead.
	 *
	 * @param string                                                                            $title Page title.
	 * @param string                                                                            $art   Category art key.
	 * @param list<array{0: string, 1: string}>                                                 $trail Breadcrumbs.
	 * @param string                                                                            $desc  Optional summary.
	 * @param array<int, string|array{text: string, before?: string, url?: string, time?: int}> $facts Optional facts.
	 */
	public static function print_section_head( string $title, string $art, array $trail, string $desc = '', array $facts = array() ): void {
		echo self::section_head( $title, $art, $trail, $desc, $facts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the shared renderer.
	}

	/**
	 * Category masthead: art, breadcrumbs, title with an optional class crest, description and facts.
	 *
	 * @param string                                                                            $title Page title.
	 * @param list<array{0: string, 1: string}>                                                 $trail Breadcrumbs.
	 * @param array<string, mixed>                                                              $art   Art of HS_Category_Archive::art().
	 * @param string                                                                            $class_key Class key for the crest, or ''.
	 * @param string                                                                            $desc  Description.
	 * @param array<int, string|array{text: string, before?: string, url?: string, time?: int}> $facts Facts.
	 * @param string                                                                            $lead  Escaped picture before the title.
	 * @param string                                                                            $aside Escaped markup at the right edge.
	 */
	protected static function masthead( string $title, array $trail, array $art, string $class_key, string $desc, array $facts, string $lead = '', string $aside = '' ): string {
		$crumbs = array();
		foreach ( $trail as $index => list( $name, $url ) ) {
			$crumbs[] = array_key_last( $trail ) === $index
				? '<span aria-current="page">' . esc_html( $name ) . '</span>'
				: '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
		}
		// A list opens with its controls: the compact head of the tools. A detail page keeps its picture and crest.
		$list = '' === $class_key . $lead . $aside ? ' hs-tool-head' : '';
		$html = '<div class="hs-cat td-container-wrap hs-arch-head' . $list . '"><section class="hs-cat-head hs-cat-head--' . esc_attr( (string) $art['kind'] ) . '">';
		if ( '' !== (string) $art['src'] ) {
			$signature = ! empty( $art['signature'] );
			$img       = '<img' . ( $signature ? '' : ' class="hs-cat-head__art"' ) . ' src="' . esc_url( (string) $art['src'] ) . '"'
				. ( '' !== (string) $art['srcset'] ? ' srcset="' . esc_attr( (string) $art['srcset'] ) . '" sizes="' . esc_attr( (string) $art['sizes'] ) . '"' : '' )
				. ' width="' . (int) $art['width'] . '" height="' . (int) $art['height'] . '" alt="" loading="eager" fetchpriority="high" decoding="async" data-no-lazy="1">';
			$source    = ! empty( $art['avif'] ) ? '<source type="image/avif" srcset="' . esc_url( (string) $art['avif'] ) . '">' : '';
			$html     .= $signature ? '<picture id="hs-archetypes-art" class="hs-cat-head__art">' . $source . $img . '</picture>' : $img;
		}
		$html .= '<div class="td-container hs-cat-head__in"><div class="hs-cat-head__text"><nav class="hs-cat-head__crumbs" aria-label="Вы здесь">' . implode( '<span class="hs-cat-head__sep" aria-hidden="true">›</span>', $crumbs ) . '</nav>'
			. '<div class="hs-cat-head__titlerow">' . $lead . ( '' !== $class_key ? '<img class="hs-cat-head__crest" src="' . esc_url( self::crest_url( $class_key ) ) . '" width="56" height="56" alt="" data-no-lazy="1">' : '' )
			. '<h1 class="hs-cat-head__title">' . esc_html( $title ) . '</h1></div>'
			. ( '' !== $desc ? '<p class="hs-cat-head__desc">' . esc_html( $desc ) . '</p>' : '' );
		return $html . HS_Section_Masthead::facts( $facts ) . '</div>' . $aside . '</div></section></div>';
	}

	/**
	 * Newspaper content frame around the page body.
	 *
	 * @param string $body Markup.
	 * @param string $kind list or detail.
	 */
	protected static function frame( string $body, string $kind = 'list' ): string {
		return '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-archetypes" class="hs-arch hs-arch--' . esc_attr( $kind ) . '">' . $body . '</main></div></div></div></div>';
	}

	/**
	 * Titled list of internal links.
	 *
	 * @param string                            $title Section title.
	 * @param list<array{0: string, 1: string}> $links Paths and labels.
	 */
	protected static function links( string $title, array $links ): string {
		return HS_Section_Links::html( $title, $links );
	}

	/**
	 * Banner of a list.
	 *
	 * @param string $format Public format value.
	 * @return array<string, mixed>
	 */
	protected static function list_art( string $format ): array {
		$key = static::LIST_ART[ $format ];
		if ( class_exists( 'HS_Category_Archive' ) ) {
			return HS_Category_Archive::art( $key, self::category_base() );
		}
		return self::no_art();
	}

	/**
	 * Class art of an archetype page; the list banner when the class is unknown.
	 *
	 * @param string $class_key  Class key.
	 * @param string $format Public format value.
	 * @return array<string, mixed>
	 */
	protected static function class_art( string $class_key, string $format ): array {
		if ( '' !== $class_key && class_exists( 'HS_Category_Archive' ) ) {
			return HS_Category_Archive::art( 'class-' . $class_key, self::category_base() );
		}
		return self::list_art( $format );
	}

	/**
	 * Masthead art of an archetype: its signature card; the class art until that is stored.
	 *
	 * @param string $format    Public format value.
	 * @param string $slug      Archetype slug.
	 * @param string $class_key Class key.
	 * @return array<string, mixed>
	 */
	protected static function archetype_art( string $format, string $slug, string $class_key ): array {
		$art = HS_Archetypes_Assets::art( $format, $slug );
		if ( null === $art ) {
			return self::class_art( $class_key, $format );
		}
		return array(
			'signature' => true,
			'kind'      => 'class',
			'src'       => $art['webp'][512],
			'avif'      => $art['avif'][512] ?? '',
			'srcset'    => '',
			'sizes'     => '',
			'width'     => 512,
			'height'    => 512,
			'focus'     => 50,
		);
	}

	/**
	 * Square art thumbnail of an archetype with its class crest. Without stored art it shows the hero of the
	 * class; the crest stays alone only when the class is unknown too.
	 *
	 * @param string $format    Public format value.
	 * @param string $slug      Archetype slug.
	 * @param string $class_key Class key or ''.
	 * @param bool   $eager     Above the fold: no lazy loading.
	 * @param int    $size      Frame size: 44 in rows, larger in tiles. The page sets the same value in --hs-thumb.
	 */
	public static function thumb( string $format, string $slug, string $class_key, bool $eager = false, int $size = 44 ): string {
		$art = HS_Archetypes_Assets::art( $format, $slug );
		if ( null === $art && '' === $class_key ) {
			return '<span class="hs-arch-thumb hs-arch-thumb--crest">' . self::crest( '', 40 ) . '</span>';
		}
		$set    = static fn( array $files ): string => esc_url( $files[128] ) . ( $size > 44 && isset( $files[256] ) ? ' 1x, ' . esc_url( $files[256] ) . ' 2x' : '' );
		$webp   = $art['webp'] ?? array( 128 => self::category_base() . 'art/card-' . $class_key . '.webp' );
		$source = isset( $art['avif'][128] ) ? '<source type="image/avif" srcset="' . $set( $art['avif'] ) . '">' : '';
		$dense  = $size > 44 && isset( $webp[256] ) ? ' srcset="' . $set( $webp ) . '"' : '';
		$img    = '<img src="' . esc_url( $webp[128] ) . '"' . $dense . ' width="' . $size . '" height="' . $size . '" alt=""' . ( $eager ? '' : ' loading="lazy"' ) . ' decoding="async">';
		return '<span class="hs-arch-thumb"><picture>' . $source . $img . '</picture>'
			. ( '' !== $class_key ? '<img class="hs-arch-thumb__crest" src="' . esc_url( self::crest_url( $class_key ) ) . '" width="20" height="20" alt="" loading="lazy" decoding="async">' : '' ) . '</span>';
	}

	/**
	 * Masthead without art.
	 *
	 * @return array<string, mixed>
	 */
	protected static function no_art(): array {
		return array(
			'kind'   => 'wide',
			'src'    => '',
			'srcset' => '',
			'sizes'  => '',
			'width'  => 0,
			'height' => 0,
		);
	}

	/** URL of the category archive plugin folder, which holds the shared art and class crests. */
	public static function category_base(): string {
		return plugin_dir_url( dirname( __DIR__ ) . '/hs-manacost-category-archive/archive.php' );
	}

	/**
	 * Class crest URL.
	 *
	 * @param string $class_key Class key.
	 */
	public static function crest_url( string $class_key ): string {
		return self::category_base() . 'crests/' . $class_key . '.webp';
	}

	/**
	 * Class crest image, decorative (the class name is next to it).
	 *
	 * @param string $class_key Class key or ''.
	 * @param int    $size  Display size.
	 */
	protected static function crest( string $class_key, int $size ): string {
		if ( '' === $class_key ) {
			return '<span class="hs-arch-crest hs-arch-crest--none" style="width:' . $size . 'px;height:' . $size . 'px" aria-hidden="true"></span>';
		}
		return '<img class="hs-arch-crest" src="' . esc_url( self::crest_url( $class_key ) ) . '" width="' . $size . '" height="' . $size . '" alt="" loading="lazy" decoding="async">';
	}

	/**
	 * Sample label of the mulligan and matchup statistics: «Легенда · 7 дней · 13 декабря, 02:20».
	 *
	 * @param array<string, mixed>|null $analysis Stored analysis.
	 */
	protected static function sample_note( ?array $analysis ): string {
		$parts = array_filter(
			array(
				array(
					'diamond_to_legend' => 'Алмаз – Легенда',
					'legend'            => 'Легенда',
					'all'               => 'Все ранги',
				)[ $analysis['rank'] ?? '' ] ?? '',
				array(
					'past_week' => '7 дней',
					'past_day'  => 'Сутки',
					'brawl'     => 'Потасовка',
				)[ $analysis['period'] ?? '' ] ?? ( ! empty( $analysis['coin'] ) ? self::patch( $analysis['period'] ) : '' ),
				array(
					'on_coin'     => 'С монеткой',
					'going_first' => 'Первый ход',
				)[ $analysis['coin'] ?? '' ] ?? '',
				(int) ( $analysis['updated'] ?? 0 ) > 0 ? self::date( (int) $analysis['updated'] ) : '',
			)
		);
		return array() === $parts ? '' : '<p class="hs-arch-sample">' . esc_html( implode( ' · ', $parts ) ) . '</p>';
	}

	/**
	 * Table cell of an impact value.
	 *
	 * @param float|null $value Percentage points.
	 */
	protected static function impact_cell( ?float $value ): string {
		return '<td class="hs-arch-table__num ' . self::impact_tone( $value ) . '" data-value="' . esc_attr( (string) ( $value ?? -1000 ) ) . '">' . esc_html( self::signed( $value ) ) . '</td>';
	}

	/**
	 * Colour class of a winrate.
	 *
	 * @param float|null $value Percent.
	 */
	public static function tone( ?float $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( $value >= 52 ) {
			return 'is-up';
		}
		return $value < 48 ? 'is-down' : '';
	}

	/**
	 * Colour class of an impact.
	 *
	 * @param float|null $value Percentage points.
	 */
	protected static function impact_tone( ?float $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( $value >= 2 ) {
			return 'is-up';
		}
		return $value <= -2 ? 'is-down' : '';
	}

	/**
	 * «57,3%».
	 *
	 * @param float|null $value Percent.
	 */
	public static function pct( ?float $value ): string {
		return null === $value ? '—' : self::decimal( $value ) . '%';
	}

	/**
	 * «+2,4» or «−1,3».
	 *
	 * @param float|null $value Number.
	 */
	public static function signed( ?float $value ): string {
		if ( null === $value ) {
			return '—';
		}
		return ( $value > 0 ? '+' : ( $value < 0 ? '−' : '' ) ) . self::decimal( abs( $value ) );
	}

	/**
	 * One decimal with a comma.
	 *
	 * @param float|null $value Number.
	 */
	public static function decimal( ?float $value ): string {
		return null === $value ? '—' : number_format( $value, 1, ',', '' );
	}

	/**
	 * Thousands with a non-breaking space.
	 *
	 * @param int $value Number.
	 */
	public static function number( int $value ): string {
		return number_format( $value, 0, ',', "\u{00a0}" );
	}

	/**
	 * Russian plural form.
	 *
	 * @param int    $number Number.
	 * @param string $one    Form for 1.
	 * @param string $few    Form for 2–4.
	 * @param string $many   Form for 5–20.
	 */
	public static function plural( int $number, string $one, string $few, string $many ): string {
		$last = $number % 10;
		$teen = $number % 100 >= 11 && $number % 100 <= 14;
		if ( 1 === $last && ! $teen ) {
			return $one;
		}
		return $last >= 2 && $last <= 4 && ! $teen ? $few : $many;
	}

	/**
	 * Label a numbered patch or a named balance change.
	 *
	 * @param string $patch API period.
	 */
	public static function patch( string $patch ): string {
		if ( 'black_empire_ban' === $patch ) {
			return 'Запреты Чёрной империи';
		}
		if ( 'black_empire' === $patch ) {
			return 'Чёрная империя';
		}
		if ( preg_match( '/^past_([0-9]+)_days$/D', $patch, $matches ) ) {
			return 'Последние ' . $matches[1] . ' дн.';
		}
		if ( 'arcane_seal_nerf' === $patch ) {
			return 'Нерф Чародейской печати';
		}
		if ( str_starts_with( $patch, 'patch_' ) && is_numeric( substr( $patch, 6, 1 ) ) ) {
			return 'патч ' . substr( $patch, 6 );
		}
		$parts = explode( '_', $patch );
		$kind  = array_pop( $parts );
		$label = match ( $kind ) {
			'nerf' => 'Ослабление',
			'buff' => 'Усиление',
			'hotfix' => 'Срочное исправление',
			default => 'Изменение баланса',
		};
		return $label . ': ' . ucwords( implode( ' ', $parts ) );
	}

	/**
	 * Local date and time, «14 декабря, 14:00».
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function date( int $timestamp ): string {
		$text = wp_date( 'j F, H:i', $timestamp );
		return false === $text ? '' : $text;
	}

	/**
	 * Local day, «14 дек».
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function day( int $timestamp ): string {
		$text = wp_date( 'j M', $timestamp );
		return false === $text ? '' : $text;
	}
}
