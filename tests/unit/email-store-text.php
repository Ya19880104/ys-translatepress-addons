<?php
/**
 * 單元測試：英文顧客信的店家文字譯文（YSTPAddonsEmailStoreText，ys_ec_email_store_text 濾器）
 *
 * 不需要 WordPress、資料庫與 TranslatePress：$wpdb、TranslatePress 外殼、WordPress 函式都是替身。
 * $wpdb 替身比照 MySQL：字串表的 original 比對不分大小寫、依 SQL 裡的 status 條件篩選。
 *
 * 執行：
 *   php tests/unit/email-store-text.php [--core=/path/to/ys-cart]
 * 給 --core 時載入該 YS CART 的訂單模型（src/Models/YSOrder.php）取同一張訂單的商品名，並印出核心版本、
 * 核心是否已有 ys_ec_email_store_text 呼叫點；沒給時用訂單模型替身。
 *
 * @package YangSheep\TPAddons\Tests
 */

if ( PHP_SAPI !== 'cli' ) {
    echo "CLI only\n";
    exit;
}

error_reporting( E_ALL );

$ystp_e_core = '';
foreach ( array_slice( $argv ?? [], 1 ) as $ystp_e_arg ) {
    if ( 0 === strpos( $ystp_e_arg, '--core=' ) ) {
        $ystp_e_core = rtrim( str_replace( '\\', '/', substr( $ystp_e_arg, 7 ) ), '/' );
    }
}

define( 'ABSPATH', rtrim( str_replace( '\\', '/', sys_get_temp_dir() ), '/' ) . '/ystp-unit-no-such-root/' );
define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
define( 'YS_TP_PLUGIN_DIR', str_replace( '\\', '/', dirname( __DIR__, 2 ) ) . '/' );

/* ───────────── 測試工具 ───────────── */

$GLOBALS['ystp_e_pass'] = 0;
$GLOBALS['ystp_e_fail'] = 0;

function t( string $name, bool $ok, string $detail = '' ): void {
    if ( $ok ) {
        $GLOBALS['ystp_e_pass']++;
        echo "PASS: {$name}\n";
        return;
    }
    $GLOBALS['ystp_e_fail']++;
    echo "FAIL: {$name}\n";
    if ( '' !== $detail ) {
        echo '      ' . str_replace( "\n", "\n      ", $detail ) . "\n";
    }
}

/* ───────────── WordPress 函式替身 ───────────── */

$GLOBALS['ystp_e_filters'] = [];
$GLOBALS['ystp_e_options'] = [];

function add_filter( $hook, $cb, $priority = 10, $args = 1 ) {
    $GLOBALS['ystp_e_filters'][ $hook ][] = [ $cb, (int) $priority, (int) $args ];
    return true;
}
function apply_filters( $hook, $value, ...$rest ) {
    foreach ( $GLOBALS['ystp_e_filters'][ $hook ] ?? [] as [ $cb, $priority, $args ] ) {
        $value = $cb( ...array_slice( array_merge( [ $value ], $rest ), 0, $args ) );
    }
    return $value;
}
function get_option( $key, $default = false ) {
    return $GLOBALS['ystp_e_options'][ $key ] ?? $default;
}
function get_locale() { return 'zh_TW'; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false ); }
/** 比照 MySQL 不分大小寫的比對（php -n 可能沒有 mbstring，退回 ASCII） */
function ystp_e_lower( string $text ): string {
    return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
}
function wp_strip_all_tags( $text ) {
    $text = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
    return trim( strip_tags( $text ) );
}

/* ───────────── $wpdb 替身 ───────────── */

/**
 * prepare() 回傳帶記號的字串，get_results()/get_var() 只收 prepare() 過的 SQL；
 * 字串表比照 MySQL：original 比對不分大小寫，依 SQL 的 status IN (...) 篩選（SQL 沒寫就不篩）。
 */
class YSTP_E_Wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    /** @var array<string, list<array{original:string,translated:string,status:int}>> */
    public array $tables = [];
    /** @var array<int, list<object>> 訂單 ID => 訂單項目 */
    public array $order_items = [];
    /** @var list<string> */
    public array $queries = [];
    /** @var list<string> 沒經過 prepare() 的 SQL */
    public array $raw = [];
    /** ok | null | throw */
    public string $mode = 'ok';
    private array $prepared = [];

    public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $i   = 0;
        $sql = preg_replace_callback( '/%[sd]/', static function ( $m ) use ( &$i, $args ) {
            $v = $args[ $i++ ] ?? '';
            return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
        }, (string) $query );
        $this->prepared[ $sql ] = true;
        return $sql;
    }

    private function take( $sql ): string {
        $sql             = (string) $sql;
        $this->queries[] = $sql;
        if ( ! isset( $this->prepared[ $sql ] ) ) {
            $this->raw[] = $sql;
        }
        if ( 'throw' === $this->mode ) {
            throw new RuntimeException( 'db failed' );
        }
        return $sql;
    }

    public function get_var( $sql ) {
        $sql = $this->take( $sql );
        if ( preg_match( "/^SHOW TABLES LIKE '(.*)'$/s", $sql, $m ) ) {
            $name = stripslashes( $m[1] );
            $name = str_replace( [ '\\_', '\\%' ], [ '_', '%' ], $name );
            return isset( $this->tables[ $name ] ) ? $name : null;
        }
        return null;
    }

    public function get_results( $sql ) {
        $sql = $this->take( $sql );
        if ( 'null' === $this->mode ) {
            $this->last_error = 'query failed';
            return null;
        }
        if ( preg_match( '/FROM `?(\w+)`? WHERE order_id = (\d+)/', $sql, $m ) ) {
            return 'wp_ys_ec_order_items' === $m[1] ? ( $this->order_items[ (int) $m[2] ] ?? [] ) : [];
        }
        if ( ! preg_match( '/FROM `(\w+)`/', $sql, $m ) || ! isset( $this->tables[ $m[1] ] ) ) {
            return [];
        }
        $rows = $this->tables[ $m[1] ];
        if ( preg_match( '/status IN \( ([\d, ]+) \)/', $sql, $s ) ) {
            $allowed = array_map( 'intval', explode( ',', $s[1] ) );
            $rows    = array_filter( $rows, static fn( $r ) => in_array( (int) $r['status'], $allowed, true ) );
        }
        if ( false !== strpos( $sql, "translated <> ''" ) ) {
            $rows = array_filter( $rows, static fn( $r ) => '' !== $r['translated'] );
        }
        $pos  = strpos( $sql, 'original IN (' );
        $list = false === $pos ? '' : substr( $sql, $pos );
        preg_match_all( "/'((?:[^'\\\\]|\\\\.)*)'/s", $list, $vals );
        $wanted = array_map( static fn( $v ) => ystp_e_lower( stripslashes( $v ) ), $vals[1] );
        $out    = [];
        foreach ( $rows as $r ) {
            if ( in_array( ystp_e_lower( $r['original'] ), $wanted, true ) ) {
                $out[] = (object) $r;
            }
        }
        return $out;
    }

    /** 這次測試查了幾次字串表（不含 SHOW TABLES 與訂單項目） */
    public function dictionary_queries(): int {
        return count( array_filter( $this->queries, static fn( $q ) => false !== strpos( $q, 'trp_dictionary_' ) && 0 !== strpos( $q, 'SHOW TABLES' ) ) );
    }

    public function show_tables(): int {
        return count( array_filter( $this->queries, static fn( $q ) => 0 === strpos( $q, 'SHOW TABLES' ) ) );
    }
}

