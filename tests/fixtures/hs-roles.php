<?php
// HS Roles: capability areas and names, lockout guard, slug rules, author screen rules,
// deletion denial and the deck feed guard. Only WordPress boundaries are substituted.
define( 'ABSPATH', __DIR__ . '/' );

final class WP_User {
	public int $ID;
	public array $roles;
	public array $caps;
	public array $allcaps;
	public int $refreshed = 0;
	public function __construct( int $id, array $roles, array $caps = array(), array $allcaps = array() ) {
		$this->ID      = $id;
		$this->roles   = $roles;
		$this->caps    = $caps + array_fill_keys( $roles, true );
		$this->allcaps = $allcaps;
	}
	public function exists(): bool {
		return $this->ID > 0;
	}
	public function get_role_caps(): array {
		$this->refreshed++;
		return $this->allcaps;
	}
}
final class WP_Roles {
	public array $roles    = array();
	public string $role_key = 'wp_user_roles';
	public bool $use_db    = true;
	public int $writes     = 0;
	public function is_role( $role ): bool {
		return isset( $this->roles[ $role ] );
	}
	public function for_site(): void {}
}
final class WP_Error {
	private string $message;
	public function __construct( string $code, string $message ) {
		$this->message = $message;
	}
	public function get_error_message(): string {
		return $this->message;
	}
}
final class Unified_HS_Capabilities {
	public static function all_capability_labels(): array {
		return array( 'edit_others_hs_decks' => 'Редактировать чужие колоды' );
	}
}

$GLOBALS['roles']   = new WP_Roles();
$GLOBALS['meta']    = array();
$GLOBALS['users']   = array();
$GLOBALS['current'] = 0;
$GLOBALS['can']     = array();
$GLOBALS['types']   = array();
$GLOBALS['filters'] = array();
$GLOBALS['options'] = array(
	'default_role'       => 'subscriber',
	'users_can_register' => '0',
);
$GLOBALS['env']     = 'production';
function wp_roles() { return $GLOBALS['roles']; }
function wp_get_environment_type() { return $GLOBALS['env']; }
function update_option( $key, $value, $autoload = null ) {
	$GLOBALS['options'][ $key ] = $value;
	$GLOBALS['roles']->writes++;
	return true;
}
function delete_option( $key ) {
	unset( $GLOBALS['options'][ $key ] );
	return true;
}
function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['options'] ) ? $GLOBALS['options'][ $key ] : $default; }
function is_multisite() { return false; }
function is_super_admin( $id ) { return false; }
function get_post_types( $args, $output ) { return array(); }
function get_taxonomies( $args, $output ) { return array(); }
function add_filter( $hook, $callback, ...$rest ) { $GLOBALS['filters'][ $hook ] = $callback; }
function remove_filter( $hook, $callback ) { unset( $GLOBALS['filters'][ $hook ] ); }
function add_action( ...$args ) {}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function count_users() { return array( 'total_users' => 1, 'avail_roles' => array( 'administrator' => 1, 'busy' => 2 ) ); }
function get_userdata( $id ) { return $GLOBALS['users'][ $id ] ?? false; }
function wp_get_current_user() { return $GLOBALS['users'][ $GLOBALS['current'] ] ?? new WP_User( 0, array() ); }
function is_user_logged_in() { return $GLOBALS['current'] > 0; }
function current_user_can( $cap ) { return ! empty( $GLOBALS['can'][ $cap ] ); }
function get_current_user_id() { return $GLOBALS['current']; }
function get_post_type( $id ) { return $GLOBALS['types'][ $id ] ?? false; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = $value; return true; }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function apply_filters( $hook, $value ) { return $value; }
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }

$root = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-roles';
foreach ( array( 'labels', 'caps', 'store', 'migration', 'feed', 'author', 'admin' ) as $file ) {
	require $root . '/' . $file . '.php';
}

