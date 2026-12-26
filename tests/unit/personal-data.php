<?php
/**
 * 單元測試：顧客資料不存進 TranslatePress 的字串表（YSTPAddonsPersonalData）
 *
 * 執行：php tests/unit/personal-data.php --tp=<translatepress-multilingual 目錄>
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Support\YSTPAddonsBuiltinTranslation as Builtin;
use YangSheep\TPAddons\Support\YSTPAddonsPersonalData as Personal;
use YangSheep\TPAddons\Support\YSTPAddonsRestTranslation as Rest;

if ( ! $GLOBALS['ystp_has_tp'] ) {
    echo "SKIP: 找不到 TranslatePress（請以 --tp= 指定）\n";
    exit( 2 );
}
if ( ! class_exists( Personal::class ) ) {
    t( 'YSTPAddonsPersonalData 存在', false );
    ystp_finish();
}
define( 'YS_ECOMMERCE_VERSION', '3.0.6' );

function wp_get_current_user() { return $GLOBALS['ystp_user'] ?? (object) [ 'ID' => 0 ]; }
function get_user_by( $field, $value ) {
    $user = $GLOBALS['ystp_users'][ $value ] ?? null;
    return 'email' === $field && $user ? $user : false;
}

/** 資料表替身：只認經過 prepare()、依索引欄位查、有筆數上限的整列查詢 */
class YSTP_PersonalDb {
    public string $prefix = 'wp_';
    /** @var array<string, list<array<string, mixed>>> */
    public array $tables = [];
    /** @var list<string> */
    public array $queries = [];
    public bool $broken = false;
    private array $prepared = [];
    public function prepare( $sql, $values ) {
        $i   = 0;
        $sql = preg_replace_callback( '/%[ds]/', static function ( $m ) use ( &$i, $values ) {
            $value = $values[ $i++ ];
            return '%d' === $m[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
        }, $sql );
        $this->prepared[ $sql ] = true;
        return $sql;
    }
    public function get_results( $sql ) {
        $this->queries[] = $sql;
        if ( ! isset( $this->prepared[ $sql ] ) || 1 !== preg_match( '/^SELECT \* FROM `wp_ys_ec_(customers|addresses|orders)` WHERE `(user_id|email|customer_id|order_number)` (?:= (\S+)|IN \( (.+) \)) LIMIT (\d+)$/s', $sql, $m ) ) {
            throw new RuntimeException( '沒有預期的查詢：' . $sql );
        }
        if ( $this->broken ) {
            return null;
        }
        $wanted = array_map( static fn( $v ) => stripslashes( trim( $v, "' " ) ), explode( ', ', '' !== $m[3] ? $m[3] : $m[4] ) );
        $rows   = array_filter( $this->tables[ $m[1] ] ?? [], static fn( $row ) => in_array( (string) $row[ $m[2] ], $wanted, true ) );
        return array_slice( array_map( static fn( $row ) => (object) $row, $rows ), 0, (int) $m[5] );
    }
}

/** 自動翻譯替身：記下送出去的字 */
class YSTP_Translator {
    public array $sent = [];
    public function is_available( $languages = [] ) { return true; }
    public function get_chunk_size() { return 50; }
    public function translate( $strings, $language, $source = null ) {
        $out = [];
        foreach ( $strings as $s ) {
            $this->sent[] = (string) $s;
            $out[ $s ]    = 'MT:' . strlen( (string) $s );
        }
        return $out;
    }
    public function release_locks( $saved = false ) {}
    public function get_lock_skipped_strings() { return []; }
}

$member = (object) [ 'ID' => 7, 'display_name' => '王小明', 'user_email' => 'ming@example.org', 'user_login' => 'ming', 'first_name' => '小明', 'last_name' => '王' ];
$tables = [
    'customers' => [ [ 'id' => 3, 'user_id' => 7, 'email' => 'ming@example.org', 'display_name' => '王小明', 'phone' => '0912345678', 'member_no' => 'M000123', 'billing_name' => '', 'shipping_name' => null, 'total_orders' => 12 ] ],
    'addresses' => [ [ 'customer_id' => 3, 'recipient_name' => "Ann O'Neil", 'phone' => '02-2345-6789', 'address' => '測試路一段 1 號 5 樓', 'address2' => '' ] ],
    'orders'    => [
        [ 'order_number' => 'ECS1024', 'customer_id' => 3, 'orderer_name' => '李大同', 'orderer_phone' => '0922-333-444', 'billing_email' => 'lee@example.org', 'billing_address' => '範例街 9 巷 3 號', 'shipping_address' => '範例街 9 巷 3 號', 'customer_note' => "請放管理室\n謝謝", 'invoice_buyer_name' => '範例實業有限公司', 'invoice_tax_id' => '12345678', 'invoice_carrier_id' => '/ABC1234', 'tracking_number' => '907123456789', 'admin_note' => '內部備註文字' ],
        // 3.0.2 以前的訂單列沒有 orderer_*、invoice_* 欄位
        [ 'order_number' => 'EC2024010100001', 'customer_id' => 8, 'billing_name' => '陳美美', 'billing_phone' => '0933444555', 'billing_email' => '', 'customer_note' => null ],
    ],
];

/** 一次請求；回傳字串表替身、自動翻譯替身 */
$request = static function ( ?object $user = null, array $boot = [ Personal::class, Rest::class, Builtin::class ], bool $machine = false ) use ( $tables ): array {
    $query                    = ystp_request( 'en_US', '/en/account/', [], $boot );
    $GLOBALS['wpdb']          = new YSTP_PersonalDb();
    $GLOBALS['wpdb']->tables  = $tables;
    $GLOBALS['ystp_user']     = $user;
    $GLOBALS['ystp_users']    = [];
    $GLOBALS['ystp_caps']     = [];
    $translator               = $machine ? new YSTP_Translator() : null;
    TRP_Translate_Press::$instance->components['machine_translator'] = $translator;
    return [ $query, $translator ];
};
$render = static fn( string $html ): string => TRP_Translate_Press::$instance->get_component( 'translation_render' )->translate_page( $html );
$page   = static fn( string $body ): string => '<!DOCTYPE html><html lang="zh-TW"><head><title>x</title></head><body><div class="ys-ec-account">' . $body . '</div></body></html>';
$saved  = static function ( YSTP_Query $query ): array {
    $out = array_values( array_unique( $query->inserted ) );
    sort( $out );
    return array_values( array_diff( $out, [ 'x' ] ) );
};

echo "== 1. 會員中心、訂單頁（沒有不翻譯標記的舊版頁面） ==\n";
$body = '<h2>您好，王小明</h2><p>王小明</p><p>ming@example.org</p><p>電話 0912-345-678</p><p>+886 2 2345 6789</p><p>Ann O&#039;Neil</p>'
    . '<p>10699 台北市測試路一段 1 號 5 樓</p><p>會員編號 M000123</p><p>本季新到貨</p><img src="/a.jpg" alt="王小明的頭像"><input type="text" placeholder="王小明">';
[ $query, $mt ] = $request( $member, [ Personal::class, Rest::class, Builtin::class ], true );
$html           = $render( $page( $body ) );
same( '登入會員的姓名、Email、電話、地址、會員編號：不存', $saved( $query ), [] );
same( '沒有送去自動翻譯（只有一般的字送出）', array_values( array_diff( $mt->sent, [ 'x' ] ) ), [ '本季新到貨' ] );
t( '照原文顯示', false !== strpos( $html, '<p>王小明</p><p>ming@example.org</p><p>電話 0912-345-678</p><p>+886 2 2345 6789</p>' ), $html );
[ $query ] = $request( $member );
$render( $page( $body ) );
same( '沒有開自動翻譯：只新增一般的字', $saved( $query ), [ '本季新到貨' ] );
same( '讀三次資料表：顧客、地址、訂單編號', count( $GLOBALS['wpdb']->queries ) <= 3, true );
$before = count( $GLOBALS['wpdb']->queries );
$render( $page( $body ) );
same( '同一個請求再翻一次：不重讀', count( $GLOBALS['wpdb']->queries ), $before );
[ $query ] = $request( null );
$render( $page( '<p>王小明</p><p>本季新到貨</p>' ) );
same( '沒有登入、內容也沒有訂單編號：不知道是誰的名字，照 TranslatePress 原來的做', [ $saved( $query ), $GLOBALS['wpdb']->queries ], [ [ '本季新到貨', '王小明' ], [] ] );

$order = '<h1>訂單 #ECS1024</h1><p>ECS1024</p><p>李大同</p><p>0922333444</p><p>lee@example.org</p><p>台北市範例街 9 巷 3 號</p><p>請放管理室</p><p>謝謝</p><p>謝謝您的購買支持</p>'
    . '<p>範例實業有限公司</p><p>統一編號 12345678</p><p>/ABC1234</p><p>物流單號 907123456789</p><p>金屬手環</p>';
[ $query ] = $request( null );
$html      = $render( $page( $order ) );
same( '感謝頁、查單結果：用內容裡的訂單編號查到的訂單資料不存（短備註整段相同才算）', $saved( $query ), [ '謝謝您的購買支持', '金屬手環' ] );
[ $query ] = $request( null );
$render( $page( '<p>訂單編號 EC2024010100001</p><p>陳美美</p><p>0933-444-555</p><p>金屬手環</p>' ) );
same( '舊的訂單列缺欄位也能用', $saved( $query ), [ '金屬手環' ] );
[ $query ] = $request( null );
$render( $page( '<p>王＊明</p><p>J＊＊n S＊＊＊h</p><p>***@example.org</p><p>**** 1234</p><p>帳號末五碼 ＊＊＊45</p><p>尺寸：長＊寬＊高</p><p>***限時優惠***</p>' ) );
same( '遮蔽過的姓名、Email、卡號、帳號不存；尺寸與裝飾用的星號照常', $saved( $query ), [ '***限時優惠***', '尺寸：長＊寬＊高' ] );
$personal = static fn( array $texts ): array => array_values( array_filter( $texts, [ \YangSheep\TPAddons\Support\YSTPAddonsPersonalData::class, 'looks_personal' ] ) );
same( '商品文字裡的星號與圓點不算遮蔽', $personal( [ '長＊寬', '尺寸（長＊寬）', '寬＊深：60 公分', 'L＊W', '●●50 元', '滿額 ••12 折', '＊＊10 月新品', '買一送一**24小時出貨', '★●●●20% OFF', '●●50元起' ] ), [] );
$masked = [ '王＊明', '高＊', '高＊明', '長＊', '訂購人：王＊', 'J＊＊n', '***@example.org', 'VISA **** 1234 (預設)', '****1234', '•••• •••• •••• 1234', '付款卡片 ****1234 已綁定', '＊＊＊45', '帳號末五碼 ＊＊＊45。', '************1234' ];
same( '遮蔽過的姓名、Email、卡號、帳號照樣認得', $personal( $masked ), $masked );
[ $query ] = $request( null );
$GLOBALS['ystp_options']['admin_email'] = 'boss@gmail.example';
$render( $page( '<p>驗證信已寄到 who@example.org</p><p>客服信箱 service@example.test</p><p>聯絡 boss@gmail.example</p>' ) );
same( '別人的 Email 不存；網站網域與管理員的 Email 照常', $saved( $query ), [ '客服信箱 service@example.test', '聯絡 boss@gmail.example' ] );

// YS CART 3.0.6：句子是 gettext，顧客的字包在帶 data-no-translation 的元素裡
$own = static fn( string $value ): string => '<span data-no-translation>' . $value . '</span>';
[ $query ] = $request( $member );
$html      = $render( $page( '<h2>' . ystp_gt( '您好，' . $own( '王小明' ) ) . '</h2><h4>' . ystp_gt( '訂單 ' . $own( 'ECS1024' ) ) . '</h4><p><strong>訂購人：</strong>' . $own( '王＊明' ) . '</p>' ) );
t( '標了不翻譯的顧客資料：句子換成英文，資料照原樣', false !== strpos( $html, 'Hello, ' . $own( '王小明' ) ) && false !== strpos( $html, 'Order ' . $own( 'ECS1024' ) ) && false !== strpos( $html, '<strong>Ordered by:&#32;</strong>' . $own( '王＊明' ) ), $html );
same( '什麼都沒存', $saved( $query ), [] );

echo "\n== 2. 店家翻過的、關閉與例外 ==\n";
[ $query ]   = $request( $member );
$query->dict = [ 'en_US' => [ '王小明' => 'Ming', '電話 0912-345-678' => [ '', 0 ] ] ];
$html        = $render( $page( '<p>王小明</p><p>電話 0912-345-678</p>' ) );
t( '字串表已經有譯文的照用', false !== strpos( $html, '<p>Ming</p>' ), $html );
[ $query ] = $request( null );
add_filter( 'ys_tp_is_personal_text', static fn( $personal, $text ) => $personal || '內部活動' === $text, 10, 2 );
$render( $page( '<p>內部活動</p><p>金屬手環</p>' ) );
same( '濾器可以多擋一段字', $saved( $query ), [ '金屬手環' ] );
[ $query ] = $request( $member );
add_filter( 'ys_tp_personal_data_guard', '__return_false' );
$render( $page( '<p>王小明</p>' ) );
same( '濾器可以關掉', [ $saved( $query ), $GLOBALS['wpdb']->queries ], [ [ '王小明' ], [] ] );
[ $query ]               = $request( $member );
$GLOBALS['wpdb']->broken = true;
$render( $page( '<p>王小明</p><p>ECS1024</p><p>金屬手環</p>' ) );
same( '資料表讀不到：帳號上的姓名仍然擋得到，頁面照常', $saved( $query ), [ 'ECS1024', '金屬手環' ] );
[ $query ]             = $request( (object) [ 'ID' => 1, 'display_name' => '星月選物', 'user_email' => 'owner@example.test', 'user_login' => 'owner' ] );
$GLOBALS['ystp_caps']  = [ 'edit_posts' ];
$render( $page( '<p>星月選物</p>' ) );
same( '後台人員登入時不拿他的名稱來擋（常常就是店名）', $saved( $query ), [ '星月選物' ] );
[ $query ] = $request( $member );
add_filter( 'trp_get_existing_translations', static function ( $dictionary, $sql, $strings ) {
    foreach ( $strings as $s ) {
        if ( '電話 0912-345-678' === $s ) {
            $dictionary[ $s ] = (object) [ 'original' => '電話 0912-345-679', 'translated' => 'Phone 0912-345-679', 'status' => 2 ];
        }
    }
    return $dictionary;
}, 10, 3 );
$html = $render( $page( '<p>電話 0912-345-678</p>' ) );
t( 'TranslatePress「相似字串共用譯文」找到別人的電話：不套用', false === strpos( $html, '0912-345-679' ), $html );

echo "\n== 2b. 只有金額的字 ==\n";
$prices         = '<p>NT$990</p><p>NT$990 ~ NT$1,200</p><p>−NT$110</p><p>+NT$50</p><p>−$110</p><p>NT$1,800&nbsp;&ndash;&nbsp;NT$2,000</p><p>NT$480 – NT$990</p><p>-NT$100</p><p>NT$ 100</p><p>US$20</p><p>USD 12.50</p><p>TWD 990</p>';
[ $query, $mt ] = $request( null, [ Personal::class, Rest::class, Builtin::class ], true );
$words = '<p>金屬手環 NT$990</p><p>US$20 coupon</p><p>免運 NT$60</p><p>Size 12</p>';
$render( $page( $prices . $words ) );
same( '不送去自動翻譯，其他的字照常', array_values( array_diff( $mt->sent, [ 'x' ] ) ), [ '金屬手環 NT$990', 'US$20 coupon', '免運 NT$60', 'Size 12' ] );
[ $query ] = $request( null );
$html      = $render( $page( $prices . $words ) );
same( '也不存', $saved( $query ), [ 'Size 12', 'US$20 coupon', '免運 NT$60', '金屬手環 NT$990' ] );
t( '照原文顯示', false !== strpos( $html, '<p>NT$990</p><p>NT$990 ~ NT$1,200</p><p>−NT$110</p><p>+NT$50</p><p>−$110</p>' ), $html );
[ $query, $mt ] = $request( null, [ Personal::class, Rest::class, Builtin::class ], true );
$query->dict    = $rows = [ 'en_US' => [ 'NT$990' => 'TWD 990', 'NT$480' => [ '', 0 ] ] ];
$html           = $render( $page( '<p>NT$990</p><p>NT$480</p><p>NT$60</p>' ) );
t( '店家填過譯文的照用', false !== strpos( $html, '<p>TWD 990</p><p>NT$480</p><p>NT$60</p>' ), $html );
same( '以前收進去、還沒翻的列：不動、也不再送去翻譯', [ $query->dict['en_US']['NT$480'], array_values( array_diff( $mt->sent, [ 'x' ] ) ) ], [ [ '', 0 ], [] ] );
[ $query ] = $request( null );
add_filter( 'ys_tp_personal_data_guard', '__return_false' );
$render( $page( '<p>NT$990</p>' ) );
same( '關掉顧客資料保護時也一樣', $saved( $query ), [] );

echo "\n== 3. 信件、動態內容、REST ==\n";
/** 與 TranslatePress 相同：wp_mail 順位 1，主旨與內容各翻一次 */
$mail = static function ( $to, string $subject, string $message ) use ( $render ): array {
    add_filter( 'wp_mail', static function ( $args ) use ( $render ) {
        $args['subject'] = $render( $args['subject'] );
        $args['message'] = $render( $args['message'] );
        return $args;
    }, 1 );
    return apply_filters( 'wp_mail', [ 'to' => $to, 'subject' => $subject, 'message' => $message ] );
};
[ $query ] = $request( null );
$sent      = $mail( 'lee@example.org', '訂單 ECS1024 成立通知信', '<html><body><h2>您好 李大同，</h2><p>寄送地址：台北市範例街 9 巷 3 號</p><p>金屬手環</p></body></html>' );
same( '訂單信：主旨、稱呼、地址不存', $saved( $query ), [ '金屬手環' ] );
same( '訂單信：收件人不變', $sent['to'], 'lee@example.org' );
[ $query ] = $request( null );
$GLOBALS['ystp_users']['ming@example.org'] = $member;
$mail( [ 'ming@example.org' ], '王小明，歡迎加入會員', '<html><body><h2>王小明 您好</h2><p>Ann O&#039;Neil</p><p>金屬手環</p></body></html>' );
same( '會員信（沒有訂單編號）：用收件人找到會員資料', $saved( $query ), [ '金屬手環' ] );
$render( $page( '<p>下一封信不受影響</p>' ) );
same( '寄完之後忘掉收件人', ( new ReflectionProperty( Personal::class, 'recipient' ) )->getValue( $GLOBALS['ystp_filters']['wp_mail'][0][0][0][0] ), '' );
[ $query ] = $request( null );
add_filter( 'wp_mail', static fn( $args ) => $args );
same( '信件參數不是陣列也不出錯', apply_filters( 'wp_mail', null ), null );
[ $query ] = $request( $member );
TRP_Translate_Press::$instance->get_component( 'translation_render' )->process_strings( [ '王小明', '0912345678', 'ECS1024', '李大同', '已加入購物車唷' ], 'en_US' );
same( '動態內容改走 admin-ajax（TranslatePress 直接處理字串）', $saved( $query ), [ '已加入購物車唷' ] );
[ $query ] = $request( $member );
$rest      = new class() {
    public function get_route() { return '/ys-ecommerce-headless/v1/account/bootstrap'; }
    public function get_method() { return 'GET'; }
    public function get_param( $key ) { return null; }
};
apply_filters( 'rest_pre_echo_response', [ 'success' => true, 'message' => '王小明，資料已儲存唷', 'data' => [ 'html' => '<p>李大同</p><p>ECS1024</p>' ] ], null, $rest );
same( 'REST 回應', $saved( $query ), [] );

echo "\n== 4. 翻譯編輯器預覽 ==\n";
$editor = static function ( ?object $user ) use ( $request ): YSTP_Query {
    [ $query ]                        = $request( $user );
    $_REQUEST['trp-edit-translation'] = 'preview';
    return $query;
};
$query = $editor( $member );
$html  = $render( $page( '<p>王小明</p><p>ECS1024</p><p>李大同</p><p>寫信給 help@gmail.example</p><p>金屬手環</p>' ) );
same( '已知的顧客資料不存；句子裡的客服信箱可以翻', $saved( $query ), [ '寫信給 help@gmail.example', '金屬手環' ] );
t( '顧客資料照常顯示，只是不能點選翻譯', false !== strpos( $html, '<p>王小明</p><p>ECS1024</p><p>李大同</p>' ) && 1 === preg_match( '~<p><translate-press [^>]*>金屬手環</translate-press></p>~', $html ), $html );

ystp_finish();
