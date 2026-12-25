<?php
/**
 * 單元測試：清除已經存進 TranslatePress 字串表的顧客資料（YSTPAddonsPersonalDataCleaner）
 *
 * 執行：php tests/unit/personal-data-cleaner.php
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Support\YSTPAddonsPersonalDataCleaner as Cleaner;

define( 'YS_ECOMMERCE_VERSION', '3.0.6' );
define( 'ARRAY_A', 'ARRAY_A' );

if ( ! class_exists( Cleaner::class ) || ! method_exists( Cleaner::class, 'scan' ) ) {
    t( 'YSTPAddonsPersonalDataCleaner 可以列出每一筆', false );
    ystp_finish();
}

function get_post_types( $args = [] ) { return [ 'post' => 'post', 'page' => 'page', 'attachment' => 'attachment' ]; }
function wp_rand() { return random_int( 0, PHP_INT_MAX ); }
function get_users( $args = [] ) {
    return [ 'capability' => 'edit_posts', 'fields' => [ 'ID', 'display_name' ] ] === $args ? [ (object) [ 'ID' => '1', 'display_name' => '小編' ] ] : [];
}
class TRP_Dynamic_Cache {
    public static int $generation = 0;
    public static function invalidate() { self::$generation++; }
}
/** 每次請求只做一批，確認接得起來 */
class YSTP_OneBatchCleaner extends Cleaner {
    protected const SECONDS = 0.0;
}