// 1. Areas and names: every capability lands in an area with a Russian name and the raw name kept.
$areas = array(
	'edit_posts' => 'posts', 'manage_categories' => 'posts', 'edit_pages' => 'pages', 'upload_files' => 'media',
	'publish_hs_decks' => 'decks', 'hs_deck_publish_to_feed' => 'decks', 'manage_hs_deck_terms' => 'decks',
	'moderate_comments' => 'comments', 'edit_wpdiscuz_form' => 'comments', 'list_users' => 'users', 'edit_roles' => 'users',
	'manage_options' => 'admin', 'unfiltered_html' => 'admin', 'aioseo_page_analysis' => 'seo', 'rank_math_titles' => 'seo',
	'vc_access_rules_shortcodes/vc_row_all' => 'composer', 'rocket_purge_posts' => 'plugins', 'wfls_show_login_security' => 'plugins',
	'level_3' => 'levels', 'read' => 'base', 'hs_author_workspace' => 'base', '0' => 'plugins',
);
foreach ( $areas as $cap => $area ) {
	check( HS_Roles_Caps::group_of( (string) $cap ) === $area, "Area of $cap" );
}
check( 'Писать и редактировать свои записи' === HS_Roles_Caps::label( 'edit_posts' ), 'Core label' );
check( 'Редактировать чужие колоды' === HS_Roles_Caps::label( 'edit_others_hs_decks' ), 'Deck plugin label' );
check( 'Блок конструктора: vc row all' === HS_Roles_Caps::label( 'vc_access_rules_shortcodes/vc_row_all' ), 'Composer block label' );
check( 'AIOSEO в записи: анализ текста' === HS_Roles_Caps::label( 'aioseo_page_analysis' ), 'Curated plugin label' );
check( 'Право плагина: view reports' === HS_Roles_Caps::label( 'view_reports' ), 'Unknown capability label' );
check( ! HS_Roles_Caps::is_real( 'do_not_allow' ) && ! HS_Roles_Caps::is_real( 'exist' ) && HS_Roles_Caps::is_real( '0' ), 'Reserved names are never offered' );

// 2. Capability map: unticked removed, ticked granted, explicit denials kept unless ticked.
$next = HS_Roles_Store::next_caps( array( 'read' => true, 'edit_posts' => true, 'delete_posts' => false, 'export' => false ), array( 'read', 'upload_files', 'export' ) );
check( array( 'delete_posts' => false, 'read' => true, 'upload_files' => true, 'export' => true ) === $next, 'Next capability map' );
$next = HS_Roles_Store::next_caps( array( 'read' => 1, 'edit_posts' => '1', 'export' => true ), array( 'read', 'edit_posts', 'upload_files' ) );
check( array( 'read' => 1, 'edit_posts' => '1', 'upload_files' => true ) === $next, 'A capability that stays ticked keeps its stored truthy value' );

// 3. Effective capabilities: later role wins, user capabilities override, any denial wins for several roles.
check( array( 'a' => true, 'b' => true ) === HS_Roles_Store::effective( array( array( 'a' => true ), array( 'b' => true ) ), array() ), 'Roles are merged' );
check( array( 'a' => true, 'b' => false ) === HS_Roles_Store::effective( array( array( 'a' => true, 'b' => true ) ), array( 'b' => false ) ), 'User capability overrides the role' );
check( false === HS_Roles_Store::effective( array( array( 'x' => false ), array( 'x' => true ) ), array() )['x'], 'Denial wins with several roles' );
check( true === HS_Roles_Store::effective( array( array( 'x' => true ) ), array( 'x' => true ) )['x'], 'User capability kept' );
check( array( 0 => true ) === HS_Roles_Store::effective( array( array( 0 => true ) ), array() ), 'Numeric capability key is not renumbered' );

// 4. Slugs and names.
check( '' === HS_Roles_Store::slug_error( 'deck_author', array( 'author' ), array( 'edit_posts' ) ), 'Valid slug' );
foreach ( array( 'a', 'Автор', '1role', 'role name', str_repeat( 'a', 51 ) ) as $bad ) {
	check( '' !== HS_Roles_Store::slug_error( $bad, array(), array() ), "Invalid slug $bad" );
}
check( '' !== HS_Roles_Store::slug_error( 'author', array( 'author' ), array() ), 'Existing slug refused' );
check( '' !== HS_Roles_Store::slug_error( 'manage_options', array(), array( 'manage_options' ) ), 'Slug equal to a capability refused (a role name grants it)' );
check( '' !== HS_Roles_Store::name_error( 'А' ) && '' === HS_Roles_Store::name_error( 'Автор колод' ), 'Name length' );