/* ───────────── TranslatePress 元件替身 ───────────── */

/** TRP_Query 替身：表名與狀態常數比照 TranslatePress（class-query.php get_table_name、get_constant_*） */
class YSTP_E_Query {
    public bool $invalid = false;
    public int $machine = 1;
    public int $human = 2;
    public function get_table_name( $language_code ) {
        if ( $this->invalid ) {
            return 'trp_language_code_is_invalid_error';
        }
        $settings = $GLOBALS['ystp_e_options']['trp_settings'] ?? [];
        return $GLOBALS['wpdb']->prefix . 'trp_dictionary_' . strtolower( (string) $settings['default-language'] ) . '_' . strtolower( (string) $language_code );
    }
    public function get_constant_machine_translated() { return $this->machine; }
    public function get_constant_human_reviewed() { return $this->human; }
}

/* ───────────── 載入本外掛 ───────────── */

$GLOBALS['ystp_e_plugin_src'] = str_replace( '\\', '/', dirname( __DIR__, 2 ) . '/src/' );
spl_autoload_register( static function ( $class ) {
    $prefix = 'YangSheep\\TPAddons\\';
    if ( 0 !== strncmp( $prefix, $class, strlen( $prefix ) ) ) {
        return;
    }
    $file = $GLOBALS['ystp_e_plugin_src'] . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
    if ( is_file( $file ) ) {
        require_once $file;
    }
} );

use YangSheep\TPAddons\Support\YSTPAddonsEmailStoreText;
use YangSheep\TPAddons\Support\YSTPAddonsTP;

const YSTP_E_TABLE = 'wp_trp_dictionary_zh_tw_en_us';

/** 每個情境重來：清掉濾器、TranslatePress 元件快取，換新的 $wpdb 與本類別實例 */
function ystp_e_reset( ?array $settings = null, bool $with_query = true ): YSTPAddonsEmailStoreText {
    global $wpdb;
    $GLOBALS['ystp_e_filters'] = [];
    $GLOBALS['ystp_e_options'] = [ 'trp_settings' => $settings ?? [
        'default-language'      => 'zh_TW',
        'translation-languages' => [ 'zh_TW', 'en_US', 'ja' ],
        'publish-languages'     => [ 'zh_TW', 'en_US' ],
    ] ];
    $wpdb = new YSTP_E_Wpdb();
    if ( class_exists( 'TRP_Translate_Press', false ) ) {
        $trp             = new TRP_Translate_Press();
        $trp->components = $with_query ? [ 'query' => new YSTP_E_Query() ] : [];
        TRP_Translate_Press::$instance = $trp;
    }
    $r = new ReflectionClass( YSTPAddonsTP::class );
    $r->getProperty( 'trp' )->setValue( null, null );
    $r->getProperty( 'components' )->setValue( null, [] );
    $obj = new YSTPAddonsEmailStoreText();
    $obj->boot();
    return $obj;
}

/** 站台語言 zh_TW → en_US 的一般字串表（original 是頁面上的寫法） */
function ystp_e_dictionary(): array {
    return [
        [ 'original' => '經典禮盒', 'translated' => 'Classic Gift Box', 'status' => 2 ],
        [ 'original' => '紅茶禮盒', 'translated' => 'Black Tea Box', 'status' => 1 ],
        [ 'original' => '烏龍茶', 'translated' => 'Oolong Tea', 'status' => 2 ],
        [ 'original' => 'Tom&#039;s 禮盒 &amp; 卡片', 'translated' => 'Tom&#039;s Gift Box &amp; Card', 'status' => 2 ],
        [ 'original' => '信用卡', 'translated' => 'Credit card', 'status' => 2 ],
        [ 'original' => '黑貓宅急便', 'translated' => 'T-cat home delivery', 'status' => 1 ],
        [ 'original' => '未翻譯禮盒', 'translated' => '', 'status' => 0 ],
        [ 'original' => '待翻譯禮盒', 'translated' => 'Waiting Box', 'status' => 0 ],
        [ 'original' => '相似禮盒', 'translated' => 'Similar Box', 'status' => 3 ],
        [ 'original' => '空白禮盒', 'translated' => '   ', 'status' => 2 ],
        [ 'original' => '標籤禮盒', 'translated' => '<strong>Tag</strong> Box<script>alert(1)</script>', 'status' => 2 ],
        [ 'original' => '實體禮盒', 'translated' => 'Entity &lt;b&gt;Box&lt;/b&gt; &quot;Gift&quot;', 'status' => 2 ],
        [ 'original' => '只有標籤', 'translated' => '<img src="x">', 'status' => 2 ],
        [ 'original' => 'gift set', 'translated' => 'Wrong Case Translation', 'status' => 2 ],
        [ 'original' => '大盒', 'translated' => 'Large', 'status' => 2 ],
        [ 'original' => '小於五公分盒', 'translated' => 'Box &lt;5cm', 'status' => 2 ],
        [ 'original' => '愛心禮盒', 'translated' => 'I &lt;3 Tea Box', 'status' => 2 ],
        [ 'original' => '空格小於', 'translated' => 'Size &lt; 5cm', 'status' => 2 ],
        [ 'original' => '原樣小於', 'translated' => 'a < b > c', 'status' => 2 ],
        [ 'original' => '註解禮盒', 'translated' => 'Gift<!-- note --> Box', 'status' => 2 ],
        [ 'original' => '實體標籤禮盒', 'translated' => '&lt;em&gt;Big&lt;/em&gt; Box', 'status' => 2 ],
        [ 'original' => '預計 3 月中出貨', 'translated' => 'Ships mid-March', 'status' => 2 ],
        [ 'original' => 'Tom&#039;s 款 &amp; 禮盒約 2 週出貨', 'translated' => 'Tom&#039;s set &amp; box <b>ships</b> in &lt;2 weeks', 'status' => 2 ],
        [ 'original' => '四月出貨', 'translated' => 'Ships in April', 'status' => 1 ],
        [ 'original' => '相似出貨說明', 'translated' => 'Similar note', 'status' => 3 ],
        [ 'original' => '金卡會員', 'translated' => 'Gold member', 'status' => 2 ],
        [ 'original' => '口味：草莓', 'translated' => 'Flavor: Strawberry', 'status' => 1 ],
        [ 'original' => '附贈手寫卡片', 'translated' => 'Free handwritten card', 'status' => 2 ],
        [ 'original' => 'Tom&#039;s 卡片 &amp; 緞帶', 'translated' => 'Tom&#039;s card &amp; <i>ribbon</i>', 'status' => 2 ],
        [ 'original' => '台新銀行', 'translated' => 'Taishin Bank', 'status' => 1 ],
        [ 'original' => '台北車站門市', 'translated' => 'Taipei Station store', 'status' => 2 ],
        [ 'original' => '相似選項', 'translated' => 'Similar option', 'status' => 3 ],
        [ 'original' => '花語 &amp; 三件組（耳環＋項鍊）', 'translated' => 'Flower &amp; Trio Set', 'status' => 2 ],
        [ 'original' => '花語', 'translated' => 'Flower', 'status' => 2 ],
        [ 'original' => '使用手冊.pdf', 'translated' => 'User manual.pdf', 'status' => 1 ],
    ];
}

