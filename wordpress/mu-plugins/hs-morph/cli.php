<?php
/**
 * Morph: WP-CLI commands.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Архетипы колод по их коду через локальную службу Morph. */
final class HS_Morph_CLI {

	private const COUNTS = array(
		'decks'          => 'Просмотрено колод',
		'identified'     => 'Архетип определён',
		'meta_written'   => 'Ответ записан впервые или обновлён',
		'no_code'        => 'Без кода',
		'invalid'        => 'Код не читается',
		'unknown'        => 'Неизвестный архетип',
		'outdated'       => 'Устаревшие карты',
		'low'            => 'Низкая уверенность',
		'agree'          => 'Архетип на сайте совпадает',
		'differ'         => 'Архетип на сайте другой (не меняется)',
		'term_none'      => 'Без архетипа на сайте',
		'term_draft'     => 'С архетипом «Черновик»',
		'term_latin'     => 'С архетипом латиницей',
		'term_automatic' => 'С архетипом, который поставила автоматика',
		'term_chosen'    => 'Архетип выбрал или снял редактор (не меняется)',
		'corrected'      => 'Архетип исправляется',
		'skipped'        => 'Не исправлен: архетип сменили во время обхода или запись не удалась',
		'unresolved'     => 'Исправить нельзя: русское имя занято или неизвестно',
	);

	/** Command registration. */
	public static function register(): void {
		$add = array( 'WP_CLI', 'add_command' );
		if ( is_callable( $add ) ) {
			call_user_func( $add, 'hs-morph', self::class );
		}
	}

	/**
	 * Состояние обмена и обхода колод. Спрашивает службу; если она не отвечает, команда кончается ошибкой.
	 */
	public function status(): void {
		$before = HS_Morph_Client::health();
		$live   = HS_Morph_Client::ping();
		$state  = HS_Morph_Backfill::state();
		self::say( 'log', 'Выключатель: ' . ( HS_Morph_Client::disabled() ? 'выключено' : 'включено' ) );
		self::say( 'log', 'Служба сейчас: ' . ( 'ok' === $live ? 'отвечает' : ( 'disabled' === $live ? 'не спрашивали' : 'не отвечает (' . $live . ')' ) ) );
		self::say( 'log', 'Последний ответ до этой проверки: ' . self::moment( $before['ok'] ) );
		self::say( 'log', 'Последняя ошибка до этой проверки: ' . self::moment( $before['error'] ) . ( '' === $before['reason'] ? '' : ' (' . $before['reason'] . ')' ) );
		self::say( 'log', 'Обход: ' . ( $state['done'] > 0 ? 'закончен ' . self::moment( $state['done'] ) : 'дошёл до колоды ' . $state['cursor'] ) );
		self::say( 'log', 'В расписании: ' . ( wp_next_scheduled( HS_Morph_Backfill::HOOK ) ? 'да' : 'нет' ) );
		self::counts( $state['counts'] );
		if ( ! in_array( $live, array( 'ok', 'disabled' ), true ) ) {
			self::say( 'error', 'Служба Morph не отвечает: systemctl status manacost-morph.' );
		}
	}

