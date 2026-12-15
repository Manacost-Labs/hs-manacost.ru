<?php
/** Local analytics admin exercise. */
define( 'ABSPATH', __DIR__ );
$wpdb = new class {
    public $prefix = 'wp_';
    public $busy = false;
    public $held = false;
    public $incoming = null;
    public function prepare($sql, $key) { return $sql; }
    public function get_var($sql) {
        if (str_contains($sql, 'RELEASE_LOCK')) {
            check($this->held, 'release owned lock');
            $this->held = false;
            return '1';
        }
        if ($this->busy || $this->held) return '0';
        if ($this->incoming) $GLOBALS['options'] = $this->incoming;
        $this->held = true;
        return '1';
    }
};
function wp_cache_delete($key, $group) { check($group === 'options', 'options only'); }
$admin = true;
$options = array();
function current_user_can( $cap ) { return $GLOBALS['admin'] && 'manage_options' === $cap; }
function wp_nonce_field( $action, $key ) { echo '<input name="' . $key . '" value="' . $action . '">'; }
function wp_verify_nonce( $nonce, $action ) { return $nonce === $action; }
function wp_unslash( $value ) { return stripslashes( $value ); }
function wp_salt() { return 'local'; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value ); }
function esc_attr( $value ) { return esc_html( $value ); }
function get_option( $key, $default ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload ) {
    check( false === $autoload, 'autoload' );
    $GLOBALS['options'][ $key ] = $value;
    return true;
}
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); return true; }
function check( $ok, $case ) { if ( ! $ok ) { throw new RuntimeException( $case ); } }
function render_tab( $fields ) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = array_map( 'addslashes', $fields );
    ob_start();
    HS_IndexPilot_Analytics::render();
    return ob_get_clean();
}

$file = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-indexpilot-editorial/analytics.php';
check( is_file( $file ), 'Missing analytics entry point' );
require $file;
require dirname( $file ) . '/topics.php';
require dirname( $file ) . '/dictionary.php';
$csv = "\u{feff}Все запросы\n\n\nЗапрос,Раздел,Тема,Класс,Архетип / тип,Показы,Клики,Что проверить\n";
$row = "секретная фраза,Тест,,,,1 000,40,Тест\n";
$form = array( 'ipa_action' => 'import', 'ipa_nonce_import' => 'ipa_import', 'ipa_source' => 'gsc',
    'ipa_date' => '2026-12-01', 'ipa_version' => 'v1', 'ipa_csv' => $csv . $row );