function ystp_e_run( string $text, string $context = 'product_name', string $locale = 'en_US', int $order_id = 0 ) {
    return apply_filters( 'ys_ec_email_store_text', $text, $context, $locale, $order_id );
}

/* ═════════════ A. TranslatePress 沒有啟用 ═════════════ */

echo "\n== A. TranslatePress 沒有啟用 ==\n";
ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
t( 'TranslatePress 不可用：原樣回傳、不查資料庫', '經典禮盒' === ystp_e_run( '經典禮盒' ) && [] === $wpdb->queries, implode( "\n", $wpdb->queries ) );

/* TranslatePress 外殼替身（執行到這裡才宣告） */
if ( ! class_exists( 'TRP_Translate_Press', false ) ) {
    class TRP_Translate_Press {
        public static $instance = null;
        public array $components = [];
        public static function get_trp_instance() { return self::$instance; }
        public function get_component( $name ) { return $this->components[ $name ] ?? null; }
    }
}

/* ═════════════ B. 掛上濾器、查到譯文 ═════════════ */

echo "\n== B. 掛上濾器、查到譯文 ==\n";
ystp_e_reset();
$hooks = $GLOBALS['ystp_e_filters']['ys_ec_email_store_text'] ?? [];
t( '掛在 ys_ec_email_store_text（優先序 10、收 4 個參數）', 1 === count( $hooks ) && 10 === $hooks[0][1] && 4 === $hooks[0][2] );
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
t( '商品名有人工核可的譯文：回譯文', 'Classic Gift Box' === ystp_e_run( '經典禮盒' ) );
t( '機器翻譯的譯文也用（狀態 1）', 'Black Tea Box' === ystp_e_run( '紅茶禮盒' ) );
t( '付款方式名稱：回譯文', 'Credit card' === ystp_e_run( '信用卡', 'payment_method_title' ) );
t( '運送方式名稱：回譯文', 'T-cat home delivery' === ystp_e_run( '黑貓宅急便', 'shipping_method_title' ) );
t( '含撇號與 & 的商品名以頁面上的寫法（esc_html）查到，譯文的實體解回一般字元', "Tom's Gift Box & Card" === ystp_e_run( "Tom's 禮盒 & 卡片" ), (string) ystp_e_run( "Tom's 禮盒 & 卡片" ) );
t( '查詢都經過 $wpdb->prepare()', [] === $wpdb->raw, implode( "\n", $wpdb->raw ) );
$sql = implode( "\n", array_filter( $wpdb->queries, static fn( $q ) => false !== strpos( $q, 'original IN' ) ) );
t( '字串表查詢帶狀態條件（1、2）與「譯文不是空字串」', false !== strpos( $sql, 'status IN ( 1, 2 )' ) && false !== strpos( $sql, "translated <> ''" ), $sql );
t( '原文裡的撇號經 prepare() 跳脫，不直接拼進 SQL', false !== strpos( $sql, "Tom\\'s" ) && false === strpos( $sql, "'Tom's" ), $sql );

/* ═════════════ B2. 預計出貨說明（preorder_display_text） ═════════════ */

echo "\n== B2. 商品的預計出貨說明（context preorder_display_text，查法同商品名） ==\n";
ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
$got = ystp_e_run( '預計 3 月中出貨', 'preorder_display_text' );
t( '預計出貨說明有人工核可的譯文：回譯文', 'Ships mid-March' === $got, var_export( $got, true ) );
$got = ystp_e_run( "Tom's 款 & 禮盒約 2 週出貨", 'preorder_display_text' );
t( '含撇號與 & 的說明以頁面上的寫法（esc_html）查到，譯文的實體解回、標籤拿掉、< 照留', "Tom's set & box ships in <2 weeks" === $got, var_export( $got, true ) );
t( '說明的機器翻譯也用（狀態 1）', 'Ships in April' === ystp_e_run( '四月出貨', 'preorder_display_text' ) );
t( '說明是相似字串（狀態 3）：不用、原樣回傳', '相似出貨說明' === ystp_e_run( '相似出貨說明', 'preorder_display_text' ) );
t( '說明沒有譯文：原樣回傳', '沒有譯文的說明' === ystp_e_run( '沒有譯文的說明', 'preorder_display_text' ) );
t( '說明的前後空白：以去掉空白的原文查到', 'Ships mid-March' === ystp_e_run( " 預計 3 月中出貨\n", 'preorder_display_text' ) );
t( '說明大小寫不同的原文不算：原樣回傳', 'Gift Set' === ystp_e_run( 'Gift Set', 'preorder_display_text' ) );
t( '預設語言的說明：原樣回傳、不查字串表', '預計 3 月中出貨' === ystp_e_run( '預計 3 月中出貨', 'preorder_display_text', 'zh_TW' ) );
// 同一張訂單先查說明時的預取，見 H 段（要先載入訂單模型）

/* ═════════════ B3. 其他店家文字、下載檔名 ═════════════ */

echo "\n== B3. 其他店家文字的 context（查法同商品名）、下載檔名不翻 ==\n";
t( '會處理的 context：YS CART 送來的清單去掉 download_filename', [ 'product_name', 'payment_method_title', 'shipping_method_title', 'preorder_display_text', 'tier_name', 'item_option', 'gift_note', 'bank_name', 'pickup_store', 'discount_name' ] === YSTPAddonsEmailStoreText::CONTEXTS, json_encode( YSTPAddonsEmailStoreText::CONTEXTS ) );
ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
$ystp_e_ctx = [
    [ 'tier_name', '金卡會員', 'Gold member' ],
    [ 'item_option', '口味：草莓', 'Flavor: Strawberry' ],
    [ 'gift_note', '附贈手寫卡片', 'Free handwritten card' ],
    [ 'bank_name', '台新銀行', 'Taishin Bank' ],
    [ 'pickup_store', '台北車站門市', 'Taipei Station store' ],
    [ 'discount_name', '花語 & 三件組（耳環＋項鍊）', 'Flower & Trio Set' ],
];
foreach ( $ystp_e_ctx as [ $ystp_e_c, $ystp_e_src, $ystp_e_want ] ) {
    $got = ystp_e_run( $ystp_e_src, $ystp_e_c );
    t( $ystp_e_c . '：回譯文', $ystp_e_want === $got, var_export( $got, true ) );
}
$got = ystp_e_run( "Tom's 卡片 & 緞帶", 'gift_note' );
t( 'gift_note 含撇號與 &：以頁面上的寫法（esc_html）查到，譯文的實體解回、標籤拿掉', "Tom's card & ribbon" === $got, var_export( $got, true ) );
t( 'item_option 是相似字串（狀態 3）：不用、原樣回傳', '相似選項' === ystp_e_run( '相似選項', 'item_option' ) );
t( 'bank_name 沒有譯文：原樣回傳', '無此銀行' === ystp_e_run( '無此銀行', 'bank_name' ) );
t( 'pickup_store 大小寫不同的原文不算：原樣回傳', 'Gift Set' === ystp_e_run( 'Gift Set', 'pickup_store' ) );
t( 'tier_name 的語言是預設語言：原樣回傳', '金卡會員' === ystp_e_run( '金卡會員', 'tier_name', 'zh_TW' ) );

ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
$got = ystp_e_run( '使用手冊.pdf', 'download_filename' );
t( 'download_filename（下載檔名）：字串表有譯文也原樣回傳、不查資料庫', '使用手冊.pdf' === $got && [] === $wpdb->queries, var_export( $got, true ) . "\n" . implode( "\n", $wpdb->queries ) );

