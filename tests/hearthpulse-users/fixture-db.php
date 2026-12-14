<?php
// A throwaway SQLite file shaped like the HearthPulse user database: the columns the screen reads plus
// secrets it must never show (marked SECRET). Used by tests/fixtures/hs-hearthpulse-users.php and,
// through `php tests/hearthpulse-users/fixture-db.php <path>`, by the integration suite.

/**
 * Write the fixture: 60 plain readers, «АннаНик» (Boosty + Telegram), a blocked admin, a manual grant and an expired one.
 *
 * @param string $path File to (re)create.
 * @param int    $now  Reference time.
 */
function hs_hp_users_fixture_db( string $path, int $now ): void {
	if ( file_exists( $path ) ) {
		unlink( $path );
	}
	$db = new SQLite3( $path );
	$db->exec(
		"CREATE TABLE users (id TEXT PRIMARY KEY, email TEXT NOT NULL UNIQUE, name TEXT NOT NULL, role TEXT NOT NULL, country TEXT,
			newsletter_opt_in INTEGER NOT NULL DEFAULT 0, avatar_initials TEXT, password_hash TEXT NOT NULL, created_at TEXT NOT NULL,
			updated_at TEXT NOT NULL, contact_vk_url TEXT, contact_telegram TEXT, contact_email TEXT, blocked_at TEXT, public_profile_id TEXT,
			public_numeric_id INTEGER, nickname TEXT, nickname_key TEXT, nickname_changed_at TEXT, public_stats_visible INTEGER NOT NULL DEFAULT 1);
		CREATE TABLE identities (id INTEGER PRIMARY KEY, user_id TEXT NOT NULL, provider TEXT NOT NULL, provider_user_id TEXT NOT NULL,
			email TEXT, username TEXT, photo_url TEXT, verified_at TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL);
		CREATE TABLE subscriptions (user_id TEXT PRIMARY KEY, has_access INTEGER NOT NULL, source TEXT NOT NULL, message TEXT NOT NULL,
			checked_at TEXT, stale INTEGER NOT NULL, boosty_json TEXT NOT NULL, telegram_json TEXT NOT NULL, updated_at TEXT NOT NULL, patreon_json TEXT NOT NULL);
		CREATE TABLE manual_subscription_grants (user_id TEXT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE, active INTEGER NOT NULL, entitlements_json TEXT NOT NULL,
			granted_by TEXT NOT NULL, granted_at TEXT NOT NULL, revoked_by TEXT, revoked_at TEXT, note TEXT NOT NULL, updated_at TEXT NOT NULL, expires_at TEXT);
		CREATE TABLE sessions (token_hash TEXT PRIMARY KEY, user_id TEXT NOT NULL, email TEXT NOT NULL, expires_at INTEGER NOT NULL,
			created_at TEXT NOT NULL, last_seen_at INTEGER, client TEXT NOT NULL, region TEXT NOT NULL);
		CREATE TABLE subscription_checks (id INTEGER PRIMARY KEY, user_id TEXT NOT NULL, source TEXT NOT NULL, has_access INTEGER NOT NULL,
			detail_json TEXT NOT NULL, checked_at TEXT NOT NULL);
		CREATE INDEX idx_subscription_checks_user_time ON subscription_checks(user_id, checked_at);
		CREATE TABLE admin_audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, actor_user_id TEXT NOT NULL, action TEXT NOT NULL,
			entity_type TEXT NOT NULL, entity_id TEXT NOT NULL, details_json TEXT NOT NULL DEFAULT '{}', created_at TEXT NOT NULL);
		CREATE TABLE tracker_profile_events (user_id TEXT NOT NULL, event_id TEXT NOT NULL, event_type TEXT NOT NULL, schema_version INTEGER NOT NULL,
			occurred_at TEXT NOT NULL, payload_json TEXT NOT NULL, received_at INTEGER NOT NULL, PRIMARY KEY (user_id, event_id));"
	);
	$iso = static fn( int $ts ): string => gmdate( 'Y-m-d\TH:i:s.000\Z', $ts );
	$add = $db->prepare( 'INSERT INTO users VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)' );
	// 60 plain accounts for pagination, created a day apart, oldest last.
	for ( $i = 1; $i <= 60; $i++ ) {
		$values = array( "user{$i}", "reader{$i}@example.test", "Читатель {$i}", 'user', '', 0, 'Ч', 'SECRET-PASSWORD-HASH', $iso( $now - ( 40 + $i ) * 86400 ), $iso( $now ), null, null, null, '', "p{$i}", 1000 + $i, null, null, null, 1 );
		foreach ( $values as $index => $value ) {
			$add->bindValue( $index + 1, $value, is_int( $value ) ? SQLITE3_INTEGER : ( null === $value ? SQLITE3_NULL : SQLITE3_TEXT ) );
		}
		$add->execute();
		$add->reset();
	}
	$db->exec(
		"INSERT INTO users VALUES
			('anna_1f2e', 'Anna@Example.test', 'Анна Ковалёва', 'user', 'Россия', 1, 'АК', 'SECRET-PASSWORD-HASH', '" . $iso( $now - 2 * 86400 ) . "', '" . $iso( $now ) . "',
				'https://vk.com/anna', '@anna_tg', 'anna.contact@example.test', '', 'pa', 77, 'АннаНик', 'анна', NULL, 1),
			('boss', 'boss@example.test', 'Boss', 'admin', 'Беларусь', 0, 'B', 'SECRET-PASSWORD-HASH', '" . $iso( $now - 200 * 86400 ) . "', '" . $iso( $now ) . "',
				NULL, NULL, NULL, '" . $iso( $now - 86400 ) . "', 'pb', NULL, NULL, NULL, NULL, 0),
			('gift', 'gift@example.test', 'Подарок', 'user', '', 0, 'П', 'SECRET-PASSWORD-HASH', '" . $iso( $now - 3 * 86400 ) . "', '" . $iso( $now ) . "',
				NULL, NULL, NULL, '', 'pg', 78, NULL, NULL, NULL, 1),
		('late', 'late@example.test', 'Просрочено', 'user', '', 0, 'П', 'SECRET-PASSWORD-HASH', '" . $iso( $now - 10 * 86400 ) . "', '" . $iso( $now ) . "',
			NULL, NULL, NULL, '', 'pl', 79, NULL, NULL, NULL, 1);
		INSERT INTO identities (user_id, provider, provider_user_id, email, username, verified_at, created_at, updated_at) VALUES
			('anna_1f2e', 'email', 'Anna@Example.test', 'Anna@Example.test', NULL, '" . $iso( $now ) . "', '" . $iso( $now ) . "', '" . $iso( $now ) . "'),
			('anna_1f2e', 'telegram', '555001', NULL, 'anna_tg', '" . $iso( $now ) . "', '" . $iso( $now ) . "', '" . $iso( $now ) . "'),
			('boss', 'google_oauth', 'g-1', 'boss@example.test', NULL, NULL, '" . $iso( $now ) . "', '" . $iso( $now ) . "'),
			('gift', 'email', 'gift@example.test', 'gift@example.test', NULL, NULL, '" . $iso( $now ) . "', '" . $iso( $now ) . "');
		INSERT INTO subscriptions VALUES
			('anna_1f2e', 1, 'boosty,telegram', 'Подписка активна', '" . $iso( $now ) . "', 0, '{\"token\":\"SECRET-BOOSTY-JSON\"}', '{}', '" . $iso( $now ) . "', '{}'),
			('boss', 0, 'none', '', '" . $iso( $now ) . "', 1, '{}', '{}', '" . $iso( $now ) . "', '{}'),
			('gift', 1, '', 'Выдана вручную', '" . $iso( $now ) . "', 0, '{}', '{}', '" . $iso( $now ) . "', '{}');
		INSERT INTO manual_subscription_grants VALUES
		('gift', 1, '{\"all\":true}', 'boss', '" . $iso( $now ) . "', NULL, NULL, 'Стример', '" . $iso( $now ) . "', '" . $iso( $now + 30 * 86400 ) . "'),
		('late', 1, '{\"all\":true}', 'boss', '" . $iso( $now - 60 * 86400 ) . "', NULL, NULL, 'Акция', '" . $iso( $now ) . "', '" . $iso( $now - 86400 ) . "');
		INSERT INTO sessions VALUES
			('SECRET-TOKEN-HASH-1', 'anna_1f2e', 'Anna@Example.test', " . ( ( $now + 9 * 86400 ) * 1000 ) . ", '" . $iso( $now - 86400 ) . "', " . ( ( $now - 3600 ) * 1000 ) . ", 'Chrome · Windows', 'RU'),
			('SECRET-TOKEN-HASH-2', 'user5', 'reader5@example.test', " . ( ( $now + 9 * 86400 ) * 1000 ) . ", '" . $iso( $now - 60 * 86400 ) . "', " . ( ( $now - 50 * 86400 ) * 1000 ) . ", 'Safari · iOS', 'RU');
		INSERT INTO subscription_checks (user_id, source, has_access, detail_json, checked_at) VALUES
			('anna_1f2e', 'boosty', 1, '{\"secret\":\"SECRET-CHECK-DETAIL\"}', '" . $iso( $now - 60 ) . "'),
			('anna_1f2e', 'telegram', 0, '{}', '" . $iso( $now - 120 ) . "');
		INSERT INTO tracker_profile_events VALUES ('anna_1f2e', 'e1', 'match_finished', 1, '" . $iso( $now ) . "', '{\"secret\":\"SECRET-PAYLOAD\"}', 1);"
	);
	$db->close();
}

if ( PHP_SAPI === 'cli' && isset( $argv[1] ) && realpath( $argv[0] ) === __FILE__ ) {
	hs_hp_users_fixture_db( $argv[1], time() );
	echo hash_file( 'sha256', $argv[1] ) . "\n";
}