// 5. Lockout guard and administrator capabilities.
$roles        = $GLOBALS['roles'];
$roles->roles = array(
	'administrator' => array( 'name' => 'Administrator', 'capabilities' => array( 'read' => true, 'manage_options' => true, 'promote_users' => true, 'edit_users' => true, 'list_users' => true ) ),
	'manager'       => array( 'name' => 'Manager', 'capabilities' => array( 'read' => true, 'manage_options' => true ) ),
	'busy'          => array( 'name' => 'Busy', 'capabilities' => array( 'read' => true ) ),
	'author'        => array( 'name' => 'Author', 'capabilities' => array( 'read' => true, 'delete_posts' => true, 'vc_access_rules_backend_editor' => true ) ),
	'subscriber'    => array( 'name' => 'Subscriber', 'capabilities' => array( 'read' => true ) ),
);
$admin   = new WP_User( 1, array( 'administrator' ) );
$manager = new WP_User( 2, array( 'manager' ) );
$locked  = HS_Roles_Store::save( 'administrator', 'Администратор', array( 'read', 'manage_options' ), array(), $admin );
check( $locked instanceof WP_Error && str_contains( $locked->get_error_message(), 'promote_users' ), 'Administrator keeps the locked capabilities' );
$no_feed = HS_Roles_Store::save( 'administrator', 'Администратор', array( 'read', 'manage_options', 'promote_users', 'edit_users', 'list_users' ), array(), $admin );
check( $no_feed instanceof WP_Error && str_contains( $no_feed->get_error_message(), 'hs_deck_publish_to_feed' ), 'Administrator keeps the deck feed capability' );
$self = HS_Roles_Store::save( 'manager', 'Manager', array( 'read' ), array(), $manager );
check( $self instanceof WP_Error && str_contains( $self->get_error_message(), 'manage_options' ), 'Own role cannot drop the roles screen capability' );
check( HS_Roles_Store::keeps_access( $manager, 'busy', array() ), 'Changing another role keeps access' );
$multi = new WP_User( 3, array( 'manager', 'busy' ) );
check( ! HS_Roles_Store::keeps_access( $multi, 'busy', array( 'manage_options' => false ) ), 'A denial on a second role would lock the user out' );
$writes = $roles->writes;
$saved  = HS_Roles_Store::save( 'busy', 'Занятая', array( 'read', 'upload_files', 'not_in_catalogue' ), array( 'view_reports' ), $admin );
check( array( 'added' => 2, 'removed' => 0 ) === $saved, 'Saved with counts' );
check( array( 'read' => true, 'upload_files' => true, 'view_reports' => true ) === $roles->roles['busy']['capabilities'], 'Unknown ticked values are dropped, typed names added' );
check( 'Занятая' === $roles->roles['busy']['name'] && $roles->writes === $writes + 1, 'Rename and capabilities in one option write' );

// 6. Deletion rules.
$roles->roles['teamplanner_publisher'] = array( 'name' => 'TeamPlanner', 'capabilities' => array( 'read' => true ) );
check( '' !== HS_Roles_Store::delete_blocker( 'administrator' ), 'Administrator is protected' );
check( '' !== HS_Roles_Store::delete_blocker( 'author' ), 'Author is protected' );
check( '' !== HS_Roles_Store::delete_blocker( 'teamplanner_publisher' ), 'TeamPlanner is protected even with 0 users' );
check( '' === HS_Roles_Store::delete_blocker( 'subscriber' ), 'Default role can be removed when open registration is disabled' );
$GLOBALS['options']['users_can_register'] = '1';
check( '' !== HS_Roles_Store::delete_blocker( 'subscriber' ), 'Default role is kept when open registration is enabled' );
$GLOBALS['options']['users_can_register'] = '0';
check( str_contains( HS_Roles_Store::delete_blocker( 'busy' ), '2' ), 'Role with users is kept' );
check( '' === HS_Roles_Store::delete_blocker( 'manager' ), 'Empty own role can be deleted' );

// 7. Typed capabilities and ticked values.
check( array( 'view_reports', 'edit_stats' ) === HS_Roles_Admin::typed_caps( ' view_reports, edit_stats ' ), 'Typed capabilities split' );
check( HS_Roles_Admin::typed_caps( 'Bad-Cap' ) instanceof WP_Error && HS_Roles_Admin::typed_caps( 'do_not_allow' ) instanceof WP_Error, 'Typed capability rules' );
$role_named = HS_Roles_Admin::typed_caps( 'view_reports, busy' );
check( $role_named instanceof WP_Error && str_contains( $role_named->get_error_message(), 'busy' ), 'A typed capability equal to a role slug is refused' );
check( 'vc_access_rules_post_types/page' === HS_Roles_Admin::cap_value( 'vc_access_rules_post_types/page' ) && '' === HS_Roles_Admin::cap_value( array( 'x' ) ), 'Ticked value kept as sent' );

