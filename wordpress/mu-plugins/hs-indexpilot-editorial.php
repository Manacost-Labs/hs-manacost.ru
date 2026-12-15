<?php
/**
 * Plugin Name: HS IndexPilot Editorial
 * Description: Optional article topic and related hub variables for IndexPilot templates.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-indexpilot-editorial/topics.php';
require_once __DIR__ . '/hs-indexpilot-editorial/dictionary.php';

/** Resolve only editorial combinations whose meaning is known. Never change a template. */
final class HS_IndexPilot_Editorial {

	/**
	 * Register unwrapped names with the optional IndexPilot registry.
	 *
	 * @param mixed $registry IndexPilot variable registry.
	 */
	public static function register( mixed $registry ): void {
		if ( ! is_object( $registry ) || ! is_callable( array( $registry, 'register' ) ) ) {
			return;
		}
		foreach ( array( 'topic', 'hub' ) as $field ) {
			$registry->register(
				'hs_article_' . $field,
				static fn( mixed $context ): string => self::article( $context )[ $field ] ?? ''
			);
		}
	}

	/**
	 * Resolve on demand. A missing ID must never fall back to the global post.
	 *
	 * @param mixed $context IndexPilot article context.
	 * @return array<string,string>
	 */
	private static function article( mixed $context ): array {
		if ( 'post' !== ( $context->type ?? '' ) || 'post' !== ( $context->subtype ?? '' ) ) {
			return array();
		}
		$id = filter_var( $context->object_id ?? null, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		if ( false === $id ) {
			return array();
		}
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return array();
		}
		$categories = get_the_terms( $id, 'category' );
		$tags       = get_the_terms( $id, 'post_tag' );
		if ( ! is_array( $categories ) || ( false !== $tags && ! is_array( $tags ) ) ) {
			return array();
		}
		$brief = HS_IndexPilot_Topics::selection( $categories, false === $tags ? array() : $tags );
		return array(
			'topic' => (string) ( $brief['topic'] ?? '' ),
			'hub'   => (string) ( $brief['hub'] ?? '' ),
		);
	}

	/**
	 * Editorial suggestions for the reviewed pilot groups. Never pass the query list to a public template.
	 *
	 * @param string[] $categories Category slugs.
	 * @param string[] $tags       Lowercase tag names.
	 * @return array<string,string|string[]>
	 */
	public static function brief( array $categories, array $tags ): array {
		$selection = self::resolve( $categories, $tags );
		if ( ! $selection ) {
			return array();
		}
		$selection['queries'] = HS_IndexPilot_Topics::QUERIES[ $selection['group'] ] ?? array();
		$selection['intent']  = match ( $selection['group'] ) {
			'bg'    => 'Выбрать сборку и понять, когда к ней переходить.',
			'arena' => 'Выбрать класс и принять решение на драфте.',
			'wild'  => 'Сравнить колоды Вольного формата.',
			default => 'Сравнить колоды, выбрать подходящую и скопировать код.',
		};
		$selection['questions'] = match ( $selection['group'] ) {
			'bg'    => array( 'Когда переходить в сборку?', 'Какие есть замены?', 'На каком патче проверен финальный стол?' ),
			'arena' => array( 'Какой класс выбрать?', 'Что изменилось в ротации?', 'Откуда взяты данные о победах?' ),
			default => array( 'Как выбрать колоду?', 'Сколько нужно пыли?', 'Для какого формата и патча проверен код?', 'Указаны источник, ранг, период и число игр?' ),
		};
		return $selection;
	}

	/**
	 * Tags refine a matching rubric. A class mention alone is insufficient.
	 *
	 * @param string[] $categories Category slugs.
	 * @param string[] $tags       Lowercase tag names.
	 * @return array<string,string>
	 */
	private static function resolve( array $categories, array $tags ): array {
		$decks    = in_array( 'top-decks-article', $categories, true );
		$strategy = in_array( 'gajdy-po-strategijam-polej-srazhenij', $categories, true );
		$bg       = $strategy || in_array( 'polya-srazhenij', $categories, true );
		$arena    = in_array( 'arena-hearthstone', $categories, true );
		$wild     = in_array( 'volnyj-rezhim', $categories, true );
		if ( 1 !== count( array_filter( array( $arena, $wild, $decks, $bg ) ) ) ) {
			return array();
		}
		if ( $arena ) {
			return array(
				'group' => 'arena',
				'topic' => 'Арена Hearthstone',
				'hub'   => '/category/gajdy-hearthstone/arena-hearthstone/',
			);
		}
		if ( $wild ) {
			return array(
				'group' => 'wild',
				'topic' => 'Вольный формат Hearthstone',
				'hub'   => '/volnyj/',
			);
		}
		if ( $decks ) {
			return self::decks( $categories, $tags );
		}
		if ( $bg && ( $strategy || array_intersect( array( 'сборки', 'стратегии' ), $tags ) ) ) {
			return array(
				'group' => 'bg',
				'topic' => 'Сборки Полей сражений',
				'hub'   => '/battleground/strategies/',
			);
		}
		return array();
	}

	/**
	 * Reuse the routing map to avoid suggesting legacy redirects or choosing the first of several classes.
	 *
	 * @param string[] $categories Category slugs.
	 * @param string[] $tags       Lowercase tag names.
	 * @return array<string,string>
	 */
	private static function decks( array $categories, array $tags ): array {
		$general = array(
			'group' => 'decks',
			'topic' => 'Колоды Hearthstone',
			'hub'   => '/hearthstone-top-decks/',
		);
		if ( ! class_exists( HS_Manacost_SEO_Decks_Routes::class ) ) {
			return $general;
		}
		$aliases = HS_Manacost_SEO_Decks_Routes::CLASS_ALIASES + array( 'прист' => 'zhrec' );
		$matches = array();
		foreach ( HS_Manacost_SEO_Decks_Routes::CLASSES as $slug => $info ) {
			$names   = array_keys( $aliases, $slug, true );
			$names[] = mb_strtolower( $info[0], 'UTF-8' );
			$names[] = $slug;
			if ( in_array( $info[2], $categories, true ) || array_intersect( $names, $tags ) ) {
				$matches[ $slug ] = $info[1];
			}
		}
		if ( 1 !== count( $matches ) ) {
			return $general;
		}
		return array(
			'group' => array_key_first( $matches ),
			'topic' => 'Колоды ' . reset( $matches ),
			'hub'   => $general['hub'] . array_key_first( $matches ) . '/',
		);
	}
}

add_action( 'indexpilot_register_variables', array( HS_IndexPilot_Editorial::class, 'register' ) );

if ( is_admin() ) {
	require_once __DIR__ . '/hs-indexpilot-editorial/admin.php';
	add_action( 'plugins_loaded', array( HS_IndexPilot_Admin::class, 'boot' ), 20 );
}
