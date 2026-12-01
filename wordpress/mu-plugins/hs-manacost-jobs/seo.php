<?php
/**
 * Search metadata for the vacancies pages through IndexPilot's public filters (the site's SEO plugin).
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Titles, descriptions, closed-vacancy noindex, JobPosting markup and the «Вакансии» breadcrumb.
 * Everything here describes the public page: private vacancies and admin-only data never reach it.
 */
final class HS_Jobs_Seo {

	public const BRAND = 'Манакост';

	/** IndexPilot per-post fields; an editor's own value always wins over the generated one. */
	private const CUSTOM_TITLE       = '_indexpilot_title';
	private const CUSTOM_DESCRIPTION = '_indexpilot_description';

	/** IndexPilot's social image field and the site option holding the default picture for vacancies. */
	private const OG_IMAGE = '_indexpilot_og_image_id';
	public const OG_OPTION = 'hs_jobs_og_image';

	/** Snippet width after which search engines cut a title (IndexPilot's default «title_max_px»). */
	private const TITLE_MAX_PX = 580;

	/** Pay unit words => schema.org unitText. Other units («за статью») have no schema.org equivalent. */
	private const SALARY_UNITS = array(
		'час'   => 'HOUR',
		'день'  => 'DAY',
		'смен'  => 'DAY',
		'недел' => 'WEEK',
		'месяц' => 'MONTH',
		'мес'   => 'MONTH',
		'год'   => 'YEAR',
	);

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'indexpilot_robots', array( self::class, 'robots' ), 10, 2 );
		add_filter( 'indexpilot_title', array( self::class, 'title' ), 10, 2 );
		add_filter( 'indexpilot_description', array( self::class, 'description' ), 10, 2 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'graph' ), 10, 2 );
		add_filter( 'post_excerpt', array( self::class, 'excerpt' ), 10, 2 );
		add_filter( 'default_post_metadata', array( self::class, 'og_image' ), 10, 4 );
	}

	/**
	 * Vacancies have no featured image, so without this IndexPilot shares the square site icon.
	 * Applies only while the vacancy has no own social image: WordPress asks for a default value then.
	 *
	 * @param mixed  $value     Default value.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Meta key.
	 * @param bool   $single    Whether one value is requested.
	 * @return mixed
	 */
	public static function og_image( $value, $object_id, $meta_key, $single ) {
		if ( self::OG_IMAGE !== $meta_key || HS_Jobs_Model::POST_TYPE !== get_post_type( (int) $object_id ) ) {
			return $value;
		}
		$image = (int) get_option( self::OG_OPTION, 0 );
		if ( $image <= 0 ) {
			return $value;
		}
		return $single ? $image : array( $image );
	}

	/**
	 * A vacancy's excerpt is its short description, and the list page's is its search description.
	 * IndexPilot reads the excerpt for social previews (og:description), which link sharing in Telegram uses.
	 *
	 * @param mixed $excerpt Stored excerpt (display context).
	 * @param mixed $post_id Post ID.
	 * @return mixed
	 */
	public static function excerpt( $excerpt, $post_id = 0 ) {
		if ( '' !== trim( (string) $excerpt ) || ! is_numeric( $post_id ) ) {
			return $excerpt;
		}
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return $excerpt;
		}
		if ( HS_Jobs_Model::POST_TYPE === $post->post_type ) {
			return (string) HS_Jobs_Model::fields( $post->ID )['summary'];
		}
		return 'page' === $post->post_type && has_shortcode( $post->post_content, HS_Jobs_Render::SHORTCODE )
			? self::list_description( HS_Jobs_Model::open_vacancies( true ) )
			: $excerpt;
	}

	/**
	 * Post ID of an IndexPilot page context, or 0.
	 *
	 * @param mixed $context IndexPilot\Resolver\Context.
	 */
	private static function post_id( $context ): int {
		return is_object( $context ) && isset( $context->type, $context->object_id ) && 'post' === $context->type ? (int) $context->object_id : 0;
	}

	/**
	 * Public vacancy for a context, or null.
	 *
	 * @param mixed $context Page context.
	 * @return array<string, mixed>|null
	 */
	private static function vacancy( $context ): ?array {
		$post = get_post( self::post_id( $context ) );
		if ( ! $post instanceof WP_Post || HS_Jobs_Model::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return null;
		}
		return HS_Jobs_Model::vacancy( $post );
	}

	/**
	 * Whether the context is the published vacancies list page.
	 *
	 * @param mixed $context Page context.
	 */
	private static function is_list( $context ): bool {
		$post = get_post( self::post_id( $context ) );
		return $post instanceof WP_Post && 'page' === $post->post_type && 'publish' === $post->post_status && has_shortcode( $post->post_content, HS_Jobs_Render::SHORTCODE );
	}

	/**
	 * Whether an editor set this field in the IndexPilot panel.
	 *
	 * @param mixed  $context Page context.
	 * @param string $key     Meta key.
	 */
	private static function has_custom( $context, string $key ): bool {
		// In IndexPilot's snippet preview the editor's unsaved value arrives as an override.
		$field    = self::CUSTOM_TITLE === $key ? 'seo_title' : 'seo_description';
		$override = is_object( $context ) && method_exists( $context, 'override' ) ? $context->override( $field ) : null;
		if ( null !== $override ) {
			return '' !== trim( (string) $override );
		}
		return '' !== trim( (string) get_post_meta( self::post_id( $context ), $key, true ) );
	}

	/**
	 * Closed vacancies leave the index and IndexPilot's sitemap; the page stays for people with the link.
	 *
	 * @param mixed $robots  Directives, e.g. array( 'index', 'follow' ).
	 * @param mixed $context Page context.
	 * @return mixed
	 */
	public static function robots( $robots, $context = null ) {
		$post = get_post( self::post_id( $context ) );
		if ( $post instanceof WP_Post && HS_Jobs_Model::POST_TYPE === $post->post_type && ! HS_Jobs_Model::is_open( HS_Jobs_Model::fields( $post->ID ), HS_Jobs_Model::today() ) ) {
			return array( 'noindex', is_array( $robots ) && in_array( 'nofollow', $robots, true ) ? 'nofollow' : 'follow' );
		}
		return $robots;
	}

	/**
	 * Search title.
	 *
	 * @param mixed $title   Title from IndexPilot.
	 * @param mixed $context Page context.
	 * @return mixed
	 */
	public static function title( $title, $context = null ) {
		if ( self::has_custom( $context, self::CUSTOM_TITLE ) ) {
			return $title;
		}
		$vacancy = self::vacancy( $context );
		if ( $vacancy ) {
			return self::vacancy_title( $vacancy );
		}
		return self::is_list( $context ) ? self::list_title() : $title;
	}

	/**
	 * Search description.
	 *
	 * @param mixed $description Description from IndexPilot.
	 * @param mixed $context     Page context.
	 * @return mixed
	 */
	public static function description( $description, $context = null ) {
		if ( self::has_custom( $context, self::CUSTOM_DESCRIPTION ) ) {
			return $description;
		}
		$vacancy = self::vacancy( $context );
		if ( $vacancy ) {
			return self::vacancy_description( $vacancy );
		}
		return self::is_list( $context ) ? self::list_description( HS_Jobs_Model::open_vacancies( true ) ) : $description;
	}

	/**
	 * «Монтажёр YouTube — вакансия, удалённо | Манакост», shortened for long titles so the snippet is not cut:
	 * first «, удалённо» goes, then the brand.
	 *
	 * @param array<string, mixed> $vacancy Vacancy.
	 */
	public static function vacancy_title( array $vacancy ): string {
		$title = $vacancy['title'] . ' — вакансия';
		foreach ( array( $title . ( self::is_remote( $vacancy ) ? ', удалённо' : '' ) . ' | ' . self::BRAND, $title . ' | ' . self::BRAND ) as $candidate ) {
			if ( self::width( $candidate ) <= self::TITLE_MAX_PX ) {
				return $candidate;
			}
		}
		return $title;
	}

	/**
	 * Snippet width in pixels, measured the way IndexPilot's editor check does.
	 *
	 * @param string $text Title.
	 */
	private static function width( string $text ): int {
		$measure = array( 'IndexPilot\Text\TextWidth', 'estimate' );
		if ( is_callable( $measure ) ) {
			return (int) call_user_func( $measure, $text );
		}
		return (int) ceil( mb_strlen( $text ) * 10.2 );
	}

	/** List page title: the search query «вакансии Hearthstone» first. */
	public static function list_title(): string {
		return 'Вакансии Hearthstone в ' . self::BRAND . 'е — удалённая работа';
	}

	/**
	 * Role, pay and format first (the snippet highlights the role people search for), then the summary.
	 * The closing call to action is added only when it still fits in 160 characters.
	 *
	 * @param array<string, mixed> $vacancy Vacancy.
	 */
	public static function vacancy_description( array $vacancy ): string {
		$pay  = '' !== $vacancy['pay'] ? trim( HS_Jobs_Render::pay( $vacancy ) . ' ' . $vacancy['pay_unit'] ) : 'оплата обсуждается';
		$text = $vacancy['title'] . ' — ' . $pay . ', ' . mb_strtolower( (string) $vacancy['format'] ) . '.';
		if ( '' !== $vacancy['summary'] ) {
			$text .= ' ' . rtrim( (string) $vacancy['summary'], '.' ) . '.';
		}
		$tail = $vacancy['open'] ? 'Отклик онлайн за 3 минуты.' : 'Набор закрыт.';
		return mb_strlen( $text . ' ' . $tail ) <= 160 || ! $vacancy['open'] ? self::cut( $text . ' ' . $tail, 160 ) : self::cut( $text, 160 );
	}

	/**
	 * Count and directions of the open vacancies.
	 *
	 * @param list<array<string, mixed>> $vacancies Public open vacancies.
	 */
	public static function list_description( array $vacancies ): string {
		if ( ! $vacancies ) {
			return 'Вакансии Hearthstone в ' . self::BRAND . 'е: пишем, снимаем и рисуем про игру. Сейчас открытых вакансий нет — отправьте свободный отклик.';
		}
		$count = count( $vacancies );
		$names = array_values( array_unique( array_map( static fn( array $v ): string => mb_strtolower( (string) $v['category']['name'] ), $vacancies ) ) );
		$text  = $count . ' ' . HS_Jobs_List::plural( $count, 'открытая вакансия', 'открытые вакансии', 'открытых вакансий' ) . ' Hearthstone в ' . self::BRAND . 'е: ' . implode( ', ', $names ) . '. Удалённо, отклик онлайн за 3 минуты.';
		return self::cut( $text, 160 );
	}

	/**
	 * Trim to a length at a word boundary.
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum characters.
	 */
	private static function cut( string $text, int $max ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$short = mb_substr( $text, 0, $max - 1 );
		$space = mb_strrpos( $short, ' ' );
		return rtrim( false !== $space ? mb_substr( $short, 0, $space ) : $short, ' ,.;:—-' ) . '…';
	}

	/**
	 * Whether the vacancy is remote work.
	 *
	 * @param array<string, mixed> $vacancy Vacancy.
	 */
	public static function is_remote( array $vacancy ): bool {
		return false !== mb_stripos( (string) $vacancy['format'], 'удал' ) || false !== mb_stripos( (string) $vacancy['format'], 'remote' );
	}

	/**
	 * Schema.org MonetaryAmount from free-text pay, or null when the amount or the period is not machine-readable.
	 *
	 * @param string $pay  For example «от 1 500 ₽», «30 000–50 000 ₽», «до 2 000 $».
	 * @param string $unit For example «в месяц».
	 * @return array<string, mixed>|null
	 */
	public static function salary( string $pay, string $unit ): ?array {
		$unit_text = '';
		foreach ( self::SALARY_UNITS as $word => $code ) {
			if ( false !== mb_stripos( $unit, $word ) ) {
				$unit_text = $code;
				break;
			}
		}
		$currency = preg_match( '/₽|руб|rub/iu', $pay ) ? 'RUB' : ( preg_match( '/\$|usd/iu', $pay ) ? 'USD' : ( preg_match( '/€|eur/iu', $pay ) ? 'EUR' : '' ) );
		$compact  = (string) preg_replace( '/(?<=\d)[\s\x{00A0}\x{202F}](?=\d{3}\b)/u', '', $pay );
		if ( '' === $unit_text || '' === $currency || ! preg_match_all( '/\d+(?:[.,]\d+)?/', $compact, $numbers ) ) {
			return null;
		}
		$values = array_map( static fn( string $n ): float => (float) str_replace( ',', '.', $n ), $numbers[0] );
		$value  = array(
			'@type'    => 'QuantitativeValue',
			'unitText' => $unit_text,
		);
		// Two numbers only as a real range («30 000–50 000», «от 30 000 до 50 000»); anything else is not machine-readable.
		$range = 2 === count( $values ) && preg_match( '/^\s*(?:от\s*)?[\d.,]+\s*(?:₽|руб\.?|\$|€)?\s*(?:[–—-]|до)\s*[\d.,]+/iu', $compact );
		if ( count( $values ) > 2 || ( 2 === count( $values ) && ! $range ) ) {
			return null;
		}
		if ( $range ) {
			$value['minValue'] = min( $values[0], $values[1] );
			$value['maxValue'] = max( $values[0], $values[1] );
		} elseif ( preg_match( '/^\s*до\b/iu', $pay ) ) {
			$value['maxValue'] = $values[0];
		} elseif ( preg_match( '/^\s*от\b/iu', $pay ) ) {
			$value['minValue'] = $values[0];
		} else {
			$value['value'] = $values[0];
		}
		return array(
			'@type'    => 'MonetaryAmount',
			'currency' => $currency,
			'value'    => $value,
		);
	}

	/**
	 * JobPosting node for an open remote vacancy. Office vacancies are skipped: we do not store an address.
	 *
	 * @param array<string, mixed> $vacancy      Vacancy.
	 * @param array<string, mixed> $organization Organization node or reference.
	 * @param string               $date_posted  ISO 8601 publication date.
	 * @return array<string, mixed>|null
	 */
	public static function job_posting( array $vacancy, array $organization, string $date_posted ): ?array {
		if ( ! $vacancy['open'] || ! self::is_remote( $vacancy ) ) {
			return null;
		}
		$node = array(
			'@type'                         => 'JobPosting',
			'@id'                           => $vacancy['url'] . '#jobposting',
			'title'                         => (string) $vacancy['title'],
			'description'                   => self::job_description( $vacancy ),
			'datePosted'                    => $date_posted,
			'hiringOrganization'            => $organization,
			'jobLocationType'               => 'TELECOMMUTE',
			'applicantLocationRequirements' => array(
				'@type' => 'Country',
				'name'  => 'Россия',
			),
			'directApply'                   => true,
			'url'                           => (string) $vacancy['url'],
			'identifier'                    => array(
				'@type' => 'PropertyValue',
				'name'  => self::BRAND,
				'value' => (string) $vacancy['id'],
			),
		);
		if ( '' !== $vacancy['employment'] ) {
			$node['employmentType'] = (string) $vacancy['employment'];
		}
		if ( '' !== $vacancy['until'] ) {
			$until = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $vacancy['until'] . ' 23:59:59', wp_timezone() );
			if ( $until ) {
				$node['validThrough'] = $until->format( 'c' );
			}
		}
		$salary = self::salary( (string) $vacancy['pay'], (string) $vacancy['pay_unit'] );
		if ( $salary ) {
			$node['baseSalary'] = $salary;
		}
		return $node;
	}

	/**
	 * Description in the simple HTML Google accepts for JobPosting, built from the same fields the page shows.
	 *
	 * @param array<string, mixed> $vacancy Vacancy.
	 */
	private static function job_description( array $vacancy ): string {
		$html  = '' !== $vacancy['summary'] ? '<p>' . esc_html( (string) $vacancy['summary'] ) . '</p>' : '';
		$html .= '<p>Оплата: ' . esc_html( trim( HS_Jobs_Render::pay( $vacancy ) . ' ' . $vacancy['pay_unit'] ) ) . '. Формат: ' . esc_html( (string) $vacancy['format'] ) . '.'
			. ( '' !== $vacancy['load'] ? ' Нагрузка: ' . esc_html( (string) $vacancy['load'] ) . '.' : '' ) . '</p>';
		foreach ( HS_Jobs_Single::SECTIONS as $key => $heading ) {
			if ( $vacancy[ $key ] ) {
				$html .= '<p><strong>' . esc_html( $heading ) . '</strong></p><ul>';
				foreach ( $vacancy[ $key ] as $item ) {
					$html .= '<li>' . esc_html( (string) $item ) . '</li>';
				}
				$html .= '</ul>';
			}
		}
		return $html;
	}

	/**
	 * Add JobPosting and the «Вакансии» breadcrumb to IndexPilot's graph.
	 *
	 * @param mixed $graph   IndexPilot\Schema\Graph.
	 * @param mixed $context Page context.
	 */
	public static function graph( $graph, $context = null ): void {
		if ( ! is_object( $graph ) || ! method_exists( $graph, 'add' ) || ! method_exists( $graph, 'first' ) ) {
			return;
		}
		$vacancy = self::vacancy( $context );
		if ( ! $vacancy ) {
			return;
		}
		self::add_breadcrumb( $graph );
		$organization = $graph->first( 'Organization' );
		$reference    = is_array( $organization ) && isset( $organization['@id'] )
			? array( '@id' => (string) $organization['@id'] )
			: array(
				'@type' => 'Organization',
				'name'  => self::BRAND,
				'url'   => home_url( '/' ),
			);
		$logo         = get_site_icon_url( 512 );
		if ( ! isset( $reference['@id'] ) && '' !== $logo ) {
			$reference['logo'] = $logo;
		}
		$node = self::job_posting( $vacancy, $reference, (string) get_post_time( 'c', true, (int) $vacancy['id'] ) );
		if ( $node ) {
			$graph->add( $node );
		}
	}

	/**
	 * Insert «Вакансии» before the vacancy in the BreadcrumbList when the list page is public.
	 *
	 * @param object $graph Graph.
	 */
	private static function add_breadcrumb( $graph ): void {
		if ( ! method_exists( $graph, 'first' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$list  = get_page_by_path( HS_Jobs_Model::SLUG );
		$crumb = $graph->first( 'BreadcrumbList' );
		if ( ! $list instanceof WP_Post || 'publish' !== $list->post_status || ! is_array( $crumb ) || empty( $crumb['itemListElement'] ) || ! is_array( $crumb['itemListElement'] ) ) {
			return;
		}
		$items = array_values( $crumb['itemListElement'] );
		$url   = (string) get_permalink( $list );
		if ( in_array( $url, array_column( $items, 'item' ), true ) ) {
			return;
		}
		array_splice(
			$items,
			count( $items ) - 1,
			0,
			array(
				array(
					'@type' => 'ListItem',
					'name'  => 'Вакансии',
					'item'  => $url,
				),
			)
		);
		foreach ( $items as $index => $item ) {
			$items[ $index ]['position'] = $index + 1;
		}
		$crumb['itemListElement'] = $items;
		$graph->add( $crumb );
	}
}
