<?php
/**
 * Plugin Name: MC Cover Hero
 * Description: Новая шапка статьи: текст на обложке, цвет кнопок по рамке.
 *
 * @package Manacost
 */

use HsManacost\S3Offload\PathPolicy;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/mc-cover-hero/class-mc-cover-palette.php';

const MC_COVER_META  = '_mc_cover_palette';
const MC_FRAME_META  = '_mc_cover_frame';
const MC_FRAME_TYPES = array(
	'auto'     => 'Обычная тонкая рамка',
	'gold'     => 'Золотая',
	'carnival' => 'Карнавальная',
	'none'     => 'Без рамки',
);

/** Включено для всех опцией mc_cover_hero_enabled; редакторы видят предпросмотр по ?mc_hero=1. */
function mc_cover_hero_active(): bool {
	if ( get_option( 'mc_cover_hero_enabled' ) !== '1' && ! ( isset( $_GET['mc_hero'] ) && current_user_can( 'edit_posts' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return false;
	}
	// Прежняя шапка остаётся там, где обложки на странице нет: в формате «Видео» тема ставит вместо неё ролик,
	// а удалённая из медиатеки обложка оставляет у статьи только свой номер.
	return is_singular( 'post' ) && 'video' !== get_post_format() && has_post_thumbnail()
		&& wp_get_attachment_image_src( (int) get_post_thumbnail_id() );
}

/**
 * Подключает копию шаблона статьи с новой шапкой и её стили. Дочерней темы на сайте нет, а файлы td-standard-pack
 * не меняются: пока шапка выключена, статью рисует их собственный шаблон.
 */
add_filter(
	'template_include',
	static function ( $template ) {
		$copy = __DIR__ . '/mc-cover-hero/vendor/' . basename( (string) $template );
		if ( ! defined( 'TDSP_THEME_PATH' ) || TDSP_THEME_PATH . '/parts/single/' . basename( $copy ) !== $template
			|| ! is_readable( $copy ) || ! mc_cover_hero_active() ) {
			return $template;
		}
		add_action( 'wp_enqueue_scripts', 'mc_cover_hero_styles', 99 );
		add_filter( 'wp_preload_resources', 'mc_cover_hero_font_preloads' );
		return $copy;
	},
	100
);

/** Подключает стили новой шапки. */
function mc_cover_hero_styles(): void {
	// Версия по содержимому: выкладка обновляет время всех файлов при каждом выпуске.
	$hash = hash_file( 'crc32b', __DIR__ . '/mc-cover-hero/mc-cover-hero.css' );
	wp_enqueue_style( 'mc-cover-hero', plugins_url( 'mc-cover-hero/mc-cover-hero.css', __FILE__ ), array(), (string) $hash );
}

/**
 * Шрифт заголовка запрашивается вместе со стилями: иначе заголовок сначала встаёт запасным шрифтом
 * и на глазах переносится на другое число строк.
 *
 * @param array<int, array<string, mixed>> $resources Подсказки браузеру.
 * @return array<int, array<string, mixed>>
 */
function mc_cover_hero_font_preloads( array $resources ): array {
	foreach ( array( 'letters', 'marks' ) as $subset ) {
		$resources[] = array(
			'href'        => plugins_url( "mc-cover-hero/fonts/piazzolla-title-{$subset}-800-normal.woff2", __FILE__ ),
			'as'          => 'font',
			'type'        => 'font/woff2',
			'crossorigin' => 'anonymous',
		);
	}
	return $resources;
}

/**
 * Оригиналы обложек лежат в облаке: берёт файл оттуда на время подсчёта, на диске ничего не остаётся.
 *
 * @param string $path Путь, по которому файл лежал бы на диске.
 * @return array<string, int|string>|null Палитра; failed, если обложки там нет или она не читается; null, если облако не ответило.
 */
function mc_cover_palette_from_cloud( string $path ): ?array {
	if ( ! defined( 'HS_MANACOST_S3_PUBLIC_BASE_URL' ) || ! defined( 'HS_MANACOST_S3_UPLOAD_PREFIX' ) || ! class_exists( PathPolicy::class ) ) {
		return null;
	}
	$relative = PathPolicy::relativeImagePath( $path, (string) wp_get_upload_dir()['basedir'] );
	if ( null === $relative ) {
		return array( 'failed' => 1 );
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	$copy     = wp_tempnam( 'mc-cover' );
	$response = wp_safe_remote_get(
		PathPolicy::objectUrl( HS_MANACOST_S3_PUBLIC_BASE_URL, HS_MANACOST_S3_UPLOAD_PREFIX, $relative ),
		array(
			'timeout'     => 10,
			'redirection' => 0,
			'stream'      => true,
			'filename'    => $copy,
		)
	);
	$code     = wp_remote_retrieve_response_code( $response );
	$pal      = 200 === $code ? MC_Cover_Palette::from_file( $copy ) : null;
	wp_delete_file( $copy );
	if ( ! $pal && in_array( $code, array( 200, 403, 404 ), true ) ) {
		return array( 'failed' => 1 );
	}
	return $pal;
}

/**
 * Считает и сохраняет палитру обложки. При отрисовке страницы не вызывается.
 * Нечитаемая обложка получает пометку failed, при сбое облака не меняется ничего.
 *
 * @param int $attachment_id Номер вложения.
 */
function mc_cover_palette_store( int $attachment_id ): bool {
	$path = get_attached_file( $attachment_id );
	if ( $path && ! is_readable( $path ) ) {
		$pal = mc_cover_palette_from_cloud( $path );
	} else {
		$pal = ( $path ? MC_Cover_Palette::from_file( $path ) : null ) ?? array( 'failed' => 1 );
	}
	if ( ! $pal ) {
		return false;
	}
	update_post_meta( $attachment_id, MC_COVER_META, $pal );
	return ! isset( $pal['failed'] );
}

/**
 * Обложку назначили или сменили.
 *
 * @param int    $meta_id Номер записи меты.
 * @param int    $post_id Номер статьи.
 * @param string $key     Ключ меты.
 * @param mixed  $value   Номер вложения.
 */
function mc_cover_on_thumbnail( $meta_id, $post_id, $key, $value ): void {
	if ( '_thumbnail_id' === $key && 'post' === get_post_type( $post_id ) ) {
		mc_cover_palette_store( (int) $value );
	}
}
add_action( 'added_post_meta', 'mc_cover_on_thumbnail', 10, 4 );
add_action( 'updated_post_meta', 'mc_cover_on_thumbnail', 10, 4 );

/** Файл уже посчитанной обложки пересоздали. */
add_filter(
	'wp_generate_attachment_metadata',
	static function ( $metadata, $attachment_id ) {
		if ( get_post_meta( $attachment_id, MC_COVER_META, true ) ) {
			mc_cover_palette_store( (int) $attachment_id );
		}
		return $metadata;
	},
	20,
	2
);

/**
 * Рамка обложки: выбор редактора, иначе по пропорциям.
 *
 * @param int $post_id Номер статьи.
 */
function mc_cover_frame_type( int $post_id ): string {
	$type = (string) get_post_meta( $post_id, MC_FRAME_META, true );
	if ( isset( MC_FRAME_TYPES[ $type ] ) && 'auto' !== $type ) {
		return $type;
	}
	$meta  = wp_get_attachment_metadata( (int) get_post_thumbnail_id( $post_id ) );
	$ratio = ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ? $meta['width'] / $meta['height'] : 0;
	return $ratio > 1.9 && $ratio < 2.05 ? 'auto' : 'none'; // Другие пропорции бывают только у старых обложек без рамки.
}

/**
 * Адрес картинки фигурной рамки, если она загружена.
 *
 * @param string $type Вид рамки.
 */
function mc_cover_frame_png( string $type ): string {
	$rel = "mc-cover-hero/frames/{$type}.png";
	return in_array( $type, array( 'gold', 'carnival' ), true ) && is_readable( __DIR__ . '/' . $rel ) ? plugins_url( $rel, __FILE__ ) : '';
}

/**
 * Классы для .td-post-header-holder.
 *
 * @param int $post_id Номер статьи.
 */
function mc_cover_hero_class( int $post_id ): string {
	$type = mc_cover_frame_type( $post_id );
	return "mc-cover-hero mc-frame--{$type}" . ( mc_cover_frame_png( $type ) ? ' has-frame-png' : '' );
}

/**
 * Значение атрибута style для .td-post-header-holder.
 *
 * @param int $post_id Номер статьи.
 */
function mc_cover_hero_style( int $post_id ): string {
	$thumb = (int) get_post_thumbnail_id( $post_id );
	$pal   = get_post_meta( $thumb, MC_COVER_META, true );
	$out   = '';
	if ( is_array( $pal ) ) {
		foreach ( array( 'top', 'bot', 'line', 'icon', 'on_top', 'on_bot' ) as $k ) {
			$hex = sanitize_hex_color( $pal[ $k ] ?? '' );
			if ( $hex ) {
				$out .= '--mc-' . str_replace( '_', '-', $k ) . ':' . $hex . ';';
			}
		}
	}
	$src = wp_get_attachment_image_url( $thumb, 'medium_large' );
	if ( $src ) {
		// Тот же адрес, что у самой обложки: телефон не скачивает картинку второй раз ради низа рамки.
		$src  = class_exists( 'Manacost_Article_Cover' ) ? Manacost_Article_Cover::negotiated_cover_url( $src ) : $src;
		$out .= "--mc-cover:url('" . esc_url( $src ) . "');";
	}
	return $out;
}

/**
 * Слои рамки: вывести последними внутри .td-post-header-holder.
 *
 * @param int $post_id Номер статьи.
 */
function mc_cover_hero_frame( int $post_id ): void {
	$png = mc_cover_frame_png( mc_cover_frame_type( $post_id ) );
	echo '<span class="mc-cover-frame mc-cover-frame--sides" aria-hidden="true"></span>';
	echo '<span class="mc-cover-frame mc-cover-frame--bottom" aria-hidden="true"></span>';
	if ( $png ) {
		printf( '<img class="mc-cover-frame mc-cover-frame--png" src="%s" alt="" aria-hidden="true" decoding="async">', esc_url( $png ) );
	}
}

/** Выбор рамки в редакторе записи. */
add_action(
	'add_meta_boxes_post',
	static function () {
		add_meta_box(
			'mc-cover-frame',
			'Рамка обложки',
			static function ( $post ) {
				wp_nonce_field( 'mc_cover_frame_' . $post->ID, 'mc_cover_frame_nonce' );
				$cur = get_post_meta( $post->ID, MC_FRAME_META, true );
				echo '<label class="screen-reader-text" for="mc_cover_frame">Рамка обложки</label><select id="mc_cover_frame" name="mc_cover_frame" style="width:100%">';
				foreach ( MC_FRAME_TYPES as $k => $label ) {
					printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $cur ? $cur : 'auto', $k, false ), esc_html( $label ) );
				}
				echo '</select>';
			},
			'post',
			'side'
		);
	}
);
add_action(
	'save_post_post',
	static function ( $post_id ) {
		$nonce = isset( $_POST['mc_cover_frame_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['mc_cover_frame_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'mc_cover_frame_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$type = sanitize_key( wp_unslash( $_POST['mc_cover_frame'] ?? 'auto' ) );
		if ( isset( MC_FRAME_TYPES[ $type ] ) ) {
			update_post_meta( $post_id, MC_FRAME_META, $type );
		}
	}
);

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
	/** Команда wp mc-cover backfill [--limit=<n>] считает палитры, новые статьи первыми, готовые пропускает. */
	WP_CLI::add_command(
		'mc-cover backfill',
		static function ( $args, $assoc ) {
			global $wpdb;
			$limit = (int) ( $assoc['limit'] ?? 500 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Команда идёт партиями, каждой нужен свежий список.
			$ids   = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT t.meta_value FROM {$wpdb->posts} p
					 JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_thumbnail_id'
					 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = CAST(t.meta_value AS UNSIGNED) AND m.meta_key = %s
					 WHERE p.post_type = 'post' AND p.post_status = 'publish' AND m.meta_id IS NULL
					 AND CAST(t.meta_value AS UNSIGNED) > 0
					 GROUP BY t.meta_value ORDER BY MAX(p.post_date) DESC LIMIT %d",
					MC_COVER_META,
					$limit
				)
			);
			$ok    = 0;
			$fail  = array();
			$later = array();
			foreach ( $ids as $id ) {
				if ( mc_cover_palette_store( (int) $id ) ) {
					++$ok;
				} elseif ( get_post_meta( (int) $id, MC_COVER_META, true ) ) {
					$fail[] = $id;
				} else {
					$later[] = $id;
					if ( count( $later ) >= 10 ) {
						WP_CLI::error( 'Облако не отвечает, остановлено. Посчитано: ' . $ok . '. Повторите позже.' );
					}
				}
			}
			WP_CLI::log( 'Не прочитаны вложения: ' . ( $fail ? implode( ', ', $fail ) : 'нет' ) );
			if ( $later ) {
				WP_CLI::warning( 'Облако не ответило, попробуйте ещё раз: ' . implode( ', ', $later ) );
			}
			WP_CLI::success( "Готово: $ok из " . count( $ids ) );
		}
	);
}