/* ═════════════ C. 沒有譯文、狀態不符、比對要逐字相同 ═════════════ */

echo "\n== C. 沒有可用的譯文時原樣回傳 ==\n";
ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
t( '字串表沒有這筆：原樣回傳', '無此商品' === ystp_e_run( '無此商品' ) );
t( '尚未翻譯（狀態 0、譯文空白）：原樣回傳', '未翻譯禮盒' === ystp_e_run( '未翻譯禮盒' ) );
t( '狀態 0 但譯文欄有字：不用、原樣回傳', '待翻譯禮盒' === ystp_e_run( '待翻譯禮盒' ) );
t( '相似字串（狀態 3）：不用、原樣回傳', '相似禮盒' === ystp_e_run( '相似禮盒' ) );
t( '譯文只有空白：原樣回傳', '空白禮盒' === ystp_e_run( '空白禮盒' ) );
t( '資料表比對不分大小寫，但大小寫不同的原文不算：原樣回傳', 'Gift Set' === ystp_e_run( 'Gift Set' ), (string) ystp_e_run( 'Gift Set' ) );
t( '前後空白：以去掉空白的原文查到', 'Classic Gift Box' === ystp_e_run( "  經典禮盒 \n" ) );

/* ═════════════ D. 譯文的 HTML ═════════════ */

echo "\n== D. 回傳純文字 ==\n";
ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
$got = ystp_e_run( '標籤禮盒' );
t( '譯文的 HTML 標籤拿掉（script 連內容一起拿掉）', 'Tag Box' === $got, (string) $got );
$got = ystp_e_run( '實體禮盒' );
t( '譯文的實體解回一般字元，解回後出現的標籤也拿掉', 'Entity Box "Gift"' === $got, (string) $got );
t( '回傳值不含 < >', false === strpbrk( (string) ystp_e_run( '標籤禮盒' ) . ystp_e_run( '實體禮盒' ), '<>' ) );
t( '譯文拿掉標籤後是空的：原樣回傳', '只有標籤' === ystp_e_run( '只有標籤' ) );

// 譯文裡的 < 不是標籤開頭時照留（實體解回後的 <5cm、<3 不可被當成標籤截斷）
$got = ystp_e_run( '小於五公分盒' );
t( '譯文 Box &lt;5cm：回 Box <5cm（不截斷）', 'Box <5cm' === $got, var_export( $got, true ) );
$got = ystp_e_run( '愛心禮盒' );
t( '譯文 I &lt;3 Tea Box：回 I <3 Tea Box（不截斷）', 'I <3 Tea Box' === $got, var_export( $got, true ) );
$got = ystp_e_run( '空格小於' );
t( '譯文 Size &lt; 5cm：回 Size < 5cm', 'Size < 5cm' === $got, var_export( $got, true ) );
$got = ystp_e_run( '原樣小於' );
t( '譯文本來就是 a < b > c（不是標籤）：照留', 'a < b > c' === $got, var_export( $got, true ) );
$got = ystp_e_run( '註解禮盒' );
t( '譯文裡的 HTML 註解拿掉', 'Gift Box' === $got, var_export( $got, true ) );
$got = ystp_e_run( '實體標籤禮盒' );
t( '實體解回後是 <em>…</em> 標籤：拿掉標籤、留文字', 'Big Box' === $got, var_export( $got, true ) );

/** 每種譯文各放一筆字串表、各查一次，回傳 [ 譯文 => 結果 ] */
function ystp_e_plain_cases( array $translations ): array {
    global $wpdb;
    ystp_e_reset();
    $rows = [];
    $i    = 0;
    foreach ( $translations as $tr ) {
        $rows[] = [ 'original' => '純文字情境' . ( ++$i ), 'translated' => $tr, 'status' => 2 ];
    }
    $wpdb->tables[ YSTP_E_TABLE ] = $rows;
    $out = [];
    $i   = 0;
    foreach ( $translations as $tr ) {
        $out[ $tr ] = ystp_e_run( '純文字情境' . ( ++$i ) );
    }
    return $out;
}

// 不是標籤的 < 照留；標籤、script、style 拿掉
$ystp_e_keep = [
    '1&lt;x&lt;2 set'                          => '1<x<2 set',
    '&lt;中文&gt; Box'                         => '<中文> Box',
    'Tom &lt;3 &amp; Jerry&gt;'                => 'Tom <3 & Jerry>',
    'a &lt;/ b'                                => 'a </ b',
    '&lt;script&gt;alert(1)&lt;/script&gt;Box' => 'Box',
    '<SCRIPT>alert(1)</SCRIPT>Box'             => 'Box',
    "<b\nclass='x'>Box</b>"                    => 'Box',
    'A<br/>B'                                  => 'AB',
    '<style>p{color:red}</style>Box'           => 'Box',
    '<em>Big</em> &lt;5cm'                     => 'Big <5cm',
    '<script>x</script>1<script>y</script>2'   => '12',
];
/* 拆開或巢狀的標籤要反覆拿到沒有為止；<!…>、處理指令（< 問號 … 問號 >）、屬性值裡有 > 的標籤也要認得 */
$ystp_e_strip = [
    '<scr<script>ipt>Box'          => 'Box',
    '<scr<scr<script>ipt>ipt>Box'  => 'Box',
    '<a title="x>y">Box</a>'       => 'Box',
    "<a title='x>y'>Box</a>"       => 'Box',
    '<!DOCTYPE html>Box'           => 'Box',
    '<?php echo 1; ?>Box'          => 'Box',
    '<![CDATA[x]]>Box'             => 'Box',
    '&lt;!DOCTYPE html&gt;Box'     => 'Box',
    '&lt;a href="x>y"&gt;Box&lt;/a&gt;' => 'Box',
];
foreach ( [ $ystp_e_keep, $ystp_e_strip ] as $ystp_e_set ) {
    $ystp_e_got = ystp_e_plain_cases( array_keys( $ystp_e_set ) );
    foreach ( $ystp_e_set as $tr => $want ) {
        t( '譯文 ' . str_replace( "\n", '\n', $tr ) . ' → ' . $want, $want === $ystp_e_got[ $tr ], 'got=' . var_export( $ystp_e_got[ $tr ], true ) );
    }
}
/* 寫法不完整的情況：結果不剩任何完整的標籤形狀（<字母…>、</字母…>、<!…>、處理指令、註解） */
$ystp_e_odd = [ 'Size &lt;M&gt; Box', 'x&lt;y and y&gt;z', '<!-- open Box', '<script>alert(1)', '&amp;lt;b&amp;gt;Box', '<a title="x>y"', '<<b>b>Box' ];
$ystp_e_got = ystp_e_plain_cases( $ystp_e_odd );
$ystp_e_bad = [];
foreach ( $ystp_e_got as $tr => $got ) {
    if ( ! is_string( $got ) || 1 === preg_match( '@<!--.*?-->|<![^<>]*>|<\?.*?\?>|</?[A-Za-z](?:[^<>"\']|"[^"]*"|\'[^\']*\')*>@s', $got ) ) {
        $ystp_e_bad[] = $tr . ' => ' . var_export( $got, true );
    }
}
t( '寫法不完整的譯文：回傳值不剩完整的標籤形狀', [] === $ystp_e_bad, implode( "\n      ", $ystp_e_bad ) );