// 8. Defaults: «Автор» deletes nothing, carries no plugin capability, publishes decks only to the hidden pool.
$author = HS_Roles_Migration::author_caps();
check( ! array_filter( array_keys( $author ), static fn( $cap ) => str_starts_with( $cap, 'delete_' ) || str_contains( $cap, '_others_' ) ), 'Author has no delete or others capability' );
check( isset( $author['publish_posts'], $author['publish_hs_decks'], $author['upload_files'], $author['hs_author_workspace'] ) && ! isset( $author['hs_deck_publish_to_feed'] ), 'Author capability set' );
check( HS_Roles_Migration::keeps_feed( 'administrator', array() ) && HS_Roles_Migration::keeps_feed( 'editor', array() ), 'Administrators and editors publish to the feed' );
check( HS_Roles_Migration::keeps_feed( 'hearthstone_author', array( 'publish_hs_decks' => true ) ) && HS_Roles_Migration::keeps_feed( 'importer', array( 'import_hs_decks' => true ) ), 'Existing deck publishers keep the feed' );
check( ! HS_Roles_Migration::keeps_feed( 'author', array( 'publish_hs_decks' => true ) ) && ! HS_Roles_Migration::keeps_feed( 'clone', array( 'publish_hs_decks' => true, 'hs_author_workspace' => true ) ), 'Workspace roles never get the feed' );

// 9. Author screens.
$verdicts = array(
	array( 'index.php', array(), 'dashboard' ),
	array( 'edit.php', array(), 'allow' ),
	array( 'edit.php', array( 'post_type' => 'hs_deck' ), 'allow' ),
	array( 'post-new.php', array( 'post_type' => 'hs_deck' ), 'allow' ),
	array( 'edit.php', array( 'post_type' => 'page' ), 'deny' ),
	array( 'edit.php', array( 'post_type' => 'hs_deck', 'page' => 'hs-decks-help' ), 'deny' ),
	array( 'edit.php', array( 'action' => 'trash', 'post' => array( 5 ) ), 'deny' ),
	array( 'edit.php', array( 'action' => '-1', 'action2' => 'trash' ), 'deny' ),
	array( 'edit.php', array( 'delete_all' => 'Очистить корзину' ), 'deny' ),
	array( 'post.php', array( 'post' => '5', 'action' => 'edit' ), 'allow' ),
	array( 'post.php', array( 'post' => '5', 'action' => 'trash' ), 'deny' ),
	array( 'upload.php', array( 'mode' => 'grid' ), 'allow' ),
	array( 'upload.php', array( 'action' => 'delete' ), 'deny' ),
	array( 'upload.php', array( 'page' => 'hs-media-favorites' ), 'allow' ),
	array( 'upload.php', array( 'page' => 'hs-media-favorites', 'action' => 'delete' ), 'deny' ),
	array( 'upload.php', array( 'page' => 'media-favorites' ), 'deny' ),
	array( 'profile.php', array(), 'allow' ),
	array( 'profile.php', array( 'page' => 'hs-author-profile' ), 'allow' ),
	array( 'profile.php', array( 'page' => 'hs-editor-stats' ), 'allow' ),
	array( 'profile.php', array( 'page' => 'hs-roles' ), 'deny' ),
	array( 'admin.php', array( 'page' => 'shortcodes-ultimate' ), 'allow' ),
	array( 'admin.php', array( 'page' => 'unified-hs-plugins' ), 'deny' ),
	array( 'admin.php', array(), 'deny' ),
	array( 'edit-comments.php', array(), 'deny' ),
	array( 'tools.php', array(), 'deny' ),
	array( 'users.php', array( 'page' => 'hs-roles' ), 'deny' ),
	array( 'edit-tags.php', array( 'taxonomy' => 'category' ), 'deny' ),
	array( 'options-general.php', array(), 'deny' ),
	array( 'user-edit.php', array( 'user_id' => '1' ), 'deny' ),
);
foreach ( $verdicts as list( $screen, $query, $expected ) ) {
	check( HS_Roles_Author::verdict( $screen, $query ) === $expected, "Verdict $screen " . json_encode( $query ) );
}