$admin = false;
check( '' === render_tab( $form ) && ! $options, 'permissions' );
$admin = true;
render_tab( array( 'ipa_nonce_import' => 'bad' ) + $form );
check( ! $options, 'nonce' );
$html = render_tab( $form );
check( str_contains( $html, '4,00 %' ) && str_contains( $html, '2026-12-01' ), 'domain CTR' );
check( ! str_contains( $html . serialize( $options ), 'секретная' ), 'private queries' );
$saved = $options;
$wpdb->busy = true;
$busy = render_tab( array('ipa_date'=>'2026-12-02') + $form );
check( $options === $saved && str_contains($busy, 'notice-error'), 'parallel write rejected' );
$wpdb->busy = false;
$wpdb->incoming = $saved;
$options = [];
render_tab( array('ipa_date'=>'2026-12-02') + $form );
check( count(reset($options)) === 2 && !$wpdb->held, 'reload under lock and release' );
$wpdb->incoming = null;
$options = $saved;
render_tab( $form );
check( $saved === $options, 'replay' );
foreach ( array( $csv . $row . $row, $csv . $row . 'bad', $csv . str_replace( '40', '-3', $row ),
    str_repeat( 'x', 4194305 ), "Query,Clicks,Impressions,Page\na,1,2,https://example.org/" ) as $bad ) {
    $html = render_tab( array( 'ipa_csv' => $bad ) + $form );
    check( $options === $saved && str_contains( $html, 'notice-error' ), 'atomic rejection' );
}
$page = "Дата;Поисковый запрос;Показы;Клики;Устройство;Регион;Страница\n2026-12-02;тест;10;3;Телефон;Россия;https://hs-manacost.ru/decks/";
$html = render_tab( array( 'ipa_source' => 'yandex', 'ipa_csv' => $page ) + $form );
foreach ( array( '4,00 %', '30,00 %', 'Россия', 'Телефон', '/decks/', '2026-12-02', 'v1' ) as $part ) {
    check( str_contains( $html, $part ), 'independent slices ' . $part );
}
$geo = "Вопрос,Статус,Цитата,Переходы\nchoice,цитата,https://hs-manacost.ru/decks/,7\nreplace,ответ,,0\npatch,нет,,0\n";
$html = render_tab( array( 'ipa_source' => 'alice', 'ipa_csv' => $geo ) + $form );
check( str_contains( $html, '33,33 %' ) && str_contains( $html, 'Переходы: 7' ) && str_contains( $html, 'choice' ), 'Alice sample' );
$saved = $options;
foreach ( array(
    array( 'ipa_source' => 'unknown' ),
    array( 'ipa_date' => '2026-02-29' ),
    array( 'ipa_source' => 'alice', 'ipa_csv' => str_replace( 'ответ,,0', 'ответ,,9', $geo ) ),
    array( 'ipa_csv' => "Query,Clicks,Impressions\n\"broken,1,2" ),
    array( 'ipa_csv' => "Query,Clicks,Impressions,Page\na,1,2,https://hs-manacost.ru/path/?s=private" ),
) as $invalid ) {
    check( str_contains( render_tab( $invalid + $form ), 'notice-error' ) && $saved === $options, 'invalid fields' );
}
$html = render_tab( array( 'ipa_csv' => str_replace( '40', '60', $form['ipa_csv'] ) ) + $form );
check( str_contains( $html, '6,00 %' ) && ! str_contains( $html, '4,00 %' ), 'replace changed query metrics' );
$many = "Top queries,Clicks,Impressions,Date\n";
for ( $i = 10; $i <= 20; ++$i ) {
    $many .= "\"a,b\",0,0,2026-12-$i\n";
}
$html = render_tab( array( 'ipa_csv' => $many ) + $form );
check( str_contains( $html, '2026-12-20' ) && ! str_contains( $html, '2026-12-10' ), 'newest page' );
$saved = $options;
$html = render_tab( array( 'ipa_action' => 'page', 'ipa_nonce_page' => 'ipa_page', 'ipa_number' => '2' ) );
check( str_contains( $html, '2026-12-10' ) && ! str_contains( $html, '2026-12-20' ) && $options === $saved, 'read second page' );
$delete = array( 'ipa_action' => 'delete', 'ipa_nonce_delete' => 'ipa_delete' );
render_tab( $delete );
check( $options === $saved, 'confirm deletion' );
render_tab( array( 'ipa_confirm' => 'yes' ) + $delete );
check( ! $options, 'clear' );
$pilot = "Запрос,Клики,Показы\n";
for ( $i = 1; $i <= 7283; ++$i ) {
    $pilot .= "фраза $i,1,2\n";
}
$html = render_tab( array( 'ipa_csv' => $pilot ) + $form );
check( str_contains( $html, 'Клики: 7283' ) && str_contains( $html, 'Показы: 14566' ), 'pilot size' );
$html = render_tab( array( 'ipa_csv' => "Запрос,Клики,Показы\nколода жреца,3,12" ) + $form );
check( str_contains( $html, 'колода жреца' ) && str_contains( $html, '3 из 12' ), 'reviewed phrases' );

$rules = [];
foreach (range(1, 130) as $id) {
    $rules[] = ['categories' => [$id], 'tags' => [], 'topic' => 'Колоды', 'hub' => '/decks/',
        'queries' => ["фраза $id"], 'questions' => [], 'synonyms' => [], 'intent' => 'Выбор',
        'format' => 'Стандарт', 'priority' => $id];
}
$options['hs_indexpilot_dictionary']['current'] = ['version' => 1, 'owner' => 1, 'date' => 'today', 'json' => json_encode($rules)];
$html = render_tab($form);
check(str_contains($html, 'фраза 130 — 1 из 2') && !str_contains($html, 'фраза 131'), 'large dictionary matches only reviewed queries');
echo "PASS\n";