/** 資料表替身：只認本外掛會用的查詢；原文比對不分大小寫、「…」與「...」當成同一句 */
class YSTP_CleanDb {
    public string $prefix        = 'wp_';
    public string $users         = 'wp_users';
    public string $usermeta      = 'wp_usermeta';
    public string $options       = 'wp_options';
    public string $posts         = 'wp_posts';
    public string $terms         = 'wp_terms';
    public string $term_taxonomy = 'wp_term_taxonomy';
    /** @var array<string, array<int, array<string, mixed>>> */
    public array $tables = [];
    /** @var list<string> */
    public array $writes = [];
    /** @var array<string, int> 各表讀了幾批 */
    public array $batches  = [];
    private array $prepared = [];
    private static function fold( string $s ): string { return strtolower( rtrim( str_replace( '…', '...', $s ) ) ); }
    public function prepare( $sql, ...$values ) {
        $this->prepared[ $sql ] = 1 === count( $values ) && is_array( $values[0] ) ? $values[0] : $values;
        return $sql;
    }
    public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
    private static function like( string $value, string $pattern ): bool {
        return 1 === preg_match( '/^' . str_replace( [ '%', '\_' ], [ '.*', '_' ], $pattern ) . '$/', $value );
    }
    private function unknown( string $sql ): void { throw new RuntimeException( '沒有預期的查詢：' . $sql ); }
    public function get_var( $sql ) {
        if ( 1 !== preg_match( '/^SELECT MAX\( (\w+) \) FROM `(\w+)`$/', $sql, $m ) ) {
            $this->unknown( $sql );
        }
        return [] === $this->tables[ $m[2] ] ? null : (string) max( array_keys( $this->tables[ $m[2] ] ) );
    }
    public function get_col( $sql ) {
        $values = $this->prepared[ $sql ] ?? [];
        if ( 'SHOW TABLES LIKE %s' === $sql ) {
            return array_values( array_filter( array_keys( $this->tables ), static fn( $table ) => self::like( $table, $values[0] ) ) );
        }
        if ( 1 === preg_match( '/^SHOW COLUMNS FROM `(\w+)`$/', $sql, $m ) ) {
            return array_merge( [ 'id' ], array_keys( reset( $this->tables[ $m[1] ] ) ?: [] ) );
        }
        if ( 'SELECT option_value FROM `wp_options` WHERE option_name LIKE %s OR option_name LIKE %s' === $sql ) {
            return array_column( array_filter( $this->tables['wp_options'], static fn( $row ) => self::like( $row['option_name'], $values[0] ) || self::like( $row['option_name'], $values[1] ) ), 'option_value' );
        }
        if ( 1 === preg_match( '/^SELECT order_number FROM `wp_ys_ec_orders` WHERE order_number IN \( %s(?:, %s)* \)$/', $sql ) ) {
            return array_values( array_intersect( array_column( $this->tables['wp_ys_ec_orders'] ?? [], 'order_number' ), $values ) );
        }
        $this->unknown( $sql );
    }
    public function get_results( $sql, $output = '' ) {
        $values = $this->prepared[ $sql ] ?? [];
        $row    = static fn( $id, $key, $data, $columns ) => array_merge( [ $key => (string) $id ], array_intersect_key( $data, array_flip( $columns ) ) );
        if ( 'SELECT setting_key, setting_value FROM `wp_ys_ec_settings`' === $sql ) {
            return array_values( $this->tables['wp_ys_ec_settings'] );
        }
        if ( 1 === preg_match( '/^SELECT user_id, meta_key, meta_value FROM `wp_usermeta` WHERE user_id IN \( (%d(?:, %d)*) \) AND meta_key IN \( (%s(?:, %s)*) \)$/', $sql, $m ) ) {
            $ids  = array_slice( $values, 0, substr_count( $m[1], '%d' ) );
            $keys = array_slice( $values, count( $ids ) );
            if ( count( $keys ) !== substr_count( $m[2], '%s' ) ) {
                $this->unknown( $sql );
            }
            return array_values( array_filter( $this->tables['wp_usermeta'], static fn( $r ) => in_array( $r['user_id'], $ids, true ) && in_array( $r['meta_key'], $keys, true ) ) );
        }
        if ( 1 === preg_match( '/^SELECT (\w+), ([\w, ]+) FROM `(\w+)` WHERE \1 > %d( AND post_status = \'publish\' AND post_type IN \( (\'[\w-]+\'(?:, \'[\w-]+\')*) \))? ORDER BY \1 ASC LIMIT %d$/', $sql, $m ) ) {
            $this->batches[ $m[3] ] = ( $this->batches[ $m[3] ] ?? 0 ) + 1;
            $types                  = isset( $m[5] ) ? explode( ', ', str_replace( "'", '', $m[5] ) ) : null;
            $columns                = explode( ', ', $m[2] );
            $out                    = [];
            foreach ( $this->tables[ $m[3] ] as $id => $data ) {
                if ( $id > $values[0] && count( $out ) < $values[1] && ( null === $types || ( 'publish' === $data['post_status'] && in_array( $data['post_type'], $types, true ) ) ) ) {
                    if ( [] !== array_diff( $columns, array_keys( $data ) ) ) {
                        throw new RuntimeException( "{$m[3]} 沒有這些欄位：" . implode( ', ', array_diff( $columns, array_keys( $data ) ) ) );
                    }
                    $out[] = $row( $id, $m[1], $data, $columns );
                }
            }
            return $out;
        }
        if ( 1 === preg_match( '/^SELECT id, original FROM `(\w+)` WHERE original IN \( %s(?:, %s)* \)$/', $sql, $m ) ) {
            $wanted = array_map( [ self::class, 'fold' ], $values );
            $out    = [];
            foreach ( $this->tables[ $m[1] ] as $id => $data ) {
                if ( in_array( self::fold( $data['original'] ), $wanted, true ) ) {
                    $out[] = (object) [ 'id' => (string) $id, 'original' => $data['original'] ];
                }
            }
            return $out;
        }
        $this->unknown( $sql );
    }
    public function query( $sql ) {
        $this->writes[] = $sql;
        if ( 1 !== preg_match( '/^DELETE FROM `(\w+)` WHERE (id|original_id) IN \( %d(?:, %d)* \)$/', $sql, $m ) ) {
            $this->unknown( $sql );
        }
        foreach ( $this->tables[ $m[1] ] as $id => $row ) {
            if ( in_array( 'id' === $m[2] ? $id : $row['original_id'], $this->prepared[ $sql ], true ) ) {
                unset( $this->tables[ $m[1] ][ $id ] );
            }
        }
        return 1;
    }
}