/* ═════════════ E. 語言與 TranslatePress 設定 ═════════════ */

echo "\n== E. 語言對不到、表不存在 ==\n";
ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
t( '語言不是 TranslatePress 的翻譯語言（fr_FR）：原樣回傳、不查資料庫', '經典禮盒' === ystp_e_run( '經典禮盒', 'product_name', 'fr_FR' ) && [] === $wpdb->queries );
t( '語言是預設語言（zh_TW）：原樣回傳、不查資料庫', '經典禮盒' === ystp_e_run( '經典禮盒', 'product_name', 'zh_TW' ) && [] === $wpdb->queries );
t( '語言大小寫不同（en_us）：對不到，原樣回傳', '經典禮盒' === ystp_e_run( '經典禮盒', 'product_name', 'en_us' ) && [] === $wpdb->queries );
t( '語言空白或不是字串：原樣回傳', '經典禮盒' === ystp_e_run( '經典禮盒', 'product_name', '' ) && '經典禮盒' === apply_filters( 'ys_ec_email_store_text', '經典禮盒', 'product_name', null, 0 ) );
t( '語言夾帶 SQL：對不到翻譯語言，原樣回傳、不查資料庫', '經典禮盒' === ystp_e_run( '經典禮盒', 'product_name', "en_US` WHERE 1=1 -- " ) && [] === $wpdb->queries );
t( '翻譯語言的字串表不存在（ja）：原樣回傳', '經典禮盒' === ystp_e_run( '經典禮盒', 'product_name', 'ja' ) );
ystp_e_run( '紅茶禮盒', 'product_name', 'ja' );
t( '表不存在：同一個請求只查一次 SHOW TABLES、不查字串表', 1 === $wpdb->show_tables() && 0 === $wpdb->dictionary_queries(), implode( "\n", $wpdb->queries ) );

ystp_e_reset( [ 'default-language' => 'zh_TW', 'translation-languages' => 'en_US' ] );
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
t( 'translation-languages 不是陣列：原樣回傳', '經典禮盒' === ystp_e_run( '經典禮盒' ) && [] === $wpdb->queries );
ystp_e_reset( [ 'translation-languages' => [ 'zh_TW', 'en_US' ] ] );
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
t( '沒有預設語言設定：原樣回傳', '經典禮盒' === ystp_e_run( '經典禮盒' ) && [] === $wpdb->queries );

ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
TRP_Translate_Press::$instance->components['query']->invalid = true;
t( 'TranslatePress 回「語言碼無效」：原樣回傳、不查資料庫', '經典禮盒' === ystp_e_run( '經典禮盒' ) && [] === $wpdb->queries );

ystp_e_reset( null, false );
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
t( '取不到 TranslatePress 的查詢元件：以 前綴＋trp_dictionary_＋預設語言＋語言 組表名，查到譯文', 'Classic Gift Box' === ystp_e_run( '經典禮盒' ) );

ystp_e_reset();
TRP_Translate_Press::$instance->components['query']->machine = 11;
TRP_Translate_Press::$instance->components['query']->human   = 12;
$wpdb->tables[ YSTP_E_TABLE ] = [ [ 'original' => '經典禮盒', 'translated' => 'Classic Gift Box', 'status' => 12 ], [ 'original' => '紅茶禮盒', 'translated' => 'Black Tea Box', 'status' => 2 ] ];
t( '狀態值取自 TranslatePress 的查詢元件', 'Classic Gift Box' === ystp_e_run( '經典禮盒' ) && '紅茶禮盒' === ystp_e_run( '紅茶禮盒' ) );

/* ═════════════ F. 其他 $context 與輸入 ═════════════ */

echo "\n== F. 其他 context 與輸入 ==\n";
ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
t( '不認得的 context：原樣回傳、不查資料庫', '經典禮盒' === ystp_e_run( '經典禮盒', 'email_subject' ) && [] === $wpdb->queries );
t( '不是字串的 $text：原樣回傳', null === apply_filters( 'ys_ec_email_store_text', null, 'product_name', 'en_US', 0 )
    && [ 'x' ] === apply_filters( 'ys_ec_email_store_text', [ 'x' ], 'product_name', 'en_US', 0 ) && [] === $wpdb->queries );
t( '空白字串：原樣回傳、不查資料庫', '  ' === ystp_e_run( '  ' ) && [] === $wpdb->queries );

/* ═════════════ G. 出錯時 ═════════════ */

echo "\n== G. 出錯時回原值 ==\n";
ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
ystp_e_run( '經典禮盒', 'payment_method_title' ); // 先確認表存在
$wpdb->mode = 'null';
t( '字串表查詢失敗（get_results 回 null）：原樣回傳', '烏龍茶' === ystp_e_run( '烏龍茶', 'payment_method_title' ) );
$wpdb->mode = 'ok';
t( '查詢失敗那次不記成「沒有譯文」：下一次照查到譯文', 'Oolong Tea' === ystp_e_run( '烏龍茶', 'payment_method_title' ) );
ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
$wpdb->mode = 'throw';
$got = 'not-run';
try {
    $got = ystp_e_run( '經典禮盒' );
} catch ( Throwable $e ) {
    $got = 'thrown: ' . $e->getMessage();
}
t( '$wpdb 丟例外：原樣回傳、不往外丟', '經典禮盒' === $got, (string) $got );

/* ═════════════ H. 同一封信多個商品只查一次 ═════════════ */

echo "\n== H. 同一封信多個商品只查一次 ==\n";

if ( '' !== $ystp_e_core ) {
    $ystp_e_version = '';
    $ystp_e_main    = (string) @file_get_contents( $ystp_e_core . '/ys-cart.php' );
    if ( preg_match( "/define\\(\\s*'YS_ECOMMERCE_VERSION',\\s*'([^']+)'/", $ystp_e_main, $m ) ) {
        $ystp_e_version = $m[1];
    }
    echo "INFO: 核心匯出 {$ystp_e_core}，YS_ECOMMERCE_VERSION={$ystp_e_version}\n";
    $ystp_e_calls = 0;
    $ystp_e_iter  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $ystp_e_core . '/src', FilesystemIterator::SKIP_DOTS ) );
    foreach ( $ystp_e_iter as $file ) {
        if ( '.php' === substr( (string) $file, -4 ) ) {
            $ystp_e_calls += substr_count( (string) file_get_contents( (string) $file ), "'ys_ec_email_store_text'" );
        }
    }
    echo 'INFO: 核心 src 裡 ys_ec_email_store_text 出現 ' . $ystp_e_calls . " 次\n";
    $ystp_e_model = $ystp_e_core . '/src/Models/YSOrder.php';
    t( '核心匯出有訂單模型 src/Models/YSOrder.php', is_file( $ystp_e_model ) );
    if ( is_file( $ystp_e_model ) ) {
        require_once $ystp_e_model;
    }
    t( '核心的 YSOrder::get_items() 存在（本外掛用它取同一張訂單的商品名）', method_exists( 'YangSheep\\Ecommerce\\Models\\YSOrder', 'get_items' ) );
} else {
    echo "INFO: 沒給 --core，用訂單模型替身\n";
    eval( 'namespace YangSheep\\Ecommerce\\Models; class YSOrder { public static function get_items( int $order_id ): array { global $wpdb; return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ys_ec_order_items WHERE order_id = %d ORDER BY id ASC", $order_id ) ) ?: []; } }' );
}

