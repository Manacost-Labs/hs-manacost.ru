<?php
/**
 * Frontend wiring and shared markup for the vacancies pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Routes, assets and shared fragments (icons, tags, application form).
 */
final class HS_Jobs_Render {

	public const SHORTCODE = 'hs_jobs';
	public const VERSION   = '1.4.0';

	/** SVG path data for the safelisted icons. */
	private const ICON_PATHS = array(
		'edit'   => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/>',
		'video'  => '<rect x="2" y="5" width="20" height="14" rx="3"/><path d="m10 9 5 3-5 3Z"/>',
		'design' => '<circle cx="13.5" cy="6.5" r="1.2"/><circle cx="17.5" cy="10.5" r="1.2"/><circle cx="8.5" cy="7.5" r="1.2"/><circle cx="6.5" cy="12.5" r="1.2"/><path d="M12 2a10 10 0 0 0 0 20c1.1 0 2-.9 2-2 0-.5-.2-1-.5-1.3-.3-.4-.5-.8-.5-1.3 0-1.1.9-2 2-2h2.3A5.5 5.5 0 0 0 22 10c0-4.4-4.5-8-10-8Z"/>',
		'dev'    => '<path d="m16 18 6-6-6-6"/><path d="m8 6-6 6 6 6"/>',
		'comm'   => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2Z"/><path d="M8 9h8M8 13h5"/>',
		'star'   => '<path d="m12 3 2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1-4.4-4.3 6.1-.9Z"/>',
		'all'    => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
		'search' => '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>',
		'arrow'  => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
		'check'  => '<path d="M20 6 9 17l-5-5"/>',
		'plus'   => '<path d="M12 5v14M5 12h14"/>',
		'wallet' => '<rect x="2" y="6" width="20" height="14" rx="2.5"/><path d="M2 10h20"/><path d="M16 15h2"/>',
		'globe'  => '<circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a15 15 0 0 1 0 20 15 15 0 0 1 0-20"/>',
		'clock'  => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
		'flag'   => '<path d="M4 22V4"/><path d="M4 4h13l-2.5 4.5L17 13H4"/>',
		'crown'  => '<path d="m2 18 2.5-11 5 4.5L12 4l2.5 7.5 5-4.5L22 18Z"/><path d="M2 21h20"/>',
		'pen'    => '<path d="m15 5 4 4"/><path d="M13 7 4 16v4h4l9-9"/><path d="m17 3 4 4-2 2-4-4Z"/>',
		'link'   => '<path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/>',
		'send'   => '<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>',
		'lock'   => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
	);