/** 要列出的：原文 => [ 譯文, 狀態, 原因 ] */
$listed = [
    '您好，王小明'                          => [ 'Hello, 王小明', 1, '顧客姓名「王小明」' ],
    '王小明'                                => [ '', 0, '顧客姓名「王小明」' ],
    '王小明 先生'                           => [ 'Mr. Wang', 1, '顧客姓名「王小明」' ],
    '王小明的規格'                          => [ '', 0, '顧客姓名「王小明」' ],
    '收件人：陳美麗'                        => [ '', 0, '顧客姓名「陳美麗」' ],
    '<strong>林大同</strong> 您好'          => [ '', 0, '顧客姓名「林大同」' ],
    '黃小虎'                                => [ '', 0, '顧客姓名「黃小虎」' ],
    '李志明，歡迎回來'                      => [ 'Welcome back', 1, '顧客姓名「李志明」' ],
    'Hello John Smith（會員）'              => [ '', 0, '顧客姓名「John Smith」' ],
    '安心'                                  => [ '', 0, '顧客姓名「安心」' ],
    '您好，安心'                            => [ '', 0, '顧客姓名「安心」' ],
    '安心 小姐，歡迎回來'                   => [ '', 0, '顧客姓名「安心」' ],
    '收件人：安心 / 自取'                   => [ '', 0, '顧客姓名「安心」' ],
    'Rose'                                  => [ '', 0, '顧客姓名「Rose」' ],
    '[星月選物] 收到新訂單 ECS1024'          => [ '[My Shop] New order ECS1024', 1, '訂單編號「ECS1024」' ],
    '收到來自 <strong>安心</strong> 的新訂單。' => [ 'You received a new order from <strong>安心</strong>.', 1, '顧客姓名「安心」' ],
    '收到來自 王小明 的新訂單。'            => [ '', 0, '顧客姓名「王小明」' ],
    '客戶：安心'                            => [ '', 0, '顧客姓名「安心」' ],
    '範例實業有限公司'                      => [ '', 0, '顧客姓名「範例實業有限公司」' ],
    '100 台北市中正區範例街 9 巷 3 號'      => [ 'No. 3, Example St.', 1, '顧客地址「100 台北市中正區範例街 9 巷 3 號」' ],
    '範例街９巷３號'                        => [ '', 0, '顧客地址「範例街９巷３號」' ],
    '收件地址：範例路二段 10 號 5 樓之 2'   => [ '', 0, '顧客地址「範例路二段 10 號」' ],
    '臺中市西區樣本路 7 號'                 => [ '', 0, '顧客地址「臺中市西區樣本路 7 號」' ],
    '寄到 buyer@mail.example'               => [ '', 0, 'Email「buyer@mail.example」' ],
    '王小明 0912-345-678'                   => [ '', 0, '顧客姓名「王小明」、電話「0912-345-678」' ],
    '訂單 ECS1024 已成立'                   => [ 'Order ECS1024 placed', 1, '訂單編號「ECS1024」' ],
    '王＊明'                                => [ '', 0, '遮蔽過的姓名或帳號' ],
];
/** 人工核可過的：列出，但不預先勾選 */
$reviewed = [ '您好，陳美麗' => [ 'Hello, 陳美麗', 2, '顧客姓名「陳美麗」（譯文人工核可過，沒有預先勾選）' ] ];
/** 不列的 */
$kept = [
    '王小明明天到貨', '小明', '安心、放心、有保障', '選得 安心 用得放心', '尺寸（長＊寬）', '●●50 元', '收到來自', '的新訂單。', '新生兒｜安心｜無香料', 'Rose Gold 項鍊', '台北市中正區', '加入購物車', '售價 1200 元', '尺寸 10*20*30 公分', '型號 ABC1024', '免付費專線 0800-123-456',
    // 商店設定裡自己的店名、電話、地址、Email，網站人員
    '星月選物', '歡迎來到 星月選物', '門市電話 02-2345-6789', '地址：台北市中正區測試路 1 號', '忠孝門市：台北市大安區忠孝東路四段 1 號', '洽詢 (02) 8765-4321', '客服信箱 help@shop.example', '小編', 'service@example.test',
    // 網頁、選單、小工具、商品、規格、分類、標籤
    '感謝王小明，推薦給大家。', '設計師 林大同', '聯絡 studio@mail.example 預約', '來電 0922-000-111', '銀戒 陳美麗', '珍珠白', '小虎隊', '黃小虎 系列',
    // YS CART 介面的字
    '訂購人',
    // 顧客的暱稱剛好是介面句子裡的一段
    '已登入，前往會員中心',
];