// 10. Deletion is denied in the workspace, even if a later edit adds a delete capability.
$GLOBALS['users'][7] = new WP_User( 7, array( 'author' ), array(), array( 'hs_author_workspace' => true, 'delete_posts' => true ) );
$GLOBALS['users'][8] = new WP_User( 8, array( 'administrator' ), array(), array( 'hs_author_workspace' => true, 'manage_options' => true ) );
foreach ( array( 'delete_post', 'delete_posts', 'delete_term', 'delete_user', 'edit_comment', 'moderate_comments' ) as $cap ) {
	check( array( 'do_not_allow' ) === HS_Roles_Author::deny_deletion( array( $cap ), $cap, 7 ), "Author cannot $cap" );
	check( array( $cap ) === HS_Roles_Author::deny_deletion( array( $cap ), $cap, 8 ), "Administrator keeps $cap" );
}
check( array( 'edit_posts' ) === HS_Roles_Author::deny_deletion( array( 'edit_posts' ), 'edit_post', 7 ), 'Editing stays allowed' );
check( array( 'edit_posts' ) === HS_Roles_Author::deny_deletion( array( 'edit_posts' ), 'delete_post_meta', 7 ), 'Clearing a field is editing, not deleting' );
foreach ( array( 'delete_app_password', 'delete_app_passwords' ) as $cap ) {
	check( array( 'edit_user' ) === HS_Roles_Author::deny_deletion( array( 'edit_user' ), $cap, 7 ), "Author revokes own application passwords ($cap)" );
}
$GLOBALS['current'] = 7;
check( HS_Roles_Author::applies() && ! HS_Roles_Author::applies( 0 ), 'User 0 is a visitor, never the current user' );
check( array( 'delete_posts' ) === HS_Roles_Author::deny_deletion( array( 'delete_posts' ), 'delete_posts', 0 ), 'user_can( 0, … ) is not judged as the signed-in author' );

// 10b. «Шорткоды»: the top-level page opens to edit_posts for the author only while it registers.
HS_Roles_Author::open_shortcodes();
check( 'edit_posts' === call_user_func( $GLOBALS['filters']['su/admin/capability'] ?? '__return_false' ), 'Shortcodes page registers with edit_posts for the author' );
HS_Roles_Author::close_shortcodes();
check( ! isset( $GLOBALS['filters']['su/admin/capability'] ), 'Settings registered later keep manage_options' );
$GLOBALS['current'] = 8;
HS_Roles_Author::open_shortcodes();
check( ! isset( $GLOBALS['filters']['su/admin/capability'] ), 'Administrators keep the plugin capability' );
$GLOBALS['current'] = 0;

// 11. Deck feed guard: a user without the feed capability stores '1' whatever is sent.
$GLOBALS['types'] = array( 10 => 'hs_deck', 11 => 'post' );
$GLOBALS['current'] = 7;
check( true === HS_Roles_Feed::guard_write( null, 10, '_hide_from_feed', '0' ) && '1' === $GLOBALS['meta'][10]['_hide_from_feed'], 'Visible flag stored as hidden' );
check( true === HS_Roles_Feed::guard_write( null, 10, '_hide_from_feed', array( '0' ) ), 'Array value stored as hidden' );
check( null === HS_Roles_Feed::guard_write( null, 10, '_hide_from_feed', '1' ), 'Hidden flag passes through' );
check( null === HS_Roles_Feed::guard_write( null, 10, '_deck_code', 'AAE' ), 'Other meta passes through' );
check( null === HS_Roles_Feed::guard_write( null, 11, '_hide_from_feed', '0' ), 'Other post types pass through' );
check( null === HS_Roles_Feed::guard_delete( null, 0, '_hide_from_feed' ), 'A delete-all call without a post is not resolved through the global post' );
$GLOBALS['meta'][10]['_hide_from_feed'] = 'x';
check( true === HS_Roles_Feed::guard_delete( null, 10, '_hide_from_feed' ) && '1' === $GLOBALS['meta'][10]['_hide_from_feed'], 'Deleting the flag keeps the deck hidden' );
$GLOBALS['meta'][12]['_hide_from_feed'] = '0';
HS_Roles_Feed::keep_hidden( 12 );
check( '1' === $GLOBALS['meta'][12]['_hide_from_feed'], 'Save safety net hides the deck' );
check( array( 'hs_hide_from_feed' => 'x' ) === HS_Roles_Feed::bulk_actions( array( 'hs_hide_from_feed' => 'x', 'hs_show_in_feed' => 'y' ) ), 'No show-in-feed bulk action' );
$GLOBALS['can'] = array( 'hs_deck_publish_to_feed' => true );
check( null === HS_Roles_Feed::guard_write( null, 10, '_hide_from_feed', '0' ), 'Editors publish to the feed' );
$GLOBALS['meta'][13]['_hide_from_feed'] = '0';
HS_Roles_Feed::keep_hidden( 13 );
check( '0' === $GLOBALS['meta'][13]['_hide_from_feed'], 'A save by a user with the feed capability keeps the deck in the feed' );
$GLOBALS['can'] = array( 'manage_options' => true );
check( null === HS_Roles_Feed::guard_write( null, 10, '_hide_from_feed', '0' ) && null === HS_Roles_Feed::guard_delete( null, 10, '_hide_from_feed' ), 'Administrators without the feed capability are never restricted (role rollback)' );
HS_Roles_Feed::keep_hidden( 13 );
check( '0' === $GLOBALS['meta'][13]['_hide_from_feed'] && isset( HS_Roles_Feed::bulk_actions( array( 'hs_show_in_feed' => 'y' ) )['hs_show_in_feed'] ), 'Administrator saves and bulk actions keep the feed' );
$GLOBALS['can'] = array();
$GLOBALS['current'] = 0;
check( null === HS_Roles_Feed::guard_write( null, 10, '_hide_from_feed', '0' ), 'Cron and WP-CLI without a user keep their behaviour' );

