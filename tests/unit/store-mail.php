<?php
/**
 * 單元測試：寄給店家的信維持網站預設語言（YSTPAddonsStoreMail），用真正的 TranslatePress 翻信程式
 *
 * 執行：php tests/unit/store-mail.php --tp=<translatepress-multilingual 目錄>
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Support\YSTPAddonsBuiltinTranslation as Builtin;
use YangSheep\TPAddons\Support\YSTPAddonsPersonalData as Personal;
use YangSheep\TPAddons\Support\YSTPAddonsStoreMail as StoreMail;

if ( ! $GLOBALS['ystp_has_tp'] ) {
    echo "SKIP: 找不到 TranslatePress（請以 --tp= 指定）\n";
    exit( 2 );
}
define( 'YS_ECOMMERCE_VERSION', '3.0.6' );

class WP_User {
    public int $ID = 0;
    public array $roles = [];
    public string $locale = '';
    public function __construct( array $fields ) {
        foreach ( $fields as $name => $value ) {
            $this->$name = $value;
        }
    }
}
class TRP_Gettext_Manager {
    public static function is_ajax_on_frontend() { return $GLOBALS['ystp_is_ajax']; }
}
class YSTP_NoRows {
    public string $prefix = 'wp_';
    public function prepare( $sql, ...$values ) { return $sql; }
    public function get_results( $sql ) { return []; }
}
class YSTP_Shop {
    public static function get_instance() { return new self(); }
    public function get_setting( $key, $default = '' ) { return $GLOBALS['ystp_shop'][ $key ] ?? $default; }
}
class_alias( YSTP_Shop::class, 'YangSheep\\Ecommerce\\YSEcommerce' );
function wp_get_current_user() { return (object) [ 'ID' => 0 ]; }
function get_user_by( $field, $value ) { return $GLOBALS['ystp_users'][ $value ] ?? false; }
function get_user_meta( $id, $key, $single = false ) { return ''; }
function do_shortcode( $content ) { return $content; }
function switch_to_locale( $locale ) { return true; }
function restore_previous_locale() { return true; }
$GLOBALS['shortcode_tags'] = [];
if ( is_file( $GLOBALS['ystp_args']['tp'] . '/includes/class-woocommerce-emails.php' ) ) {
    require_once $GLOBALS['ystp_args']['tp'] . '/includes/class-woocommerce-emails.php';
}

/** 英文頁的一次請求：網站管理員信箱 owner@example.test，YS CART 的通知信箱 orders@mail.example */
$request = static function ( array $boot = [ Personal::class, Builtin::class, StoreMail::class ], string $language = 'en_US', string $uri = '/en/wp-json/ys-ecommerce-headless/v1/checkout/submit' ): YSTP_Query {
    $query                                  = ystp_request( $language, $uri, [], $boot );
    $query->dict                            = [ 'en_US' => [ '您有一筆新訂單' => 'You have a new order', '經典耳環' => 'Classic earrings' ] ];
    $GLOBALS['wpdb']                        = new YSTP_NoRows();
    $GLOBALS['ystp_options']['admin_email'] = 'owner@example.test';
    $GLOBALS['ystp_shop']                   = [ 'admin_email' => 'orders@mail.example' ];
    $GLOBALS['ystp_users']                  = [];
    ( new ReflectionProperty( Personal::class, 'site_emails' ) )->setValue( null, null );
    TRP_Translate_Press::$instance->components['settings'] = new class() {
        public function get_settings() { return $GLOBALS['ystp_options']['trp_settings']; }
    };
    add_filter( 'wp_mail', [ TRP_Translate_Press::$instance->get_component( 'translation_render' ), 'wp_mail_filter' ], 1 );
    return $query;
};
$subject = '您有一筆新訂單';
$body    = '<html><body><h2>您有一筆新訂單</h2><p>訂單編號</p><p>經典耳環</p><p>測試路 1 號 5 樓</p></body></html>';
$mail    = static fn( $to, string $message = '' ): array => apply_filters( 'wp_mail', [ 'to' => $to, 'subject' => $subject, 'message' => '' !== $message ? $message : $body ] );
/** 主旨與內文都沒變、沒有存進字串表、頁面語言還原 */
$chinese = static fn( array $sent, YSTP_Query $query ): array => [ $sent['subject'], $sent['message'], $query->inserted, $GLOBALS['TRP_LANGUAGE'] ];
$want    = [ $subject, $body, [], 'en_US' ];