$strings = static function ( array $texts ): array {
    $out = [];
    foreach ( $texts as $text => $row ) {
        $out[] = [ 'original' => (string) $text, 'translated' => $row[0], 'status' => $row[1] ];
    }
    return array_combine( range( 1, count( $out ) ), $out );
};
$post  = static fn( string $title, string $content, string $type = 'page', string $status = 'publish' ) => [ 'post_title' => $title, 'post_excerpt' => '', 'post_content' => $content, 'post_type' => $type, 'post_status' => $status ];
$order = static fn( string $number, array $over ) => array_merge( [ 'order_number' => $number, 'orderer_name' => null, 'billing_name' => '', 'shipping_name' => '', 'invoice_buyer_name' => null, 'billing_address' => '', 'billing_address2' => null, 'shipping_address' => '', 'shipping_address2' => null, 'shipping_city' => '台北市' ], $over );
$all   = $strings( $listed + $reviewed + array_fill_keys( $kept, [ 'Translated', 1 ] ) );
$start = [
    'wp_ys_ec_orders'               => [
        1 => $order( 'ECS1024', [ 'orderer_name' => '王小明', 'shipping_name' => '陳美麗', 'invoice_buyer_name' => '範例實業有限公司', 'shipping_address' => '範例街 9 巷 3 號' ] ),
        2 => $order( 'ECS2000', [ 'orderer_name' => '訂購人', 'shipping_name' => '星月選物', 'billing_address' => '測試路1號', 'shipping_address' => '台北市大安區忠孝東路四段1號' ] ),
    ],
    'wp_ys_ec_customers'            => [
        1 => [ 'display_name' => 'John Smith', 'email' => 'john@mail.example', 'billing_name' => '小虎隊', 'shipping_name' => '珍珠白', 'billing_address' => '範例路二段10號', 'billing_address2' => '5樓之2', 'shipping_address' => '台北市中正區' ],
    ],
    'wp_ys_ec_addresses'            => [
        1 => [ 'recipient_name' => '林大同', 'address' => '樣本路7號', 'address2' => null ],
        2 => [ 'recipient_name' => '安心', 'address' => '', 'address2' => null ],
        3 => [ 'recipient_name' => 'Rose', 'address' => '', 'address2' => null ],
        4 => [ 'recipient_name' => '前往會員中心', 'address' => '', 'address2' => null ],
    ],
    'wp_ys_ec_settings'             => [
        1 => [ 'setting_key' => 'shop_name', 'setting_value' => '星月選物' ],
        2 => [ 'setting_key' => 'shop_phone', 'setting_value' => '02-23456789' ],
        3 => [ 'setting_key' => 'shop_address', 'setting_value' => '台北市中正區測試路1號' ],
        4 => [ 'setting_key' => 'shop_email', 'setting_value' => 'help@shop.example' ],
        5 => [ 'setting_key' => 'pickup', 'setting_value' => '{"locations":[{"name":"忠孝門市","address":"台北市大安區忠孝東路四段1號","phone":"(02) 8765-4321"}]}' ],
        6 => [ 'setting_key' => 'pay_hash_key', 'setting_value' => '王小明' ],
    ],
    'wp_ys_ec_products'             => [ 1 => [ 'title' => '銀戒 陳美麗', 'short_description' => null, 'description' => '<p>設計師 <b>林大同</b></p>' ] ],
    'wp_ys_ec_product_variants'     => [ 1 => [ 'label' => '白', 'attributes' => '{"顏色":"珍珠白"}' ] ],
    'wp_ys_ec_categories'           => [ 1 => [ 'name' => '小虎隊' ] ],
    'wp_users'                      => [ 1 => [ 'display_name' => '小編' ], 2 => [ 'display_name' => '黃小虎' ], 3 => [ 'display_name' => 'member3' ] ],
    'wp_usermeta'                   => [
        1 => [ 'user_id' => 3, 'meta_key' => 'first_name', 'meta_value' => '志明' ],
        2 => [ 'user_id' => 3, 'meta_key' => 'last_name', 'meta_value' => '李' ],
        3 => [ 'user_id' => 3, 'meta_key' => 'wp_capabilities', 'meta_value' => 'a:0:{}' ],
    ],
    'wp_options'                    => [
        1 => [ 'option_name' => 'widget_text', 'option_value' => serialize( [ 2 => [ 'text' => '<p>來電 0922-000-111</p>' ], '_multiwidget' => 1 ] ) ],
        2 => [ 'option_name' => 'other', 'option_value' => '王小明' ],
    ],
    'wp_posts'                      => [
        1 => $post( '關於我們', '<!-- wp:paragraph --><p>感謝王小明，推薦給大家。</p><!-- /wp:paragraph --><p>來信 <a href="mailto:studio@mail.example">預約</a></p>' ),
        2 => $post( '草稿', '<p>您好，王小明</p>', 'page', 'draft' ),
        3 => $post( '聯絡表單', '<p>王小明</p>', 'form_entry' ),
        4 => $post( '黃小虎 系列', '', 'nav_menu_item' ),
    ],
    'wp_terms'                      => [ 1 => [ 'name' => '未分類' ] ],
    'wp_term_taxonomy'              => [ 1 => [ 'description' => '' ] ],
    'wp_trp_dictionary_zh_tw_en_us' => $all,
    'wp_trp_dictionary_zh_tw_ja'    => [ 7 => [ 'original' => '您好，王小明', 'translated' => 'こんにちは', 'status' => 1 ], 9 => [ 'original' => '加入購物車', 'translated' => 'カートに入れる', 'status' => 1 ] ],
    'wp_trp_original_strings'       => array_map( static fn( $row ) => [ 'original' => $row['original'] ], $all ),
    'wp_trp_original_meta'          => [ 1 => [ 'original_id' => 1 ], 2 => [ 'original_id' => count( $all ) ] ],
    'wp_trp_gettext_en_us'          => [ 1 => [ 'original' => '王小明', 'translated' => '', 'status' => 0 ] ],
];
$request = static function ( ?array $tables = null ) use ( $start ): YSTP_CleanDb {
    if ( null !== $tables || ! ( $GLOBALS['wpdb'] ?? null ) instanceof YSTP_CleanDb ) {
        $GLOBALS['wpdb']         = new YSTP_CleanDb();
        $GLOBALS['wpdb']->tables = $tables ?? $start;
    }
    $GLOBALS['ystp_options']['blogname']                  = '星月選物';
    $kept                                                 = $GLOBALS['ystp_transients'];
    ystp_request( 'zh_TW', '/wp-admin/admin-ajax.php' );
    $GLOBALS['ystp_transients']                           = $kept;
    TRP_Translate_Press::$instance->components['languages'] = new class() {
        public function get_language_names( $codes, $type = '' ) { return array_combine( $codes, array_map( static fn( $c ) => [ 'zh_TW' => '繁體中文', 'en_US' => 'English', 'ja' => '日本語' ][ $c ], $codes ) ); }
    };
    return $GLOBALS['wpdb'];
};
/** 檢查到底，回傳 [ 原文 => 項目 ]、每次的進度、途中的暫存、暫存的秒數 */
$scan = static function ( string $class ) use ( $request ): array {
    $items  = [];
    $steps  = [];
    $states = [];
    $ttl    = [];
    $cursor = '';
    do {
        $request();
        $step    = ( new $class() )->scan( $cursor );
        $cursor  = $step['cursor'];
        $steps[] = $step['percent'];
        $states += $GLOBALS['ystp_transients'];
        $ttl    += $GLOBALS['ystp_transient_ttl'];
        foreach ( $step['items'] as $item ) {
            if ( isset( $items[ $item['text'] ] ) ) {
                $item['translations'] = array_merge( $items[ $item['text'] ]['translations'], $item['translations'] );
                $item['checked']      = $item['checked'] && $items[ $item['text'] ]['checked'];
                $item['reason']       = $items[ $item['text'] ]['reason'];
            }
            $items[ $item['text'] ] = $item;
        }
    } while ( '' !== $cursor );
    return [ $items, $steps, $states, array_values( array_unique( $ttl ) ) ];
};

