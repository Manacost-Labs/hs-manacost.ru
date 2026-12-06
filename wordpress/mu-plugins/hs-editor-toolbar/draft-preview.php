<?php
/**
 * Revocable guest preview of a saved article draft.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** A preview credential never grants a WordPress capability. */
final class HS_Editor_Draft_Preview {
	private const KEY    = 'hs_draft_preview';
	private const META   = '_hs_draft_preview';
	private const STATUS = array( 'draft', 'pending' );

	/** Register the Classic Editor control and the guest request boundary. */
	public static function register(): void {
		add_action( 'post_submitbox_misc_actions', array( self::class, 'render' ) );
		add_action( 'wp_ajax_hs_draft_preview', array( self::class, 'change_link' ) );
		add_action( 'parse_request', array( self::class, 'open_link' ), 0 );
		add_action( 'transition_post_status', array( self::class, 'clear_on_status_change' ), 10, 3 );
	}

	/**
	 * Only ordinary saved, unpublished articles can be shared.
	 *
	 * @param WP_Post|null $post Article.
	 */
	private static function shareable( ?WP_Post $post ): bool {
		return $post instanceof WP_Post && 'post' === $post->post_type && in_array( $post->post_status, self::STATUS, true ) && '' === $post->post_password;
	}

	/**
	 * Render controls in the publish box. They never submit the editor form.
	 *
	 * @param WP_Post $post Current article.
	 */
	public static function render( WP_Post $post ): void {
		if ( ! self::shareable( $post ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$relative = 'draft-preview.js';
		wp_enqueue_script( 'hs-draft-preview', plugins_url( $relative, __FILE__ ), array(), (string) filemtime( __DIR__ . '/' . $relative ), true );
		$grant = get_post_meta( $post->ID, self::META, true );
		?>
		<div id="hs-draft-preview" class="misc-pub-section" data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-post="<?php echo esc_attr( (string) $post->ID ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( self::KEY . $post->ID ) ); ?>">
			<p class="description">Любой получатель ссылки сможет посмотреть сохранённый черновик без входа. Ссылка действует 24 часа. Новая ссылка заменит старую.</p>
			<button type="button" class="button" data-action="create">Создать ссылку</button>
			<button type="button" class="button" data-action="revoke" <?php disabled( ! is_array( $grant ) || time() >= (int) ( $grant['until'] ?? 0 ) ); ?>>Отозвать ссылку</button>
			<p hidden data-preview-result>
				<label for="hs-draft-preview-url">Ссылка на предпросмотр</label>
				<input id="hs-draft-preview-url" type="url" class="widefat" readonly>
				<button type="button" class="button" data-action="copy">Скопировать</button>
			</p>
			<p role="status" class="description" data-preview-status></p>
		</div>
		<?php
	}

	/** Issue or revoke a single link, using the same permission as the editor. */
	public static function change_link(): void {
		$post_id = isset( $_POST['post_id'] ) && is_string( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		if ( ! $post_id || ! check_ajax_referer( self::KEY . $post_id, 'nonce', false ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( null, 403 );
		}
		$post = get_post( $post_id );
		if ( ! self::shareable( $post ) ) {
			wp_send_json_error( null, 409 );
		}
		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
		if ( 'revoke' === $operation ) {
			delete_post_meta( $post_id, self::META );
			if ( metadata_exists( 'post', $post_id, self::META ) ) {
				wp_send_json_error( null, 500 );
			}
			wp_send_json_success();
		}
		if ( 'create' !== $operation ) {
			wp_send_json_error( null, 400 );
		}
		$secret = bin2hex( random_bytes( 24 ) );
		$grant  = array(
			'hash'   => hash( 'sha256', $secret ),
			'until'  => time() + DAY_IN_SECONDS,
			'author' => (int) $post->post_author,
		);
		if ( ! update_post_meta( $post_id, self::META, $grant ) ) {
			wp_send_json_error( null, 500 );
		}
		$url = add_query_arg(
			array(
				'p'       => $post_id,
				'preview' => 'true',
				self::KEY => '1',
			),
			home_url( '/' )
		);
		// Fragments are not sent in the URL or Referer, so the secret stays out of proxy access logs.
		wp_send_json_success( array( 'url' => $url . '#' . $secret ) );
	}

	/**
	 * Enter the normal single-article template only after validating the exact draft grant.
	 *
	 * @param WP $wp Main WordPress request.
	 */
	public static function open_link( WP $wp ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only request with its own bearer credential.
		if ( ! isset( $_GET[ self::KEY ] ) ) {
			return;
		}
		$marker  = is_string( $_GET[ self::KEY ] ) ? absint( $_GET[ self::KEY ] ) : 0;
		$post_id = isset( $_GET['p'] ) && is_string( $_GET['p'] ) ? absint( $_GET['p'] ) : 0;
		$preview = isset( $_GET['preview'] ) && is_string( $_GET['preview'] ) ? sanitize_key( wp_unslash( $_GET['preview'] ) ) : '';
		$exact   = 1 === $marker && $post_id > 0 && 3 === count( $_GET ) && 'true' === $preview && '' === $wp->request;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- An anonymous read is authenticated by the share credential below.
		$secret = isset( $_POST[ self::KEY ] ) && is_string( $_POST[ self::KEY ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::KEY ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
		header( 'Referrer-Policy: no-referrer' );
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( $exact && 'get' === $method ) {
			self::exchange_page();
		}
		$post  = $exact && 'post' === $method && preg_match( '/\A[a-f0-9]{48}\z/', $secret ) ? get_post( $post_id ) : null;
		$grant = $post ? get_post_meta( $post_id, self::META, true ) : null;
		if ( ! self::shareable( $post ) || ! is_array( $grant ) || ! is_string( $grant['hash'] ?? null ) || time() >= (int) ( $grant['until'] ?? 0 ) || ( $grant['author'] ?? null ) !== (int) $post->post_author || ! hash_equals( $grant['hash'], hash( 'sha256', $secret ) ) ) {
			wp_die( 'Ссылка на черновик недействительна или срок её действия истёк.', 'Предпросмотр недоступен', array( 'response' => 404 ) );
		}

		// Ignore all request-derived query vars. This exception is for one exact article, not for the visitor.
		$wp->query_vars = array(
			'p'           => $post_id,
			'post_type'   => 'post',
			'post_status' => $post->post_status,
			'preview'     => 'true',
		);
		remove_action( 'wp_head', array( 'Manacost_Plausible_Analytics', 'render_tracker' ), 20 );
		remove_action( 'wp_head', 'manacost_render_umami_tracker', 21 );
	}

	/** Return a static page which exchanges the URL fragment in the request body. */
	private static function exchange_page(): void {
		$script = plugins_url( 'draft-preview-open.js', __FILE__ );
		wp_die(
			'<p id="hs-draft-preview-open">Открываем предпросмотр…</p><noscript><p>Для открытия ссылки включите JavaScript.</p></noscript>'
			. wp_get_script_tag( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core escapes script attributes for this standalone response.
				array(
					'src'   => $script,
					'defer' => true,
				)
			),
			'Предпросмотр черновика',
			array( 'response' => 200 )
		);
	}

	/**
	 * A previously shared draft cannot become shareable again after publication and reversion.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Previous status.
	 * @param WP_Post $post       Updated post.
	 */
	public static function clear_on_status_change( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'post' === $post->post_type && in_array( $old_status, self::STATUS, true ) && ! in_array( $new_status, self::STATUS, true ) ) {
			delete_post_meta( $post->ID, self::META );
		}
	}
}