	/**
	 * Спросить Morph о коде колоды.
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : Код колоды.
	 *
	 * @param string[] $args Аргументы.
	 */
	public function check( array $args ): void {
		$code   = HS_Morph_Client::code( $args[0] ?? '' );
		$answer = HS_Morph_Client::detect( array( $code ), 5 )['answers'][ $code ] ?? null;
		if ( null === $answer ) {
			self::say( 'error', '' === $code ? 'Это не код колоды.' : 'Служба не ответила.' );
			return;
		}
		$term = HS_Morph_Client::usable( $answer ) ? HS_Morph_Terms::resolve( $answer ) : array(
			'term_id' => 0,
			'state'   => 'not usable',
			'label'   => '',
		);
		self::say( 'log', (string) wp_json_encode( $answer + array( 'term' => $term ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
	}

	/**
	 * Обойти опубликованные колоды: записать ответы и исправить архетипы, которых нет, черновые, латинские и
	 * поставленные автоматикой.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Только посчитать и показать, что на что сменится. У колод ничего не записывается.
	 *
	 * [--limit=<number>]
	 * : Сколько колод посмотреть при --dry-run.
	 *
	 * [--background]
	 * : Отдать обход планировщику: 100 колод в минуту.
	 *
	 * [--stop]
	 * : Остановить обход, фоновый и запущенный в другой консоли. Место сохранится.
	 *
	 * [--restart]
	 * : Начать с первой колоды, например после обновления Morph.
	 *
	 * @param string[]                   $args  Не используются.
	 * @param array<string, string|bool> $flags Флаги.
	 */
	public function backfill( array $args, array $flags ): void {
		unset( $args );
		if ( isset( $flags['stop'] ) ) {
			HS_Morph_Backfill::stop();
			self::say( 'success', 'Обход остановлен.' );
			return;
		}
		if ( isset( $flags['dry-run'] ) ) {
			$this->preview( max( 0, (int) ( $flags['limit'] ?? 0 ) ) );
			return;
		}
		if ( isset( $flags['background'] ) ) {
			HS_Morph_Backfill::start( isset( $flags['restart'] ) );
			self::say( 'success', HS_Morph_Backfill::state()['done'] > 0 ? 'Обход уже закончен. Новый проход: --restart.' : 'Обход поставлен в расписание.' );
			return;
		}
		HS_Morph_Backfill::allow( isset( $flags['restart'] ) );
		$step = HS_Morph_Backfill::state()['done'] > 0 ? 'done' : 'more';
		while ( 'done' !== $step ) {
			$step = HS_Morph_Backfill::step( 100 );
			if ( 'wait' === $step ) {
				self::say( 'error', 'Служба не ответила или идёт другой обход. Записанное сохранено, повторите команду позже.' );
				return;
			}
			if ( 'stopped' === $step ) {
				self::say( 'error', 'Обход остановлен из другого места. Записанное сохранено.' );
				return;
			}
			sleep( 1 );
		}
		self::counts( HS_Morph_Backfill::state()['counts'] );
		self::say( 'success', 'Обход закончен.' );
	}

	/**
	 * Вернуть архетипы, которые исправил обход, и остановить сам обход.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Только посчитать.
	 *
	 * @param string[]                   $args  Не используются.
	 * @param array<string, string|bool> $flags Флаги.
	 */
	public function undo( array $args, array $flags ): void {
		unset( $args );
		$dry_run = isset( $flags['dry-run'] );
		if ( ! HS_Morph_Client::disabled() ) {
			self::say( 'log', 'Внимание: модуль включён. Следующее сохранение колоды снова поставит архетип по коду. Сначала выключите: wp option update ' . HS_Morph_Client::DISABLED . ' 1' );
		}
		$counts = HS_Morph_Backfill::undo( $dry_run );
		if ( null === $counts ) {
			self::say( 'error', 'Партия обхода не закончилась за минуту. Обход остановлен, архетипы ещё не возвращены: повторите команду.' );
			return;
		}
		self::say( 'log', 'Возвращаются прежние архетипы: ' . $counts['restored'] );
		self::say( 'log', 'Архетип с тех пор изменили, оставлен: ' . $counts['changed_since'] );
		self::say( 'log', 'Прежнего архетипа больше нет, оставлен нынешний: ' . $counts['previous_gone'] );
		self::say( 'success', $dry_run ? 'Проверка без записи.' : 'Архетипы возвращены.' );
	}

	/**
	 * A time for people.
	 *
	 * @param int $time Unix time, 0 for never.
	 */
	private static function moment( int $time ): string {
		return $time > 0 ? gmdate( 'Y-m-d H:i', $time ) . ' UTC' : 'не было';
	}

	/**
	 * Print a line of WP-CLI output; "error" also ends the command.
	 *
	 * @param string $kind log, success or error.
	 * @param string $text Text.
	 */
	private static function say( string $kind, string $text ): void {
		$print = array( 'WP_CLI', $kind );
		if ( is_callable( $print ) ) {
			call_user_func( $print, $text );
		}
	}

	/**
	 * Print what a pass would do.
	 *
	 * @param int $limit Decks to look at; 0 for all.
	 */
	private function preview( int $limit ): void {
		$result = HS_Morph_Backfill::preview( $limit );
		self::counts( $result['counts'] );
		foreach ( array(
			'corrections' => 'Исправления: было → станет',
			'new_terms'   => 'Новые архетипы',
			'differ'      => 'Расхождения (не меняются): на сайте → Morph',
		) as $part => $title ) {
			arsort( $result[ $part ] );
			self::say( 'log', $title . ': ' . count( $result[ $part ] ) );
			foreach ( $result[ $part ] as $name => $count ) {
				self::say( 'log', '  ' . $count . '  ' . $name );
			}
		}
		if ( ! $result['complete'] ) {
			self::say( 'error', 'Служба перестала отвечать, счёт неполный.' );
			return;
		}
		self::say( 'success', 'Проверка без записи.' );
	}

	/**
	 * Print counters.
	 *
	 * @param array<string, int> $counts Counters.
	 */
	private static function counts( array $counts ): void {
		foreach ( self::COUNTS as $name => $title ) {
			if ( isset( $counts[ $name ] ) ) {
				self::say( 'log', $title . ': ' . $counts[ $name ] );
			}
		}
	}
}