echo "== 1. 列出 ==\n";
$db        = $request( $start );
[ $items ] = $scan( Cleaner::class );
$want      = [];
foreach ( $listed + $reviewed as $text => $row ) {
    $want[ $text ] = $row[2];
}
$got = array_map( static fn( $item ) => $item['reason'], $items );
same( '姓名、地址、Email、電話、訂單編號：每一筆都有原因', array_intersect_key( $got, $want ), $want );
same( '不列：只是包含姓名的句子、商店自己的資料、網頁商品分類裡的字、介面的字', array_keys( array_diff_key( $got, $want ) ), [] );
same( '每一筆帶出各語言的譯文', $items['您好，王小明']['translations'] ?? null, [ [ 'language' => 'English', 'text' => 'Hello, 王小明' ], [ 'language' => '日本語', 'text' => 'こんにちは' ] ] );
same( '沒有譯文的', $items['王小明'] ?? null, [ 'text' => '王小明', 'translations' => [], 'reason' => '顧客姓名「王小明」', 'checked' => true ] );
same( '譯文人工核可過的不預先勾選', array_keys( array_filter( $items, static fn( $item ) => ! $item['checked'] ) ), array_keys( $reviewed ) );
same( '只列出，不動資料；做完不留暫存', [ $db->writes, $db->tables, $GLOBALS['ystp_transients'] ], [ [], $start, [] ] );

