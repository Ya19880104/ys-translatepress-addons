<?php
/**
 * 單元測試：總覽頁清理工具的 AJAX（ys_tp_cleanup）
 *
 * 執行：php tests/unit/cleanup-ajax.php
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Admin\YSTPAddonsAjaxHandler as Handler;

/** wp_send_json_* 送出後就結束請求 */
class YSTP_Sent extends Exception {
    public array $response;
    public function __construct( bool $success, $data, int $status ) {
        parent::__construct( 'sent' );
        $this->response = [ $success, $data, $status ];
    }
}
function check_ajax_referer( $action, $arg, $stop ) { return 'ys_tp_nonce' === $action && 'good' === ( $_POST[ $arg ] ?? '' ); }
function get_post_types( $args = [] ) { return [ 'page' => 'page' ]; }
function absint( $n ) { return abs( (int) $n ); }
function wp_send_json_success( $data = null, $status = 200 ) { throw new YSTP_Sent( true, $data, $status ); }
function wp_send_json_error( $data = null, $status = 200 ) { throw new YSTP_Sent( false, $data, $status ); }

/** 只有一張程式字串表的資料庫 */
class YSTP_AjaxDb {
    public string $prefix        = 'wp_';
    public string $users         = 'wp_users';
    public string $options       = 'wp_options';
    public string $posts         = 'wp_posts';
    public string $terms         = 'wp_terms';
    public string $term_taxonomy = 'wp_term_taxonomy';
    public string $last_error    = '';
    public array $rows        = [];
    public array $updated     = [];
    public array $queries     = [];
    private array $values     = [];
    public function query( $sql ) { $this->queries[] = $sql; return 1; }
    public function prepare( $sql, ...$values ) { $this->values = 1 === count( $values ) && is_array( $values[0] ) ? $values[0] : $values; return $sql; }
    public function esc_like( $s ) { return $s; }
    public function get_col( $sql ) { return 'wp_trp_gettext_en_us' === $this->values[0] ? [ 'wp_trp_gettext_en_us' ] : []; }
    public function get_var( $sql ) { return '9'; }
    public function get_results( $sql ) {
        $in = false !== strpos( $sql, 'original IN' );
        return array_values( array_filter( $this->rows, fn( $row ) => $in ? in_array( $row->original, $this->values, true ) : $row->id > $this->values[0] ) );
    }
    public function update( $table, $data, $where, $f = null, $wf = null ) { $this->updated[] = [ $table, $data, $where ]; return 1; }
}
define( 'YS_ECOMMERCE_VERSION', '3.0.6' );

$ajax = static function ( array $post, bool $admin = true ): array {
    ystp_request( 'zh_TW', '/wp-admin/admin-ajax.php' );
    \YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks::reset();
    $GLOBALS['ystp_caps'] = $admin ? [ 'manage_options' ] : [ 'edit_posts' ];
    // WordPress 會替 $_POST 加上反斜線
    $_POST = array_map( 'addslashes', $post );
    new Handler();
    try {
        do_action( 'wp_ajax_ys_tp_cleanup' );
    } catch ( YSTP_Sent $e ) {
        return $e->response;
    }
    return [ '沒有回應' ];
};
$GLOBALS['wpdb']       = new YSTP_AjaxDb();
$GLOBALS['wpdb']->rows = [
    (object) [ 'id' => 3, 'original' => '信用卡', 'translated' => 'Credit card' ],
    (object) [ 'id' => 5, 'original' => '訂單備註', 'translated' => 'Order notes' ],
    (object) [ 'id' => 6, 'original' => '運費', 'translated' => 'Our own words' ],
];
$ok = [ 'nonce' => 'good', 'kind' => 'imported' ];

echo "== 1. 誰可以用 ==\n";
same( '沒有驗證碼', array_slice( $ajax( [ 'kind' => 'imported' ] ), 0, 3 ), [ false, [ 'message' => '安全驗證失敗' ], 403 ] );
same( '不是管理員', $ajax( $ok, false ), [ false, [ 'message' => '權限不足' ], 403 ] );
same( '沒有這個項目', $ajax( [ 'nonce' => 'good', 'kind' => 'other' ] )[0], false );
$texts = [ 'texts' => json_encode( [ '信用卡' ] ) ];
same( '沒有驗證碼、驗證碼不對、不是管理員，都不能清', array_column( [
    $ajax( [ 'kind' => 'imported' ] + $texts ),
    $ajax( [ 'nonce' => 'bad', 'kind' => 'imported' ] + $texts ),
    $ajax( [ 'nonce' => 'bad', 'kind' => 'personal' ] + $texts ),
    $ajax( $ok + $texts, false ),
    $ajax( [ 'nonce' => 'good', 'kind' => 'personal' ] + $texts, false ),
], 2 ), [ 403, 403, 403, 403, 403 ] );
same( '擋下的都沒有動資料', [ $GLOBALS['wpdb']->updated, $GLOBALS['wpdb']->queries ], [ [], [] ] );

echo "\n== 2. 檢查 ==\n";
$got = $ajax( $ok );
same( '列出內容、接下去的位置、進度', [ $got[0], array_column( $got[1]['items'], 'text' ), $got[1]['cursor'], $got[1]['percent'] ], [ true, [ '信用卡', '訂單備註' ], '', 100 ] );
same( '位置不對：訊息給店家看', $ajax( [ 'nonce' => 'good', 'kind' => 'personal', 'cursor' => 'x' ] ), [ false, [ 'message' => '檢查中斷了，請重新檢查。' ], 200 ] );
same( '檢查不動資料', $GLOBALS['wpdb']->updated, [] );

echo "\n== 3. 清除 ==\n";
same( '只清送來的', $ajax( $ok + [ 'texts' => json_encode( [ '訂單備註', '運費', 7, [ 'x' ] ] ) ] ), [ true, [ 'removed' => 1 ], 200 ] );
same( '只動那一列', array_column( $GLOBALS['wpdb']->updated, 2 ), [ [ 'id' => 5 ] ] );
same( '內容不對：什麼都不清', $ajax( $ok + [ 'texts' => '訂單備註' ] ), [ true, [ 'removed' => 0 ], 200 ] );
same( '清單是空的：不會當成檢查', $ajax( $ok + [ 'texts' => '[]' ] ), [ true, [ 'removed' => 0 ], 200 ] );
$GLOBALS['wpdb']->updated = [];
$quoted                   = '他說 "好" \\ 再見';
t( '有引號與反斜線的原文照樣對得上', [ true, [ 'removed' => 0 ], 200 ] === $ajax( $ok + [ 'texts' => json_encode( [ $quoted ] ) ] ) && in_array( $quoted, ( fn() => $this->values )->call( $GLOBALS['wpdb'] ), true ) );

ystp_finish();
