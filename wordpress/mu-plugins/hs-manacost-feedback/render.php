<?php
/**
 * Frontend: the [hs_feedback] shortcode, its scoped assets and the form.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * One page for both bugs and ideas; «?type=idea» or «?type=bug» preselects the kind, «?from=<url>» the page.
 */
final class HS_Feedback_Render {

	public const SHORTCODE = 'hs_feedback';
	public const VERSION   = '1.0.1';

	/** SVG path data for the safelisted icons. */
	private const ICON_PATHS = array(
		'bug'   => '<path d="M8 2l1.9 1.9M16 2l-1.9 1.9"/><path d="M9 7.1V6a3 3 0 0 1 6 0v1.1"/><path d="M12 20c-3.3 0-6-2.7-6-6v-3a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v3c0 3.3-2.7 6-6 6Z"/><path d="M12 20v-9M6 13H2M22 13h-4M6.5 8.5 3 7M17.5 8.5 21 7M6.5 17.5 3 19M17.5 17.5 21 19"/>',
		'idea'  => '<path d="M9 18h6M10 22h4"/><path d="M12 2a7 7 0 0 0-4 12.7c.6.5 1 1.2 1 2V18h6v-1.3c0-.8.4-1.5 1-2A7 7 0 0 0 12 2Z"/>',
		'clip'  => '<path d="m21.4 11.1-9.2 9.2a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5"/>',
		'send'  => '<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>',
		'check' => '<path d="M20 6 9 17l-5-5"/>',
	);

	/** Hook registration. */
	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/** Whether the current request shows the feedback form. */
	public static function is_feedback_request(): bool {
		$post = is_singular() ? get_post() : null;
		return $post instanceof WP_Post && has_shortcode( $post->post_content, self::SHORTCODE );
	}