echo "\n== 2. 分成很多次請求 ==\n";
$request( $start );
[ $again, $steps, $states, $ttl ] = $scan( YSTP_OneBatchCleaner::class );
same( '一次只做一批，列出的完全相同', $again, $items );
same( '進度只會往前，最後是 100', [ $steps, end( $steps ), count( $steps ) > 10 ], [ ( static function () use ( $steps ) { sort( $steps ); return $steps; } )(), 100, true ] );
$raw = implode( '', array_map( static fn( $state ) => $state . base64_decode( $state ), $states ) );
same( '途中的暫存只有雜湊值，沒有姓名、地址、電話；會過期', [ [] !== $states, 1 === preg_match( '/王小明|陳美麗|範例街|2345|王/', $raw ), $ttl ], [ true, false, [ HOUR_IN_SECONDS ] ] );
same( '做完不留暫存', $GLOBALS['ystp_transients'], [] );
$message = static function ( string $cursor ): string {
    try {
        ( new YSTP_OneBatchCleaner() )->scan( $cursor );
        return '沒有擋下';
    } catch ( RuntimeException $e ) {
        return $e->getMessage();
    }
};
same( '位置不對時請店家重新檢查', array_map( $message, [ 'x', 'abcdefabcdef:0:0:wp_users', "abcdefabcdef:0:0:orders\n", 'abcdefabcdef:0:0:options; DROP' ] ), array_fill( 0, 4, '檢查中斷了，請重新檢查。' ) );
$cursor = '';
for ( $i = 0; $i < 9; $i++ ) {
    $cursor = ( new YSTP_OneBatchCleaner() )->scan( $cursor )['cursor'];
}
$GLOBALS['ystp_transients'] = [];
$expired                    = '';
for ( $i = 0; $i < 9 && '' === $expired; $i++ ) {
    try {
        $cursor = ( new YSTP_OneBatchCleaner() )->scan( $cursor )['cursor'];
    } catch ( RuntimeException $e ) {
        $expired = $e->getMessage();
    }
}
same( '暫存過期時請店家重新檢查，不會漏列', $expired, '檢查中斷了，請重新檢查。' );