/** 訂單項目（YS CART order_items 的欄位：product_title、product_name、variant_label） */
function ystp_e_item( int $id, string $title, ?string $name = null, string $variant = '' ): object {
    return (object) [ 'id' => $id, 'order_id' => 12, 'product_title' => $title, 'product_name' => $name ?? $title, 'variant_label' => $variant, 'quantity' => 1 ];
}

ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
$wpdb->order_items[12]        = [ ystp_e_item( 1, '經典禮盒' ), ystp_e_item( 2, '紅茶禮盒', null, '大盒' ), ystp_e_item( 3, "Tom's 禮盒 & 卡片" ), ystp_e_item( 4, '無此商品' ) ];
$a = ystp_e_run( '經典禮盒', 'product_name', 'en_US', 12 );
$after_first = $wpdb->dictionary_queries();
$b = ystp_e_run( '紅茶禮盒', 'product_name', 'en_US', 12 );
$v = ystp_e_run( '大盒', 'product_name', 'en_US', 12 );
$c = ystp_e_run( "Tom's 禮盒 & 卡片", 'product_name', 'en_US', 12 );
$d = ystp_e_run( '無此商品', 'product_name', 'en_US', 12 );
t( '四個商品與規格名稱各自回譯文（沒有譯文的原樣）', 'Classic Gift Box' === $a && 'Black Tea Box' === $b && 'Large' === $v && "Tom's Gift Box & Card" === $c && '無此商品' === $d, json_encode( [ $a, $b, $v, $c, $d ], JSON_UNESCAPED_UNICODE ) );
t( '第一個商品就把整張訂單的商品名一起查（字串表查詢 1 次）', 1 === $after_first, "after_first={$after_first}" );
t( '同一張訂單其餘商品與規格名稱（YS CART 以 product_name 送來）不再查字串表（共 1 次）', 1 === $wpdb->dictionary_queries(), implode( "\n", $wpdb->queries ) );
$items_reads = count( array_filter( $wpdb->queries, static fn( $q ) => false !== strpos( $q, 'ys_ec_order_items' ) ) );
t( '訂單項目只讀一次', 1 === $items_reads, "reads={$items_reads}" );
$e = ystp_e_run( '信用卡', 'payment_method_title', 'en_US', 12 );
t( '付款方式名稱不在預取裡：另查一次', 'Credit card' === $e && 2 === $wpdb->dictionary_queries() );
ystp_e_run( '信用卡', 'payment_method_title', 'en_US', 12 );
ystp_e_run( '經典禮盒', 'product_name', 'en_US', 12 );
t( '查過的字同一個請求內不再查', 2 === $wpdb->dictionary_queries() );
t( 'SHOW TABLES 只查一次', 1 === $wpdb->show_tables() );

ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
$wpdb->order_items[12]        = [ ystp_e_item( 1, '經典禮盒' ) ];
t( '訂單 ID 是 0：不讀訂單項目，只查這一句', 'Black Tea Box' === ystp_e_run( '紅茶禮盒', 'product_name', 'en_US', 0 )
    && 0 === count( array_filter( $wpdb->queries, static fn( $q ) => false !== strpos( $q, 'ys_ec_order_items' ) ) ) );
t( '訂單項目裡沒有這個商品名：照查到這一句', 'Oolong Tea' === ystp_e_run( '烏龍茶', 'product_name', 'en_US', 12 ) );

ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
$wpdb->order_items[55]        = [ ystp_e_item( 1, '經典禮盒' ), ystp_e_item( 2, '紅茶禮盒', null, '大盒' ) ];
$got = [
    ystp_e_run( '預計 3 月中出貨', 'preorder_display_text', 'en_US', 55 ),
    ystp_e_run( '經典禮盒', 'product_name', 'en_US', 55 ),
    ystp_e_run( '紅茶禮盒', 'product_name', 'en_US', 55 ),
    ystp_e_run( '大盒', 'product_name', 'en_US', 55 ),
];
t( '同一張訂單先查預計出貨說明：比照商品名把整張訂單的商品名與規格名稱一起查（之後不再查，共 1 次）', [ 'Ships mid-March', 'Classic Gift Box', 'Black Tea Box', 'Large' ] === $got && 1 === $wpdb->dictionary_queries(), json_encode( $got, JSON_UNESCAPED_UNICODE ) . ' queries=' . $wpdb->dictionary_queries() );
$items_reads = count( array_filter( $wpdb->queries, static fn( $q ) => false !== strpos( $q, 'ys_ec_order_items' ) ) );
t( '先查說明時訂單項目也只讀一次', 1 === $items_reads, "reads={$items_reads}" );

ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
$wpdb->order_items[56]        = [ ystp_e_item( 1, '經典禮盒' ), ystp_e_item( 2, '紅茶禮盒' ) ];
$got = [];
foreach ( [ [ '金卡會員', 'tier_name' ], [ '口味：草莓', 'item_option' ], [ '附贈手寫卡片', 'gift_note' ], [ '台新銀行', 'bank_name' ], [ '台北車站門市', 'pickup_store' ] ] as [ $ystp_e_src, $ystp_e_c ] ) {
    $got[] = ystp_e_run( $ystp_e_src, $ystp_e_c, 'en_US', 56 );
}
$items_reads = count( array_filter( $wpdb->queries, static fn( $q ) => false !== strpos( $q, 'ys_ec_order_items' ) ) );
t( '其他店家文字帶訂單 ID：不讀訂單項目、不一起查商品名，每段各查一次（共 5 次）', [ 'Gold member', 'Flavor: Strawberry', 'Free handwritten card', 'Taishin Bank', 'Taipei Station store' ] === $got && 0 === $items_reads && 5 === $wpdb->dictionary_queries(), json_encode( $got, JSON_UNESCAPED_UNICODE ) . " reads={$items_reads} queries=" . $wpdb->dictionary_queries() );

ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
$wpdb->order_items[30]        = [];
for ( $i = 1; $i <= 150; $i++ ) {
    $wpdb->order_items[30][] = ystp_e_item( $i, '商品 ' . $i );
}
$wpdb->order_items[30][] = ystp_e_item( 151, '經典禮盒' );
$first = ystp_e_run( '商品 1', 'product_name', 'en_US', 30 );
$n     = $wpdb->dictionary_queries();
$last  = ystp_e_run( '經典禮盒', 'product_name', 'en_US', 30 );
t( '一張訂單 151 個商品名：分兩批查（每批最多 100 個），之後不再查', '商品 1' === $first && 'Classic Gift Box' === $last && 2 === $n && 2 === $wpdb->dictionary_queries(), "n={$n} total=" . $wpdb->dictionary_queries() );

/* ═════════════ H2. 品項表的組合標頭 ═════════════ */

