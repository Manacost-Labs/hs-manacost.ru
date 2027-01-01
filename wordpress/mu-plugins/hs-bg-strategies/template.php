<?php
/**
 * Strategy masthead, shared controls and content frame.
 *
 * @package HSManacost
 */

namespace Manacost\BGStrategies;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/links.php';
require_once __DIR__ . '/../common-virtual-page/masthead.php';
require_once __DIR__ . '/components.php';

get_header();
render();
get_footer();

/** Render inside a local scope, independent of global theme variables. */
function render(): void {
	$data = \HS_BG_Strategies::catalog();
	$rows = $data['rows'];
	$slug = \HS_BG_Strategies::slug();
	$row  = $rows[ $slug ] ?? null;
	$root = \HS_BG_Strategies::PATH;
	$art  = \HS_Section_Masthead::head_art( 'bg-strategies' );
	?>
	<main id="hs-bg-strategies" class="<?php echo $row ? 'is-detail' : 'is-list'; ?>">
		<div class="hs-cat td-container-wrap<?php echo $row ? '' : ' hs-tool-head'; ?>">
			<section class="hs-cat-head hs-cat-head--own">
				<?php if ( null !== $art ) : ?>
					<img alt="" class="hs-cat-head__art" data-no-lazy="1" decoding="async" fetchpriority="high" height="260" loading="eager" sizes="<?php echo esc_attr( $art['sizes'] ); ?>" src="<?php echo esc_url( $art['src'] ); ?>" srcset="<?php echo esc_attr( $art['srcset'] ); ?>" width="960">
				<?php endif; ?>
				<div class="td-container hs-cat-head__in"><div class="hs-cat-head__text">
				<?php if ( $row ) : ?>
					<a class="return" data-home href="<?php echo esc_url( $root ); ?>"><?php icon( 'left' ); ?> Тир-лист стратегий</a>
					<div class="topic">
						<?php portrait( $row ); ?>
						<div>
							<?php foreach ( $row['sources'] as $source => $info ) : ?>
								<div class="eyebrow" data-provider="<?php echo esc_attr( $source ); ?>" <?php hidden_source( $source, $row ); ?>>
									<?php rank_badge( $info['tier'] ); ?> <?php echo esc_html( $row['tribe'] ); ?> <i></i> <?php echo esc_html( DIFFICULTY[ $info['diff'] ] ); ?> сложность
								</div>
							<?php endforeach; ?>
							<h1 class="hs-cat-head__title"><?php echo esc_html( $row['title'] ); ?></h1>
						</div>
					</div>
				<?php else : ?>
					<nav aria-label="Вы здесь" class="hs-cat-head__crumbs">
						<a href="/">Главная</a><span aria-hidden="true" class="hs-cat-head__sep">›</span>
						<a href="/category/polya-srazhenij/">Поля сражений</a><span aria-hidden="true" class="hs-cat-head__sep">›</span>
						<span aria-current="page">Тир-лист стратегий</span>
					</nav>
					<div class="hs-cat-head__titlerow"><h1 class="hs-cat-head__title">Сборки Полей сражений — тир-лист меты</h1></div>
					<ul class="hs-cat-head__stats">
						<?php $patch = get_option( Automation::STATUS, array() )['patch'] ?? ''; ?>
						<?php if ( is_string( $patch ) && strlen( $patch ) <= 30 && preg_match( '/^\d+(?:\.\d+)+$/D', $patch ) ) : ?>
							<?php // The published 37.2 announcement confirms season 15 for this patch family only. ?>
							<?php if ( preg_match( '/^37\.2(?:\.|$)/', $patch ) ) : ?>
								<li>15-й сезон</li>
							<?php endif; ?>
							<li>Патч <?php echo esc_html( $patch ); ?></li>
						<?php endif; ?>
						<?php foreach ( array( 'hs', 'patch', 3, 7 ) as $period ) : ?>
							<li data-stamp="<?php echo esc_attr( (string) $period ); ?>" <?php echo 'hs' === $period ? '' : 'hidden'; ?>>
								<?php echo \HS_Section_Masthead::fact( isset( $data['dates'][ $period ] ) ? \HS_Section_Masthead::updated( (int) $data['dates'][ $period ] ) : 'данные на 13 декабря 2026' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the shared renderer. ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				</div></div>
			</section>
		</div>
		<div class="td-main-content-wrap td-container-wrap hs-cat-body"><div class="td-container">
			<section id="hs-bg-catalog" aria-label="Стратегии">
				<?php
				if ( $row ) {
					require_once __DIR__ . '/detail.php';
					detail();
				} else {
					require_once __DIR__ . '/group.php';
					require_once __DIR__ . '/listing.php';
					listing();
				}
				?>
				<dialog id="zoom" class="one" aria-label="Карта"><button aria-label="Закрыть"><?php icon( 'close' ); ?></button><img alt=""></dialog>
				<div role="status" data-copy-status></div>
				<div hidden id="tip" aria-hidden="true"></div>
			</section>
			<?php
			if ( ! $row ) {
				echo \HS_Section_Links::html( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the shared renderer.
					'Ещё по Полям сражений',
					array(
						array( '/battleground/heroes/', 'Тир-лист героев' ),
						array( '/battleground/timewarp/', 'Хрономальные карты' ),
						array( '/battleground/games/', 'Финальные столы' ),
						array( '/category/polya-srazhenij/gajdy-po-strategijam-polej-srazhenij/', 'Гайды по стратегиям' ),
					)
				);
			}
			?>
		</div></div>
	</main>
	<?php
}