// 12. Migration: local environment applies v1 defaults without auto-pruning core fixture roles.
$GLOBALS['env']     = 'local';
$GLOBALS['current'] = 8;
$writes             = $roles->writes;
HS_Roles_Migration::run();
check( HS_Roles_Migration::author_caps() === $roles->roles['author']['capabilities'] && 'Автор' === $roles->roles['author']['name'], 'Author defaults written' );
check( ! empty( $roles->roles['administrator']['capabilities']['hs_deck_publish_to_feed'] ) && empty( $roles->roles['author']['capabilities']['hs_deck_publish_to_feed'] ), 'Feed capability granted to administrators only' );
check( $roles->writes === $writes + 2, 'One roles write and one marker write' );
check( 1 === $GLOBALS['users'][8]->refreshed, 'Current user capabilities rebuilt after the migration' );
check( isset( $roles->roles['subscriber'] ), 'Local environment keeps core roles for integration fixtures' );

// 13. Production v1->v2 upgrade: keeps manual edits, prunes all 13 unused junk roles, preserves protected & occupied roles, and supports 1-click rollback.
$GLOBALS['env'] = 'production';
$roles->roles['author']['capabilities']['custom_manual_edit'] = true;
$junk = array(
	'editor', 'contributor', 'subscriber', 'bbp_keymaster', 'bbp_spectator', 'bbp_blocked',
	'bbp_moderator', 'bbp_participant', 'author_deck', 'social_subscriber', 'aioseo_manager',
	'aioseo_editor', 'hearthstone_author',
);
foreach ( $junk as $slug ) {
	$roles->roles[ $slug ] = array( 'name' => ucfirst( $slug ), 'capabilities' => array( 'read' => true ) );
}
HS_Roles_Migration::run( '1' );
check( ! empty( $roles->roles['author']['capabilities']['custom_manual_edit'] ), 'Upgrade from v1 to v2 preserves manual author edits' );
foreach ( array( 'administrator', 'author', 'teamplanner_publisher', 'busy' ) as $kept_slug ) {
	check( isset( $roles->roles[ $kept_slug ] ), "Protected or occupied role $kept_slug is kept" );
}
foreach ( $junk as $slug ) {
	check( ! isset( $roles->roles[ $slug ] ), "Unused junk role $slug is pruned" );
}
check( isset( $roles->roles['manager'] ) === false, 'Unused custom role without users is pruned' );
check( HS_Roles_Migration::VERSION === get_option( HS_Roles_Migration::OPTION ), 'Migration version updated to 2' );
$backup = HS_Roles_Migration::pruned_backup();
foreach ( $junk as $slug ) {
	check( isset( $backup[ $slug ] ), "Backup stores pruned role $slug" );
}

// Idempotence: second prune does nothing and performs zero writes.
$writes_before = $roles->writes;
check( array() === HS_Roles_Migration::prune_unused_roles(), 'Pruning is idempotent' );
check( $writes_before === $roles->writes, 'Idempotent prune performs zero writes' );

// 1-click rollback restores backed-up roles without overwriting existing ones.
$restored = HS_Roles_Migration::restore_pruned_roles();
foreach ( $junk as $slug ) {
	check( in_array( $slug, $restored, true ) && isset( $roles->roles[ $slug ] ), "Restored pruned role $slug" );
}
check( array() === HS_Roles_Migration::pruned_backup(), 'Backup cleared after restore' );

echo "PASS\n";