echo "\n== H2. 品項表的組合標頭：名稱和商品名用同一筆譯文 ==\n";
/** 帶組合快照的訂單項目（meta.combo，YS CART 下單時寫的） */
$ystp_e_combo = static function ( int $id, string $title, string $combo, bool $json = true ): object {
    $meta = [ 'combo' => [ 'key' => 'k' . $id, 'title' => $combo ] ];
    return (object) ( [ 'meta' => $json ? json_encode( $meta ) : $meta ] + (array) ystp_e_item( $id, $title ) );
};
$ystp_e_line  = static fn( string $text ): string => '<br><span style="font-size:13px;color:#64748b;">' . $text . '</span>';
$ystp_e_mail  = static fn( string $message, $to = 'guest@example.test' ): string => apply_filters( 'wp_mail', [ 'to' => $to, 'subject' => 's', 'message' => $message ] )['message'];
ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
$wpdb->order_items[90]        = [ $ystp_e_combo( 1, '經典禮盒', '花語 & 三件組（耳環＋項鍊）' ), $ystp_e_combo( 2, '紅茶禮盒', '花語', false ), $ystp_e_combo( 3, '烏龍茶', '沒有譯文的組' ), ystp_e_item( 4, '無此商品' ) ];
ystp_e_run( '經典禮盒', 'product_name', 'en_US', 90 );
t( '組合名稱和商品名一起查（字串表仍是 1 次）', 1 === $wpdb->dictionary_queries(), implode( "\n", $wpdb->queries ) );
foreach ( [
    '固定套組'             => [ '[Bundle] 花語 &amp; 三件組（耳環＋項鍊） × 1 set · Bundle price $1,800 (save $200)', '[Bundle] Flower &amp; Trio Set × 1 set · Bundle price $1,800 (save $200)' ],
    '一起購買、好幾組'     => [ '[Buy together] 花語 × 12 sets · Bundle price $1,800 (save $200)', '[Buy together] Flower × 12 sets · Bundle price $1,800 (save $200)' ],
    '連動組合'             => [ '[Linked set] 花語 · Save $200', '[Linked set] Flower · Save $200' ],
    '沒有金額'             => [ '[Bundle] 花語 × 1 set', '[Bundle] Flower × 1 set' ],
    '沒有譯文的照原字'     => [ '[Bundle] 沒有譯文的組 × 1 set', '[Bundle] 沒有譯文的組 × 1 set' ],
    '名稱只對到前半段的不動' => [ '[Bundle] 花語六件組 × 1 set', '[Bundle] 花語六件組 × 1 set' ],
    '不是標頭的同樣幾個字不動' => [ '花語 × 1 set', '花語 × 1 set' ],
] as $ystp_e_name => [ $ystp_e_src, $ystp_e_want ] ) {
    $got = $ystp_e_mail( $ystp_e_line( $ystp_e_src ) );
    t( $ystp_e_name, $ystp_e_line( $ystp_e_want ) === $got, $got );
}
t( '寄信時不再查資料庫', 1 === $wpdb->dictionary_queries() );
$ystp_e_zh = $ystp_e_line( '【套組】花語 × 1 組　套組價 $1,800（省 $200）' );
t( '中文信不動', $ystp_e_zh === $ystp_e_mail( $ystp_e_zh ) );
t( '沒有內容的信、參數不是陣列：原樣', [ 'to' => 'a' ] === apply_filters( 'wp_mail', [ 'to' => 'a' ] ) && null === apply_filters( 'wp_mail', null ) );
ystp_e_reset();
$wpdb->tables[ YSTP_E_TABLE ] = ystp_e_dictionary();
$ystp_e_en = $ystp_e_line( '[Bundle] 花語 × 1 set' );
t( '這個請求沒有查過英文訂單信的商品名：原樣、不查資料庫', $ystp_e_en === $ystp_e_mail( $ystp_e_en ) && [] === $wpdb->queries );

/* ═════════════ H3. 口味明細與附贈 ═════════════ */

echo "\n== H3. 口味明細與附贈：和頁面上同一套拆法（YS CART 自選口味） ==\n";
/** 兩包內建英文都啟用；字串表加上口味、附贈品項與單位 */
$ystp_e_flavor = static function (): void {
    global $wpdb;
    ystp_e_reset();
    \YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks::reset();
    add_filter( 'ys_tp_builtin_packs', static fn( $packs ) => array_map( static fn( $pack ) => [ 'active' => true ] + $pack, $packs ) );
    $wpdb->tables[ YSTP_E_TABLE ] = array_merge( ystp_e_dictionary(), array_map( static fn( $pair ) => [ 'original' => $pair[0], 'translated' => $pair[1], 'status' => 2 ], [
        [ '130g 杯裝', '130g cup' ], [ '原味', 'Plain' ], [ '藍莓', 'Blueberry' ], [ '芒果 &amp; 椰子', 'Mango &amp; Coconut' ], [ '保冷袋', 'Cooler bag' ], [ '個', 'pc' ],
    ] ) );
};
$ystp_e_flavor();
$wpdb->order_items[91] = [ (object) [ 'id' => 1, 'product_title' => '水果六入', 'variant_label' => '', 'meta' => '{"options":[{"label":"130g 杯裝","value":"原味 ×2、藍莓 ×2"},{"label":"附贈","value":"保冷袋 ×1 個"}]}' ] ];
$ystp_e_before         = serialize( $wpdb->order_items );
foreach ( [
    '尺寸（標籤）'                 => [ '130g 杯裝', '130g cup' ],
    '口味明細'                     => [ '原味 ×2、藍莓 ×2、芒果 & 椰子 ×2', 'Plain × 2, Blueberry × 2, Mango & Coconut × 2' ],
    '一種口味'                     => [ '藍莓 ×6', 'Blueberry × 6' ],
    '附贈（標籤）'                 => [ '附贈', 'Bonus items' ],
    '附贈品項'                     => [ '保冷袋 ×1 個', 'Cooler bag × 1 pc' ],
    '有一種口味沒有譯文：整段照原文' => [ '原味 ×2、沒有譯文的口味 ×1', '原味 ×2、沒有譯文的口味 ×1' ],
    '顧客自己填的字：照原文'       => [ '送給王小明', '送給王小明' ],
    '本來就是英文的字：照原文'     => [ 'Plain ×2', 'Plain ×2' ],
] as $ystp_e_name => [ $ystp_e_src, $ystp_e_want ] ) {
    $got = ystp_e_run( $ystp_e_src, 'item_option', 'en_US', 91 );
    t( $ystp_e_name, $ystp_e_want === $got, var_export( $got, true ) );
}
$ystp_e_count = $wpdb->dictionary_queries();
ystp_e_run( '原味 ×2、藍莓 ×2、芒果 & 椰子 ×2', 'item_option', 'en_US', 91 );
t( '同一段再出現一次：不再查資料庫', $ystp_e_count === $wpdb->dictionary_queries() );
t( '只有選項列這樣拆：商品名剛好同樣幾個字時照字串表', '原味 ×2' === ystp_e_run( '原味 ×2', 'product_name' ) && '附贈' === ystp_e_run( '附贈', 'gift_note' ) );
t( '訂單項目不變；只讀不寫資料庫', $ystp_e_before === serialize( $wpdb->order_items ) && [] === preg_grep( '/^\s*(?:SELECT|SHOW)\b/', $wpdb->queries, PREG_GREP_INVERT ), implode( "\n", $wpdb->queries ) );
$ystp_e_zh = $ystp_e_line( '130g 杯裝：原味 ×2、藍莓 ×2' ) . $ystp_e_line( '附贈：保冷袋 ×1 個' ) . $ystp_e_line( '【套組】花語 × 1 組　套組價 $1,800（省 $200）' ) . $ystp_e_line( '套組優惠：花語' );
t( '同一個請求接著寄的中文信：一個字都不變', $ystp_e_zh === $ystp_e_mail( $ystp_e_zh ) );
$ystp_e_flavor();
$ystp_e_same = [];
foreach ( YSTPAddonsEmailStoreText::CONTEXTS as $ystp_e_c ) {
    foreach ( [ '原味 ×2、藍莓 ×2', '附贈', '保冷袋 ×1 個', '花語' ] as $ystp_e_src ) {
        $ystp_e_same[] = $ystp_e_src === ystp_e_run( $ystp_e_src, $ystp_e_c, 'zh_TW', 91 );
    }
}
t( '訂單語言是中文：每一種店家文字都原樣、不查資料庫', ! in_array( false, $ystp_e_same, true ) && [] === $wpdb->queries );
$wpdb->tables['wp_trp_dictionary_zh_tw_ja'] = [ [ 'original' => '原味', 'translated' => 'プレーン', 'status' => 2 ] ];
t( '沒有內建譯文的語言（ja）：整段照原文', '原味 ×2' === ystp_e_run( '原味 ×2', 'item_option', 'ja' ) );
\YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks::reset();

