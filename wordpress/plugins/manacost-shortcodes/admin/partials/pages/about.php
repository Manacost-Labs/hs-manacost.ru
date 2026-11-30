<?php defined( 'ABSPATH' ) || exit; ?>
<?php
/**
 * Manacost Shortcodes: overview page (replaces the original marketing "About" page).
 */
$mcs_groups     = su_get_config( 'groups' );
$mcs_shortcodes = su_get_all_shortcodes();
$mcs_by_group   = array();
foreach ( $mcs_shortcodes as $mcs_id => $mcs_shortcode ) {
	if ( ! empty( $mcs_shortcode['deprecated'] ) || ! empty( $mcs_shortcode['hidden'] ) ) {
		continue;
	}
	$mcs_group                    = explode( ' ', (string) ( $mcs_shortcode['group'] ?? 'other' ) )[0];
	$mcs_by_group[ $mcs_group ][] = $mcs_id;
}
?>
<div class="su-admin-about-wrap wrap">
	<h1>
		<img src="<?php echo esc_attr( su_get_plugin_url() . 'admin/images/plugin-icon.svg' ); ?>" alt="" width="36" height="36" style="vertical-align:middle">
		Manacost Shortcodes
	</h1>
	<p>Собственная копия Shortcodes Ultimate с дополнениями Extra Shortcodes и Additional Skins для hs-manacost.ru.
		Все шорткоды <code>[<?php echo esc_html( su_get_shortcode_prefix() ); ?>…]</code> работают как раньше.</p>
	<p>Вставка в записи: кнопка <strong>«Вставить шорткод»</strong> над классическим редактором.
		Настройки: <a href="<?php echo esc_url( admin_url( 'admin.php?page=shortcodes-ultimate-settings' ) ); ?>">Шорткоды → Настройки</a>.</p>
	<h2>Доступные шорткоды (<?php echo (int) array_sum( array_map( 'count', $mcs_by_group ) ); ?>)</h2>
	<?php foreach ( $mcs_by_group as $mcs_group => $mcs_ids ) : ?>
		<h3><?php echo esc_html( $mcs_groups[ $mcs_group ] ?? $mcs_group ); ?></h3>
		<p>
			<?php foreach ( $mcs_ids as $mcs_id ) : ?>
				<code><?php echo esc_html( su_get_shortcode_prefix() . $mcs_id ); ?></code>
			<?php endforeach; ?>
		</p>
	<?php endforeach; ?>
</div>
