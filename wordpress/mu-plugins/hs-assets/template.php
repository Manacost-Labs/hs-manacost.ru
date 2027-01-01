<?php
/**
 * Downloads inside the Newspaper content frame.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

$hs_assets_groups = require __DIR__ . '/catalog.php';
// Public read-only filters. No state is changed.
// phpcs:disable WordPress.Security.NonceVerification.Recommended
$hs_assets_search = isset( $_GET['asset_search'] ) && is_string( $_GET['asset_search'] )
	? sanitize_text_field( wp_unslash( $_GET['asset_search'] ) ) : '';
$hs_assets_filter = isset( $_GET['asset_group'] ) && is_string( $_GET['asset_group'] )
	? sanitize_text_field( wp_unslash( $_GET['asset_group'] ) ) : '';
$hs_assets_page   = isset( $_GET['asset_page'] ) && is_string( $_GET['asset_page'] )
	? (int) sanitize_text_field( wp_unslash( $_GET['asset_page'] ) ) : 1;
// phpcs:enable WordPress.Security.NonceVerification.Recommended

$hs_assets_search = mb_substr( trim( $hs_assets_search ), 0, 100 );
$hs_assets_filter = isset( $hs_assets_groups[ $hs_assets_filter ] ) ? $hs_assets_filter : '';
$hs_assets_found  = array();
foreach ( $hs_assets_groups as $hs_assets_key => $hs_assets_group ) {
	if ( '' !== $hs_assets_filter && $hs_assets_filter !== $hs_assets_key ) {
		continue;
	}
	foreach ( $hs_assets_group['items'] as $hs_assets_file => $hs_assets_item ) {
		$hs_assets_text = $hs_assets_group['title'] . ' ' . $hs_assets_item[0] . ' ' . $hs_assets_file;
		if ( '' === $hs_assets_search || false !== mb_stripos( $hs_assets_text, $hs_assets_search ) ) {
			$hs_assets_found[ $hs_assets_file ] = $hs_assets_key;
		}
	}
}

$hs_assets_limit   = 36;
$hs_assets_total   = count( $hs_assets_found );
$hs_assets_pages   = max( 1, (int) ceil( $hs_assets_total / $hs_assets_limit ) );
$hs_assets_page    = max( 1, min( $hs_assets_pages, $hs_assets_page ) );
$hs_assets_offset  = ( $hs_assets_page - 1 ) * $hs_assets_limit;
$hs_assets_visible = array();
foreach ( array_slice( $hs_assets_found, $hs_assets_offset, $hs_assets_limit, true ) as $hs_assets_file => $hs_assets_key ) {
	$hs_assets_visible[ $hs_assets_key ][ $hs_assets_file ] = $hs_assets_groups[ $hs_assets_key ]['items'][ $hs_assets_file ];
}

$hs_assets_link = static function ( int $page ) use ( $hs_assets_search, $hs_assets_filter ): string {
	$params = array( 'asset_page' => $page );
	if ( '' !== $hs_assets_search ) {
		$params['asset_search'] = $hs_assets_search;
	}
	if ( '' !== $hs_assets_filter ) {
		$params['asset_group'] = $hs_assets_filter;
	}
	return '/assets/?' . http_build_query( $params ) . '#hs-assets-results';
};

get_header();
do_action( 'hs_render_section_head', 'Ассеты Hearthstone', 'assets', array( array( 'Главная', home_url( '/' ) ), array( 'Ассеты', '' ) ), 'Скачивайте графику с прозрачным фоном в PNG и WebP.' );
?>
<div class="td-main-content-wrap td-container-wrap">
	<div class="td-container">
		<div class="td-pb-row">
			<main class="td-pb-span12 td-main-content hs-assets">
				<form class="hs-assets-search" method="get" action="/assets/#hs-assets-results" role="search">
					<input type="search" name="asset_search" maxlength="100" value="<?php echo esc_attr( $hs_assets_search ); ?>" aria-label="Поиск по всему каталогу" placeholder="Например, Алмаз 5">
					<button type="submit">Найти</button>
				</form>
				<details class="hs-assets-categories">
					<summary>Категория · <?php echo esc_html( $hs_assets_groups[ $hs_assets_filter ]['title'] ?? 'Все' ); ?> (<?php echo (int) $hs_assets_total; ?>)</summary>
					<nav aria-label="Разделы каталога">
						<a href="/assets/" <?php echo '' === $hs_assets_filter && '' === $hs_assets_search ? 'aria-current="true"' : ''; ?>>Все</a>
						<?php foreach ( $hs_assets_groups as $hs_assets_key => $hs_assets_group ) : ?>
							<a href="/assets/?asset_group=<?php echo esc_attr( $hs_assets_key ); ?>#hs-assets-results" <?php echo $hs_assets_filter === $hs_assets_key ? 'aria-current="true"' : ''; ?>><?php echo esc_html( $hs_assets_group['title'] ); ?></a>
						<?php endforeach; ?>
					</nav>
				</details>
				<div id="hs-assets-results" tabindex="-1">
					<?php if ( $hs_assets_total ) : ?>
						<p><?php echo esc_html( ( $hs_assets_offset + 1 ) . '–' . min( $hs_assets_offset + $hs_assets_limit, $hs_assets_total ) . ' из ' . $hs_assets_total ); ?></p>
					<?php else : ?>
						<p>Ничего не найдено. <a href="/assets/">Показать все ассеты</a></p>
					<?php endif; ?>
				</div>
				<?php foreach ( $hs_assets_visible as $hs_assets_key => $hs_assets_items ) : ?>
					<?php $hs_assets_group = $hs_assets_groups[ $hs_assets_key ]; ?>
					<section id="hs-assets-<?php echo esc_attr( $hs_assets_key ); ?>">
						<h2 class="hs-article-component hs-v-section"><?php echo esc_html( $hs_assets_group['title'] ); ?></h2>
						<div class="hs-assets-grid">
							<?php foreach ( $hs_assets_items as $hs_assets_file => $hs_assets_item ) : ?>
								<?php
								$hs_assets_url     = '/wp-content/mu-plugins/hs-assets/images/' . $hs_assets_file;
								$hs_assets_preview = ! empty( $hs_assets_group['preview'] )
									? '/wp-content/mu-plugins/hs-assets/previews/' . basename( $hs_assets_file, '.png' ) . '.webp'
									: $hs_assets_url;
								?>
								<a download="<?php echo esc_attr( $hs_assets_file ); ?>" href="<?php echo esc_url( $hs_assets_url ); ?>">
									<img src="<?php echo esc_url( $hs_assets_preview ); ?>" width="64" height="64" alt="" loading="lazy">
									<strong><?php echo esc_html( $hs_assets_item[0] ); ?></strong>
									<small><?php echo esc_html( $hs_assets_item[1] ); ?></small>
									<span>Скачать</span>
								</a>
							<?php endforeach; ?>
						</div>
					</section>
				<?php endforeach; ?>
				<?php if ( $hs_assets_pages > 1 ) : ?>
					<nav class="hs-assets-pages" aria-label="Страницы каталога">
						<?php if ( $hs_assets_page > 1 ) : ?>
							<a rel="prev" href="<?php echo esc_url( $hs_assets_link( $hs_assets_page - 1 ) ); ?>">Назад</a>
						<?php endif; ?>
						<?php for ( $hs_assets_n = 1; $hs_assets_n <= $hs_assets_pages; ++$hs_assets_n ) : ?>
							<?php if ( 1 !== $hs_assets_n && $hs_assets_pages !== $hs_assets_n && abs( $hs_assets_n - $hs_assets_page ) > 1 ) : ?>
								<?php if ( 2 === abs( $hs_assets_n - $hs_assets_page ) ) : ?>
									<span>…</span>
								<?php endif; ?>
							<?php elseif ( $hs_assets_n === $hs_assets_page ) : ?>
								<span aria-current="page"><?php echo (int) $hs_assets_n; ?></span>
							<?php else : ?>
								<a href="<?php echo esc_url( $hs_assets_link( $hs_assets_n ) ); ?>"><?php echo (int) $hs_assets_n; ?></a>
							<?php endif; ?>
						<?php endfor; ?>
						<?php if ( $hs_assets_page < $hs_assets_pages ) : ?>
							<a rel="next" href="<?php echo esc_url( $hs_assets_link( $hs_assets_page + 1 ) ); ?>">Далее</a>
						<?php endif; ?>
					</nav>
				<?php endif; ?>
				<p>Графика Hearthstone © Blizzard Entertainment · Источники — <a href="https://hsreplay.net/">HSReplay.net</a> и <a href="https://huggingface.co/datasets/Zulut/hearthstone-assets">Zulut</a></p>
			</main>
		</div>
	</div>
</div>
<?php
get_footer();