/* ═════════════ I. 請求內快取接近上限 ═════════════ */

echo "\n== I. 請求內快取接近上限（500 筆） ==\n";
ystp_e_reset();
$ystp_e_rows = ystp_e_dictionary();
for ( $i = 1; $i <= 600; $i++ ) {
    $ystp_e_rows[] = [ 'original' => '品項' . $i, 'translated' => 'Item ' . $i, 'status' => 2 ];
}
$ystp_e_rows[]                = [ 'original' => '新品甲', 'translated' => 'New A', 'status' => 2 ];
$ystp_e_rows[]                = [ 'original' => '新品乙', 'translated' => 'New B', 'status' => 2 ];
$wpdb->tables[ YSTP_E_TABLE ] = $ystp_e_rows;
// 先查經典禮盒（付款方式名稱，不預取），再查 498 個不同的字：快取到 499 筆
$ystp_e_first = ystp_e_run( '經典禮盒', 'payment_method_title' );
for ( $i = 1; $i <= 498; $i++ ) {
    ystp_e_run( '品項' . $i, 'payment_method_title' );
}
$ystp_e_before = $wpdb->dictionary_queries();
// 新訂單：經典禮盒（已在快取）＋兩個新商品（預取時是新的字）→ 超過 500 筆，快取清空重來
$wpdb->order_items[77] = [ ystp_e_item( 1, '經典禮盒' ), ystp_e_item( 2, '新品甲' ), ystp_e_item( 3, '新品乙', null, '大盒' ) ];
$ystp_e_got            = [
    ystp_e_run( '經典禮盒', 'product_name', 'en_US', 77 ),
    ystp_e_run( '新品甲', 'product_name', 'en_US', 77 ),
    ystp_e_run( '新品乙', 'product_name', 'en_US', 77 ),
    ystp_e_run( '大盒', 'product_name', 'en_US', 77 ),
];
t( '快取到 499 筆前的字照回譯文', 'Classic Gift Box' === $ystp_e_first );
t( '清空快取那一次：新訂單的商品名與規格名稱全部拿到譯文（含原本已在快取裡的經典禮盒）', [ 'Classic Gift Box', 'New A', 'New B', 'Large' ] === $ystp_e_got, json_encode( $ystp_e_got, JSON_UNESCAPED_UNICODE ) );
t( '新訂單只多查 1 次字串表（清空後這次要用的字一起重查）', 1 === $wpdb->dictionary_queries() - $ystp_e_before, 'delta=' . ( $wpdb->dictionary_queries() - $ystp_e_before ) );

/* ═════════════ J. 兩種語言的快取互相隔離 ═════════════ */

echo "\n== J. 兩種語言的快取互相隔離 ==\n";
ystp_e_reset( [
    'default-language'      => 'zh_TW',
    'translation-languages' => [ 'zh_TW', 'en_US', 'en_GB' ],
    'publish-languages'     => [ 'zh_TW', 'en_US', 'en_GB' ],
] );
$wpdb->tables[ YSTP_E_TABLE ]                    = [
    [ 'original' => '經典禮盒', 'translated' => 'Classic Gift Box', 'status' => 2 ],
    [ 'original' => '紅茶禮盒', 'translated' => 'Black Tea Box', 'status' => 2 ],
    [ 'original' => '信用卡', 'translated' => 'Credit card', 'status' => 2 ],
];
$wpdb->tables['wp_trp_dictionary_zh_tw_en_gb'] = [
    [ 'original' => '經典禮盒', 'translated' => 'Classic Gift Box (UK)', 'status' => 2 ],
    [ 'original' => '紅茶禮盒', 'translated' => 'Black Tea Box (UK)', 'status' => 2 ],
];
$wpdb->order_items[1] = [ ystp_e_item( 1, '經典禮盒' ), ystp_e_item( 2, '紅茶禮盒' ) ];
$ystp_e_lang          = [
    ystp_e_run( '經典禮盒', 'product_name', 'en_US', 1 ),
    ystp_e_run( '紅茶禮盒', 'product_name', 'en_US', 1 ),
    ystp_e_run( '經典禮盒', 'product_name', 'en_GB', 1 ),
    ystp_e_run( '紅茶禮盒', 'product_name', 'en_GB', 1 ),
    ystp_e_run( '經典禮盒', 'product_name', 'en_US', 2 ),
    ystp_e_run( '信用卡', 'payment_method_title', 'en_US', 1 ),
    ystp_e_run( '信用卡', 'payment_method_title', 'en_GB', 1 ),
];
t( 'en_US／en_GB 各回自己字串表的譯文，不會用到另一種語言的快取', [ 'Classic Gift Box', 'Black Tea Box', 'Classic Gift Box (UK)', 'Black Tea Box (UK)', 'Classic Gift Box', 'Credit card', '信用卡' ] === $ystp_e_lang, json_encode( $ystp_e_lang, JSON_UNESCAPED_UNICODE ) );
$ystp_e_by_table = [
    'us' => count( array_filter( $wpdb->queries, static fn( $q ) => false !== strpos( $q, 'FROM `wp_trp_dictionary_zh_tw_en_us`' ) ) ),
    'gb' => count( array_filter( $wpdb->queries, static fn( $q ) => false !== strpos( $q, 'FROM `wp_trp_dictionary_zh_tw_en_gb`' ) ) ),
];
t( '同一張訂單在兩種語言各預取一次（en_US 2 次：訂單＋付款方式；en_GB 2 次）', [ 'us' => 2, 'gb' => 2 ] === $ystp_e_by_table, json_encode( $ystp_e_by_table ) );

echo "\nRESULT: {$GLOBALS['ystp_e_pass']} passed, {$GLOBALS['ystp_e_fail']} failed\n";
exit( $GLOBALS['ystp_e_fail'] > 0 ? 1 : 0 );