echo "\n== 3. 刪除 ==\n";
$db                            = $request( $start );
TRP_Dynamic_Cache::$generation = 0;
$chosen                        = array_values( array_diff( array_keys( $listed ), [ '王小明 先生', '黃小虎' ] ) );
same( '回傳刪掉的筆數（同一段在好幾個表算一筆）；字串表裡沒有的不算', ( new Cleaner() )->remove( array_merge( $chosen, [ '沒有這句' ] ) ), count( $chosen ) );
$left = static fn( string $table ) => array_column( $GLOBALS['wpdb']->tables[ $table ], 'original' );
$rest = array_merge( [ '王小明 先生', '黃小虎' ], array_keys( $reviewed ), $kept );
same( '取消勾選的與沒列出的都留著', $left( 'wp_trp_dictionary_zh_tw_en_us' ), $rest );
same( '其他語言、原文總表與附加資料一起刪', [ $left( 'wp_trp_dictionary_zh_tw_ja' ), $left( 'wp_trp_original_strings' ), array_keys( $db->tables['wp_trp_original_meta'] ) ], [ [ '加入購物車' ], $rest, [ 2 ] ] );
same( 'Gettext 表不碰', count( $db->tables['wp_trp_gettext_en_us'] ), 1 );
same( 'TranslatePress 的動態翻譯快取跟著更新', TRP_Dynamic_Cache::$generation, 1 );
[ $items ] = $scan( Cleaner::class );
same( '再檢查一次：只剩沒刪的', array_keys( $items ), [ '王小明 先生', '黃小虎', '您好，陳美麗' ] );
$db->tables['wp_trp_dictionary_zh_tw_en_us'] = [ 1 => [ 'original' => '王小明…', 'translated' => '', 'status' => 0 ], 2 => [ 'original' => '王小明...', 'translated' => '', 'status' => 0 ] ];
( new Cleaner() )->remove( [ '王小明...' ] );
same( '資料庫當成同一句的不會一起刪', $left( 'wp_trp_dictionary_zh_tw_en_us' ), [ '王小明…' ] );

echo "\n== 4. 其他情況 ==\n";
$request( array_diff_key( $start, array_flip( preg_grep( '/^wp_ys_ec_/', array_keys( $start ) ) ) ) );
[ $items ] = $scan( Cleaner::class );
t( '沒有 YS CART 的資料表：不出錯，會員姓名照樣找得到', isset( $items['黃小虎'], $items['李志明，歡迎回來'] ) && ! isset( $items['您好，王小明'] ) );
$request( array_diff_key( $start, array_flip( preg_grep( '/^wp_trp_/', array_keys( $start ) ) ) ) );
same( '沒有 TranslatePress 的資料表', [ $scan( Cleaner::class )[0], ( new Cleaner() )->remove( [ '王小明' ] ) ], [ [], 0 ] );
$many = $start;
for ( $i = 1; $i <= 4100; $i++ ) {
    $many['wp_ys_ec_orders'][ $i ]               = $order( "ECS{$i}", [ 'orderer_name' => "顧客甲{$i}號" ] );
    $many['wp_trp_dictionary_zh_tw_en_us'][ $i ] = [ 'original' => 0 === $i % 2 ? "您好，顧客甲{$i}號" : "一般的句子 {$i}", 'translated' => '', 'status' => 0 ];
}
$many['wp_trp_original_strings'] = [];
$db                              = $request( $many );
[ $items ]                       = $scan( YSTP_OneBatchCleaner::class );
same( '大量訂單與字串：分批讀，每一批只讀一次，一筆不漏', [ count( $items ), $db->batches['wp_ys_ec_orders'], $db->batches['wp_trp_dictionary_zh_tw_en_us'] ], [ 2050, 3, 3 ] );
same( '大量刪除', [ ( new Cleaner() )->remove( array_keys( $items ) ), count( $db->tables['wp_trp_dictionary_zh_tw_en_us'] ), count( $db->writes ) > 1 ], [ 2050, 2050, true ] );

ystp_finish();