	/** Enqueue the scoped assets only on the feedback page. */
	public static function enqueue(): void {
		if ( ! self::is_feedback_request() ) {
			return;
		}
		$base = plugin_dir_url( __FILE__ );
		wp_enqueue_style( 'hs-manacost-feedback', $base . 'feedback.css', array(), self::VERSION );
		wp_enqueue_script(
			'hs-manacost-feedback',
			$base . 'feedback.js',
			array(),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Inline SVG icon from the safelist.
	 *
	 * @param string $name Icon key.
	 */
	public static function icon( string $name ): string {
		return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ( self::ICON_PATHS[ $name ] ?? '' ) . '</svg>';
	}

	/**
	 * Text that differs for bugs and ideas; feedback.js shows the matching half.
	 *
	 * @param string $bug  Text for a bug.
	 * @param string $idea Text for an idea.
	 */
	private static function pair( string $bug, string $idea ): string {
		return '<span data-for="bug">' . esc_html( $bug ) . '</span><span data-for="idea" hidden>' . esc_html( $idea ) . '</span>';
	}

	/** Shortcode output. Locked until feedback.js loads: it posts multipart to the endpoint, never a GET with the text. */
	public static function shortcode(): string {
		$policy  = function_exists( 'get_privacy_policy_url' ) ? get_privacy_policy_url() : '';
		$consent = '' !== $policy
			? 'Согласен на <a href="' . esc_url( $policy ) . '" target="_blank" rel="noopener">обработку персональных данных</a>'
			: 'Согласен на обработку персональных данных';
		$nonce   = is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '';
		$limits  = array(
			'files' => HS_Feedback_Files::MAX_FILES,
			'image' => HS_Feedback_Files::IMAGE_MAX,
			'video' => HS_Feedback_Files::VIDEO_MAX,
			'text'  => HS_Feedback_Files::TEXT_MAX,
			'total' => HS_Feedback_Files::TOTAL_MAX,
		);
		ob_start();
		?>
		<div id="mc-feedback" data-kind="bug">
			<header class="mcf-hero">
				<h1>Нашли ошибку или есть идея?</h1>
				<p>Каждое сообщение читает команда Манакоста.</p>
			</header>
			<div class="mcf-card">
				<noscript><p class="mcf-note">Чтобы отправить сообщение, включите JavaScript в браузере.</p></noscript>
				<form novalidate method="post" action="#" data-endpoint="<?php echo esc_attr( HS_Feedback::endpoint() ); ?>" data-limits="<?php echo esc_attr( (string) wp_json_encode( $limits ) ); ?>"<?php echo '' !== $nonce ? ' data-nonce="' . esc_attr( $nonce ) . '"' : ''; ?>>
					<fieldset disabled data-enable="js" class="mcf-body">
						<fieldset class="mcf-kinds">
							<legend class="mcf-sr">Тип сообщения</legend>
							<div class="mcf-kinds-row">
								<label class="mcf-kind is-bug"><input type="radio" name="kind" value="bug" checked><span class="mcf-kind-ico"><?php echo self::icon( 'bug' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static safelisted SVG. ?></span><span class="mcf-kind-t"><b>Ошибка</b><small>Что-то сломалось</small></span></label>
								<label class="mcf-kind is-idea"><input type="radio" name="kind" value="idea"><span class="mcf-kind-ico"><?php echo self::icon( 'idea' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static safelisted SVG. ?></span><span class="mcf-kind-t"><b>Идея</b><small>Чего не хватает</small></span></label>
							</div>
						</fieldset>
						<label class="mcf-f"><span><?php echo self::pair( 'Что случилось', 'В чём идея' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in pair(). ?></span><input name="title" required minlength="5" maxlength="120" autocomplete="off" data-placeholder-bug="Например: не открывается колода" data-placeholder-idea="Например: фильтр колод по стоимости пыли" placeholder="Например: не открывается колода"></label>
						<label class="mcf-f"><span>Подробности</span><textarea name="body" required minlength="10" maxlength="4000" rows="5" aria-describedby="mcf-cnt" data-placeholder-bug="Что вы делали и что пошло не так" data-placeholder-idea="Как это должно работать и чем поможет" placeholder="Что вы делали и что пошло не так"></textarea></label>
						<span class="mcf-cnt" id="mcf-cnt" hidden></span>
						<label class="mcf-f" data-for="bug"><span>Страница с ошибкой</span><input name="page_url" type="url" maxlength="300" inputmode="url" autocomplete="off" placeholder="https://hs-manacost.ru/…"></label>
						<div class="mcf-attach">
							<label class="mcf-drop" data-slot="drop">
								<input type="file" name="files[]" multiple accept="image/png,image/jpeg,image/webp,image/gif,video/mp4,video/quicktime,video/webm,.txt,.log,text/plain" aria-label="Прикрепить скриншот или файл">
								<span class="mcf-drop-ico"><?php echo self::icon( 'clip' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static safelisted SVG. ?></span>
								<span class="mcf-drop-t"><b>Прикрепить скриншот</b><span class="mcf-paste"> или вставьте через Ctrl+V</span></span>
							</label>
							<ul class="mcf-files" data-slot="files" aria-live="polite"></ul>
						</div>
						<label class="mcf-f"><span>Telegram <small>— если ждёте ответа</small></span><span class="mcf-pre"><b>@</b><input name="telegram" pattern="[A-Za-z0-9_]{5,32}" maxlength="40" autocomplete="off" placeholder="username"></span></label>
						<div class="mcf-checks">
							<label class="mcf-check" data-for="bug"><input name="with_client" type="checkbox" checked><span>Приложить данные о браузере</span></label>
							<label class="mcf-check"><input name="agree" type="checkbox" required><span><?php echo $consent; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static text with an escaped URL. ?></span></label>
						</div>
						<div class="mcf-hp" aria-hidden="true"><label>Сайт <input name="website" tabindex="-1" autocomplete="off"></label></div>
						<p class="mcf-error" role="alert" tabindex="-1" hidden></p>
						<div class="mcf-progress" hidden><span></span></div>
						<button class="mcf-btn" type="submit"><?php echo self::icon( 'send' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static safelisted SVG. ?><span>Отправить</span></button>
					</fieldset>
				</form>
				<div class="mcf-ok" hidden tabindex="-1">
					<div class="mcf-ring"><?php echo self::icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static safelisted SVG. ?></div>
					<b>Спасибо, сообщение отправлено</b>
					<p>Если вы оставили Telegram, ответим туда.</p>
					<button class="mcf-btn is-soft" type="button" data-act="again">Написать ещё</button>
				</div>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
