<?php
// Integration check of the fixture database around tests/hearthpulse-users/browser.mjs:
//   php tests/hearthpulse-users/verify-db.php <db> digest           digest of every table the screen must never change
//   php tests/hearthpulse-users/verify-db.php <db> check <digest>   those tables are unchanged and only the browser's
//                                                                  grants and their audit lines were written

/**
 * Rows of the tables WordPress never writes, as one digest.
 *
 * @param SQLite3 $db Connection.
 */
function hs_hp_users_untouched( SQLite3 $db ): string {
	$all = '';
	foreach ( array( 'users', 'identities', 'subscriptions', 'sessions', 'subscription_checks', 'tracker_profile_events' ) as $table ) {
		$result = $db->query( "SELECT * FROM {$table} ORDER BY rowid" );
		for ( $row = $result->fetchArray( SQLITE3_ASSOC ); false !== $row; $row = $result->fetchArray( SQLITE3_ASSOC ) ) {
			$all .= json_encode( $row );
		}
	}
	return hash( 'sha256', $all );
}

$db = new SQLite3( $argv[1], SQLITE3_OPEN_READONLY );
if ( 'digest' === ( $argv[2] ?? '' ) ) {
	echo hs_hp_users_untouched( $db ) . "\n";
	exit( 0 );
}
$failures = array();
if ( hs_hp_users_untouched( $db ) !== ( $argv[3] ?? '' ) ) {
	$failures[] = 'accounts, logins, subscriptions, sessions or checks changed';
}
$grants = array();
$result = $db->query( 'SELECT user_id, active, granted_by, revoked_by, expires_at FROM manual_subscription_grants ORDER BY user_id' );
for ( $row = $result->fetchArray( SQLITE3_ASSOC ); false !== $row; $row = $result->fetchArray( SQLITE3_ASSOC ) ) {
	$grants[ $row['user_id'] ] = $row;
}
// Who granted: «WordPress: <display name> (#<id>)», the same on every row the browser wrote.
$admin = (string) ( $grants['user2']['granted_by'] ?? '' );
if ( 1 !== preg_match( '/^WordPress: .+ \(#\d+\)$/', $admin ) ) {
	$failures[] = "granted_by «{$admin}» names the WordPress account";
}
if ( array( 'gift', 'late', 'user1', 'user2', 'user3' ) !== array_keys( $grants ) ) {
	$failures[] = 'grants: ' . implode( ',', array_keys( $grants ) );
} else {
	if ( 0 !== $grants['user1']['active'] || $admin !== $grants['user1']['revoked_by'] ) {
		$failures[] = 'user1 was granted, then revoked';
	}
	if ( 1 !== $grants['user2']['active'] || $admin !== $grants['user2']['granted_by'] || abs( strtotime( (string) $grants['user2']['expires_at'] ) - ( time() + 90 * 86400 ) ) > 900 ) {
		$failures[] = 'user2 has 90 days';
	}
	if ( 1 !== $grants['user3']['active'] || ! str_ends_with( (string) $grants['user3']['expires_at'], ':59:59.000Z' ) ) {
		$failures[] = 'user3 has access until the end of a chosen day';
	}
	if ( 'boss' !== $grants['gift']['granted_by'] || 'boss' !== $grants['late']['granted_by'] ) {
		$failures[] = 'existing grants are untouched';
	}
}
$audit = (int) $db->querySingle( "SELECT COUNT(*) FROM admin_audit_log WHERE action = 'user.updated' AND entity_type = 'user' AND actor_user_id = '" . SQLite3::escapeString( $admin ) . "'" );
$total = (int) $db->querySingle( 'SELECT COUNT(*) FROM admin_audit_log' );
if ( 4 !== $audit || 4 !== $total ) {
	$failures[] = "audit lines {$audit}/{$total}, expected 4: grant user1, user2, revoke user1, grant user3";
}
if ( $failures ) {
	fwrite( STDERR, 'HearthPulse database: ' . implode( '; ', $failures ) . "\n" );
	exit( 1 );
}
echo "HearthPulse database: only the expected grants and audit lines\n";
