<?php
/**
 * Battlegrounds strategy guides.
 *
 * @package HSManacost
 */

namespace Manacost\BGStrategies;

defined( 'ABSPATH' ) || exit;

/** Native Tools screen. Editorial text is never included in generation prompts. */
final class Editor {
	private const CAP    = 'manage_options';
	private const PAGE   = 'hs-bg-guides';
	private const LABELS = array(
		'title' => 'Название',
		'desc'  => 'Когда собирать',
		'plan'  => 'План на ход',
		'tech'  => 'Как усилить стол',
		'tip'   => 'На что обратить внимание',
	);

	/** Register only in the Tools menu. */
	public static function menu(): void {
		$hook = add_management_page( 'Стратегии Полей сражений', 'Стратегии Полей сражений', self::CAP, self::PAGE, array( self::class, 'screen' ) );
		add_action(
			'load-' . $hook,
			static function () {
				wp_add_inline_style( 'common', '#wpbody .hs-bg-guides select{max-width:100%;width:26rem} #wpbody .hs-bg-guides :is(.button,select){min-height:44px}' );
			}
		);
	}

	/** One guide per form, never a bulk replacement of the generated catalog. */
	public static function screen(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Недостаточно прав.' );
		}
		$rows = \HS_BG_Strategies::catalog()['rows'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only strategy selector.
		$slug = isset( $_GET['guide'] ) ? sanitize_key( wp_unslash( $_GET['guide'] ) ) : '';
		$slug = isset( $rows[ $slug ] ) ? $slug : array_key_first( $rows );
		if ( ! $slug ) {
			return;
		}
		$state  = get_option( Automation::STATUS, array() );
		$pinned = isset( get_option( Automation::MANUAL, array() )[ $slug ] );
		?>
		<div class="wrap hs-bg-guides">
			<h1>Стратегии Полей сражений</h1>
			<?php self::summary( $state ); ?>
			<form method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>">
				<input type="hidden" name="page" value="hs-bg-guides">
				<label for="guide">Сборка</label>
				<select class="large-text" id="guide" name="guide">
					<?php foreach ( $rows as $id => $row ) : ?>
						<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $slug, $id ); ?>><?php echo esc_html( $row['title'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<button class="button">Открыть</button>
			</form>
			<h2><?php echo esc_html( $rows[ $slug ]['title'] ); ?></h2>
			<p role="status"><?php echo $pinned ? 'Текст закреплён. Автообновление его не изменит.' : 'Автообновление включено. После сохранения ваш текст будет закреплён.'; ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="hs_bg_save_guide">
				<input type="hidden" name="guide" value="<?php echo esc_attr( $slug ); ?>">
				<?php wp_nonce_field( 'hs_bg_guide_' . $slug ); ?>
				<?php foreach ( self::LABELS as $field => $label ) : ?>
					<p><label for="bg-<?php echo esc_attr( $field ); ?>"><strong><?php echo esc_html( $label ); ?></strong></label><br>
					<textarea class="large-text" id="bg-<?php echo esc_attr( $field ); ?>" name="copy[<?php echo esc_attr( $field ); ?>]" rows="<?php echo 'title' === $field ? 1 : 3; ?>" maxlength="<?php echo (int) Writer::FIELDS[ $field ]; ?>" required><?php echo esc_textarea( $rows[ $slug ][ $field ] ); ?></textarea></p>
				<?php endforeach; ?>
				<button class="button button-primary" name="mode" value="pin">Сохранить и закрепить</button>
				<?php if ( $pinned ) : ?>
					<p><label><input type="checkbox" name="confirm" value="1"> Удалить ручную версию этой сборки и вернуть автоматический текст</label></p>
					<button class="button" name="mode" value="reset" formnovalidate>Вернуть автообновление</button>
				<?php endif; ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Summarize the last check without exposing upstream payloads.
	 *
	 * @param array<string,mixed> $state Public-feed status, never prompts or replies.
	 */
	private static function summary( array $state ): void {
		$labels = array(
			'current'   => 'Изменений нет',
			'published' => 'Обновление опубликовано',
			'deferred'  => 'Обновление отложено, сохранён предыдущий текст',
			'limit'     => 'Достигнут дневной лимит',
			'key'       => 'Нет доступа к ключу OpenRouter',
			'feed'      => 'Нет свежих данных о сборках или картах',
			'blocked'   => 'Не все сборки прошли проверку',
		);
		if ( ! isset( $state['checked'] ) ) {
			echo '<p>Проверка новых сборок запускается на основном сайте по расписанию.</p>';
			return;
		}
		$message = $labels[ $state['result'] ] ?? '';
		echo '<p>' . esc_html( wp_date( 'd.m.Y H:i', $state['checked'] ) . ' · ' . $message . ' · Патч ' . ( $state['patch'] ?? '—' ) ) . '</p>';
		foreach ( $state['review'] ?? array() as $slug ) {
			echo '<p>' . esc_html( 'Сборка ' . $slug . ' требует проверки. Три попытки исчерпаны.' ) . '</p>';
		}
	}

	/** Authenticated, strategy-specific write. */
	public static function save(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Недостаточно прав.' );
		}
		$slug = isset( $_POST['guide'] ) ? sanitize_key( wp_unslash( $_POST['guide'] ) ) : '';
		check_admin_referer( 'hs_bg_guide_' . $slug );
		if ( ! isset( \HS_BG_Strategies::catalog()['rows'][ $slug ] ) ) {
			wp_die( 'Неизвестная сборка.' );
		}
		$manual = get_option( Automation::MANUAL, array() );
		$mode   = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		if ( 'reset' === $mode && isset( $_POST['confirm'] ) && '1' === $_POST['confirm'] ) {
			unset( $manual[ $slug ] );
		} elseif ( 'pin' === $mode && isset( $_POST['copy'] ) && is_array( $_POST['copy'] ) ) {
			$copy            = map_deep( wp_unslash( $_POST['copy'] ), 'sanitize_text_field' );
			$manual[ $slug ] = Writer::validate( $copy );
			if ( ! $manual[ $slug ] ) {
				wp_die( 'Заполните все поля разными текстами на русском языке без ссылок. Минимум 5 символов для названия и 24 для каждого совета.', '', array( 'back_link' => true ) );
			}
		} else {
			wp_die( 'Подтвердите возврат автоматического текста.', '', array( 'back_link' => true ) );
		}
		if ( update_option( Automation::MANUAL, $manual, false ) ) {
			\HS_BG_Strategies_Sync::purge( true, array( $slug ) );
		}
		wp_safe_redirect( admin_url( 'tools.php?page=hs-bg-guides&guide=' . $slug ) );
		exit;
	}
}

add_action( 'admin_menu', array( Editor::class, 'menu' ) );
add_action( 'admin_post_hs_bg_save_guide', array( Editor::class, 'save' ) );
