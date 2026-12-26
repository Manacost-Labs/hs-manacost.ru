<?php
/**
 * wp --path=<site> --user=<administrator> eval-file ops/seo/editorial-repair.php mode=dry_run
 * Add batch=20261226 to every command for the four article links and eleven IndexPilot fields.
 * Repeat with mode=apply backup=/private/unique.json after staging and a restore drill.
 * Use mode=rollback backup=/private/unique.json on the same site, including after interruption.
 * Use a private 0700 directory outside the web root. Resume apply with a fresh backup
 * and roll batches back newest first. Coordinate a quiet editorial window for writes.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

final class HS_Editorial_Repair {
	// Reviewed links.csv, 2026-12-14. Empty targets unwrap 404s, category redirects,
	// an illustration instead of a card list and a hypothetical achievements article.
	// The Druid link redirected to its own Mage article. Use the actual Druid guide.
	private const LINKS = array(
		733 => array(
			'gajd-koloda-handlock' => 'gajd-koloda-handlock-rlt',
		),
		1449 => array(
			'koloda-dlya-novichkov' => 'bazovaya-koloda-druid',
		),
		1733 => array(
			'dostizheniya-v-hearthstone' => '',
			'osnovnye-resursy-hearthstone-na-primerax' => 'osnovnye-resursy',
		),
		3300 => array(
			'luchshie-igry-empire-hearthstone-closed-series-ii-7-i-8-raund' => 'luchshie-igry-empire',
		),
		4576 => array(
			'bitva-12-manacost-weekly-wars' => 'bitva-12-manacost-weekly-wars-mks-vs-daniel',
		),
		80226 => array(
			'navigaciya-naksramas' => '',
			'novosti-hearthstone-naksramas-paryashhij-nekropol' => '',
			'whispers-of-the-old-gods' => '',
			'probuzhdenie-drevnix-bogov' => 'probuzhdenie-drevnix-bogov-27-aprelya',
		),
		81921 => array(
			'dryzheglot-shaman-na-boevyx-klichax' => '',
		),
		86504 => array(
			'koloda-chetnyj-chernoknizhnik-lok-varlok' => '',
		),
		92617 => array(
			'zoolok-proekt-bumnogo-dnya' => '',
			'kolody-ot-pro-igrokov-i-izvestnyx-strimerov-proekta-bumnogo-dnya-3-den' => '',
		),
		94499 => array(
			'spell-ohotnik-bumnogo-dnya' => '',
		),
		95643 => array(
			'koloda-big-otk-zhreca-bumnogo-dnya' => '',
		),
		108193 => array(
			'kolody-posle-nerfov-fevral-2019' => '',
		),
		114916 => array(
			'vozmezdie-tenej-rotaciya-xartstoun' => '',
		),
		118526 => array(
			'bitva-na-tol-barade' => '',
		),
		121171 => array(
			'novye-karty-i-zal-slavy-izmenyat-metu' => '',
		),
		129655 => array(
			'gajd-zoolok-na-prixvostnyax-spasitelej-ulduma' => '',
		),
		134681 => array(
			'7-fishek-polej-srazhenij' => 'fishki-polej-srazhenij',
		),
		138653 => array(
			'vse-o-rotacii-standartnogo-rezhima' => '',
		),
		139732 => array(
			'byudzhetnyj-kvest-zhrec-na-voskreshenii' => '',
		),
		149929 => array(
			'sovety-kak-vzyat-vysokij-rejting-na-polyax-srazhenij' => '',
		),
		199263 => array(
			'mulligan-grandmasters-kvest-shamana' => '',
		),
		305835 => array(
			'kak-menyat-strategiyu-vo-vremya-partii-i-postoyanno-pobezhdat-na-polyah-srazhenij' => '',
		),
		325293 => array(
			'luchshie-naemniki-top-predmety' => '',
		),
	);

	// SHA-256 of reviewed content before and after each byte-preserving edit.
	private const HASHES = array(
		733 => array( '32f12d365727bbd153271e146e9e211aea9c724a92d09d02279fe00cd7e2a414', 'e9851946e0ad964d0e9a88822f7483a75ca032173b158b0ea7c8450350f77542' ),
		1449 => array( '2f9d598d268e89a9424fab5f922438d2d325f6a5203aaa5cf07acb3bdd31b74a', 'e9e97fbc079a0f53d32feb6cbe18c1f4da654aa62b8a86b26511a9d4eb73c1e7' ),
		1733 => array( '7f42f1acd58adbf4ae3f525f840ad9bc144c78035a6c5d222dc519ac0edea2b3', '593685d66583eb410063e014ef9b02ce4e1b0a68cc798f8aa940a4d31b395f62' ),
		3300 => array( '95e06592c6fe5410d654746bd753981f50807ee4e3a2ea94086706b664077a40', '65a321d6d94e7e89381e289c5f436cbe7b986a646d16f5977547616aefdec41e' ),
		4576 => array( 'ebb4891f21235d791b633510b9ec35568b942572c7fc684173588ee451e03d5c', '58af0f0cb7d5af654ee1396c1edb9e43e4361a82faa1848c1fd830dae7c24fca' ),
		80226 => array( '93513cb89148f50c2904cb3824416efeaf77c83b073ad5430ad509374b0a8dfe', '39e5b0a1b656607a16fadc2dbd49e5e1bfc485724be2e0dfcaef8c7f6192275c' ),
		81921 => array( '515d74cc52e8fe817c18c19ec5dea05281c93180ca1a00e114b79264dfcfb28c', 'be6d05269a643edda1b5e3323945d43f4391d9fb26a2a5605228c95559bc1204' ),
		86504 => array( '29a2bb5e96e637af96e8b1f66b4ed3090011bd41e9a2006c08796bd2845a44fc', 'c619aff6653c3e7b1394cbc2a03f63b0881bcdd769535915bf860f0d3393fb3d' ),
		92617 => array( '7a61ee8cb0006ec68bf461350d6dd96458ab769d4ab84820fca4b16e0c886c79', '2e457ea3e9dd707d5acad09d1f83ff9f0bdaac0b3caf79863165416a035acd3f' ),
		94499 => array( '4f689389b829f1c32a8d0b514671eab6e9c27d813e1e33a82d35f65f22c3f30f', '0951f1b9b2196fd5dc4ecf13bd2fd72cd953cf2e723120c874ec572f2507efc7' ),
		95643 => array( '9ed53502e38eb7ac1e63afabaf4231a58fba7c582303fe31d4fecdbcac54e7e8', '132cb11a9c7b88e302ae24d60c46e58b2d35758dfccea5539bbebca7b346608a' ),
		108193 => array( '72e0fb7ce7d2276baed371fcdf8403a61850c2376b4ed223a7df1eb7b3c8251f', '9233b0d87cc334162d4d6ed2eeb2f400a05dc32a10c0f9db9fc7e96386166910' ),
		114916 => array( '026dd7441fc54d11b0b982c2981a0c98cf4c1f7a7f11f6e29965f7a82a2a5d13', '6f0041143d3ea8399711b6da4572a874c4bfee90226d2eaf99a160de72cefaad' ),
		118526 => array( '7849755397fe7edd1bd4280a0974dbf050c4372ad82dae89e05fb678c4e6f302', '95afb211c4946374b6cb85e99c03fea023334b435b084ec71d38e48067193ef2' ),
		121171 => array( '6a1bccb1b1ea57bafdf141384f70f7883ca627e524c2e343d16fcd0388ba5571', '8240bdb96289e1f1b51d0278dbd8a23fdeee14a550e9e6e67dd49e867017341b' ),
		129655 => array( '6802e09409598936e387cc3abd27351050f325f745be829d56d286dd6a271baf', 'a4165aa70de1acc9e0b673f7f24bffc22c6d46ae33027c2bdc6f874fcdfb3f09' ),
		134681 => array( '0365595ec978ef695d6cd20350cdfb3594dbe3d43edc71a14531461929d6c465', 'f9af26eef07908052eedc2ca2ae3045e61a03cec7e499608eeb3ee2fd9649319' ),
		138653 => array( '95bb11f27c43f22c4301357f8c518c9d3ec02bead51d2528e85b9b53bd19a62f', 'b579c0078235c66048d700e28d4e74278492ff7e38e7633240f427df2602981f' ),
		139732 => array( '32476f983b4c7e2fd0cce1af7bc58116cf00beb1fb9b154f2c8d4865293df7e6', '1864f22fc822f4110b2d9798decd87b497fe9b5c4240f552ae6ebc4aaffd5ef1' ),
		149929 => array( '659eacbf8c58ac85ef2bf6200d19ef89b68d26bffc2d1794b12f7f7d94fb7ac7', '7740de4766f414c3a66b2ffa4b75195657fdd99bba3fae72036ce9d62dfa59b4' ),
		199263 => array( '9eecafcce6193e64544ab1cc49c22603a6b6e8261ac9937dd9ae09a5b7e31e4b', 'd579b827e37753db8fcc9a3662e45d71b80a563d2cffb3beb4c9ec6cd8281737' ),
		299979 => array( 'd0ca4e77c20585439f72c5f597178f1ad2145cf50e9406af761c36442d5d30b5', '801e186571698df8cdf3bad3d75e9a67314f32b07212bb3f2cf4657fa022f912' ),
		305835 => array( '8fcbb260a5c85fdd2427a06d2ab62683f77d79a32ca3bcd53d7acee8da55a92f', '6b1000a9ae26b221118e77c979e1dad6a0d13d93137ac53d7e722fd62031385a' ),
		325293 => array( '5e7ccbf63e0ff441e7b46c78dadf990a25f8d17a300d156c0760456d85f950db', 'fefc4a9197c06566dc774d5998d1f7bd9432ebf896248c4f005ddb8ff1473408' ),
	);

	private const META = array(
		7593   => array( '_indexpilot_title', 'Черная гора', 'Черная гора — первый квартал на героике, видео BlackWorld' ),
		7601   => array( '_indexpilot_title', 'Черная гора', 'Черная гора — первый квартал на героике за 0–160 пыли' ),
		299979 => array( '_indexpilot_description', null, 'Новости Hearthstone о патчах, турнирах и игровых событиях. Читайте краткие обзоры на русском языке и переходите к публикациям Blizzard.' ),
	);

	private const AUDIT_HASHES = array(
		14315  => array( 'bdb9361c978c3c0542d9a36b0de8beaa42bf4ac7598567edcf433ef4490513c9', '9879e52675a7c46e1800f619eccef696be9dc9a0489cd0e33ae31119a9f3e8a4' ),
		45888  => array( 'ccea7af2a4a5697ff04db8bada1e2d84a69a7b5092f3a5e760baf30584fa2681', '53d52689251c0819620e3b116da19cb78345b29575083a8ece9e9693ad09e5c9' ),
		50198  => array( '58b3e30c294b0e438a05aaa8aaad886f7c52ce648350495923fcb86c0c2ec246', '6025c7000ba799db2c4b10e4942e4c4ca7b479cbb098d72ca45a822263c1bf5b' ),
		135059 => array( 'e508dbcc1400c91a877f67bb541c71d6fd6c9b6ea04c21590afb4214cf846f84', '6fe1cf0d09c45f9959fc994815108c65d0491fcc4c09de3628d040f4b82e0eb7' ),
	);

	private const AUDIT_LINKS = array(
		14315  => array( '<a href="http://hs-manacost.ru/category/adventure/bolshoj-turnir/" target="_blank" rel="nofollow">', '<a href="https://hs-manacost.ru/tag/bolshoj-turnir/" target="_blank" rel="noopener">' ),
		45888  => array( 'href="hs-manacost.ru"', 'href="https://hs-manacost.ru/"' ),
		50198  => array( 'href="hs-manacost.ru"', 'href="https://hs-manacost.ru/"' ),
		135059 => array( 'с опорой на статистику HSReplay.</p>', 'с опорой на статистику HSReplay. Сравните их оценки со <a href="https://hs-manacost.ru/battleground/heroes/">статистикой героев по рейтингу игроков</a>.</p>' ),
	);

	private const AUDIT_META = array(
		42255  => array( '_indexpilot_description', 'Мы подготовили для вас расписание самых лучших и интересных соревнований. Бесплатные турниры Hearthstone. Возможность в них выиграть привлекает много игроков.', 'Расписание турниров Hearthstone на 13 сентября 2016 года. В таблице указаны время начала соревнований, призовые фонды и очки HSC.' ),
		47696  => array( '_indexpilot_description', 'Мы подготовили для вас расписание самых лучших и интересных соревнований. Бесплатные турниры Hearthstone. Возможность в них выиграть привлекает много игроков.', 'Какие турниры Hearthstone проходили 27 ноября 2016 года? В архиве анонсов Манакоста собраны время старта и призы каждого соревнования.' ),
		62904  => array( '_indexpilot_description', 'Новая подборка Funny and Lucky Moments от Trolden. Самые сочные и лучшие моменты. Больше видео у нас на сайте!', 'Funny and Lucky Moments № 262 от Trolden. Июльская подборка смешных моментов и неожиданных исходов партий в Hearthstone за 2017 год.' ),
		79109  => array( '_indexpilot_description', 'Новая подборка Funny and Lucky Moments от Trolden. Самые сочные и лучшие моменты. Больше видео у нас на сайте!', 'Случайные победы и забавные ситуации в Hearthstone в выпуске № 346 Funny and Lucky Moments. Видео Trolden за март 2018 года.' ),
		319083 => array( '_indexpilot_description', 'Дополнение «Власть Темной Империи» уже в игре, а значит самое время отправиться в ладдер, чтобы опробовать новые колоды в деле!', 'Чем играли в первый день «Власти Темной Империи»? Колоды стримеров и профессиональных игроков с составами и кодами для Hearthstone.' ),
		319394 => array( '_indexpilot_description', 'Дополнение «Власть Темной Империи» уже в игре, а значит самое время отправиться в ладдер, чтобы опробовать новые колоды в деле!', 'Второй день «Власти Темной Империи» в Hearthstone. Посмотрите, какие сборки пробовали стримеры после старта дополнения, и скопируйте код колоды.' ),
		313190 => array( '_indexpilot_description', 'Дополнение «Побег из Аметистовой крепости» уже в игре, а значит самое время отправиться в ладдер, чтобы опробовать новые колоды в деле!', 'Колоды второго дня «Побега из Аметистовой крепости». Составы и коды сборок, которые стримеры и профессиональные игроки тестировали в ладдере Hearthstone.' ),
		312901 => array( '_indexpilot_description', 'Дополнение «Побег из Аметистовой крепости» уже в игре, а значит самое время отправиться в ладдер, чтобы опробовать новые колоды в деле!', 'Первые колоды Hearthstone с картами «Побега из Аметистовой крепости». На чём играли стримеры и профессионалы в день выхода дополнения.' ),
		306509 => array( '_indexpilot_description', 'Дополнение «КАТАКЛИЗМ» уже в игре, а значит самое время отправиться в ладдер, чтобы опробовать новые колоды в деле!', 'Какие колоды выбрали стримеры и профессионалы на второй день «КАТАКЛИЗМА»? Подборка сборок Hearthstone с картами и кодами для импорта.' ),
		306218 => array( '_indexpilot_description', 'Дополнение «КАТАКЛИЗМ» уже в игре, а значит самое время отправиться в ладдер, чтобы опробовать новые колоды в деле!', 'Колоды стримеров и профессиональных игроков на старте «КАТАКЛИЗМА» в Hearthstone. Списки карт и коды сборок за первый день дополнения.' ),
		319755 => array( '_indexpilot_title', '10 лучших бюджетных колод Темной Империи', '10 бюджетных колод Темной Империи до 5 000 пыли | Hearthstone' ),
	);

	/** Operate only on the exact markup represented by the two audited hashes. */
	public static function content( int $id, string $html ): string {
		if ( isset( self::AUDIT_LINKS[ $id ] ) ) {
			[ $from, $to ] = self::AUDIT_LINKS[ $id ];
			return str_replace( $from, $to, $html );
		}
		if ( 299979 === $id ) {
			return str_replace(
				array(
					'<title>Hearthstone News · Koloda</title>',
					'<meta name="description" content="Яркая статичная копия Hearthstone News с эффектными фонами, анимациями и фильтрами."/>',
				),
				'',
				$html
			);
		}
		foreach ( self::LINKS[ $id ] ?? array() as $slug => $target ) {
			$pattern = '~<a\b([^>]*?\shref=")https?://hs-manacost\.ru/' . preg_quote( $slug, '~' ) . '/("[^>]*>)(.*?)</a>~s';
			$html    = preg_replace_callback(
				$pattern,
				static fn( $match ) => '' === $target ? $match[3] :
					'<a' . $match[1] . 'https://hs-manacost.ru/' . $target . '/' . $match[2] . $match[3] . '</a>',
				$html
			);
			if ( null === $html ) {
				throw new RuntimeException( "Could not parse post $id." );
			}
		}
		return $html;
	}

	private static function read( int $id, string $field ): ?string {
		$post = get_post( $id );
		$type = 299979 === $id ? 'page' : 'post';
		if ( ! $post || $type !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			throw new RuntimeException( "Unexpected publication state for $id." );
		}
		if ( 'post_content' === $field ) {
			return $post->post_content;
		}
		$values = get_post_meta( $id, $field, false );
		if ( ! is_array( $values ) || count( $values ) > 1 || ( $values && ! is_string( $values[0] ) ) ) {
			throw new RuntimeException( "Unexpected metadata for $id." );
		}
		return $values[0] ?? null;
	}

	/** Recompute the only permitted target, including when validating a backup. */
	private static function target( int $id, string $field, ?string $before, array $hashes, array $meta ): string {
		if ( 'post_content' === $field && isset( $hashes[ $id ] ) && null !== $before ) {
			if ( hash( 'sha256', $before ) === $hashes[ $id ][0] ) {
				$after = self::content( $id, $before );
				if ( hash( 'sha256', $after ) === $hashes[ $id ][1] ) {
					return $after;
				}
			}
		} elseif ( isset( $meta[ $id ] ) && $meta[ $id ][0] === $field && $meta[ $id ][1] === $before ) {
			return $meta[ $id ][2];
		}
		throw new RuntimeException( "Unapproved change for $id." );
	}

	private static function plan( array &$skipped, array $hashes, array $meta ): array {
		$rows = array();
		foreach ( $hashes as $id => [ $original, $applied ] ) {
			$value = self::read( $id, 'post_content' );
			$hash  = hash( 'sha256', $value );
			if ( $hash === $original ) {
				$rows[ $id ]['post_content'] = $value;
			} elseif ( $hash !== $applied ) {
				$skipped[] = "$id:post_content";
			}
		}
		foreach ( $meta as $id => [ $key, $original, $applied ] ) {
			$value = self::read( $id, $key );
			if ( $value === $original ) {
				$rows[ $id ][ $key ] = $value;
			} elseif ( $value !== $applied ) {
				$skipped[] = "$id:$key";
			}
		}
		return $rows;
	}

	private static function backup( string $path, string $mode, array $rows ): array {
		$dir = realpath( dirname( $path ) );
		if ( ! $dir || ( 'apply' === $mode && file_exists( $path ) ) || ! str_starts_with( $path, '/' ) || ( fileperms( $dir ) & 0077 ) ||
			str_starts_with( $dir . '/', realpath( ABSPATH ) . '/' ) || is_link( $path ) ) {
			throw new RuntimeException( 'Use an absolute backup path in a private directory outside WordPress.' );
		}
		$site = home_url( '/' );
		if ( 'apply' === $mode ) {
			$data = json_encode( array( 'site' => $site, 'editorial_v1' => $rows ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
			$file = fopen( $path, 'xb' );
			if ( ! $file ) {
				throw new RuntimeException( 'Cannot create exclusive backup.' );
			}
			try {
				if ( ! chmod( $path, 0600 ) || fwrite( $file, $data ) !== strlen( $data ) || ! fsync( $file ) ) {
					throw new RuntimeException( 'Incomplete backup.' );
				}
			} finally {
				fclose( $file );
			}
		}
		if ( ! is_file( $path ) || filesize( $path ) > 4000000 || ( fileperms( $path ) & 0077 ) ) {
			throw new RuntimeException( 'Invalid backup file.' );
		}
		$backup = json_decode( file_get_contents( $path ), true, 6, JSON_THROW_ON_ERROR );
		if ( ( $backup['site'] ?? null ) !== $site || ! is_array( $backup['editorial_v1'] ?? null ) ||
			( 'apply' === $mode && $rows !== $backup['editorial_v1'] ) ) {
			throw new RuntimeException( 'Backup verification failed.' );
		}
		return $backup['editorial_v1'];
	}

	private static function write( int $id, string $field, ?string $from, ?string $to ): void {
		clean_post_cache( $id );
		if ( ! current_user_can( 'edit_post', $id ) || self::read( $id, $field ) !== $from ) {
			throw new RuntimeException( "Cannot edit or concurrent change at $id." );
		}
		if ( 'post_content' === $field ) {
			if ( ! current_user_can( 'unfiltered_html' ) || ! wp_revisions_enabled( get_post( $id ) ) ) {
				throw new RuntimeException( "Require unfiltered HTML and revisions for $id." );
			}
			$revision = wp_save_post_revision( $id );
			if ( is_wp_error( $revision ) || 0 === $revision ) {
				throw new RuntimeException( "Cannot preserve revision for $id." );
			}
			// Reject save-filter rewrites before the database update. A rewritten
			// article would no longer match the audited rollback precondition.
			$guard = static function ( $post_id, $data ) use ( $id, $from, $to ) {
				if ( $id !== (int) $post_id ) {
					return;
				}
				clean_post_cache( $id );
				if ( $data['post_content'] !== $to || self::read( $id, 'post_content' ) !== $from ) {
					throw new RuntimeException( "Content changed before saving $id." );
				}
			};
			add_action( 'pre_post_update', $guard, PHP_INT_MAX, 2 );
			try {
				$result = wp_update_post( array( 'ID' => $id, 'post_content' => wp_slash( $to ) ), true );
			} finally {
				remove_action( 'pre_post_update', $guard, PHP_INT_MAX );
			}
		} elseif ( null === $to ) {
			$result = delete_post_meta( $id, $field, $from );
		} elseif ( null === $from ) {
			$result = add_post_meta( $id, $field, $to, true );
		} else {
			$result = update_post_meta( $id, $field, $to, $from );
		}
		clean_post_cache( $id );
		if ( ! $result || is_wp_error( $result ) || self::read( $id, $field ) !== $to ) {
			throw new RuntimeException( "Write verification failed for $id, inspect backup before continuing." );
		}
	}

	public static function run( array $args ): array {
		$options = array();
		foreach ( $args as $arg ) {
			if ( ! preg_match( '/^(mode|backup|batch)=(.+)$/D', $arg, $match ) || isset( $options[ $match[1] ] ) ) {
				throw new RuntimeException( 'Invalid or duplicate argument.' );
			}
			$options[ $match[1] ] = $match[2];
		}
		if ( isset( $options['batch'] ) && '20261226' !== $options['batch'] ) {
			throw new RuntimeException( 'Unknown editorial batch.' );
		}
		$hashes = isset( $options['batch'] ) ? self::AUDIT_HASHES : self::HASHES;
		$meta   = isset( $options['batch'] ) ? self::AUDIT_META : self::META;
		$mode   = $options['mode'] ?? 'dry_run';
		if ( ! in_array( $mode, array( 'dry_run', 'apply', 'rollback' ), true ) ||
			( 'dry_run' !== $mode && ( empty( $options['backup'] ) || ! current_user_can( 'manage_options' ) ) ) ) {
			throw new RuntimeException( 'Expected dry_run or administrator with apply/rollback and backup.' );
		}
		if ( ! in_array( home_url( '/' ), array( 'https://hs-manacost.ru/', 'https://test.hs-manacost.ru/' ), true ) ) {
			throw new RuntimeException( 'Unexpected WordPress site.' );
		}
		$skipped  = array();
		$rollback = 'rollback' === $mode;
		$rows     = $rollback ? self::backup( $options['backup'], $mode, array() ) : self::plan( $skipped, $hashes, $meta );
		$changes  = array();
		foreach ( $rows as $id => $fields ) {
			if ( ! is_int( $id ) || ! is_array( $fields ) || ! $fields ) {
				throw new RuntimeException( 'Malformed backup row.' );
			}
			foreach ( $fields as $field => $before ) {
				$after = self::target( $id, $field, $before, $hashes, $meta );
				if ( $rollback ) {
					$current = self::read( $id, $field );
					if ( $current === $before ) {
						continue;
					}
					if ( $current !== $after ) {
						$skipped[] = "$id:$field";
						continue;
					}
				}
				$changes[ "$id:$field" ] = $rollback ? array( $id, $field, $after, $before ) : array( $id, $field, $before, $after );
			}
		}
		if ( 'apply' === $mode && $changes ) {
			self::backup( $options['backup'], $mode, $rows );
		}
		if ( 'dry_run' !== $mode ) {
			foreach ( $changes as $change ) {
				self::write( ...$change );
			}
		}
		return array( 'mode' => $mode, 'count' => count( $changes ), 'fields' => array_keys( $changes ), 'skipped' => $skipped );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	try {
		WP_CLI::line( json_encode( HS_Editorial_Repair::run( $args ), JSON_THROW_ON_ERROR ) );
	} catch ( Throwable $error ) {
		WP_CLI::error( $error->getMessage() );
	}
}