	/** Hook registration. */
	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'shortcode' ) );
		add_filter( 'template_include', array( self::class, 'template' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		// After IndexPilot (999), which replaces the whole directive set.
		add_filter( 'wp_robots', array( self::class, 'robots' ), 1000 );
		add_filter( 'aioseo_robots_meta', array( self::class, 'aioseo_robots' ) );
		add_filter( 'aioseo_sitemap_exclude_posts', array( self::class, 'sitemap_exclude' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_query_args', array( self::class, 'core_sitemap_args' ), 10, 2 );
	}

	/** Shortcode callback for the list page. */
	public static function shortcode(): string {
		$page = get_post();
		return HS_Jobs_List::html( HS_Jobs_Model::open_vacancies(), $page instanceof WP_Post && 'publish' === $page->post_status ? $page->ID : 0 );
	}

	/**
	 * Render vacancies with our own template inside the theme header and footer.
	 *
	 * @param string $template Template chosen by WordPress.
	 */
	public static function template( string $template ): string {
		return is_singular( HS_Jobs_Model::POST_TYPE ) ? __DIR__ . '/hs-jobs-single.php' : $template;
	}

	/** Whether the current request shows vacancy markup. */
	public static function is_jobs_request(): bool {
		if ( is_singular( HS_Jobs_Model::POST_TYPE ) ) {
			return true;
		}
		$post = is_singular() ? get_post() : null;
		return $post instanceof WP_Post && has_shortcode( $post->post_content, self::SHORTCODE );
	}

	/** Enqueue the scoped assets only on vacancy pages. */
	public static function enqueue(): void {
		if ( ! self::is_jobs_request() ) {
			return;
		}
		do_action( 'hs_enqueue_section_style' );
		if ( class_exists( 'HS_Article_Cards_Render' ) ) {
			HS_Article_Cards_Render::component_assets();
		}
		$base = plugin_dir_url( __FILE__ );
		wp_enqueue_style( 'hs-manacost-jobs', $base . 'jobs.css', array(), self::VERSION );
		do_action( 'hs_enqueue_tool_controls', 'hs-manacost-jobs' );
		wp_enqueue_script(
			'hs-manacost-jobs',
			$base . 'jobs.js',
			array(),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/** Whether the current request is a closed vacancy page. */
	public static function is_closed_vacancy(): bool {
		$post = is_singular( HS_Jobs_Model::POST_TYPE ) ? get_post() : null;
		return $post instanceof WP_Post && ! HS_Jobs_Model::is_open( HS_Jobs_Model::fields( $post->ID ), HS_Jobs_Model::today() );
	}

	/**
	 * Keep closed vacancies out of search results (WordPress core robots).
	 *
	 * @param array<string, bool|string> $robots Robots directives.
	 * @return array<string, bool|string>
	 */
	public static function robots( array $robots ): array {
		if ( self::is_closed_vacancy() ) {
			unset( $robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}
		return $robots;
	}

	/**
	 * Same rule for All in One SEO, which removes core wp_robots filters.
	 *
	 * @param mixed $attributes AIOSEO robots attributes.
	 * @return array<string, string>
	 */
	public static function aioseo_robots( $attributes ): array {
		$attributes = is_array( $attributes ) ? $attributes : array();
		if ( self::is_closed_vacancy() ) {
			$attributes['noindex'] = 'noindex';
			unset( $attributes['index'] );
		}
		return $attributes;
	}

	/**
	 * Exclude closed vacancies from the AIOSEO sitemap.
	 *
	 * @param mixed  $ids  Excluded post IDs.
	 * @param string $type Sitemap type.
	 * @return array<int|string, mixed>
	 */
	public static function sitemap_exclude( $ids, $type = '' ): array {
		unset( $type );
		return array_merge( is_array( $ids ) ? $ids : array(), HS_Jobs_Model::closed_ids() );
	}

	/**
	 * Exclude closed vacancies from the core sitemap.
	 *
	 * @param array<string, mixed> $args      WP_Query arguments.
	 * @param string               $post_type Post type.
	 * @return array<string, mixed>
	 */
	public static function core_sitemap_args( array $args, string $post_type ): array {
		if ( HS_Jobs_Model::POST_TYPE === $post_type ) {
			$args['post__not_in'] = HS_Jobs_Model::closed_ids();
		}
		return $args;
	}

	/** URL of the vacancies list. */
	public static function list_url(): string {
		return home_url( '/' . HS_Jobs_Model::SLUG . '/' );
	}

	/**
	 * Inline SVG icon from the safelist.
	 *
	 * @param string $name Icon key.
	 */
	public static function icon( string $name ): string {
		$paths = self::ICON_PATHS[ $name ] ?? self::ICON_PATHS['star'];
		return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths . '</svg>';
	}

	/**
	 * Tags in one line.
	 *
	 * @param string[] $tags Tags.
	 * @param string   $extra Optional last item.
	 */
	public static function tags( array $tags, string $extra = '' ): string {
		$html = '';
		foreach ( $tags as $tag ) {
			$html .= '<span>' . esc_html( $tag ) . '</span>';
		}
		if ( '' !== $extra ) {
			$html .= '<span class="mcj-ago">' . esc_html( $extra ) . '</span>';
		}
		return '<span class="mcj-tags">' . $html . '</span>';
	}

	/**
	 * Pay label: empty pay is shown as negotiable.
	 *
	 * @param array<string, mixed> $vacancy Vacancy.
	 */
	public static function pay( array $vacancy ): string {
		return '' !== $vacancy['pay'] ? (string) $vacancy['pay'] : 'Обсуждается';
	}

	/**
	 * Human publication age such as «2 дня назад».
	 *
	 * @param int $time Unix timestamp.
	 */
	public static function age( int $time ): string {
		return $time > 0 ? sprintf( '%s назад', human_time_diff( $time ) ) : '';
	}

	/**
	 * Application form. Locked until jobs.js loads: it posts JSON to the intake endpoint, never a GET with personal data.
	 *
	 * @param string $vacancy_id Vacancy ID or «open» for a free application.
	 * @param string $title      Shown in the form header.
	 * @param string $until      Last day of applications (Y-m-d) or empty.
	 */
	public static function form( string $vacancy_id, string $title, string $until = '' ): string {
		$id      = 'mcj-form-' . sanitize_html_class( $vacancy_id );
		$policy  = function_exists( 'get_privacy_policy_url' ) ? get_privacy_policy_url() : '';
		$consent = '' !== $policy
			? 'Согласен на <a href="' . esc_url( $policy ) . '" target="_blank" rel="noopener">обработку персональных данных</a>'
			: 'Согласен на обработку персональных данных';
		$nonce   = is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '';
		$date    = '' !== $until ? DateTimeImmutable::createFromFormat( '!Y-m-d', $until, wp_timezone() ) : false;
		ob_start();
		?>
		<aside class="mcj-form" id="<?php echo esc_attr( $id ); ?>" data-slot="form">
			<div class="mcj-form-h"><h2 class="hs-article-component hs-v-section">Откликнуться</h2><p><?php echo esc_html( $title ); ?></p>
			<?php if ( $date ) : ?>
				<p class="mcj-until">Приём откликов до <?php echo esc_html( (string) wp_date( 'j F', $date->getTimestamp() ) ); ?></p>
			<?php endif; ?>
			</div>
			<noscript><p class="mcj-note">Чтобы отправить отклик, включите JavaScript в браузере.</p></noscript>
			<form novalidate method="post" action="#" data-vacancy="<?php echo esc_attr( $vacancy_id ); ?>" data-endpoint="<?php echo esc_attr( HS_Jobs_Applications::endpoint() ); ?>"<?php echo '' !== $nonce ? ' data-nonce="' . esc_attr( $nonce ) . '"' : ''; ?>>
				<fieldset disabled data-enable="js">
					<label class="mcj-f"><span>Имя или ник <em>*</em></span><input name="name" required minlength="2" maxlength="80" autocomplete="name" placeholder="Как к вам обращаться"></label>
					<label class="mcj-f"><span>Telegram <em>*</em></span><span class="mcj-pre"><b>@</b><input name="telegram" required pattern="[A-Za-z0-9_]{5,32}" maxlength="40" autocomplete="off" placeholder="username"></span></label>
					<label class="mcj-f"><span>E-mail</span><input name="email" type="email" maxlength="120" autocomplete="email" placeholder="если удобнее почтой"></label>
					<label class="mcj-f"><span>Ссылка на работы</span><input name="portfolio" type="url" maxlength="300" placeholder="https://… статьи, ролики, Behance, GitHub"></label>
					<label class="mcj-f"><span>О себе</span><textarea name="about" maxlength="800" aria-describedby="<?php echo esc_attr( $id ); ?>-cnt" placeholder="Опыт, рейтинг, сколько времени готовы уделять"></textarea></label>
					<span class="mcj-cnt" id="<?php echo esc_attr( $id ); ?>-cnt">0 / 800</span>
					<div class="mcj-hp" aria-hidden="true"><label>Сайт <input name="website" tabindex="-1" autocomplete="off"></label></div>
					<label class="mcj-agree"><input name="agree" type="checkbox" required><span><?php echo $consent; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static text with an escaped URL. ?>. Отклик видят только редакторы, храним его не дольше года.</span></label>
					<p class="mcj-error" role="alert" hidden data-default="Заполните поля, отмеченные красным: имя, Telegram (от 5 символов: буквы, цифры, _) и согласие.">Заполните поля, отмеченные красным: имя, Telegram (от 5 символов: буквы, цифры, _) и согласие.</p>
					<button class="mcj-btn" type="submit"><?php echo self::icon( 'send' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static safelisted SVG. ?><span>Отправить отклик</span></button>
				</fieldset>
			</form>
			<div class="mcj-ok" hidden tabindex="-1">
				<div class="mcj-ring"><?php echo self::icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static safelisted SVG. ?></div>
				<b>Отклик отправлен</b>
				<p>Спасибо! Мы прочитаем его и напишем вам в Telegram, обычно в течение 2–3 дней.</p>
			</div>
		</aside>
		<?php
		return (string) ob_get_clean();
	}
}