echo "== 1. 寄給店家的信 ==\n";
$query = $request( [ Personal::class, Builtin::class ] );
t( '（對照）沒有這個處理時，TranslatePress 會把店家信翻成英文', 'You have a new order' === $mail( 'orders@mail.example' )['subject'] );
$query = $request();
same( 'YS CART 的通知信箱（不是網站使用者）：維持中文、不存', $chinese( $mail( 'orders@mail.example' ), $query ), $want );
$query = $request();
same( '網站管理員信箱', $chinese( $mail( 'owner@example.test' ), $query ), $want );
foreach ( [ 'shop_email', 'ys_ec_store_contact_email' ] as $key ) {
    $query                = $request();
    $GLOBALS['ystp_shop'] = [ $key => 'Shop@mail.example' ];
    same( "YS CART 設定的 {$key}，大小寫不同也算", $chinese( $mail( 'shop@MAIL.example' ), $query ), $want );
}
$query = $request();
same( '收件人寫成「名稱 <信箱>」', $chinese( $mail( '星月選物 <orders@mail.example>' ), $query ), $want );
$query = $request();
same( '收件人是陣列', $chinese( $mail( [ 'orders@mail.example', 'staff@mail.example' ] ), $query ), $want );
$query                 = $request();
$GLOBALS['ystp_users'] = [ 'orders@mail.example' => new WP_User( [ 'ID' => 1, 'roles' => [ 'administrator' ], 'locale' => 'en_US' ] ) ];
same( '收件人是管理員帳號，而且個人語言設成英文', $chinese( $mail( 'orders@mail.example' ), $query ), $want );
$query = $request();
add_filter( 'trp_before_translate_content', static function ( $output ) {
    $GLOBALS['TRP_LANGUAGE'] = 'en_US';
    return $output;
}, 20 );
same( 'admin-ajax 請求（TranslatePress 翻譯前依來源頁再設一次語言）', $chinese( $mail( 'orders@mail.example' ), $query ), $want );
$query = $request();
same( '已經帶 TranslatePress gettext 標記的字：標記拿掉、內容照舊', $mail( 'orders@mail.example', '<p>' . ystp_gt( '付款方式' ) . '</p>' )['message'], '<p>付款方式</p>' );

echo "\n== 2. 其他的信與頁面照常 ==\n";
$query = $request();
$sent  = $mail( 'lee@example.org' );
same( '寄給顧客的信照 TranslatePress 原來的做', [ $sent['subject'], false !== strpos( $sent['message'], 'Classic earrings' ), $GLOBALS['TRP_LANGUAGE'] ], [ 'You have a new order', true, 'en_US' ] );
$query = $request();
$sent  = $mail( [ 'lee@example.org', 'orders@mail.example' ] );
same( '第一位收件人是顧客：當顧客信', $sent['subject'], 'You have a new order' );
$query = $request( [ Personal::class, Builtin::class, StoreMail::class ], 'en_US', '/en/checkout/' );
$mail( 'orders@mail.example' );
same('寄完店家信，頁面照常翻成英文', TRP_Translate_Press::$instance->get_component( 'translation_render' )->translate_page( '<p>經典耳環</p>' ), '<p>Classic earrings</p>' );
same( '接著寄的顧客信照常', $mail( 'lee@example.org' )['subject'], 'You have a new order' );
$query = $request( [ Personal::class, Builtin::class, StoreMail::class ], 'en_US', '/en/checkout/' );
$once  = true;
add_filter( 'wp_mail', static function ( $args ) use ( &$once ) {
    if ( $once ) {
        $once = false;
        throw new RuntimeException( 'mail filter' );
    }
    return $args;
}, 5 );
try {
    $mail( 'orders@mail.example' );
} catch ( RuntimeException $e ) {
    same( '別的外掛在寄店家信時出錯、請求繼續：頁面照常翻成英文', [ $GLOBALS['TRP_LANGUAGE'], TRP_Translate_Press::$instance->get_component( 'translation_render' )->translate_page( '<p>經典耳環</p>' ) ], [ 'en_US', '<p>Classic earrings</p>' ] );
    same( '別的外掛在寄店家信時出錯：下一封顧客信照常', $mail( 'lee@example.org' )['subject'], 'You have a new order' );
}
same( '語言也還原', $GLOBALS['TRP_LANGUAGE'], 'en_US' );
$query = $request();
add_filter( 'ys_tp_is_store_mail', static fn( $store, $args ) => $store || 'wms@mail.example' === $args['to'], 10, 2 );
same( '濾器可以多認一個店家信箱', $chinese( $mail( 'wms@mail.example' ), $query ), $want );
$query = $request();
same( '信件參數不是陣列也不出錯', apply_filters( 'wp_mail', null ), null );
$query                                  = $request();
$GLOBALS['ystp_options']['admin_email'] = '';
$GLOBALS['ystp_shop']                   = [];
same( '沒有設定任何店家信箱、收件人空白', [ $mail( '' )['subject'], $GLOBALS['TRP_LANGUAGE'] ], [ $subject, 'en_US' ] );
$query = $request( [ Personal::class, Builtin::class, StoreMail::class ], 'zh_TW' );
same( '中文頁寄店家信：不變', $chinese( $mail( 'orders@mail.example' ), $query ), [ $subject, $body, [], 'zh_TW' ] );

ystp_finish();
