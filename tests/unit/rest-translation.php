<?php
/**
 * YS CART 商店 REST 回應翻譯 — 單元測試（不需 WordPress）
 *
 * 第一部分（一律執行）：以 TranslatePress 替身驗證 YSTPAddonsRestTranslation
 * - 只處理 ys-ecommerce-headless/v1 下 cart、checkout 開頭的路由；其他命名空間、admin 路由不動
 * - 只翻白名單欄位（html、*_html、addon_offers、message、*_message、*_notice、*_sentence、
 *   cart_notices 清單、texts 對照表）；金額、ID、網址、nonce、代碼、選項值、顧客資料不動
 * - 名稱欄位只認從回應最外層算起的 data.items.*.title、data.items.*.variant_label、data.partitions.*.title、
 *   data.totals.breakdown.*.title（購物車頁折扣列的活動名）：送翻前比照 YS CART 模板以 esc_html() 轉成頁面上的寫法，
 *   有譯文才換、解回實體；沒有譯文逐字原樣；其他位置的 title、name、option_lines 不動
 * - 組合小字 data.items.*.combo_note（只認這條完整路徑）當文字欄位翻
 * - 預設語言、TranslatePress 不可用、濾器關閉時回傳原陣列且不呼叫 TranslatePress
 * - 網址前綴語言，或請求帶 trp-form-language（TranslatePress 表單語言參數）
 * - 翻譯出錯（丟例外、回非字串、回空字串、標記拆不回）時回原字串，不擋請求
 * - 一次請求只呼叫一次 translate_page()（字串去重後合併），拆不回才逐欄位
 * - 物件（{}）維持物件；純文字欄位的譯文解回 HTML 實體
 * - 物件只進入 meta.mini_cart_preorder.lines（從回應最外層算起的完整路徑；購物車行 key => 預購件數句）：
 *   只翻直接的字串值，鍵、順序、型別不變，原物件不被改寫；已是目標語言或字典沒有譯文的句子原樣保留；
 *   其他位置的 mini_cart_preorder.lines 與其他物件不進入
 *
 * 第二部分（找得到 TranslatePress 原始碼時執行）：載入真正的 TRP_Translation_Render::translate_page()、
 * TRP_Url_Converter 與 simple_html_dom，字典查詢用替身，驗證：
 * - 在 rest_pre_echo_response 內確實翻譯，合併內容能逐欄位拆回
 * - 字典只查一次（一次請求一次查詢）
 * - 同一份內容在 rest_post_dispatch 內呼叫 translate_page() 不會翻（掛錯濾器就無效）
 * - 名稱欄位與迷你購物車首次渲染（模板片段交給 translate_page() 當頁面翻）查同一筆字串表、顯示同一句
 * - 字串表沒有譯文的訊息（如「已加入購物車。」）回原文並交給 TranslatePress 寫入字串表；有譯文就翻
 *
 * 執行：
 *   php tests/unit/rest-translation.php [--tp=/path/to/translatepress-multilingual]
 * 未指定 --tp 時依序找：環境變數 YS_TP_TRANSLATEPRESS_DIR → 與本外掛同層的 translatepress-multilingual。
 * 找不到 TranslatePress 時第二部分標示 SKIP。
 *
 * 結束碼：0 全部通過；1 有失敗。
 */

// 只准命令列執行（避免被當成網頁直接存取）
if ( 'cli' !== PHP_SAPI ) {
    exit;
}

error_reporting( E_ALL );

/* ───────────── 找 TranslatePress（第二部分用） ───────────── */

$ystp_r_tp_dir = '';
foreach ( array_slice( $argv ?? [], 1 ) as $ystp_r_arg ) {
    if ( 0 === strpos( $ystp_r_arg, '--tp=' ) ) {
        $ystp_r_tp_dir = substr( $ystp_r_arg, 5 );
    }
}
if ( '' === $ystp_r_tp_dir && getenv( 'YS_TP_TRANSLATEPRESS_DIR' ) ) {
    $ystp_r_tp_dir = (string) getenv( 'YS_TP_TRANSLATEPRESS_DIR' );
}
if ( '' === $ystp_r_tp_dir ) {
    $ystp_r_tp_dir = dirname( __DIR__, 3 ) . '/translatepress-multilingual';
}
$ystp_r_tp_dir = rtrim( str_replace( '\\', '/', $ystp_r_tp_dir ), '/' );
$ystp_r_has_tp = is_file( $ystp_r_tp_dir . '/includes/class-translation-render.php' );

/*
 * --core=：YS CART 匯出目錄。讀 ys-cart.php 的版本定義 YS_ECOMMERCE_VERSION（本外掛依此決定是否改用 Gettext 譯文），
 * 並從該版 src 找出以 __() 等函式（網域 ys-cart）輸出的字句，模擬 TranslatePress 的 Gettext 字串表。
 * 沒給時不定義 YS_ECOMMERCE_VERSION（等同 YS CART 3.0.5.x 以前：只查一般字串）。
 * --core-version=：改用這個版號定義 YS_ECOMMERCE_VERSION（例 3.0.6-rc，驗證帶後綴的版號），字句仍取自 --core。
 */
$ystp_r_core_dir      = '';
$ystp_r_core_version  = '';
$ystp_r_core_override = '';
$ystp_r_core_gettext  = [];
foreach ( array_slice( $argv ?? [], 1 ) as $ystp_r_arg ) {
    if ( 0 === strpos( $ystp_r_arg, '--core=' ) ) {
        $ystp_r_core_dir = rtrim( str_replace( '\\', '/', substr( $ystp_r_arg, 7 ) ), '/' );
    }
    if ( 0 === strpos( $ystp_r_arg, '--core-version=' ) ) {
        $ystp_r_core_override = substr( $ystp_r_arg, 15 );
    }
}
if ( '' !== $ystp_r_core_dir ) {
    if ( ! is_file( $ystp_r_core_dir . '/ys-cart.php' ) ) {
        echo "FAIL: --core 指定的目錄沒有 ys-cart.php：{$ystp_r_core_dir}\n";
        exit( 1 );
    }
    if ( preg_match( "/define\\(\\s*'YS_ECOMMERCE_VERSION',\\s*'([^']+)'\\s*\\)/", (string) file_get_contents( $ystp_r_core_dir . '/ys-cart.php' ), $ystp_r_m ) ) {
        $ystp_r_core_version = '' !== $ystp_r_core_override ? $ystp_r_core_override : $ystp_r_m[1];
        define( 'YS_ECOMMERCE_VERSION', $ystp_r_core_version );
    }
    $ystp_r_iter = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $ystp_r_core_dir . '/src', FilesystemIterator::SKIP_DOTS ) );
    foreach ( $ystp_r_iter as $ystp_r_file ) {
        if ( '.php' !== substr( (string) $ystp_r_file, -4 ) ) {
            continue;
        }
        preg_match_all( "/\\b(?:__|esc_html__|esc_attr__|_e|esc_html_e|esc_attr_e)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'ys-cart'\\s*\\)/", (string) file_get_contents( (string) $ystp_r_file ), $ystp_r_m );
        foreach ( $ystp_r_m[1] as $ystp_r_s ) {
            $ystp_r_core_gettext[ str_replace( [ "\\'", '\\\\' ], [ "'", '\\' ], $ystp_r_s ) ] = true;
        }
    }
}

/* ───────────── 常數 ───────────── */

define( 'ABSPATH', rtrim( str_replace( '\\', '/', sys_get_temp_dir() ), '/' ) . '/ystp-unit-no-such-root/' );
define( 'WP_HOME', 'https://example.test' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
$_SERVER['HTTPS'] = 'on';

/* ───────────── 最小 WordPress 替身 ───────────── */

$GLOBALS['ystp_r_filters']    = [];
$GLOBALS['ystp_r_cache']      = [];
$GLOBALS['ystp_r_transients'] = [];
$GLOBALS['ystp_r_options']    = [];
$GLOBALS['wp_current_filter'] = [];

function add_filter( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['ystp_r_filters'][ $tag ][ $priority ][] = [ $cb, (int) $accepted_args ];
    return true;
}
function add_action( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
    return add_filter( $tag, $cb, $priority, $accepted_args );
}
function remove_filter( $tag, $cb, $priority = 10 ) {
    if ( empty( $GLOBALS['ystp_r_filters'][ $tag ][ $priority ] ) ) {
        return false;
    }
    foreach ( $GLOBALS['ystp_r_filters'][ $tag ][ $priority ] as $i => [ $registered ] ) {
        if ( $registered === $cb ) {
            unset( $GLOBALS['ystp_r_filters'][ $tag ][ $priority ][ $i ] );
            return true;
        }
    }
    return false;
}
/** 與 WordPress 相同：執行期間把濾器名稱放上 $wp_current_filter，current_filter() 才讀得到 */
function apply_filters( $tag, $value, ...$rest ) {
    $GLOBALS['wp_current_filter'][] = $tag;
    try {
        if ( empty( $GLOBALS['ystp_r_filters'][ $tag ] ) ) {
            return $value;
        }
        $by_priority = $GLOBALS['ystp_r_filters'][ $tag ];
        ksort( $by_priority );
        foreach ( $by_priority as $callbacks ) {
            foreach ( $callbacks as [ $cb, $accepted ] ) {
                $args  = array_slice( array_merge( [ $value ], $rest ), 0, max( 1, $accepted ) );
                $value = call_user_func_array( $cb, $args );
            }
        }
        return $value;
    } finally {
        array_pop( $GLOBALS['wp_current_filter'] );
    }
}
function do_action( $tag, ...$args ) {
    apply_filters( $tag, $args[0] ?? null, ...array_slice( $args, 1 ) );
}
function current_filter() {
    $stack = $GLOBALS['wp_current_filter'];
    return empty( $stack ) ? false : end( $stack );
}
function add_shortcode( $tag, $cb ) {}
function __return_false() { return false; }
function __return_true() { return true; }
function is_admin() { return false; }
function is_multisite() { return false; }
function is_feed() { return false; }
function get_current_blog_id() { return 1; }
function did_action( $tag ) { return 1; }
function wp_allowed_protocols() {
    return [ 'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs', 'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn' ];
}
function current_user_can( $cap ) { return false; }
function get_locale() { return 'zh_TW'; }
function get_option( $name, $default = false ) {
    return $GLOBALS['ystp_r_options'][ $name ] ?? $default;
}
function home_url( $path = '' ) { return WP_HOME . ( '' === $path ? '' : '/' . ltrim( (string) $path, '/' ) ); }
function admin_url( $path = '' ) { return WP_HOME . '/wp-admin/' . ltrim( (string) $path, '/' ); }
function wp_login_url() { return WP_HOME . '/wp-login.php'; }
function plugins_url( $path = '' ) { return WP_HOME . '/wp-content/plugins/' . ltrim( (string) $path, '/' ); }
/** TranslatePress 在非預設語言把 home_url 加上語言前綴，REST 根網址因此帶 /en/ */
function get_rest_url() {
    global $TRP_LANGUAGE;
    $settings = $GLOBALS['ystp_r_options']['trp_settings'] ?? [];
    $slug     = $settings['url-slugs'][ $TRP_LANGUAGE ] ?? '';
    $default  = $settings['default-language'] ?? '';
    return WP_HOME . ( ( '' !== $slug && $TRP_LANGUAGE !== $default ) ? '/' . $slug : '' ) . '/wp-json/';
}
function get_permalink() { return WP_HOME . '/'; }
function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function esc_url_raw( $url, $protocols = null ) {
    return preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\\x80-\\xff]|i', '', str_replace( ' ', '%20', trim( (string) $url ) ) );
}
function esc_url( $url ) {
    return str_replace( [ '&', "'" ], [ '&#038;', '&#039;' ], esc_url_raw( $url ) );
}
function wp_strip_all_tags( $text, $remove_breaks = false ) {
    $text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
    $text = strip_tags( $text );
    if ( $remove_breaks ) {
        $text = preg_replace( '/[\r\n\t ]+/', ' ', $text );
    }
    return trim( $text );
}
function wp_doing_ajax() { return false; }
function is_customize_preview() { return false; }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
/** 與 WordPress 相同：結果經過 esc_html 濾器（參數：跳脫後、原字串） */
function esc_html( $s ) { return apply_filters( 'esc_html', htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ), $s ); }
/** 與 wp_kses_normalize_entities 相同的重點：單獨的 & 轉成 &amp;，已是實體者不動 */
function wp_kses_post( $s ) {
    return preg_replace( '/&(?![a-zA-Z][a-zA-Z0-9]*;|#[0-9]+;|#x[0-9a-fA-F]+;)/', '&amp;', (string) $s );
}
function __( $s, $d = 'default' ) { return $s; }
function esc_attr__( $s, $d = 'default' ) { return esc_attr( $s ); }
function esc_html__( $s, $d = 'default' ) { return esc_html( $s ); }
function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
    $k = $group . '|' . $key;
    if ( array_key_exists( $k, $GLOBALS['ystp_r_cache'] ) ) {
        $found = true;
        return $GLOBALS['ystp_r_cache'][ $k ];
    }
    $found = false;
    return false;
}
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
    $GLOBALS['ystp_r_cache'][ $group . '|' . $key ] = $data;
    return true;
}
function get_transient( $k ) { return $GLOBALS['ystp_r_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $e = 0 ) { $GLOBALS['ystp_r_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['ystp_r_transients'][ $k ] ); return true; }

/** WP_REST_Request 替身：只提供本外掛會用到的方法 */
class WP_REST_Request {
    private string $method;
    private string $route;
    private array $params;
    public function __construct( string $method = 'GET', string $route = '', array $params = [] ) {
        $this->method = $method;
        $this->route  = $route;
        $this->params = $params;
    }
    public function get_method() { return $this->method; }
    public function get_route() { return $this->route; }
    public function get_param( $key ) { return $this->params[ $key ] ?? null; }
}

/* ───────────── TranslatePress 外殼替身 ───────────── */

class TRP_Translate_Press {
    public static $instance = null;
    public array $components = [];
    public int $component_calls = 0;
    public static function get_trp_instance() { return self::$instance; }
    public function get_component( $name ) {
        $this->component_calls++;
        return $this->components[ $name ] ?? null;
    }
}
class TRP_Translation_Manager {
    public static function strip_gettext_tags( $s ) { return $s; }
}

/**
 * 網址轉換器替身：比照 TranslatePress get_lang_from_url_string()（class-url-converter.php），
 * 網址路徑第一段對到某語言的 slug、且該語言已發佈，就回該語言；否則 null。與「預設語言也加子目錄」設定無關。
 */
class YSTP_R_FakeUrlConverter {
    public int $calls = 0;
    public bool $throw = false;
    public function get_lang_from_url_string( $url = null ) {
        $this->calls++;
        if ( $this->throw ) {
            throw new RuntimeException( 'url converter failed' );
        }
        $settings = $GLOBALS['ystp_r_options']['trp_settings'] ?? [];
        $path     = (string) parse_url( null === $url ? (string) ( $_SERVER['REQUEST_URI'] ?? '' ) : (string) $url, PHP_URL_PATH );
        $first    = explode( '/', ltrim( $path, '/' ) )[0];
        $code     = array_search( $first, (array) ( $settings['url-slugs'] ?? [] ), true );
        return ( is_string( $code ) && in_array( $code, (array) ( $settings['publish-languages'] ?? [] ), true ) ) ? $code : null;
    }
}

/**
 * translate_page() 替身
 *
 * 與 TranslatePress 相同：目前濾器不是 rest_pre_echo_response 時，REST 內容原樣回傳（class-translation-render.php 第 569 行）；
 * 預設語言不翻。其餘依字典把中文換成英文（最長字串優先）。可切換故障模式。
 */
class YSTP_R_FakeRender {
    public int $calls = 0;
    /** @var string[] */
    public array $inputs = [];
    /** ok | throw | throw_first | nonstring | drop_markers_first | empty | attrs */
    public string $mode = 'ok';
    /** @var array<string, array<string,string>> */
    public array $dict = [];
    /** @var array<int, string> 每次呼叫當下的 $TRP_LANGUAGE */
    public array $languages_seen = [];

    public function translate_page( $output ) {
        global $TRP_LANGUAGE;
        $this->calls++;
        $this->inputs[]         = $output;
        $this->languages_seen[] = (string) $TRP_LANGUAGE;
        if ( 'rest_pre_echo_response' !== current_filter() ) {
            return $output;
        }
        $settings = $GLOBALS['ystp_r_options']['trp_settings'] ?? [];
        if ( $TRP_LANGUAGE === ( $settings['default-language'] ?? '' ) ) {
            return $output;
        }
        switch ( $this->mode ) {
            case 'throw':
                throw new RuntimeException( 'translate failed' );
            case 'throw_first':
                if ( 1 === $this->calls ) {
                    throw new RuntimeException( 'translate failed' );
                }
                break;
            case 'nonstring':
                return null;
            case 'empty':
                return '';
            case 'drop_markers_first':
                if ( 1 === $this->calls ) {
                    return strip_tags( strtr( $output, $this->dict[ $TRP_LANGUAGE ] ?? [] ), '<div><span><p><a><h3>' );
                }
                break;
            case 'attrs':
                // 模擬 TranslatePress 在外層加屬性、改用單引號
                $output = preg_replace( '/<ystp-rest-seg data-ystp-seg="(\d+)">/', "<ystp-rest-seg data-no-translation=\"\" data-trp-gettext data-ystp-seg='$1'>", $output );
                break;
        }
        return strtr( $output, $this->dict[ $TRP_LANGUAGE ] ?? [] );
    }
}

/* ───────────── 載入本外掛 ───────────── */

$GLOBALS['ystp_r_plugin_src'] = str_replace( '\\', '/', dirname( __DIR__, 2 ) . '/src/' );
spl_autoload_register( static function ( $class ) {
    $prefix = 'YangSheep\\TPAddons\\';
    if ( 0 !== strncmp( $prefix, $class, strlen( $prefix ) ) ) {
        return;
    }
    $file = $GLOBALS['ystp_r_plugin_src'] . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
    if ( is_file( $file ) ) {
        require_once $file;
    }
} );

use YangSheep\TPAddons\Support\YSTPAddonsTP;

const YSTP_R_CLASS = 'YangSheep\\TPAddons\\Support\\YSTPAddonsRestTranslation';

/* 本外掛程式碼發出的 PHP 警告／注意一律算失敗 */
$GLOBALS['ystp_r_notices'] = [];
set_error_handler( static function ( $errno, $errstr, $errfile, $errline ) {
    $file = str_replace( '\\', '/', (string) $errfile );
    if ( 0 === strpos( $file, $GLOBALS['ystp_r_plugin_src'] ) || false !== strpos( $file, '/tests/unit/rest-translation.php' ) ) {
        $GLOBALS['ystp_r_notices'][] = "{$errstr} @ {$file}:{$errline}";
    }
    return true;
} );

/* ───────────── 測試工具 ───────────── */

$GLOBALS['ystp_r_pass'] = 0;
$GLOBALS['ystp_r_fail'] = 0;

function t( string $name, bool $ok, string $detail = '' ): void {
    echo ( $ok ? 'PASS' : 'FAIL ***' ) . "  {$name}\n";
    if ( ! $ok && '' !== $detail ) {
        echo '        ' . str_replace( "\n", "\n        ", $detail ) . "\n";
    }
    $ok ? $GLOBALS['ystp_r_pass']++ : $GLOBALS['ystp_r_fail']++;
}

function ystp_r_json( $v ): string {
    return (string) json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
}

/** 兩份回應逐字相同（含 {} 與 [] 的差別） */
function ystp_r_same( $a, $b ): bool {
    return ystp_r_json( $a ) === ystp_r_json( $b );
}

function ystp_r_diff( $got, $want ): string {
    $g = explode( "\n", ystp_r_json( $got ) );
    $w = explode( "\n", ystp_r_json( $want ) );
    $out = [];
    $n   = max( count( $g ), count( $w ) );
    for ( $i = 0; $i < $n; $i++ ) {
        if ( ( $g[ $i ] ?? '' ) !== ( $w[ $i ] ?? '' ) ) {
            $out[] = '行 ' . ( $i + 1 ) . "\n  實際：" . trim( $g[ $i ] ?? '' ) . "\n  應為：" . trim( $w[ $i ] ?? '' );
            if ( count( $out ) >= 6 ) {
                break;
            }
        }
    }
    return implode( "\n", $out );
}

function ystp_r_settings( array $over = [] ): array {
    return array_merge( [
        'default-language'                     => 'zh_TW',
        'publish-languages'                    => [ 'zh_TW', 'en_US' ],
        'translation-languages'                => [ 'zh_TW', 'en_US', 'ja' ],
        'url-slugs'                            => [ 'zh_TW' => 'zh', 'en_US' => 'en', 'ja' => 'ja' ],
        'add-subdirectory-to-default-language' => 'no',
        'force-language-to-custom-links'       => 'yes',
        'native_or_english_name'               => 'native_name',
    ], $over );
}

const YSTP_R_DICT_EN = [
    '訂單摘要'                       => 'Order summary',
    '商品小計'                       => 'Item subtotal',
    '運費'                           => 'Shipping',
    '免運費'                         => 'Free shipping',
    '現貨與預購件數以下單當下為準'   => 'In-stock and pre-order quantities are confirmed when you place the order',
    '分期預估'                       => 'Installment estimate',
    '此付款方式目前無法使用'         => 'This payment method is not available right now',
    '會先刷 NT$1 驗證卡片，隨即退款' => 'We charge NT$1 to verify the card and refund it right away',
    '本單沒有可折抵的商品金額。'     => 'Nothing on this order can be paid with store credit.',
    '已達免運門檻'                   => 'You have unlocked free shipping',
    '已移除優惠券'                   => 'The coupon was removed',
    '購物車已更新'                   => 'Your cart was updated',
    '請重新整理'                     => 'Please refresh the page',
    '條款與細則'                     => 'Terms &amp; Conditions',
    '試用 7 天'                      => '7-day trial',
    '付款方式'                       => 'Payment method',
    '小計'                           => 'Subtotal',
    '庫存不足'                       => 'Out of stock',
    '預購 1 件（以下單當下為準）'    => '1 item on pre-order (confirmed when you place the order)',
    '預購 3 件（以下單當下為準）'    => '3 items on pre-order (confirmed when you place the order)',
    '預購 4 件（以下單當下為準）'    => '4 items on pre-order &amp; confirmed when you place the order',
    // 名稱：字串表的原文是頁面上的寫法（esc_html 之後），所以含 ' 與 & 的商品名以 &#039;、&amp; 為鍵
    '經典禮盒'                       => 'Classic Gift Box',
    '紅色 / L'                       => 'Red / L',
    '一般商品'                       => 'Regular items',
    '冷凍'                           => 'Frozen',
    'Tom&#039;s 禮盒 &amp; 卡片'     => 'Tom&#039;s Gift Box &amp; Card',
    // 折扣列的活動名（YSDiscountEngine 明細的 title）與組合小字（YSComboLineNote）
    '夏季特賣'                       => 'Summer sale',
    '會員等級折扣'                   => 'Member tier discount',
    '優惠券：SAVE10'                 => 'Coupon: SAVE10',
    'Tom&#039;s 夏季 &amp; 秋季特賣' => 'Tom&#039;s Summer &amp; Autumn Sale',
    '優惠促銷：夏季特賣'             => 'Promotion: Summer sale',
    '套組內'                         => 'Kit item',
    '連動配件'                       => 'Linked accessory',
    // 核心字面字串（YSCartHandler）
    '已加入購物車。'                 => 'Added to cart.',
    '優惠碼無效或已停用。'           => 'This coupon code is invalid or no longer active.',
];

/** 商品名含撇號與 &：REST 的原值、頁面上的寫法（esc_html）、譯文解回實體後 */
const YSTP_R_NAME_RAW  = "Tom's 禮盒 & 卡片";
const YSTP_R_NAME_HTML = 'Tom&#039;s 禮盒 &amp; 卡片';
const YSTP_R_NAME_EN   = "Tom's Gift Box & Card";
/** 字典沒有譯文的商品名（含撇號、雙引號、角括號、&） */
const YSTP_R_NAME_NONE = 'Amy\'s "Best" <Set> & Co 禮盒';
/** 字典沒有譯文、原值本身含實體的商品名 */
const YSTP_R_NAME_ENTITY = 'A &amp; B\'s 禮盒';
/** 活動名含撇號與 &：REST 的原值、頁面上的寫法（esc_html）、譯文解回實體後 */
const YSTP_R_PROMO_RAW  = "Tom's 夏季 & 秋季特賣";
const YSTP_R_PROMO_HTML = 'Tom&#039;s 夏季 &amp; 秋季特賣';
const YSTP_R_PROMO_EN   = "Tom's Summer & Autumn Sale";

/** 迷你購物車預購件數句（YS CART YSPreorderStorefront::mini_cart_counts() 的預設句型） */
const YSTP_R_PRE1_ZH = '預購 1 件（以下單當下為準）';
const YSTP_R_PRE1_EN = '1 item on pre-order (confirmed when you place the order)';
const YSTP_R_PRE3_ZH = '預購 3 件（以下單當下為準）';
const YSTP_R_PRE3_EN = '3 items on pre-order (confirmed when you place the order)';
/** 字典譯文含 &amp;（TranslatePress 存譯文時會把 & 寫成 &amp;） */
const YSTP_R_PRE4_ZH = '預購 4 件（以下單當下為準）';
const YSTP_R_PRE4_EN = '4 items on pre-order & confirmed when you place the order';
/** 字典沒有譯文的中文句 */
const YSTP_R_PRE2_ZH = '預購 2 件（以下單當下為準）';
/** 站方以 ys_ec_preorder_counts_text 濾器在英文頁直接回英文的句子（字典沒有這句） */
const YSTP_R_PRE_EN_SITE    = 'Pre-order: 1 item will ship as pre-order (confirmed when you place the order)';
const YSTP_R_PRE_EN_SPECIAL = "Pre-order: 2 items won't ship until they're back & confirmed";

/** 模擬一次新的 REST 請求（TranslatePress 已依網址決定 $TRP_LANGUAGE） */
function ystp_r_request( array $settings, string $lang, string $uri ): YSTP_R_FakeRender {
    global $TRP_LANGUAGE;
    $GLOBALS['ystp_r_options']['trp_settings'] = $settings;
    $GLOBALS['ystp_r_cache']                   = [];
    $GLOBALS['ystp_r_filters']                 = [];
    $GLOBALS['ystp_r_transients']              = [];
    $GLOBALS['wp_current_filter']              = [];
    $TRP_LANGUAGE                              = $lang;
    $_SERVER['REQUEST_URI']                    = $uri;

    $render       = new YSTP_R_FakeRender();
    $render->dict = [ 'en_US' => YSTP_R_DICT_EN, 'ja' => [ '運費' => '送料' ] ];

    $trp                                   = new TRP_Translate_Press();
    $trp->components['translation_render'] = $render;
    $trp->components['url_converter']      = new YSTP_R_FakeUrlConverter();
    TRP_Translate_Press::$instance         = $trp;
    ystp_r_reset_tp_cache();

    $class = YSTP_R_CLASS;
    if ( class_exists( $class ) ) {
        ( new $class() )->boot();
    }
    return $render;
}

function ystp_r_reset_tp_cache(): void {
    $r = new ReflectionClass( YSTPAddonsTP::class );
    $r->getProperty( 'trp' )->setValue( null, null );
    $r->getProperty( 'components' )->setValue( null, [] );
}

/** 依 WP_REST_Server::serve_request 的順序：rest_post_dispatch 之後、輸出前跑 rest_pre_echo_response */
function ystp_r_echo( array $payload, string $route, string $method = 'POST', array $params = [] ) {
    $request = new WP_REST_Request( $method, $route, $params );
    $server  = new stdClass();
    return apply_filters( 'rest_pre_echo_response', $payload, $server, $request );
}

/* ───────────── 回應形狀（依 YS CART 3.0.6 盤點） ───────────── */

function ystp_r_review_payload(): array {
    return [
        'success' => true,
        'code'    => 'checkout_review',
        'message' => '',
        'data'    => [
            'subtotal'                  => 1200,
            'shipping'                  => 60,
            'total'                     => 1260,
            'credit_cap'                => 100,
            'html'                      => '<div class="ys-ec-order-review"><h3>訂單摘要</h3><div class="row"><span>商品小計</span><span class="amount">NT$ 1,200</span></div><div class="row"><span>運費</span><span>免運費</span></div><p class="ys-ec-preorder-note">現貨與預購件數以下單當下為準</p><p>分期預估</p><a href="https://example.test/cart/">購物車</a></div>',
            'partition_context'         => [ 'partition_key' => 'ambient', 'title' => '常溫' ],
            'payment_methods'           => [ [ 'id' => 'ys_ecpay', 'title' => '信用卡', 'description' => '付款方式' ] ],
            'payment_unavailable'       => [ 'reason' => 'no_payment_method', 'message' => '此付款方式目前無法使用' ],
            'card_binding_verification' => [ 'amount' => 1, 'message' => '會先刷 NT$1 驗證卡片，隨即退款' ],
            'credit_display'            => [ 'balance_text' => 'NT$ 500', 'reason' => 'no_eligible_amount', 'minimum' => 0, 'message' => '本單沒有可折抵的商品金額。' ],
            'discount_notices'          => [ [ 'type' => 'free_shipping', 'message' => '已達免運門檻' ], [ 'type' => 'free_shipping_layer', 'message' => '已達免運門檻' ] ],
            'coupon_adjustment'         => [ 'status' => 'removed', 'code' => 'SAVE10', 'reason_code' => 'not_eligible', 'message' => '已移除優惠券' ],
            'cart_notices'              => [ '購物車已更新', '請重新整理' ],
            'notices'                   => [ 'stock_changed', 'coupon_removed' ],
            'coupon_read_notice'        => '條款與細則',
            'gift_line_issues'          => new stdClass(),
            'shipping_method_prices'    => [ 'home' => 60, 'cvs' => 0 ],
            'checkout_url'              => 'https://example.test/checkout/',
            'nonce'                     => 'a1b2c3d4e5',
            'cart_generation'           => 7,
            'maintenance'               => [ 'active' => false, 'message' => '' ],
        ],
        'meta'    => [ 'timestamp' => 1766100000 ],
    ];
}

function ystp_r_review_expected(): array {
    $e                                              = ystp_r_review_payload();
    $e['data']['html']                              = strtr( $e['data']['html'], YSTP_R_DICT_EN );
    $e['data']['payment_unavailable']['message']    = 'This payment method is not available right now';
    $e['data']['card_binding_verification']['message'] = 'We charge NT$1 to verify the card and refund it right away';
    $e['data']['credit_display']['message']         = 'Nothing on this order can be paid with store credit.';
    $e['data']['discount_notices'][0]['message']    = 'You have unlocked free shipping';
    $e['data']['discount_notices'][1]['message']    = 'You have unlocked free shipping'; // 同一句出現兩次，只送一次
    $e['data']['coupon_adjustment']['message']      = 'The coupon was removed';
    $e['data']['cart_notices']                      = [ 'Your cart was updated', 'Please refresh the page' ];
    $e['data']['coupon_read_notice']                = 'Terms & Conditions'; // 純文字欄位：實體解回
    return $e;
}

function ystp_r_cart_payload(): array {
    return [
        'success' => true,
        'code'    => 'cart_snapshot',
        'message' => '',
        'data'    => [
            // 購物車行（YS CART YSCartHandler::add_item() 寫入的欄位＋YSCartController::items_with_trial_sentences()），鍵是購物車行 key
            'items'            => [
                'a1b2' => [
                    'product_id'      => 101,
                    'variant_id'      => 7,
                    'title'           => '經典禮盒',
                    'variant_label'   => '紅色 / L',
                    'sku'             => 'GB-01',
                    'price'           => 180.0,
                    'original_price'  => 200.0,
                    'qty'             => 1,
                    'image'           => 'https://example.test/wp-content/uploads/gift-box.jpg',
                    'is_subscription' => false,
                    'trial_sentence'  => '試用 7 天',
                    'option_lines'    => [ '刻字：生日快樂' ],
                    'combo_note'      => '套組內',
                ],
            ],
            // 合計（YSCartHandler::calculate_totals()）：breakdown 是折扣引擎的明細，購物車頁折扣列讀 title
            'totals'           => [
                'subtotal'        => 180.0,
                'discount'        => 18.0,
                'discount_total'  => 18.0,
                'auto_discount'   => 18.0,
                'coupon_discount' => 0.0,
                'tier_discount'   => 0.0,
                'total'           => 162.0,
                'item_count'      => 1,
                'breakdown'       => [
                    [ 'discount_id' => 12, 'title' => '夏季特賣', 'type' => 'percentage', 'amount' => 18.0, 'level' => 'product' ],
                ],
            ],
            'partitions'       => [
                [ 'partition_key' => 'default', 'title' => '一般商品', 'quantity' => 1, 'totals' => [ 'subtotal' => 180.0, 'discount_total' => 0.0, 'total' => 180.0, 'item_count' => 1 ], 'selected' => true, 'state' => 'active_eligible', 'allowed_safe_actions' => [ 'read', 'add', 'remove' ], 'deferred_sources' => [] ],
            ],
            'partition_policy' => [ 'key' => 'default', 'active' => false ],
            'gift_line_issues' => new stdClass(),
        ],
        'meta'    => [
            'cart_count'           => 1,
            'promotion_hint'       => [ 'met' => false, 'remaining' => 300, 'message' => '已達免運門檻' ],
            'timestamp'            => 1766100000,
            'cart_scope'           => 'default',
            'partition_navigation' => [ 'surface' => 'mini_cart', 'html' => '<nav><a href="https://example.test/cart/">小計</a></nav>' ],
            'mini_cart_footer'     => [ 'surface' => 'mini_cart', 'html' => '<div class="foot">運費</div>' ],
            'mini_cart_preorder'   => [ 'surface' => 'mini_cart', 'lines' => (object) [ 0 => YSTP_R_PRE1_ZH, 3 => YSTP_R_PRE3_ZH ] ],
            'cart_page'            => [ 'surface' => 'cart', 'items_html' => '<tr><td>小計</td></tr>', 'thresholds_html' => '<p>已達免運門檻</p>' ],
            'addon_offers'         => '<section><h3>付款方式</h3></section>',
            'addon_offer_styles'   => '.ys-ec-addon::after{content:"運費"}',
        ],
    ];
}

function ystp_r_cart_expected(): array {
    $e                                            = ystp_r_cart_payload();
    $e['data']['items']['a1b2']['title']          = 'Classic Gift Box';
    $e['data']['items']['a1b2']['variant_label']  = 'Red / L';
    $e['data']['items']['a1b2']['trial_sentence'] = '7-day trial';
    $e['data']['items']['a1b2']['combo_note']     = 'Kit item';
    $e['data']['totals']['breakdown'][0]['title'] = 'Summer sale';
    $e['data']['partitions'][0]['title']          = 'Regular items';
    $e['meta']['promotion_hint']['message']       = 'You have unlocked free shipping';
    $e['meta']['partition_navigation']['html']    = '<nav><a href="https://example.test/cart/">Subtotal</a></nav>';
    $e['meta']['mini_cart_footer']['html']        = '<div class="foot">Shipping</div>';
    $e['meta']['mini_cart_preorder']['lines']     = (object) [ 0 => YSTP_R_PRE1_EN, 3 => YSTP_R_PRE3_EN ];
    $e['meta']['cart_page']['items_html']         = '<tr><td>Subtotal</td></tr>';
    $e['meta']['cart_page']['thresholds_html']    = '<p>You have unlocked free shipping</p>';
    $e['meta']['addon_offers']                    = '<section><h3>Payment method</h3></section>';
    return $e;
}

function ystp_r_checkout_ui_payload(): array {
    return [
        'success' => true,
        'code'    => 'checkout_ui',
        'message' => '',
        'data'    => [
            'contract_version' => '2026-05-06.checkout-ui.v1',
            'html'             => '<form class="ys-ec-checkout" action="https://example.test/checkout/"><h2>付款方式</h2><input type="hidden" name="_wpnonce" value="9f8e7d"></form>',
            'assets'           => [ 'css' => [ 'https://example.test/wp-content/plugins/ys-cart/assets/css/ys-ec-checkout.css' ], 'html' => '運費' ],
            'config'           => [
                'ysEcMoney'    => [ 'currency' => 'TWD', 'symbol' => 'NT$' ],
                'ysEcCheckout' => [
                    'texts'          => [ 'checkout.payment' => '付款方式', 'summary.subtotal' => '小計', 'summary.empty' => '' ],
                    'nonce'          => '1a2b3c',
                    'defaultAddress' => [ 'name' => '王小明', 'address' => '中正路 1 號' ],
                    'lastOrderer'    => [ 'name' => '運費', 'email' => 'buyer@example.test' ],
                ],
            ],
            'maintenance'      => [ 'active' => false ],
        ],
        'meta'    => [ 'timestamp' => 1766100000 ],
    ];
}

function ystp_r_checkout_ui_expected(): array {
    $e                                                      = ystp_r_checkout_ui_payload();
    $e['data']['html']                                      = strtr( $e['data']['html'], YSTP_R_DICT_EN );
    $e['data']['config']['ysEcCheckout']['texts']['checkout.payment'] = 'Payment method';
    $e['data']['config']['ysEcCheckout']['texts']['summary.subtotal'] = 'Subtotal';
    return $e;
}

/* ═════════════ 第一部分：替身 TranslatePress ═════════════ */

echo "== 第一部分：替身 TranslatePress ==\n";
t( '類別 YSTPAddonsRestTranslation 存在', class_exists( YSTP_R_CLASS ) );

$base = ystp_r_settings();

echo "\n== A. 英文頁（網址前綴 /en/）checkout/review ==\n";
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
$out  = ystp_r_echo( ystp_r_review_payload(), '/ys-ecommerce-headless/v1/checkout/review' );
t( '白名單欄位翻成英文、其他欄位逐字不變', ystp_r_same( $out, ystp_r_review_expected() ), ystp_r_diff( $out, ystp_r_review_expected() ) );
t( 'gift_line_issues 仍是物件（JSON {}）', is_array( $out ) && ( $out['data']['gift_line_issues'] ?? null ) instanceof stdClass );
t( '一次請求只呼叫一次 translate_page()', 1 === $fake->calls, "calls={$fake->calls}" );
$seg_count = isset( $fake->inputs[0] ) ? substr_count( $fake->inputs[0], '<ystp-rest-seg ' ) : -1;
t( '送去翻譯的字串已去重（10 處、9 句）', 9 === $seg_count, "segments={$seg_count}" );
t( '送去翻譯的內容不含金額欄位、nonce、網址、代碼', isset( $fake->inputs[0] )
    && false === strpos( $fake->inputs[0], 'a1b2c3d4e5' )
    && false === strpos( $fake->inputs[0], 'SAVE10' )
    && false === strpos( $fake->inputs[0], 'https://example.test/checkout/' )
    && false === strpos( $fake->inputs[0], 'NT$ 500' )
    && false === strpos( $fake->inputs[0], 'stock_changed' ) );

echo "\n== B. 英文頁 cart（快照＋迷你購物車片段） ==\n";
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart?surface=mini_cart' );
$out  = ystp_r_echo( ystp_r_cart_payload(), '/ys-ecommerce-headless/v1/cart', 'GET' );
t( 'meta 片段、加購區、提示句、試用句、預購件數句、商品名、規格名稱、溫層名稱、組合小字、折扣列活動名翻譯；選項、SKU、CSS、圖片網址、折扣金額與類型不動', ystp_r_same( $out, ystp_r_cart_expected() ), ystp_r_diff( $out, ystp_r_cart_expected() ) );
t( 'meta.mini_cart_preorder.lines 仍是物件', is_array( $out ) && ( $out['meta']['mini_cart_preorder']['lines'] ?? null ) instanceof stdClass );
t( 'cart 也只呼叫一次 translate_page()', 1 === $fake->calls, "calls={$fake->calls}" );

echo "\n== C. 英文頁 checkout/ui 與 cart/ui ==\n";
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/ui' );
$out  = ystp_r_echo( ystp_r_checkout_ui_payload(), '/ys-ecommerce-headless/v1/checkout/ui', 'GET' );
t( 'html 與 texts 對照表翻譯；assets、nonce、幣別、顧客資料不動', ystp_r_same( $out, ystp_r_checkout_ui_expected() ), ystp_r_diff( $out, ystp_r_checkout_ui_expected() ) );
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart/ui' );
$cart_ui = [ 'success' => true, 'code' => 'cart_ui', 'message' => '', 'data' => [ 'contract_version' => 'x', 'html' => '<div>小計</div>', 'assets' => [ 'js' => [ 'https://example.test/a.js' ] ] ] ];
$out     = ystp_r_echo( $cart_ui, '/ys-ecommerce-headless/v1/cart/ui', 'GET' );
t( 'cart/ui 的 html 翻譯', is_array( $out ) && '<div>Subtotal</div>' === ( $out['data']['html'] ?? '' ) && $out['data']['assets'] === $cart_ui['data']['assets'] );

echo "\n== D. 錯誤回應與結帳送出 ==\n";
$fake  = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
$error = [ 'success' => false, 'code' => 'review_failed', 'message' => '請重新整理', 'data' => [ 'outcome' => 'shipping_quote_unavailable', 'retryable' => false ], 'meta' => [ 'timestamp' => 1 ] ];
$out   = ystp_r_echo( $error, '/ys-ecommerce-headless/v1/checkout/review' );
$want  = $error;
$want['message'] = 'Please refresh the page';
t( '頂層 message 翻譯，code／outcome 不動', ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );

$fake    = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/process' );
$process = [ 'success' => false, 'code' => 'checkout_failed', 'message' => '庫存不足', 'data' => [ 'form_data' => [ 'message' => '運費', 'TradeDesc' => '付款方式', 'CheckMacValue' => 'ABC' ], 'action_url' => 'https://pay.example.test/' ], 'meta' => [] ];
$out     = ystp_r_echo( $process, '/ys-ecommerce-headless/v1/checkout/process' );
$want    = $process;
$want['message'] = 'Out of stock';
t( '金流表單欄位（form_data）整段不碰', ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );

echo "\n== E. 範圍外：完全不動、不呼叫 TranslatePress ==\n";
$review = ystp_r_review_payload();
foreach ( [
    '其他命名空間 wp/v2'                    => '/wp/v2/posts/1',
    '其他外掛命名空間同名路由'              => '/ys-other/v1/cart',
    '同命名空間 admin 路由'                 => '/ys-ecommerce-headless/v1/admin/orders',
    '同命名空間 print 路由'                 => '/ys-ecommerce-headless/v1/print/invoice',
    '路由第一段只是開頭相同（cartography）' => '/ys-ecommerce-headless/v1/cartography',
    '命名空間只是開頭相同'                  => '/ys-ecommerce-headless/v10/cart',
] as $label => $route ) {
    $fake = ystp_r_request( $base, 'en_US', '/en/wp-json' . $route );
    $out  = ystp_r_echo( $review, $route );
    t( "{$label}：回傳原陣列、未呼叫 TranslatePress", $out === $review && 0 === $fake->calls, "calls={$fake->calls}" );
}

$fake = ystp_r_request( $base, 'zh_TW', '/wp-json/ys-ecommerce-headless/v1/checkout/review' );
$out  = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review' );
t( '預設語言（zh_TW）：回傳原陣列、未呼叫 TranslatePress', $out === $review && 0 === $fake->calls, "calls={$fake->calls}" );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
TRP_Translate_Press::$instance = null;
ystp_r_reset_tp_cache();
$out = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review' );
t( 'TranslatePress 主實例不可用：回傳原陣列', $out === $review && 0 === $fake->calls );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
TRP_Translate_Press::$instance->components['translation_render'] = new stdClass();
ystp_r_reset_tp_cache();
$out = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review' );
t( 'TranslatePress 翻譯元件沒有 translate_page()：回傳原陣列', $out === $review );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
add_filter( 'ys_tp_rest_translation_enabled', '__return_false' );
$out = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review' );
t( '濾器 ys_tp_rest_translation_enabled 關閉：回傳原陣列', $out === $review && 0 === $fake->calls );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
$out  = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review', 'HEAD' );
t( 'HEAD 請求（沒有回應內容）：不翻', $out === $review && 0 === $fake->calls );

$fake  = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$plain = [ 'success' => true, 'code' => 'cart_snapshot', 'message' => '', 'data' => [ 'items' => [], 'html' => '   ', 'message' => '1,200', 'notice_html' => 'https://example.test/x' ], 'meta' => [ 'timestamp' => 1 ] ];
$out   = ystp_r_echo( $plain, '/ys-ecommerce-headless/v1/cart', 'GET' );
t( '只有空白、純數字、網址的白名單欄位：不送翻譯', $out === $plain && 0 === $fake->calls, "calls={$fake->calls}" );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$out  = ystp_r_echo( [ 'not' => 'used' ], '/ys-ecommerce-headless/v1/cart', 'GET' );
t( '沒有白名單欄位：不呼叫 TranslatePress', 0 === $fake->calls );

echo "\n== F. 請求帶語言（trp-form-language） ==\n";
$fake = ystp_r_request( $base, 'zh_TW', '/wp-json/ys-ecommerce-headless/v1/checkout/review' );
$out  = ystp_r_echo( ystp_r_review_payload(), '/ys-ecommerce-headless/v1/checkout/review', 'POST', [ 'trp-form-language' => 'en' ] );
t( '網址沒有前綴、表單帶 en：翻成英文', ystp_r_same( $out, ystp_r_review_expected() ), ystp_r_diff( $out, ystp_r_review_expected() ) );
t( '翻譯當下 $TRP_LANGUAGE 為 en_US', [ 'en_US' ] === array_values( array_unique( $fake->languages_seen ) ), implode( ',', $fake->languages_seen ) );
t( '翻譯後 $TRP_LANGUAGE 還原為 zh_TW', 'zh_TW' === $GLOBALS['TRP_LANGUAGE'] );

// 網址本身帶語言前綴時以網址為準：預設語言前綴（/zh/）不讓表單參數改成其他語言
foreach ( [
    '開「預設語言也加子目錄」' => ystp_r_settings( [ 'add-subdirectory-to-default-language' => 'yes' ] ),
    '沒開「預設語言也加子目錄」' => $base,
] as $label => $settings ) {
    $fake = ystp_r_request( $settings, 'zh_TW', '/zh/wp-json/ys-ecommerce-headless/v1/checkout/review' );
    $out  = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review', 'POST', [ 'trp-form-language' => 'en' ] );
    t( "網址帶預設語言前綴 /zh/（{$label}）、表單帶 en：以網址為準，不翻、不呼叫 TranslatePress",
        $out === $review && 0 === $fake->calls && 'zh_TW' === $GLOBALS['TRP_LANGUAGE'], "calls={$fake->calls}" );
}

$fake = ystp_r_request( $base, 'zh_TW', '/wp-json/ys-ecommerce-headless/v1/checkout/review' );
unset( TRP_Translate_Press::$instance->components['url_converter'] );
$out  = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review', 'POST', [ 'trp-form-language' => 'en' ] );
t( '取不到網址轉換器、表單帶 en：無法確認網址沒有語言前綴，不翻、不呼叫 TranslatePress', $out === $review && 0 === $fake->calls, "calls={$fake->calls}" );

$fake = ystp_r_request( $base, 'zh_TW', '/wp-json/ys-ecommerce-headless/v1/checkout/review' );
TRP_Translate_Press::$instance->components['url_converter']->throw = true;
$escaped = null;
try {
    $out = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review', 'POST', [ 'trp-form-language' => 'en' ] );
} catch ( \Throwable $e ) {
    $out     = null;
    $escaped = get_class( $e );
}
t( '網址轉換器丟例外、表單帶 en：例外不外漏，回應逐字不變、不呼叫 TranslatePress',
    null === $escaped && $out === $review && 0 === $fake->calls && 'zh_TW' === $GLOBALS['TRP_LANGUAGE'], (string) $escaped );

foreach ( [
    '預設語言 slug（zh）'                 => 'zh',
    '未發佈語言 slug（ja）'               => 'ja',
    '不存在的 slug'                       => 'xx',
    '空字串'                              => '',
    '陣列（非字串）'                      => [ 'en' ],
    '大小寫不同（EN，比照 TranslatePress 精確比對）' => 'EN',
] as $label => $slug ) {
    $fake = ystp_r_request( $base, 'zh_TW', '/wp-json/ys-ecommerce-headless/v1/checkout/review' );
    $out  = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review', 'POST', [ 'trp-form-language' => $slug ] );
    t( "表單語言為{$label}：不翻、不呼叫 TranslatePress", $out === $review && 0 === $fake->calls && 'zh_TW' === $GLOBALS['TRP_LANGUAGE'] );
}

$fake = ystp_r_request( ystp_r_settings( [ 'publish-languages' => [ 'zh_TW', 'en_US', 'ja' ] ] ), 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$out  = ystp_r_echo( [ 'success' => false, 'code' => 'x', 'message' => '運費', 'data' => null ], '/ys-ecommerce-headless/v1/cart', 'POST', [ 'trp-form-language' => 'ja' ] );
t( '網址前綴（en）優先於表單語言（ja）', is_array( $out ) && 'Shipping' === $out['message'] && [ 'en_US' ] === array_values( array_unique( $fake->languages_seen ) ) );

$fake = ystp_r_request( ystp_r_settings( [ 'publish-languages' => [ 'zh_TW', 'en_US', 'ja' ] ] ), 'ja', '/ja/wp-json/ys-ecommerce-headless/v1/cart' );
$out  = ystp_r_echo( [ 'success' => false, 'code' => 'x', 'message' => '運費', 'data' => null ], '/ys-ecommerce-headless/v1/cart' );
t( '日文頁翻成日文', is_array( $out ) && '送料' === $out['message'] );

echo "\n== G. 翻譯出錯：回原字串，不擋請求 ==\n";
foreach ( [
    'throw'     => 'translate_page() 丟例外',
    'nonstring' => 'translate_page() 回 null',
    'empty'     => 'translate_page() 回空字串',
] as $mode => $label ) {
    $fake       = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
    $fake->mode = $mode;
    $out        = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review' );
    t( "{$label}：回應逐字等於原回應", ystp_r_same( $out, $review ), ystp_r_diff( $out, $review ) );
}

$fake       = ystp_r_request( $base, 'zh_TW', '/wp-json/ys-ecommerce-headless/v1/checkout/review' );
$fake->mode = 'throw';
$out        = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review', 'POST', [ 'trp-form-language' => 'en' ] );
t( '暫設語言後丟例外：$TRP_LANGUAGE 仍還原為 zh_TW', 'zh_TW' === $GLOBALS['TRP_LANGUAGE'] && ystp_r_same( $out, $review ) );

$fake       = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
$fake->mode = 'drop_markers_first';
$out        = ystp_r_echo( ystp_r_review_payload(), '/ys-ecommerce-headless/v1/checkout/review' );
t( '合併翻譯的標記拆不回：改逐欄位翻，結果仍正確', ystp_r_same( $out, ystp_r_review_expected() ), ystp_r_diff( $out, ystp_r_review_expected() ) );
t( '逐欄位時每句各呼叫一次（1＋9）', 10 === $fake->calls, "calls={$fake->calls}" );

$fake       = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
$fake->mode = 'throw_first';
$out        = ystp_r_echo( ystp_r_review_payload(), '/ys-ecommerce-headless/v1/checkout/review' );
t( '合併翻譯丟例外：改逐欄位翻，結果仍正確', ystp_r_same( $out, ystp_r_review_expected() ), ystp_r_diff( $out, ystp_r_review_expected() ) );

$fake       = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
$fake->mode = 'attrs';
$out        = ystp_r_echo( ystp_r_review_payload(), '/ys-ecommerce-headless/v1/checkout/review' );
t( 'TranslatePress 在外層加屬性、改單引號：仍拆得回', ystp_r_same( $out, ystp_r_review_expected() ) && 1 === $fake->calls, ystp_r_diff( $out, ystp_r_review_expected() ) );

echo "\n== H. 掛載點 ==\n";
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
$out  = apply_filters( 'rest_post_dispatch', ystp_r_review_payload(), new stdClass(), new WP_REST_Request( 'POST', '/ys-ecommerce-headless/v1/checkout/review' ) );
t( 'rest_post_dispatch 階段不處理（交給 rest_pre_echo_response）', 0 === $fake->calls );
$hooked = [];
foreach ( $GLOBALS['ystp_r_filters']['rest_pre_echo_response'] ?? [] as $prio => $cbs ) {
    foreach ( $cbs as [ $cb, $accepted ] ) {
        if ( is_array( $cb ) && is_a( $cb[0], YSTP_R_CLASS ) ) {
            $hooked[] = "{$prio}/{$accepted}";
        }
    }
}
t( '掛在 rest_pre_echo_response（優先序 20、3 個參數）', [ '20/3' ] === $hooked, implode( ',', $hooked ) );

echo "\n== I. 物件形式的預購件數句（meta.mini_cart_preorder.lines） ==\n";

/**
 * GET /cart（navigation_surface=mini_cart）的回應形狀（YS CART YSCartController::get_cart()）：
 * meta.mini_cart_preorder＝{ surface: mini_cart, lines: (object) [ 購物車行 key => 件數句 ] }
 */
function ystp_r_preorder_payload( $lines, array $extra_meta = [] ): array {
    return [
        'success' => true,
        'code'    => 'cart_snapshot',
        'message' => '',
        'data'    => [ 'items' => [], 'gift_line_issues' => new stdClass() ],
        'meta'    => array_merge( [
            'cart_count'         => 2,
            'timestamp'          => 1766100000,
            'mini_cart_preorder' => [ 'surface' => 'mini_cart', 'lines' => $lines ],
        ], $extra_meta ),
    ];
}

function ystp_r_compact_json( $v ): string {
    return (string) json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}

/** 公開屬性的非 stdClass 物件（放在 lines 位置也不進入） */
class YSTP_R_LinesObject {
    public $line = YSTP_R_PRE1_ZH;
}

$mini = [ 'navigation_surface' => 'mini_cart' ];

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart?navigation_surface=mini_cart' );
$in   = ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE1_ZH, 3 => YSTP_R_PRE3_ZH ] );
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$got  = ystp_r_compact_json( is_array( $out ) ? ( $out['meta']['mini_cart_preorder'] ?? null ) : $out );
$want = ystp_r_compact_json( [ 'surface' => 'mini_cart', 'lines' => (object) [ 0 => YSTP_R_PRE1_EN, 3 => YSTP_R_PRE3_EN ] ] );
t( '中文件數句＋字典有譯文：翻成英文，輸出仍是 {"surface":"mini_cart","lines":{"0":…,"3":…}}', $want === $got, "實際：{$got}\n應為：{$want}" );
t( 'lines 仍是 stdClass', is_array( $out ) && ( $out['meta']['mini_cart_preorder']['lines'] ?? null ) instanceof stdClass );
t( '其他欄位逐字不變（surface、cart_count、空物件 gift_line_issues）', is_array( $out )
    && 'mini_cart' === $out['meta']['mini_cart_preorder']['surface'] && 2 === $out['meta']['cart_count']
    && $out['data']['gift_line_issues'] instanceof stdClass && '{}' === ystp_r_compact_json( $out['data']['gift_line_issues'] ) );
t( '一次請求只呼叫一次 translate_page()', 1 === $fake->calls, "calls={$fake->calls}" );
t( '原回應的 lines 物件沒被改寫（仍是中文）', YSTP_R_PRE1_ZH === $in['meta']['mini_cart_preorder']['lines']->{'0'}
    && YSTP_R_PRE3_ZH === $in['meta']['mini_cart_preorder']['lines']->{'3'} );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$out  = ystp_r_echo( ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE1_ZH ] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$got  = ystp_r_compact_json( is_array( $out ) ? ( $out['meta']['mini_cart_preorder']['lines'] ?? null ) : $out );
t( '只有第 0 行（單溫層）：仍輸出 JSON 物件 {"0":…}，不變成陣列', '{"0":"' . YSTP_R_PRE1_EN . '"}' === $got, $got );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$out  = ystp_r_echo( ystp_r_preorder_payload( (object) [ 3 => YSTP_R_PRE3_ZH, 0 => YSTP_R_PRE1_ZH, 'qty' => 7, 'count' => '12', 'link' => 'https://example.test/cart/', 'none' => null, 'nested' => [ 'message' => '運費' ] ] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$got  = ystp_r_compact_json( is_array( $out ) ? ( $out['meta']['mini_cart_preorder']['lines'] ?? null ) : $out );
$want = ystp_r_compact_json( (object) [ 3 => YSTP_R_PRE3_EN, 0 => YSTP_R_PRE1_EN, 'qty' => 7, 'count' => '12', 'link' => 'https://example.test/cart/', 'none' => null, 'nested' => [ 'message' => '運費' ] ] );
t( '鍵、順序、型別不變：只翻直接的字串值，數字、數字字串、網址、null、巢狀值原樣', $want === $got, "實際：{$got}\n應為：{$want}" );
$seg_count = isset( $fake->inputs[0] ) ? substr_count( $fake->inputs[0], '<ystp-rest-seg ' ) : -1;
t( '物件內只有兩句件數句送去翻譯（數字字串、網址不送）', 2 === $seg_count, "segments={$seg_count}" );

// 站方已讓件數句在英文頁直接回英文：英文原文進、英文原文出
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$in   = ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE_EN_SITE, 3 => YSTP_R_PRE_EN_SPECIAL ] );
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
t( '英文原文進、英文原文出（字典沒有這句）：整份回應逐字不變', ystp_r_same( $out, $in ), ystp_r_diff( $out, $in ) );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$out  = ystp_r_echo( ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE_EN_SITE, 1 => YSTP_R_PRE1_ZH, 2 => YSTP_R_PRE2_ZH ] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$lines = is_array( $out ) ? ( $out['meta']['mini_cart_preorder']['lines'] ?? null ) : null;
t( '同一回應混合：英文原文原樣保留', $lines instanceof stdClass && YSTP_R_PRE_EN_SITE === $lines->{'0'}, ystp_r_compact_json( $lines ) );
t( '同一回應混合：中文原文＋字典有譯文才翻', $lines instanceof stdClass && YSTP_R_PRE1_EN === $lines->{'1'}, ystp_r_compact_json( $lines ) );
t( '同一回應混合：中文原文、字典沒有譯文：原樣保留', $lines instanceof stdClass && YSTP_R_PRE2_ZH === $lines->{'2'}, ystp_r_compact_json( $lines ) );

$fake  = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$out   = ystp_r_echo( ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE4_ZH ] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$lines = is_array( $out ) ? ( $out['meta']['mini_cart_preorder']['lines'] ?? null ) : null;
t( '件數句是純文字：字典譯文的 &amp; 解回 &（前端以文字顯示）', $lines instanceof stdClass && YSTP_R_PRE4_EN === $lines->{'0'}, ystp_r_compact_json( $lines ) );

// 其他物件照舊不進入
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$in   = ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE1_ZH ], [
    'other_preorder' => [ 'surface' => 'mini_cart', 'lines' => (object) [ 0 => YSTP_R_PRE1_ZH ] ], // 子鍵同名、父鍵不同
    'notice_object'  => (object) [ 'message' => '運費', 'title_html' => '<b>小計</b>' ],              // 物件內有白名單鍵名
] );
$in['meta']['mini_cart_preorder']['extra'] = (object) [ 0 => YSTP_R_PRE3_ZH ];                     // 父鍵同名、子鍵不同
$in['data']['gift_line_issues']            = (object) [ 'a1b2' => '庫存不足' ];
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$want = $in;
$want['meta']['mini_cart_preorder']['lines'] = (object) [ 0 => YSTP_R_PRE1_EN ];
t( '其他物件不進入（同名子鍵在別的父鍵下、同父鍵的其他子鍵、物件內的 message／*_html、gift_line_issues）', ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );
t( '其他物件原樣保留（同一個實例）', is_array( $out )
    && $out['meta']['notice_object'] === $in['meta']['notice_object']
    && $out['meta']['other_preorder']['lines'] === $in['meta']['other_preorder']['lines']
    && $out['meta']['mini_cart_preorder']['extra'] === $in['meta']['mini_cart_preorder']['extra']
    && $out['data']['gift_line_issues'] === $in['data']['gift_line_issues'] );

$fake  = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$obj   = new YSTP_R_LinesObject();
$in    = ystp_r_preorder_payload( $obj, [ 'promotion_hint' => [ 'met' => false, 'message' => '已達免運門檻' ] ] );
$out   = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
t( 'lines 位置是非 stdClass 物件：不進入、原實例原樣；同一回應的其他白名單欄位照翻', is_array( $out )
    && $obj === ( $out['meta']['mini_cart_preorder']['lines'] ?? null ) && YSTP_R_PRE1_ZH === $obj->line
    && 'You have unlocked free shipping' === ( $out['meta']['promotion_hint']['message'] ?? '' ) && 1 === $fake->calls, "calls={$fake->calls}" );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$out  = ystp_r_echo( ystp_r_preorder_payload( [ 5 => YSTP_R_PRE1_ZH, 2 => YSTP_R_PRE3_ZH ] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$lines = is_array( $out ) ? ( $out['meta']['mini_cart_preorder']['lines'] ?? null ) : null;
t( 'lines 是陣列時：照樣只翻字串，仍是陣列、鍵與順序不變', is_array( $lines ) && [ 5 => YSTP_R_PRE1_EN, 2 => YSTP_R_PRE3_EN ] === $lines && [ 5, 2 ] === array_keys( $lines ), ystp_r_compact_json( $lines ) );

$fake  = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$out   = ystp_r_echo( ystp_r_preorder_payload( [ 8 => YSTP_R_PRE4_ZH ] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$lines = is_array( $out ) ? ( $out['meta']['mini_cart_preorder']['lines'] ?? null ) : null;
t( 'lines 是陣列時：件數句是純文字，字典譯文的 &amp; 解回 &', is_array( $lines ) && [ 8 => YSTP_R_PRE4_EN ] === $lines, ystp_r_compact_json( $lines ) );

// 只認從回應最外層算起的 meta.mini_cart_preorder.lines
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$in   = ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE1_ZH ], [
    'partition' => [ 'mini_cart_preorder' => [ 'surface' => 'mini_cart', 'lines' => (object) [ 0 => YSTP_R_PRE1_ZH ] ] ], // meta 底下更深一層
] );
$in['data']['mini_cart_preorder']         = [ 'surface' => 'mini_cart', 'lines' => (object) [ 0 => YSTP_R_PRE1_ZH ] ];         // data 底下
$in['data']['meta']                       = [ 'mini_cart_preorder' => [ 'surface' => 'mini_cart', 'lines' => (object) [ 3 => YSTP_R_PRE3_ZH ] ] ]; // data.meta 底下
$in['data']['list']                       = [ 'mini_cart_preorder' => [ 'surface' => 'mini_cart', 'lines' => [ 5 => YSTP_R_PRE3_ZH ] ] ]; // 別處的陣列形式
$in['mini_cart_preorder']                 = [ 'surface' => 'mini_cart', 'lines' => (object) [ 0 => YSTP_R_PRE3_ZH ] ];         // 最外層
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$want = $in;
$want['meta']['mini_cart_preorder']['lines'] = (object) [ 0 => YSTP_R_PRE1_EN ];
t( '只認 meta.mini_cart_preorder.lines：meta 底下更深一層、data、data.meta、別處的陣列形式、最外層的 mini_cart_preorder.lines 都不進入',
    ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );
t( '其他位置的 mini_cart_preorder.lines 原樣保留（同一個實例）', is_array( $out )
    && $out['meta']['partition']['mini_cart_preorder']['lines'] === $in['meta']['partition']['mini_cart_preorder']['lines']
    && $out['data']['mini_cart_preorder']['lines'] === $in['data']['mini_cart_preorder']['lines']
    && $out['data']['meta']['mini_cart_preorder']['lines'] === $in['data']['meta']['mini_cart_preorder']['lines']
    && $out['mini_cart_preorder']['lines'] === $in['mini_cart_preorder']['lines'] );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$out  = ystp_r_echo( ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE1_ZH, 4 => YSTP_R_PRE1_ZH ] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$seg_count = isset( $fake->inputs[0] ) ? substr_count( $fake->inputs[0], '<ystp-rest-seg ' ) : -1;
t( '兩行同一句：只送一次、兩行都翻', 1 === $seg_count && '{"0":"' . YSTP_R_PRE1_EN . '","4":"' . YSTP_R_PRE1_EN . '"}' === ystp_r_compact_json( $out['meta']['mini_cart_preorder']['lines'] ?? null ), "segments={$seg_count}" );

foreach ( [ 'throw' => 'translate_page() 丟例外', 'nonstring' => 'translate_page() 回 null' ] as $mode => $label ) {
    $fake       = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
    $fake->mode = $mode;
    $in         = ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE1_ZH, 3 => YSTP_R_PRE3_ZH ] );
    $out        = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
    t( "{$label}：件數句維持原文、仍是物件、回應逐字不變", ystp_r_same( $out, $in ) && ( $out['meta']['mini_cart_preorder']['lines'] ?? null ) instanceof stdClass, ystp_r_diff( $out, $in ) );
}

$fake       = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$fake->mode = 'drop_markers_first';
$out        = ystp_r_echo( ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE1_ZH, 3 => YSTP_R_PRE3_ZH ] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
t( '合併翻譯拆不回：改逐句翻，件數句仍翻成英文、仍是物件', '{"0":"' . YSTP_R_PRE1_EN . '","3":"' . YSTP_R_PRE3_EN . '"}' === ystp_r_compact_json( $out['meta']['mini_cart_preorder']['lines'] ?? null ) && 3 === $fake->calls, "calls={$fake->calls}" );

$fake = ystp_r_request( $base, 'zh_TW', '/wp-json/ys-ecommerce-headless/v1/cart' );
$in   = ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE1_ZH ] );
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
t( '預設語言：件數句不動、不呼叫 TranslatePress', ystp_r_same( $out, $in ) && 0 === $fake->calls );

echo "\n== J. 名稱欄位（data.items.*.title／variant_label、data.partitions.*.title） ==\n";

/** 購物車行（YS CART YSCartHandler::add_item() 的欄位；trial_sentence 由 YSCartController 補上，沒有試用時是空字串） */
function ystp_r_line( string $title, string $variant = '', array $extra = [] ): array {
    return array_merge( [
        'product_id'      => 101,
        'variant_id'      => '' === $variant ? null : 7,
        'title'           => $title,
        'variant_label'   => $variant,
        'sku'             => 'GB-01',
        'price'           => 180.0,
        'original_price'  => 200.0,
        'qty'             => 1,
        'image'           => 'https://example.test/wp-content/uploads/gift-box.jpg',
        'is_subscription' => false,
        'trial_sentence'  => '',
    ], $extra );
}

/** 溫層摘要（YS CART YSDefaultCartPartitionPolicy::partition_summary() 的欄位） */
function ystp_r_partition( string $key, string $title, bool $selected ): array {
    return [
        'partition_key'        => $key,
        'title'                => $title,
        'quantity'             => 1,
        'totals'               => [ 'subtotal' => 180.0, 'discount_total' => 0.0, 'total' => 180.0, 'item_count' => 1 ],
        'selected'             => $selected,
        'state'                => 'active_eligible',
        'allowed_safe_actions' => [ 'read', 'add', 'remove' ],
        'target'               => [ 'partition_key' => $key ],
        'deferred_sources'     => [],
    ];
}

/** GET /cart 與購物車寫入路由的回應形狀：data＝購物車快照（YSCartHandler::coherent_snapshot()＋gift_line_issues） */
function ystp_r_names_payload( array $items, array $partitions, string $message = '', string $code = 'cart_snapshot' ): array {
    return [
        'success' => true,
        'code'    => $code,
        'message' => $message,
        'data'    => [
            'items'            => $items,
            'coupon'           => null,
            'totals'           => [ 'subtotal' => 360.0, 'discount_total' => 0.0, 'total' => 360.0, 'item_count' => 2, 'breakdown' => [] ],
            'cart_generation'  => 4,
            'partitions'       => $partitions,
            'partition_policy' => [ 'key' => 'default', 'active' => false ],
            'gift_line_issues' => new stdClass(),
        ],
        'meta'    => [ 'cart_count' => 2, 'timestamp' => 1766100000, 'cart_scope' => 'default' ],
    ];
}

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart?navigation_surface=mini_cart' );
$in   = ystp_r_names_payload(
    [ 'a1b2' => ystp_r_line( '經典禮盒', '紅色 / L' ), 3 => ystp_r_line( YSTP_R_NAME_RAW ), 5 => ystp_r_line( '無譯文禮盒', '無譯文規格' ) ],
    [ ystp_r_partition( 'default', '一般商品', true ), ystp_r_partition( 'frozen', '冷凍', false ) ]
);
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$want = $in;
$want['data']['items']['a1b2']['title']         = 'Classic Gift Box';
$want['data']['items']['a1b2']['variant_label'] = 'Red / L';
$want['data']['items'][3]['title']              = YSTP_R_NAME_EN;
$want['data']['partitions'][0]['title']         = 'Regular items';
$want['data']['partitions'][1]['title']         = 'Frozen';
t( '商品名、規格名稱、溫層名稱有譯文才翻；沒有譯文的原樣；金額、SKU、圖片、ID、溫層鍵等其他欄位逐字不變', ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );
t( '購物車行的鍵與順序不變（a1b2、3、5）', is_array( $out ) && [ 'a1b2', 3, 5 ] === array_keys( $out['data']['items'] ?? [] ) );
t( '一次請求只呼叫一次 translate_page()', 1 === $fake->calls, "calls={$fake->calls}" );
$sent = $fake->inputs[0] ?? '';
t( '名稱比照模板以 esc_html() 送出（含撇號與 & 的商品名送 ' . YSTP_R_NAME_HTML . '，不送原值）',
    false !== strpos( $sent, '>' . YSTP_R_NAME_HTML . '<' ) && false === strpos( $sent, YSTP_R_NAME_RAW ), $sent );
t( '送去翻譯的內容不含 SKU、圖片網址、溫層鍵', '' !== $sent && false === strpos( $sent, 'GB-01' ) && false === strpos( $sent, 'gift-box.jpg' ) && false === strpos( $sent, 'frozen' ), $sent );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$in   = ystp_r_names_payload( [ 0 => ystp_r_line( YSTP_R_NAME_NONE ), 1 => ystp_r_line( YSTP_R_NAME_ENTITY ), 2 => ystp_r_line( '經典禮盒' ) ], [ ystp_r_partition( 'default', '一般商品', true ) ] );
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$want = $in;
$want['data']['items'][2]['title']      = 'Classic Gift Box';
$want['data']['partitions'][0]['title'] = 'Regular items';
t( '沒有譯文的名稱逐字原樣（含撇號、雙引號、角括號、&，以及原值本身含實體）；同一回應有譯文的照翻', ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$out  = ystp_r_echo( ystp_r_names_payload( [ 0 => ystp_r_line( '經典禮盒' ), 4 => ystp_r_line( '經典禮盒' ) ], [ ystp_r_partition( 'default', '一般商品', true ) ] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$seg_count = isset( $fake->inputs[0] ) ? substr_count( $fake->inputs[0], '<ystp-rest-seg ' ) : -1;
t( '兩行同一個商品名：只送一次、兩行都翻', 2 === $seg_count && is_array( $out )
    && 'Classic Gift Box' === $out['data']['items'][0]['title'] && 'Classic Gift Box' === $out['data']['items'][4]['title'], "segments={$seg_count}" );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$out  = ystp_r_echo( ystp_r_names_payload( [ 0 => ystp_r_line( '2026', '' ), 1 => ystp_r_line( 'https://example.test/p/1', '   ' ) ], [] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
t( '空白、純數字、網址的名稱與空的規格名稱：不送翻譯', 0 === $fake->calls, "calls={$fake->calls}" );

// 只認從回應最外層算起的三條路徑，其他位置的名稱類欄位不動
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$in   = ystp_r_names_payload(
    [
        'a1b2' => ystp_r_line( '經典禮盒', '紅色 / L', [ 'name' => '冷凍', 'option_lines' => [ '經典禮盒', '套組內' ], 'meta' => [ 'title' => '冷凍', 'combo_note' => '套組內' ] ] ),
        'a1b3' => ystp_r_line( '', '', [ 'title' => [ '冷凍' ], 'variant_label' => [ 'label' => '經典禮盒' ], 'combo_note' => [ '套組內' ] ] ), // 位置不是字串：底下的字串不算
    ],
    [ ystp_r_partition( 'default', '一般商品', true ) + [ 'extra' => [ 'title' => '冷凍' ] ] ]
);
$in['data']['partitions'][0]['totals']['breakdown'] = [ [ 'level' => 'order', 'title' => '冷凍', 'amount' => 10.0 ] ];
$in['data']['cart']             = [
    'items'      => [ 'a1b2' => [ 'title' => [ '經典禮盒' ], 'name' => '經典禮盒', 'meta' => [ 'title' => '冷凍', 'combo_note' => '套組內' ] ] ],
    'partitions' => [ [ 'title' => '一般商品' ] ],
    'totals'     => [ 'breakdown' => [ [ 'level' => 'order', 'title' => '冷凍', 'amount' => 10.0 ] ] ],
];
$in['data']['totals']['title']     = '冷凍';
$in['data']['totals']['breakdown'] = [ [ 'level' => 'order', 'title' => [ '冷凍' ], 'amount' => 10.0, 'meta' => [ 'title' => '冷凍' ] ] ]; // title 位置不是字串、更深一層
$in['data']['breakdown']        = [ [ 'level' => 'order', 'title' => '冷凍', 'amount' => 10.0 ] ];
$in['data']['combo_note']       = '套組內';
$in['data']['gift_offers']      = [ [ 'discount_id' => 9, 'title' => '冷凍', 'options' => [ [ 'title' => '經典禮盒' ] ] ] ];
$in['data']['payment_methods']  = [ [ 'id' => 'ys_ecpay', 'title' => '冷凍' ] ];
$in['data']['partition_context'] = [ 'partition_key' => 'frozen', 'title' => '冷凍' ];
$in['data']['title']            = '冷凍';
$in['meta']['items']            = [ 'a1b2' => [ 'title' => '經典禮盒', 'combo_note' => '套組內' ] ];
$in['meta']['partitions']       = [ [ 'title' => '一般商品' ] ];
$in['meta']['totals']           = [ 'breakdown' => [ [ 'level' => 'order', 'title' => '冷凍', 'amount' => 10.0 ] ] ];
$in['items']                    = [ 'a1b2' => [ 'title' => '經典禮盒', 'combo_note' => '套組內' ] ];
$in['partitions']               = [ [ 'title' => '一般商品' ] ];
$in['totals']                   = [ 'breakdown' => [ [ 'level' => 'order', 'title' => '冷凍', 'amount' => 10.0 ] ] ];
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$want = $in;
$want['data']['items']['a1b2']['title']         = 'Classic Gift Box';
$want['data']['items']['a1b2']['variant_label'] = 'Red / L';
$want['data']['partitions'][0]['title']         = 'Regular items';
t( '只翻固定路徑；name、option_lines、更深一層的 title／combo_note、位置是陣列時底下的字串、溫層小計裡的明細、data.cart 的 partitions／totals 與購物車行的 name、更深一層的欄位、data.totals.title、data.breakdown、data.combo_note、gift_offers、payment_methods、partition_context、data.title、meta 與最外層的同名欄位都不動',
    ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );

echo "\n== J2. SDK 結帳啟動資料的購物車行（data.cart.items.*.title／variant_label／combo_note） ==\n";

/** POST /checkout/bootstrap 的回應形狀：data＝YSCheckoutService 的結帳啟動資料，購物車行在 data.cart.items */
function ystp_r_bootstrap_payload( array $items ): array {
    return [
        'success' => true,
        'code'    => 'checkout_bootstrap',
        'message' => '',
        'data'    => [
            'contract_version' => '2026-05-06.checkout-bootstrap.v1',
            'cart'             => [
                'items'           => $items,
                'coupon'          => '',
                'totals'          => [ 'subtotal' => 360.0, 'total' => 360.0, 'breakdown' => [ [ 'level' => 'order', 'title' => '夏季特賣', 'amount' => 10.0 ] ] ],
                'cart_generation' => 4,
                'partition_key'   => 'default',
            ],
            'cart_count'       => 2,
            'customer'         => null,
            'checkout'         => [ 'guest_checkout_enabled' => true, 'all_virtual' => false, 'has_subscription' => false, 'currency' => 'TWD' ],
            'shipping_methods' => [ 'ys_home' => [ 'id' => 'ys_home', 'title' => '冷凍' ] ],
            'payment_methods'  => [ 'ys_ecpay' => [ 'id' => 'ys_ecpay', 'title' => '冷凍' ] ],
            'totals'           => [ 'subtotal' => 360.0, 'total' => 360.0 ],
        ],
        'meta'    => [ 'timestamp' => 1766100000 ],
    ];
}

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/bootstrap' );
$in   = ystp_r_bootstrap_payload( [
    'a1b2' => ystp_r_line( '經典禮盒', '紅色 / L', [ 'combo_note' => '套組內', 'option_lines' => [ '經典禮盒' ], 'name' => '冷凍' ] ),
    3      => ystp_r_line( YSTP_R_NAME_RAW ),
    5      => ystp_r_line( '無譯文禮盒', '無譯文規格', [ 'combo_note' => '連動配件' ] ),
] );
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/checkout/bootstrap', 'POST' );
$want = $in;
$want['data']['cart']['items']['a1b2']['title']         = 'Classic Gift Box';
$want['data']['cart']['items']['a1b2']['variant_label'] = 'Red / L';
$want['data']['cart']['items']['a1b2']['combo_note']    = 'Kit item';
$want['data']['cart']['items'][3]['title']              = YSTP_R_NAME_EN;
$want['data']['cart']['items'][5]['combo_note']         = 'Linked accessory';
t( 'SDK 結帳啟動資料：data.cart.items 的商品名、規格名稱、組合小字有譯文才翻；沒有譯文的原樣；name、option_lines、data.cart.totals 明細、運送與付款方式名稱等其他欄位逐字不變',
    ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );
t( 'data.cart.items 的鍵與順序不變（a1b2、3、5）', is_array( $out ) && [ 'a1b2', 3, 5 ] === array_keys( $out['data']['cart']['items'] ?? [] ) );
t( 'SDK 結帳啟動資料一次請求只呼叫一次 translate_page()', 1 === $fake->calls, "calls={$fake->calls}" );
$sent = $fake->inputs[0] ?? '';
t( 'data.cart.items 的商品名比照模板以 esc_html() 送出（送 ' . YSTP_R_NAME_HTML . '，不送原值）',
    false !== strpos( $sent, '>' . YSTP_R_NAME_HTML . '<' ) && false === strpos( $sent, YSTP_R_NAME_RAW ), $sent );

// 列表形式（data.cart.items 是陣列）與沒有前綴的預設語言
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/bootstrap' );
$out  = ystp_r_echo( ystp_r_bootstrap_payload( [ ystp_r_line( '經典禮盒' ), ystp_r_line( '經典禮盒', '紅色 / L' ) ] ), '/ys-ecommerce-headless/v1/checkout/bootstrap', 'POST' );
t( 'data.cart.items 是陣列時逐行翻譯；同一個商品名只送一次', is_array( $out )
    && 'Classic Gift Box' === ( $out['data']['cart']['items'][0]['title'] ?? '' ) && 'Classic Gift Box' === ( $out['data']['cart']['items'][1]['title'] ?? '' )
    && 'Red / L' === ( $out['data']['cart']['items'][1]['variant_label'] ?? '' )
    && 2 === substr_count( $fake->inputs[0] ?? '', '<ystp-rest-seg ' ), $fake->inputs[0] ?? '' );

$fake = ystp_r_request( $base, 'zh_TW', '/wp-json/ys-ecommerce-headless/v1/checkout/bootstrap' );
$in   = ystp_r_bootstrap_payload( [ 'a1b2' => ystp_r_line( '經典禮盒', '紅色 / L', [ 'combo_note' => '套組內' ] ) ] );
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/checkout/bootstrap', 'POST' );
t( '預設語言：SDK 結帳啟動資料不翻、不呼叫 translate_page()', ystp_r_same( $out, $in ) && 0 === $fake->calls, "calls={$fake->calls}" );

// 送出的寫法用 WordPress 的 esc_html()（與模板同一支，站上掛了 esc_html 濾器時兩邊一起變）
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
add_filter( 'esc_html', static fn( $safe, $raw = '' ) => '經典禮盒' === $raw ? $safe . '（限定）' : $safe, 10, 2 );
$out  = ystp_r_echo( ystp_r_names_payload( [ 'a1b2' => ystp_r_line( '經典禮盒' ) ], [] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
t( '名稱送出前經過 esc_html()（含 esc_html 濾器）', false !== strpos( $fake->inputs[0] ?? '', '>經典禮盒（限定）<' )
    && is_array( $out ) && 'Classic Gift Box（限定）' === $out['data']['items']['a1b2']['title'], ( $fake->inputs[0] ?? '' ) . "\n" . ystp_r_compact_json( $out['data']['items'] ?? null ) );

// HTML 片段的譯文照舊不解實體（與名稱、文字欄位不同）
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$in   = ystp_r_names_payload( [ 'a1b2' => ystp_r_line( '經典禮盒' ) ], [] );
$in['meta']['cart_page'] = [ 'surface' => 'cart', 'items_html' => '<p>條款與細則</p>' ];
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
t( 'HTML 片段的譯文保留 &amp;；同一回應的商品名照翻', is_array( $out ) && '<p>Terms &amp; Conditions</p>' === $out['meta']['cart_page']['items_html']
    && 'Classic Gift Box' === $out['data']['items']['a1b2']['title'], ystp_r_compact_json( $out['meta']['cart_page'] ?? null ) );

// 加入購物車（POST /cart/items，201）：data 是 YSCartHandler::add_item() 的 items／coupon／totals（沒有 partitions）
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart/items' );
$in   = [
    'success' => true,
    'code'    => 'cart_item_added',
    'message' => '已加入購物車。',
    'data'    => [
        'items'  => [ 'p101_v7' => ystp_r_line( '經典禮盒', '紅色 / L' ), 'p102' => ystp_r_line( YSTP_R_NAME_RAW ) ],
        'coupon' => null,
        'totals' => [ 'subtotal' => 360.0, 'discount_total' => 0.0, 'total' => 360.0, 'item_count' => 2, 'breakdown' => [] ],
    ],
    'meta'    => [ 'cart_count' => 2, 'timestamp' => 1766100000 ],
];
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart/items', 'POST', [ 'product_id' => 101, 'variant_id' => 7, 'qty' => 1 ] );
$want = $in;
$want['message']                                   = 'Added to cart.';
$want['data']['items']['p101_v7']['title']         = 'Classic Gift Box';
$want['data']['items']['p101_v7']['variant_label'] = 'Red / L';
$want['data']['items']['p102']['title']            = YSTP_R_NAME_EN;
t( 'POST /cart/items：訊息、商品名、規格名稱都翻，code、件數、金額不動', ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );

// 優惠碼錯誤（POST /cart/coupon，400）
$fake   = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart/coupon' );
$coupon = [ 'success' => false, 'code' => 'coupon_invalid', 'message' => '優惠碼無效或已停用。', 'data' => [ 'reason_code' => 'coupon_not_found', 'coupon_code' => 'SAVE10' ], 'meta' => [ 'timestamp' => 1766100000 ] ];
$out    = ystp_r_echo( $coupon, '/ys-ecommerce-headless/v1/cart/coupon', 'POST', [ 'code' => 'SAVE10' ] );
$want   = $coupon;
$want['message'] = 'This coupon code is invalid or no longer active.';
t( 'POST /cart/coupon 錯誤：訊息翻譯，原因碼與券碼不動', ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );

foreach ( [ 'throw' => 'translate_page() 丟例外', 'nonstring' => 'translate_page() 回 null' ] as $mode => $label ) {
    $fake       = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
    $fake->mode = $mode;
    $in         = ystp_r_names_payload( [ 'a1b2' => ystp_r_line( '經典禮盒', '紅色 / L' ), 3 => ystp_r_line( YSTP_R_NAME_RAW ) ], [ ystp_r_partition( 'default', '一般商品', true ) ] );
    $out        = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
    t( "{$label}：名稱維持原值、回應逐字不變", ystp_r_same( $out, $in ), ystp_r_diff( $out, $in ) );
}

$fake       = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$fake->mode = 'drop_markers_first';
$out        = ystp_r_echo( ystp_r_names_payload( [ 'a1b2' => ystp_r_line( '經典禮盒', '紅色 / L' ), 3 => ystp_r_line( YSTP_R_NAME_RAW ) ], [ ystp_r_partition( 'default', '一般商品', true ) ] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
t( '合併翻譯拆不回：改逐句翻，名稱仍翻（1＋4 次）', is_array( $out ) && 5 === $fake->calls
    && 'Classic Gift Box' === $out['data']['items']['a1b2']['title'] && 'Red / L' === $out['data']['items']['a1b2']['variant_label']
    && YSTP_R_NAME_EN === $out['data']['items'][3]['title'] && 'Regular items' === $out['data']['partitions'][0]['title'], "calls={$fake->calls}" );

$fake = ystp_r_request( $base, 'zh_TW', '/wp-json/ys-ecommerce-headless/v1/cart' );
$in   = ystp_r_names_payload( [ 'a1b2' => ystp_r_line( '經典禮盒', '紅色 / L' ) ], [ ystp_r_partition( 'default', '一般商品', true ) ] );
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
t( '預設語言：名稱不動、不呼叫 TranslatePress', ystp_r_same( $out, $in ) && 0 === $fake->calls );

$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/admin/orders' );
$in   = ystp_r_names_payload( [ 'a1b2' => ystp_r_line( '經典禮盒', '紅色 / L' ) ], [ ystp_r_partition( 'default', '一般商品', true ) ] );
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/admin/orders', 'GET' );
t( '範圍外路由（admin）：名稱不動、不呼叫 TranslatePress', $out === $in && 0 === $fake->calls );

echo "\n== K. 組合小字（data.items.*.combo_note）與購物車頁折扣列活動名（data.totals.breakdown.*.title） ==\n";

/** 折扣明細一筆（YSDiscountEngine 的 breakdown 條目） */
function ystp_r_discount( string $title, string $level, float $amount, string $type = 'percentage', int $id = 12 ): array {
    return [ 'discount_id' => $id, 'title' => $title, 'type' => $type, 'amount' => $amount, 'level' => $level ];
}

/** 有折扣的 totals（YSCartHandler::calculate_totals() 的鍵） */
function ystp_r_totals_with( array $breakdown ): array {
    $sum = 0.0;
    foreach ( $breakdown as $entry ) {
        $sum += 'credit' === $entry['type'] ? 0.0 : $entry['amount'];
    }
    return [
        'subtotal'        => 360.0,
        'discount'        => $sum,
        'discount_total'  => $sum,
        'auto_discount'   => $sum,
        'coupon_discount' => 0.0,
        'tier_discount'   => 0.0,
        'total'           => 360.0 - $sum,
        'item_count'      => 2,
        'breakdown'       => $breakdown,
    ];
}

// 迷你購物車重畫（3.0.6 起的組合購列）：combo_note 當文字欄位，有譯文才翻
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart?navigation_surface=mini_cart' );
$in   = ystp_r_names_payload(
    [
        'c1' => ystp_r_line( '經典禮盒', '', [ 'combo_note' => '套組內', 'option_lines' => [ '套組內', '連動配件' ] ] ),
        'c2' => ystp_r_line( '經典禮盒', '', [ 'combo_note' => '連動配件' ] ),
        'c3' => ystp_r_line( '經典禮盒', '', [ 'combo_note' => '無譯文小字' ] ),
        'c4' => ystp_r_line( '經典禮盒' ),
    ],
    [ ystp_r_partition( 'default', '一般商品', true ) ]
);
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$want = $in;
foreach ( [ 'c1', 'c2', 'c3', 'c4' ] as $k ) {
    $want['data']['items'][ $k ]['title'] = 'Classic Gift Box';
}
$want['data']['items']['c1']['combo_note'] = 'Kit item';
$want['data']['items']['c2']['combo_note'] = 'Linked accessory';
$want['data']['partitions'][0]['title']    = 'Regular items';
t( 'combo_note「套組內」「連動配件」翻譯；沒有譯文的原樣；option_lines 逐字不變；一般列不多出 combo_note', ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );
t( 'combo_note 與名稱同一次 translate_page()', 1 === $fake->calls, "calls={$fake->calls}" );

// combo_note 是文字欄位：原值送出（不像名稱轉成 esc_html() 的寫法）；沒有譯文時原樣
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart?navigation_surface=mini_cart' );
$out  = ystp_r_echo( ystp_r_names_payload( [ 'c1' => ystp_r_line( '2026', '', [ 'combo_note' => 'Kit & Co' ] ) ], [] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
$sent = $fake->inputs[0] ?? '';
t( 'combo_note 是文字欄位：原值送出（Kit & Co，不轉成 &amp;），沒有譯文時原樣',
    false !== strpos( $sent, '>Kit & Co<' ) && false === strpos( $sent, 'Kit &amp; Co' ) && is_array( $out ) && 'Kit & Co' === $out['data']['items']['c1']['combo_note'], $sent );

// 購物車頁重畫（GET /cart?navigation_surface=cart）：折扣列的活動名比照 templates/cart/cart.php 以 esc_html() 送出
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart?navigation_surface=cart' );
$in   = ystp_r_names_payload( [ 'a1b2' => ystp_r_line( '經典禮盒' ) ], [ ystp_r_partition( 'default', '一般商品', true ) ] );
$in['data']['totals'] = ystp_r_totals_with( [
    ystp_r_discount( '夏季特賣', 'product', 18.0 ),
    ystp_r_discount( YSTP_R_PROMO_RAW, 'order', 20.0, 'fixed_cart', 13 ),
    ystp_r_discount( '會員等級折扣', 'tier', 9.0, 'tier', 0 ),
    ystp_r_discount( '優惠券：SAVE10', 'coupon', 10.0, 'coupon', 0 ),
    ystp_r_discount( '無譯文活動', 'order', 5.0, 'fixed_cart', 14 ),
    ystp_r_discount( '購物金抵扣', 'credit', 30.0, 'credit', 0 ),
] );
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', [ 'navigation_surface' => 'cart' ] );
$want = $in;
$want['data']['items']['a1b2']['title']            = 'Classic Gift Box';
$want['data']['partitions'][0]['title']            = 'Regular items';
$want['data']['totals']['breakdown'][0]['title']   = 'Summer sale';
$want['data']['totals']['breakdown'][1]['title']   = YSTP_R_PROMO_EN;
$want['data']['totals']['breakdown'][2]['title']   = 'Member tier discount';
$want['data']['totals']['breakdown'][3]['title']   = 'Coupon: SAVE10';
t( '折扣列活動名有譯文才翻、解回實體；沒有譯文的原樣；金額、類型、層級、折扣 ID、合計逐字不變', ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );
$sent = $fake->inputs[0] ?? '';
t( '活動名比照模板以 esc_html() 送出（' . YSTP_R_PROMO_HTML . '，不送原值）',
    false !== strpos( $sent, '>' . YSTP_R_PROMO_HTML . '<' ) && false === strpos( $sent, YSTP_R_PROMO_RAW ), $sent );
t( '送去翻譯的內容不含金額、類型、層級', '' !== $sent && false === strpos( $sent, 'fixed_cart' ) && false === strpos( $sent, '>order<' ) && false === strpos( $sent, '>18<' ), $sent );

// 套券（POST /cart/coupon 成功，data＝購物車快照）：購物車頁以這份回應重畫折扣列
$fake = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart/coupon' );
$in   = ystp_r_names_payload( [ 'a1b2' => ystp_r_line( '經典禮盒', '', [ 'combo_note' => '套組內' ] ) ], [ ystp_r_partition( 'default', '一般商品', true ) ], '', 'coupon_applied' );
$in['data']['coupon'] = 'SAVE10';
$in['data']['totals'] = ystp_r_totals_with( [ ystp_r_discount( '優惠券：SAVE10', 'coupon', 10.0, 'coupon', 0 ) ] );
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart/coupon', 'POST', [ 'code' => 'SAVE10' ] );
$want = $in;
$want['data']['items']['a1b2']['title']          = 'Classic Gift Box';
$want['data']['items']['a1b2']['combo_note']     = 'Kit item';
$want['data']['partitions'][0]['title']          = 'Regular items';
$want['data']['totals']['breakdown'][0]['title'] = 'Coupon: SAVE10';
t( 'POST /cart/coupon 成功：優惠券列名稱、組合小字、商品名都翻；券碼不動', ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );

foreach ( [ 'throw' => 'translate_page() 丟例外', 'nonstring' => 'translate_page() 回 null' ] as $mode => $label ) {
    $fake       = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
    $fake->mode = $mode;
    $in         = ystp_r_names_payload( [ 'c1' => ystp_r_line( '經典禮盒', '', [ 'combo_note' => '套組內' ] ) ], [] );
    $in['data']['totals'] = ystp_r_totals_with( [ ystp_r_discount( YSTP_R_PROMO_RAW, 'order', 20.0 ) ] );
    $out        = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', [ 'navigation_surface' => 'cart' ] );
    t( "{$label}：組合小字與活動名維持原值、回應逐字不變", ystp_r_same( $out, $in ), ystp_r_diff( $out, $in ) );
}

$fake       = ystp_r_request( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
$fake->mode = 'drop_markers_first';
$in         = ystp_r_names_payload( [ 'c1' => ystp_r_line( '經典禮盒', '', [ 'combo_note' => '套組內' ] ) ], [] );
$in['data']['totals'] = ystp_r_totals_with( [ ystp_r_discount( YSTP_R_PROMO_RAW, 'order', 20.0 ) ] );
$out        = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', [ 'navigation_surface' => 'cart' ] );
t( '合併翻譯拆不回：改逐句翻，組合小字與活動名仍翻（1＋3 次）', is_array( $out ) && 4 === $fake->calls
    && 'Kit item' === $out['data']['items']['c1']['combo_note'] && YSTP_R_PROMO_EN === $out['data']['totals']['breakdown'][0]['title']
    && 'Classic Gift Box' === $out['data']['items']['c1']['title'], "calls={$fake->calls}\n" . ystp_r_compact_json( $out ) );

$fake = ystp_r_request( $base, 'zh_TW', '/wp-json/ys-ecommerce-headless/v1/cart' );
$in   = ystp_r_names_payload( [ 'c1' => ystp_r_line( '經典禮盒', '', [ 'combo_note' => '套組內' ] ) ], [] );
$in['data']['totals'] = ystp_r_totals_with( [ ystp_r_discount( '夏季特賣', 'product', 18.0 ) ] );
$out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', [ 'navigation_surface' => 'cart' ] );
t( '預設語言：組合小字與活動名不動、不呼叫 TranslatePress', ystp_r_same( $out, $in ) && 0 === $fake->calls );

/* ═════════════ L. 改用 Gettext 譯文的版本判斷 ═════════════ */

echo "\n== L. 改用 Gettext 譯文的 YS CART 版本判斷（只取版號開頭的數字部分） ==\n";
$ystp_r_versions = [
    '3.0.6'         => true,
    '3.0.6-rc'      => true,
    '3.0.6-rc.1'    => true,
    '3.0.6-beta2'   => true,
    '3.0.6rc1'      => true,
    '3.0.6.1'       => true,
    '3.0.7-alpha'   => true,
    '3.1'           => true,
    '10.0.0'        => true,
    ' 3.0.6 '       => true,
    '3.0.5.1'       => false,
    '3.0.5.99-beta' => false,
    '3.0.5-rc'      => false,
    '3.0'           => false,
    '3'             => false,
    ''              => false,
    'rc-3.0.6'      => false,
    'v3.0.6'        => false,
];
$ystp_r_has_gate = method_exists( YSTP_R_CLASS, 'core_uses_gettext' );
t( '版本判斷 core_uses_gettext() 存在', $ystp_r_has_gate );
if ( $ystp_r_has_gate ) {
    $ystp_r_gate_method = new ReflectionMethod( YSTP_R_CLASS, 'core_uses_gettext' );
    $ystp_r_gate_wrong  = [];
    foreach ( $ystp_r_versions as $ystp_r_v => $ystp_r_want ) {
        if ( $ystp_r_want !== $ystp_r_gate_method->invoke( null, (string) $ystp_r_v ) ) {
            $ystp_r_gate_wrong[] = "'{$ystp_r_v}' 應為 " . ( $ystp_r_want ? 'true' : 'false' );
        }
    }
    t( '版號帶後綴（3.0.6-rc、3.0.6-beta2、3.0.6rc1）算 3.0.6 以上；3.0.5.x 帶後綴仍不算；非版號字串不算', [] === $ystp_r_gate_wrong, implode( '；', $ystp_r_gate_wrong ) );
    t( '版本判斷收到非字串（例如 null、數字）回 false、不出錯', false === $ystp_r_gate_method->invoke( null, null ) && false === $ystp_r_gate_method->invoke( null, 306 ) );
}

/* ═════════════ 第二部分：真正的 TranslatePress ═════════════ */

echo "\n== 第二部分：真正的 TranslatePress translate_page() ==\n";
if ( ! $ystp_r_has_tp ) {
    echo "SKIP: 找不到 TranslatePress（請以 --tp= 指定 translatepress-multilingual 目錄）\n";
} else {
    $ystp_r_tp_version = preg_match( '/^\s*Version:\s*(\S+)/mi', (string) file_get_contents( $ystp_r_tp_dir . '/index.php' ), $ystp_r_vm ) ? $ystp_r_vm[1] : '?';
    echo "TranslatePress {$ystp_r_tp_version}（{$ystp_r_tp_dir}）\n";

    require_once $ystp_r_tp_dir . '/assets/lib/simplehtmldom/simple_html_dom.php';
    require_once $ystp_r_tp_dir . '/includes/class-uri.php';
    require_once $ystp_r_tp_dir . '/includes/functions.php';
    require_once $ystp_r_tp_dir . '/includes/external-functions.php'; // trp_full_trim()
    require_once $ystp_r_tp_dir . '/includes/class-url-converter.php';
    require_once $ystp_r_tp_dir . '/includes/class-translation-render.php';

    /** 字典查詢替身：只回已翻譯字串；其他寫入方法記錄呼叫次數 */
    class YSTP_R_Query {
        public array $dict = [];
        public int $lookups = 0;
        /** @var string[] */
        public array $looked_up = [];
        public array $calls = [];
        public function get_existing_translations( $strings, $language_code ) {
            if ( ! is_array( $strings ) || [] === $strings ) {
                return []; // 與 TRP_Query 相同：空清單不查資料庫
            }
            $this->lookups++;
            $out = [];
            foreach ( (array) $strings as $s ) {
                $this->looked_up[] = $s;
                if ( isset( $this->dict[ $language_code ][ $s ] ) ) {
                    $out[ $s ] = (object) [ 'id' => 1, 'original' => $s, 'translated' => $this->dict[ $language_code ][ $s ], 'status' => 2, 'block_type' => 0 ];
                }
            }
            // 與 TRP_Query::get_existing_translations() 相同：結果最後經過 trp_get_existing_translations 濾器
            return apply_filters( 'trp_get_existing_translations', $out, 'SELECT original,translated, status FROM `wp_trp_dictionary_zh_tw_' . strtolower( (string) $language_code ) . '` WHERE ...', $strings, $language_code, null );
        }
        public function get_gettext_table_name( $language_code ) { return 'wp_trp_gettext_' . strtolower( (string) $language_code ); }
        public function get_table_name_for_gettext_original_strings() { return 'wp_trp_gettext_original_strings'; }
        public function get_all_translation_blocks( $language_code ) { return []; }
        public function get_constant_machine_translated() { return 1; }
        public function get_constant_human_reviewed() { return 2; }
        public function get_constant_not_translated() { return 0; }
        public function get_constant_similar_translated() { return 3; }
        public function get_untranslated_strings( $strings, $language_code ) { return []; }
        public function original_strings_sync( $language_code, $strings ) { return []; }
        /** @var string[] TranslatePress 交來寫入字串表（未翻譯）的字串 */
        public array $inserted = [];
        public function insert_strings( $new_strings, $language_code, $block_type = null ) {
            foreach ( (array) $new_strings as $s ) {
                $this->inserted[] = (string) $s;
            }
        }
        public function __call( $name, $args ) {
            $this->calls[] = $name;
            return [];
        }
    }
    class YSTP_R_Manager {
        public function get_merge_rules() { return [ 'top_parents' => [ 'p', 'div', 'li', 'ol', 'ul', 'table', 'body', 'footer', 'article', 'main', 'header', 'aside', 'td', 'th' ], 'self_object_type' => [ 'translate-press' ], 'incompatible_self_closing_tags' => [] ]; }
    }

    $GLOBALS['wp_rewrite'] = new stdClass();

    /** 真正的 TranslatePress 版請求：翻譯元件與網址轉換器用真的，字典查詢用替身 */
    $ystp_r_real = static function ( array $settings, string $lang, string $uri ): YSTP_R_Query {
        global $TRP_LANGUAGE;
        $GLOBALS['ystp_r_options']['trp_settings'] = $settings;
        $GLOBALS['ystp_r_cache']                   = [];
        $GLOBALS['ystp_r_filters']                 = [];
        $GLOBALS['ystp_r_transients']              = [];
        $GLOBALS['wp_current_filter']              = [];
        $TRP_LANGUAGE                              = $lang;
        $_SERVER['REQUEST_URI']                    = $uri;
        $_REQUEST                                  = [];

        $query        = new YSTP_R_Query();
        $query->dict  = [ 'en_US' => YSTP_R_DICT_EN ];
        $trp          = new TRP_Translate_Press();
        $trp->components['url_converter']       = new TRP_Url_Converter( $settings );
        $trp->components['translation_render']  = new TRP_Translation_Render( $settings );
        $trp->components['query']               = $query;
        $trp->components['translation_manager'] = new YSTP_R_Manager();
        TRP_Translate_Press::$instance          = $trp;
        ystp_r_reset_tp_cache();
        $class = YSTP_R_CLASS;
        if ( class_exists( $class ) ) {
            ( new $class() )->boot();
        }
        return $query;
    };

    $query = $ystp_r_real( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
    $out   = ystp_r_echo( ystp_r_review_payload(), '/ys-ecommerce-headless/v1/checkout/review' );
    $html  = is_array( $out ) ? (string) ( $out['data']['html'] ?? '' ) : '';
    t( 'data.html：TranslatePress 逐節點翻譯（訂單摘要／商品小計／運費／免運費／預購註記／分期預估）',
        false !== strpos( $html, '<h3>Order summary</h3>' )
        && false !== strpos( $html, '<span>Item subtotal</span>' )
        && false !== strpos( $html, '<span>Shipping</span>' )
        && false !== strpos( $html, '<span>Free shipping</span>' )
        && false !== strpos( $html, '>In-stock and pre-order quantities are confirmed when you place the order<' )
        && false !== strpos( $html, '<p>Installment estimate</p>' ), $html );
    t( 'data.html：金額 NT$ 1,200 原樣保留', false !== strpos( $html, '<span class="amount">NT$ 1,200</span>' ), $html );
    t( 'data.html：站內連結改成目前語言（/en/cart/）', false !== strpos( $html, 'href="https://example.test/en/cart/"' ), $html );
    t( 'data.html：沒有殘留分段標記', false === stripos( $html, 'ystp-rest-seg' ) && false === strpos( ystp_r_json( $out ), 'ystp-rest-seg' ) );
    t( '訊息欄位翻譯（付款方式無法使用／驗證卡片／購物金／提示／移券／購物車提示）',
        is_array( $out )
        && 'This payment method is not available right now' === $out['data']['payment_unavailable']['message']
        && 'We charge NT$1 to verify the card and refund it right away' === $out['data']['card_binding_verification']['message']
        && 'Nothing on this order can be paid with store credit.' === $out['data']['credit_display']['message']
        && 'You have unlocked free shipping' === $out['data']['discount_notices'][0]['message']
        && 'The coupon was removed' === $out['data']['coupon_adjustment']['message']
        && [ 'Your cart was updated', 'Please refresh the page' ] === $out['data']['cart_notices'],
        ystp_r_json( is_array( $out ) ? $out['data']['cart_notices'] : $out ) );
    t( '純文字欄位：TranslatePress 存成 &amp; 的譯文解回 &', is_array( $out ) && 'Terms & Conditions' === $out['data']['coupon_read_notice'], is_array( $out ) ? (string) $out['data']['coupon_read_notice'] : '' );
    $untouched = ystp_r_review_payload();
    $same_keys = is_array( $out )
        && $out['data']['subtotal'] === $untouched['data']['subtotal']
        && $out['data']['nonce'] === $untouched['data']['nonce']
        && $out['data']['checkout_url'] === $untouched['data']['checkout_url']
        && $out['data']['payment_methods'] === $untouched['data']['payment_methods']
        && $out['data']['credit_display']['balance_text'] === $untouched['data']['credit_display']['balance_text']
        && $out['data']['coupon_adjustment']['code'] === $untouched['data']['coupon_adjustment']['code']
        && $out['data']['gift_line_issues'] instanceof stdClass;
    t( '非白名單欄位不變（金額、nonce、網址、付款方式卡片、餘額文字、券碼、物件）', $same_keys );
    t( '一次請求字典只查一次', 1 === $query->lookups, "lookups={$query->lookups}" );

    $query = $ystp_r_real( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/ui' );
    $out   = ystp_r_echo( ystp_r_checkout_ui_payload(), '/ys-ecommerce-headless/v1/checkout/ui', 'GET' );
    $html  = is_array( $out ) ? (string) ( $out['data']['html'] ?? '' ) : '';
    t( 'checkout/ui：表單內標題翻譯、nonce 隱藏欄位原值保留', false !== strpos( $html, '<h2>Payment method</h2>' ) && false !== strpos( $html, 'value="9f8e7d"' ), $html );
    t( 'checkout/ui：表單加上 trp-form-language=en（之後的試算帶語言）', false !== strpos( $html, 'name="trp-form-language" value="en"' ), $html );
    t( 'checkout/ui：texts 翻譯、顧客資料不動', is_array( $out )
        && 'Payment method' === $out['data']['config']['ysEcCheckout']['texts']['checkout.payment']
        && '王小明' === $out['data']['config']['ysEcCheckout']['defaultAddress']['name']
        && '運費' === $out['data']['config']['ysEcCheckout']['lastOrderer']['name'] );

    $query = $ystp_r_real( $base, 'zh_TW', '/wp-json/ys-ecommerce-headless/v1/checkout/review' );
    $out   = ystp_r_echo( ystp_r_review_payload(), '/ys-ecommerce-headless/v1/checkout/review', 'POST', [ 'trp-form-language' => 'en' ] );
    t( '網址沒前綴、表單帶 en：真正的 TranslatePress 也翻成英文',
        is_array( $out ) && false !== strpos( (string) $out['data']['html'], '<h3>Order summary</h3>' )
        && 'This payment method is not available right now' === $out['data']['payment_unavailable']['message'] );
    t( '並把站內連結改成 /en/', is_array( $out ) && false !== strpos( (string) $out['data']['html'], 'href="https://example.test/en/cart/"' ) );
    t( '結束後 $TRP_LANGUAGE 還原為 zh_TW', 'zh_TW' === $GLOBALS['TRP_LANGUAGE'] );

    $query  = $ystp_r_real( array_merge( $base, [ 'add-subdirectory-to-default-language' => 'yes' ] ), 'zh_TW', '/zh/wp-json/ys-ecommerce-headless/v1/checkout/review' );
    $review = ystp_r_review_payload();
    $out    = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review', 'POST', [ 'trp-form-language' => 'en' ] );
    t( '真正的 TranslatePress：網址帶 /zh/（預設語言也加子目錄）、表單帶 en：以網址為準，回應逐字不變、沒有查字典',
        ystp_r_same( $out, $review ) && 0 === $query->lookups && 'zh_TW' === $GLOBALS['TRP_LANGUAGE'], "lookups={$query->lookups}" );

    $query  = $ystp_r_real( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/review' );
    $render = TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' );
    $html   = ystp_r_review_payload()['data']['html'];
    $GLOBALS['ystp_r_filters']['rest_post_dispatch'][10][] = [ static fn( $v ) => $render->translate_page( $v ), 1 ];
    $after_dispatch = apply_filters( 'rest_post_dispatch', $html );
    t( '對照：在 rest_post_dispatch 內呼叫 translate_page()，TranslatePress 不翻（所以必須掛 rest_pre_echo_response）',
        false === strpos( (string) $after_dispatch, 'Order summary' ) && false !== strpos( (string) $after_dispatch, '訂單摘要' ), (string) $after_dispatch );

    // 迷你購物車重畫：meta.mini_cart_preorder.lines（物件）
    $query = $ystp_r_real( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
    $in    = ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE1_ZH, 3 => YSTP_R_PRE_EN_SITE, 5 => YSTP_R_PRE2_ZH, 7 => YSTP_R_PRE_EN_SPECIAL, 9 => YSTP_R_PRE4_ZH ] );
    $out   = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', [ 'navigation_surface' => 'mini_cart' ] );
    $lines = is_array( $out ) ? ( $out['meta']['mini_cart_preorder']['lines'] ?? null ) : null;
    t( '真正的 TranslatePress：lines 仍是物件，鍵與順序不變（0、3、5、7、9）',
        $lines instanceof stdClass && [ '0', '3', '5', '7', '9' ] === array_map( 'strval', array_keys( get_object_vars( $lines ) ) ), ystp_r_compact_json( $lines ) );
    t( '真正的 TranslatePress：字典譯文的 &amp; 解回 &', $lines instanceof stdClass && YSTP_R_PRE4_EN === $lines->{'9'}, ystp_r_compact_json( $lines ) );
    t( '真正的 TranslatePress：中文件數句＋字典有譯文才翻', $lines instanceof stdClass && YSTP_R_PRE1_EN === $lines->{'0'}, ystp_r_compact_json( $lines ) );
    t( '真正的 TranslatePress：英文原文進、英文原文出（字典沒有這句）', $lines instanceof stdClass && YSTP_R_PRE_EN_SITE === $lines->{'3'}, ystp_r_compact_json( $lines ) );
    t( '真正的 TranslatePress：英文原文含撇號與 &：逐字原樣', $lines instanceof stdClass && YSTP_R_PRE_EN_SPECIAL === $lines->{'7'}, ystp_r_compact_json( $lines ) );
    t( '真正的 TranslatePress：中文件數句、字典沒有譯文：原樣保留', $lines instanceof stdClass && YSTP_R_PRE2_ZH === $lines->{'5'}, ystp_r_compact_json( $lines ) );
    t( '真正的 TranslatePress：件數句都有送去查字典、字典只查一次',
        1 === $query->lookups && in_array( YSTP_R_PRE1_ZH, $query->looked_up, true ) && in_array( YSTP_R_PRE_EN_SITE, $query->looked_up, true ) && in_array( YSTP_R_PRE2_ZH, $query->looked_up, true ),
        "lookups={$query->lookups}\n" . ystp_r_compact_json( $query->looked_up ) );
    t( '真正的 TranslatePress：沒有殘留分段標記', false === strpos( ystp_r_compact_json( $out ), 'ystp-rest-seg' ) );

    $query = $ystp_r_real( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
    $in    = ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE_EN_SITE, 3 => YSTP_R_PRE_EN_SPECIAL ] );
    $out   = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', [ 'navigation_surface' => 'mini_cart' ] );
    t( '真正的 TranslatePress：件數句全是英文原文：整份回應逐字不變', ystp_r_same( $out, $in ), ystp_r_diff( $out, $in ) );

    // 名稱欄位：迷你購物車重畫（GET /cart?navigation_surface=mini_cart）
    $ystp_r_names = [ 'a1b2' => [ '經典禮盒', '紅色 / L' ], 3 => [ YSTP_R_NAME_RAW, '' ], 5 => [ "Amy's & Co 禮盒", '無譯文規格' ] ];
    $ystp_r_parts = [ [ 'default', '一般商品', true ], [ 'frozen', '冷凍', false ] ];
    $items = [];
    foreach ( $ystp_r_names as $key => [ $title, $variant ] ) {
        $items[ $key ] = ystp_r_line( $title, $variant );
    }
    $parts = [];
    foreach ( $ystp_r_parts as [ $key, $title, $selected ] ) {
        $parts[] = ystp_r_partition( $key, $title, $selected );
    }

    $query = $ystp_r_real( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
    $in    = ystp_r_names_payload( $items, $parts );
    $out   = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', [ 'navigation_surface' => 'mini_cart' ] );
    $want  = $in;
    $want['data']['items']['a1b2']['title']         = 'Classic Gift Box';
    $want['data']['items']['a1b2']['variant_label'] = 'Red / L';
    $want['data']['items'][3]['title']              = YSTP_R_NAME_EN;
    $want['data']['partitions'][0]['title']         = 'Regular items';
    $want['data']['partitions'][1]['title']         = 'Frozen';
    t( '真正的 TranslatePress：商品名、規格名稱、溫層名稱有譯文才翻、解回實體；沒有譯文的原樣；其他欄位逐字不變', ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );
    $rest_lookups = $query->looked_up;
    t( '真正的 TranslatePress：含撇號與 & 的商品名以頁面上的寫法查字典（' . YSTP_R_NAME_HTML . '）、字典只查一次',
        1 === $query->lookups && in_array( YSTP_R_NAME_HTML, $rest_lookups, true ) && ! in_array( YSTP_R_NAME_RAW, $rest_lookups, true ),
        "lookups={$query->lookups}\n" . ystp_r_compact_json( $rest_lookups ) );
    t( '真正的 TranslatePress：名稱沒有殘留分段標記', false === strpos( ystp_r_compact_json( $out ), 'ystp-rest-seg' ) );

    // 同一批名稱放進迷你購物車模板片段（templates/cart/mini-cart.php、partition-navigation.php 的寫法），交給 translate_page() 當頁面翻
    $page = '<div class="ys-ec-mini-cart-partitions">';
    foreach ( $ystp_r_parts as [ $key, $title, $selected ] ) {
        $page .= '<a class="ys-ec-mini-cart-partition-tab" href="https://example.test/en/?partition_key=' . esc_attr( $key ) . '" data-ys-ec-partition-tab="' . esc_attr( $key ) . '">'
            . "\n            " . esc_html( $title ) . "\n            "
            . '<span class="ys-ec-partition-tab__count" aria-label="1 件商品">1</span></a>';
    }
    $page .= '</div>';
    foreach ( $ystp_r_names as $key => [ $title, $variant ] ) {
        $page .= '<div class="ys-ec-mini-cart-item" data-key="' . esc_attr( (string) $key ) . '">'
            . '<div class="ys-ec-mini-cart-item-info">'
            . '<span class="ys-ec-mini-cart-item-title">' . esc_html( $title ) . '</span>'
            . ( '' !== $variant ? '<span class="ys-ec-mini-cart-item-variant">' . esc_html( $variant ) . '</span>' : '' )
            . '</div></div>';
    }
    $query    = $ystp_r_real( $base, 'en_US', '/en/' );
    $render   = TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' );
    $rendered = (string) $render->translate_page( $page );
    $page_lookups = $query->looked_up;
    $shown = static function ( string $html, string $class ): array {
        preg_match_all( '#<span class="' . preg_quote( $class, '#' ) . '">(.*?)</span>#s', $html, $m );
        return array_map( static fn( $s ) => html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $m[1] );
    };
    preg_match_all( '#data-ys-ec-partition-tab="[^"]*">(.*?)<span#s', $rendered, $tabs );
    $page_titles   = $shown( $rendered, 'ys-ec-mini-cart-item-title' );
    $page_variants = $shown( $rendered, 'ys-ec-mini-cart-item-variant' );
    $page_parts    = array_map( static fn( $s ) => html_entity_decode( trim( $s ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $tabs[1] );
    $rest_titles   = is_array( $out ) ? array_values( array_column( $out['data']['items'], 'title' ) ) : [];
    $rest_variants = is_array( $out ) ? array_values( array_filter( array_column( $out['data']['items'], 'variant_label' ), static fn( $v ) => '' !== $v ) ) : [];
    $rest_parts    = is_array( $out ) ? array_column( $out['data']['partitions'], 'title' ) : [];
    t( '首次渲染對照：頁面上的商品名在瀏覽器顯示的文字＝REST 重畫的商品名（有譯文、含實體、沒有譯文三種）',
        [ 'Classic Gift Box', YSTP_R_NAME_EN, "Amy's & Co 禮盒" ] === $page_titles && $page_titles === $rest_titles,
        '頁面：' . ystp_r_compact_json( $page_titles ) . "\nREST：" . ystp_r_compact_json( $rest_titles ) . "\n" . $rendered );
    t( '首次渲染對照：規格名稱相同', [ 'Red / L', '無譯文規格' ] === $page_variants && $page_variants === $rest_variants,
        '頁面：' . ystp_r_compact_json( $page_variants ) . "\nREST：" . ystp_r_compact_json( $rest_variants ) );
    t( '首次渲染對照：溫層名稱相同', [ 'Regular items', 'Frozen' ] === $page_parts && $page_parts === $rest_parts,
        '頁面：' . ystp_r_compact_json( $page_parts ) . "\nREST：" . ystp_r_compact_json( $rest_parts ) );
    $name_keys = [];
    foreach ( $ystp_r_names as [ $title, $variant ] ) {
        $name_keys[] = esc_html( $title );
        if ( '' !== $variant ) {
            $name_keys[] = esc_html( $variant );
        }
    }
    foreach ( $ystp_r_parts as [ , $title ] ) {
        $name_keys[] = esc_html( $title );
    }
    t( '首次渲染對照：每個名稱在頁面與 REST 查的是同一筆字典原文',
        [] === array_diff( $name_keys, $page_lookups ) && [] === array_diff( $name_keys, $rest_lookups ),
        '頁面缺：' . ystp_r_compact_json( array_values( array_diff( $name_keys, $page_lookups ) ) ) . "\nREST 缺：" . ystp_r_compact_json( array_values( array_diff( $name_keys, $rest_lookups ) ) ) );

    // 組合小字與購物車頁折扣列活動名（GET /cart?navigation_surface=cart）
    $ystp_r_notes     = [ 'c1' => '套組內', 'c2' => '連動配件', 'c3' => '無譯文小字' ];
    $ystp_r_discounts = [
        [ '夏季特賣', 'product', 18.0, 'percentage' ],
        [ YSTP_R_PROMO_RAW, 'order', 20.0, 'fixed_cart' ],
        [ '會員等級折扣', 'tier', 9.0, 'tier' ],
        [ '優惠券：SAVE10', 'coupon', 10.0, 'coupon' ],
        [ '無譯文活動', 'order', 5.0, 'fixed_cart' ],
    ];
    $items = [];
    foreach ( $ystp_r_notes as $key => $note ) {
        $items[ $key ] = ystp_r_line( '經典禮盒', '', [ 'combo_note' => $note ] );
    }
    $breakdown = [];
    foreach ( $ystp_r_discounts as [ $title, $level, $amount, $type ] ) {
        $breakdown[] = ystp_r_discount( $title, $level, $amount, $type );
    }
    $query = $ystp_r_real( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart' );
    $in    = ystp_r_names_payload( $items, [ ystp_r_partition( 'default', '一般商品', true ) ] );
    $in['data']['totals'] = ystp_r_totals_with( $breakdown );
    $out   = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', [ 'navigation_surface' => 'cart' ] );
    $want  = $in;
    foreach ( array_keys( $ystp_r_notes ) as $key ) {
        $want['data']['items'][ $key ]['title'] = 'Classic Gift Box';
    }
    $want['data']['items']['c1']['combo_note']       = 'Kit item';
    $want['data']['items']['c2']['combo_note']       = 'Linked accessory';
    $want['data']['partitions'][0]['title']          = 'Regular items';
    $want['data']['totals']['breakdown'][0]['title'] = 'Summer sale';
    $want['data']['totals']['breakdown'][1]['title'] = YSTP_R_PROMO_EN;
    $want['data']['totals']['breakdown'][2]['title'] = 'Member tier discount';
    $want['data']['totals']['breakdown'][3]['title'] = 'Coupon: SAVE10';
    t( '真正的 TranslatePress：組合小字與折扣列活動名有譯文才翻、解回實體；沒有譯文的原樣；金額與其他欄位逐字不變', ystp_r_same( $out, $want ), ystp_r_diff( $out, $want ) );
    $rest_lookups = $query->looked_up;
    t( '真正的 TranslatePress：含撇號與 & 的活動名以頁面上的寫法查字典（' . YSTP_R_PROMO_HTML . '）、字典只查一次',
        1 === $query->lookups && in_array( YSTP_R_PROMO_HTML, $rest_lookups, true ) && ! in_array( YSTP_R_PROMO_RAW, $rest_lookups, true ),
        "lookups={$query->lookups}\n" . ystp_r_compact_json( $rest_lookups ) );
    t( '真正的 TranslatePress：沒有譯文的活動名與組合小字交給 TranslatePress 寫入字串表',
        in_array( '無譯文活動', $query->inserted, true ) && in_array( '無譯文小字', $query->inserted, true ), ystp_r_compact_json( $query->inserted ) );

    // 首次渲染對照：3.0.6 templates/cart/mini-cart.php 的組合小字、templates/cart/cart.php 的折扣列（標籤規則照抄模板）
    $page = '';
    foreach ( $ystp_r_notes as $key => $note ) {
        $page .= '<div class="ys-ec-mini-cart-item" data-key="' . esc_attr( (string) $key ) . '"><div class="ys-ec-mini-cart-item-info">'
            . '<span class="ys-ec-mini-cart-item-title">' . esc_html( '經典禮盒' ) . '</span>'
            . '<span class="ys-ec-mini-cart-item-trial" data-ys-ec-mini-cart-combo-note>' . esc_html( $note ) . '</span>'
            . '</div></div>';
    }
    $page .= '<div class="ys-ec-cart-discount-rows" data-ys-ec-cart-discount-rows>';
    $ystp_r_labels = [];
    foreach ( $ystp_r_discounts as [ $title, $level, $amount ] ) {
        $label = match ( $level ) {
            'coupon'           => $title,
            'product', 'order' => '優惠促銷：' . $title,
            'tier'             => '會員折扣：' . $title,
            default            => '折扣：' . $title,
        };
        $ystp_r_labels[] = $label;
        $page .= '<div class="ys-ec-cart-totals-row ys-ec-cart-totals-discount">'
            . '<span class="ys-ec-cart-discount-label">' . esc_html( $label ) . '</span>'
            . '<span class="ys-ec-cart-discount">-$' . esc_html( (string) (int) $amount ) . '</span>'
            . '</div>';
    }
    $page .= '</div>';
    $query        = $ystp_r_real( $base, 'en_US', '/en/' );
    $render       = TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' );
    $rendered     = (string) $render->translate_page( $page );
    $page_lookups = $query->looked_up;
    preg_match_all( '#data-ys-ec-mini-cart-combo-note>(.*?)</span>#s', $rendered, $m_notes );
    preg_match_all( '#<span class="ys-ec-cart-discount-label">(.*?)</span>#s', $rendered, $m_labels );
    $decode      = static fn( array $list ): array => array_map( static fn( $s ) => html_entity_decode( trim( $s ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $list );
    $page_notes  = $decode( $m_notes[1] );
    $page_labels = $decode( $m_labels[1] );
    $rest_notes  = is_array( $out ) ? array_values( array_column( $out['data']['items'], 'combo_note' ) ) : [];
    $rest_titles = is_array( $out ) ? array_column( $out['data']['totals']['breakdown'], 'title' ) : [];
    t( '首次渲染對照：組合小字在頁面顯示的文字＝REST 重畫的組合小字（有譯文、沒有譯文）',
        [ 'Kit item', 'Linked accessory', '無譯文小字' ] === $page_notes && $page_notes === $rest_notes,
        '頁面：' . ystp_r_compact_json( $page_notes ) . "\nREST：" . ystp_r_compact_json( $rest_notes ) . "\n" . $rendered );
    $note_keys = array_map( 'esc_html', array_values( $ystp_r_notes ) );
    t( '首次渲染對照：組合小字在頁面與 REST 查的是同一筆字典原文',
        [] === array_diff( $note_keys, $page_lookups ) && [] === array_diff( $note_keys, $rest_lookups ),
        '頁面：' . ystp_r_compact_json( $page_lookups ) . "\nREST：" . ystp_r_compact_json( $rest_lookups ) );
    t( '首次渲染對照：優惠券列（標籤就是 title）頁面顯示＝REST 重畫、查同一筆字典原文',
        'Coupon: SAVE10' === ( $page_labels[3] ?? null ) && 'Coupon: SAVE10' === ( $rest_titles[3] ?? null )
        && in_array( esc_html( '優惠券：SAVE10' ), $page_lookups, true ) && in_array( esc_html( '優惠券：SAVE10' ), $rest_lookups, true ),
        '頁面：' . ystp_r_compact_json( $page_labels ) . "\nREST：" . ystp_r_compact_json( $rest_titles ) );
    $same_escape = true;
    foreach ( $ystp_r_discounts as $i => [ $title, $level ] ) {
        if ( 'coupon' === $level ) {
            continue;
        }
        $page_key = esc_html( $ystp_r_labels[ $i ] );
        $rest_key = esc_html( $title );
        $same_escape = $same_escape && in_array( $page_key, $page_lookups, true ) && in_array( $rest_key, $rest_lookups, true )
            && substr( $page_key, -strlen( $rest_key ) ) === $rest_key;
    }
    t( '首次渲染對照：其他層級的列，頁面查「前綴＋活動名」整串、REST 查活動名，兩邊活動名部分的轉義寫法相同（' . YSTP_R_PROMO_HTML . '）',
        $same_escape, '頁面：' . ystp_r_compact_json( $page_lookups ) . "\nREST：" . ystp_r_compact_json( $rest_lookups ) );

    // 字串表沒有譯文的訊息：TranslatePress 回原文並寫入字串表；填了譯文就翻（「已加入購物車。」「優惠碼無效或已停用。」）
    $added = [
        'success' => true,
        'code'    => 'cart_item_added',
        'message' => '已加入購物車。',
        'data'    => [ 'items' => [ 'p101_v7' => ystp_r_line( '經典禮盒' ) ], 'coupon' => null, 'totals' => [ 'subtotal' => 180.0, 'total' => 180.0, 'item_count' => 1 ] ],
        'meta'    => [ 'cart_count' => 1, 'timestamp' => 1766100000 ],
    ];
    $query = $ystp_r_real( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart/items' );
    unset( $query->dict['en_US']['已加入購物車。'] );
    $out   = ystp_r_echo( $added, '/ys-ecommerce-headless/v1/cart/items', 'POST', [ 'product_id' => 101, 'qty' => 1 ] );
    t( '真正的 TranslatePress：「已加入購物車。」字串表沒有譯文：回原文，並交給 TranslatePress 寫入字串表（之後可在字串翻譯的一般字串填譯文）',
        is_array( $out ) && '已加入購物車。' === $out['message'] && in_array( '已加入購物車。', $query->inserted, true ) && in_array( '已加入購物車。', $query->looked_up, true ),
        ystp_r_compact_json( [ 'message' => is_array( $out ) ? $out['message'] : null, 'inserted' => $query->inserted ] ) );
    t( '真正的 TranslatePress：同一回應的商品名照翻（有譯文）', is_array( $out ) && 'Classic Gift Box' === $out['data']['items']['p101_v7']['title'] );
    $query = $ystp_r_real( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart/items' );
    $out   = ystp_r_echo( $added, '/ys-ecommerce-headless/v1/cart/items', 'POST', [ 'product_id' => 101, 'qty' => 1 ] );
    t( '真正的 TranslatePress：「已加入購物車。」字串表有譯文：翻成英文', is_array( $out ) && 'Added to cart.' === $out['message'], is_array( $out ) ? (string) $out['message'] : '' );

    $coupon = [ 'success' => false, 'code' => 'coupon_invalid', 'message' => '優惠碼無效或已停用。', 'data' => [ 'reason_code' => 'coupon_not_found', 'coupon_code' => 'SAVE10' ], 'meta' => [ 'timestamp' => 1766100000 ] ];
    $query  = $ystp_r_real( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart/coupon' );
    unset( $query->dict['en_US']['優惠碼無效或已停用。'] );
    $out    = ystp_r_echo( $coupon, '/ys-ecommerce-headless/v1/cart/coupon', 'POST', [ 'code' => 'SAVE10' ] );
    t( '真正的 TranslatePress：「優惠碼無效或已停用。」字串表沒有譯文：回應逐字不變，並寫入字串表',
        ystp_r_same( $out, $coupon ) && in_array( '優惠碼無效或已停用。', $query->inserted, true ), ystp_r_compact_json( $query->inserted ) );
    $query  = $ystp_r_real( $base, 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/cart/coupon' );
    $out    = ystp_r_echo( $coupon, '/ys-ecommerce-headless/v1/cart/coupon', 'POST', [ 'code' => 'SAVE10' ] );
    t( '真正的 TranslatePress：「優惠碼無效或已停用。」字串表有譯文：翻成英文、券碼不動',
        is_array( $out ) && 'This coupon code is invalid or no longer active.' === $out['message'] && 'SAVE10' === $out['data']['coupon_code'] );

    $query = $ystp_r_real( $base, 'zh_TW', '/wp-json/ys-ecommerce-headless/v1/checkout/review' );
    $review = ystp_r_review_payload();
    $out    = ystp_r_echo( $review, '/ys-ecommerce-headless/v1/checkout/review' );
    t( '預設語言：回應逐字不變、沒有查字典', ystp_r_same( $out, $review ) && 0 === $query->lookups );

    /* ═════════════ 第三部分：YS CART 3.0.6 改用 __() 的字句改用 Gettext 譯文 ═════════════ */

    echo "\n== 第三部分：YS CART 改用 __() 的字句與 TranslatePress 的 Gettext 譯文 ==\n";

    /**
     * $wpdb 替身：只認本外掛查 Gettext 字串的 SQL（SHOW TABLES、tt LEFT JOIN ot），比照 MySQL 依 SQL 的網域與狀態條件篩選；
     * 查詢都要經過 prepare()。
     */
    class YSTP_R_Wpdb {
        public string $prefix = 'wp_';
        /** @var array<string, bool> 存在的資料表 */
        public array $tables = [];
        /** @var list<array{original:string,translated:string,domain:string,status:int,plural_form:int,context:?string}> */
        public array $gettext = [];
        /** @var list<string> */
        public array $queries = [];
        /** @var list<string> */
        public array $raw = [];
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
            $this->queries[] = (string) $sql;
            if ( ! isset( $this->prepared[ (string) $sql ] ) ) {
                $this->raw[] = (string) $sql;
            }
            return (string) $sql;
        }
        public function get_var( $sql ) {
            $sql = $this->take( $sql );
            if ( preg_match( "/^SHOW TABLES LIKE '(.*)'$/s", $sql, $m ) ) {
                $name = str_replace( [ '\\_', '\\%' ], [ '_', '%' ], stripslashes( $m[1] ) );
                return isset( $this->tables[ $name ] ) ? $name : null;
            }
            return null;
        }
        public function get_results( $sql ) {
            $sql = $this->take( $sql );
            if ( ! preg_match( '/FROM `(\w+)` AS tt LEFT JOIN `(\w+)` AS ot/', $sql, $m ) || ! isset( $this->tables[ $m[1] ], $this->tables[ $m[2] ] ) ) {
                return [];
            }
            $rows = $this->gettext;
            if ( preg_match( "/= '([^']*)' AND/", $sql, $d ) ) {
                $rows = array_filter( $rows, static fn( $r ) => $r['domain'] === $d[1] );
            }
            if ( preg_match( '/status IN \( ([\d, ]+) \)/', $sql, $s ) ) {
                $allowed = array_map( 'intval', explode( ',', $s[1] ) );
                $rows    = array_filter( $rows, static fn( $r ) => in_array( (int) $r['status'], $allowed, true ) );
            }
            if ( false !== strpos( $sql, "translated <> ''" ) ) {
                $rows = array_filter( $rows, static fn( $r ) => '' !== $r['translated'] );
            }
            return array_values( array_map( static fn( $r ) => (object) [ 'original' => $r['original'], 'translated' => $r['translated'], 'plural_form' => $r['plural_form'], 'context' => $r['context'] ], $rows ) );
        }
        public function gettext_selects(): int {
            return count( array_filter( $this->queries, static fn( $q ) => false !== strpos( $q, 'AS tt LEFT JOIN' ) ) );
        }
    }

    /** Gettext 字串表一列（網域 ys-cart、沒有 context、單數形、人工核可） */
    $ystp_r_gt = static function ( string $original, string $translated, array $over = [] ): array {
        return array_merge( [ 'original' => $original, 'translated' => $translated, 'domain' => 'ys-cart', 'status' => 2, 'plural_form' => 0, 'context' => 'trp_context' ], $over );
    };

    /** 一般字串與 Gettext 字串都填了譯文的字句：Gettext 譯文刻意寫得與一般字串不同，才分得出用了哪一筆 */
    $ystp_r_gettext_en = [
        '已加入購物車。'              => 'Added to your cart.',
        '優惠碼無效或已停用。'        => 'That coupon code is not valid or is no longer active.',
        '一般商品'                    => 'Standard items',
        '套組內'                      => 'In this kit',
        '預購 %d 件（以下單當下為準）' => '%d on pre-order (as of when you order)',
    ];
    // 版號只取開頭的數字部分比對（3.0.6-rc 算 3.0.6）
    $ystp_r_gate = defined( 'YS_ECOMMERCE_VERSION' ) && 1 === preg_match( '/^\d+(?:\.\d+)*/', (string) constant( 'YS_ECOMMERCE_VERSION' ), $ystp_r_vm )
        && version_compare( $ystp_r_vm[0], '3.0.6', '>=' );
    echo 'INFO: YS_ECOMMERCE_VERSION=' . ( defined( 'YS_ECOMMERCE_VERSION' ) ? constant( 'YS_ECOMMERCE_VERSION' ) : '（未定義）' )
        . '；' . ( $ystp_r_gate ? '應改用 Gettext 譯文' : '應維持查一般字串（0.18.4 行為）' ) . "\n";
    if ( '' !== $ystp_r_core_dir ) {
        foreach ( array_keys( $ystp_r_gettext_en ) as $ystp_r_s ) {
            echo 'INFO: 核心 ' . $ystp_r_core_version . ' 的「' . $ystp_r_s . '」' . ( isset( $ystp_r_core_gettext[ $ystp_r_s ] ) ? '以 __() 輸出' : '不是 __() 輸出' ) . "\n";
        }
        echo 'INFO: 核心 ' . $ystp_r_core_version . ' 的訪客長句「優惠碼無效或已停用；若是領券碼，請先登入會員再輸入。」'
            . ( isset( $ystp_r_core_gettext['優惠碼無效或已停用；若是領券碼，請先登入會員再輸入。'] ) ? '以 __() 輸出' : '不是 __() 輸出' ) . "\n";
    }

    /**
     * 這次的 Gettext 字串表：給 --core 時只放該版以 __() 輸出的字句（TranslatePress 只會從頁面的 gettext 呼叫收進這些字句）；
     * 沒給時全放（用來確認沒有 YS_ECOMMERCE_VERSION 時即使表裡有譯文也不用）。
     */
    $ystp_r_gettext_rows = static function () use ( $ystp_r_gettext_en, $ystp_r_core_dir, $ystp_r_core_gettext, $ystp_r_gt ): array {
        $rows = [];
        foreach ( $ystp_r_gettext_en as $original => $translated ) {
            if ( '' === $ystp_r_core_dir || isset( $ystp_r_core_gettext[ $original ] ) ) {
                $rows[] = $ystp_r_gt( $original, $translated );
            }
        }
        return $rows;
    };
    $ystp_r_expect = static function ( string $original, string $regular ) use ( $ystp_r_gate, $ystp_r_gettext_en, $ystp_r_core_dir, $ystp_r_core_gettext ): string {
        $in_table = isset( $ystp_r_gettext_en[ $original ] ) && ( '' === $ystp_r_core_dir || isset( $ystp_r_core_gettext[ $original ] ) );
        return ( $ystp_r_gate && $in_table ) ? $ystp_r_gettext_en[ $original ] : $regular;
    };
    /** 換一個請求：真正的 TranslatePress＋$wpdb 替身（Gettext 字串表存在） */
    $ystp_r_gettext_request = static function ( string $uri, array $rows, bool $tables = true ) use ( $ystp_r_real, $base ): array {
        $query = $ystp_r_real( $base, 'en_US', $uri );
        $db    = new YSTP_R_Wpdb();
        if ( $tables ) {
            $db->tables = [ 'wp_trp_gettext_en_us' => true, 'wp_trp_gettext_original_strings' => true ];
        }
        $db->gettext     = $rows;
        $GLOBALS['wpdb'] = $db;
        return [ $query, $db ];
    };

    // 「已加入購物車。」：一般字串與 Gettext 字串都有譯文
    [ $query, $db ] = $ystp_r_gettext_request( '/en/wp-json/ys-ecommerce-headless/v1/cart/items', $ystp_r_gettext_rows() );
    $out  = ystp_r_echo( $added, '/ys-ecommerce-headless/v1/cart/items', 'POST', [ 'product_id' => 101, 'qty' => 1 ] );
    $want = $ystp_r_expect( '已加入購物車。', 'Added to cart.' );
    t( 'Gettext／一般字串都有譯文的「已加入購物車。」：' . ( $ystp_r_gate ? '用 Gettext 譯文（不被一般字串蓋掉）' : '維持用一般字串的譯文' ) . "（應為 {$want}）",
        is_array( $out ) && $want === $out['message'], is_array( $out ) ? (string) $out['message'] : '' );
    t( '同一回應的商品名照查一般字串（Gettext 字串表沒有這筆）', is_array( $out ) && 'Classic Gift Box' === $out['data']['items']['p101_v7']['title'] );
    t( 'Gettext 字串只查一次、經過 prepare()、只查網域 ys-cart 與狀態 1、2',
        ( $ystp_r_gate ? 1 : 0 ) === $db->gettext_selects() && [] === $db->raw
        && ( ! $ystp_r_gate || ( false !== strpos( implode( "\n", $db->queries ), "= 'ys-cart' AND" ) && false !== strpos( implode( "\n", $db->queries ), 'status IN ( 1, 2 )' ) ) ),
        implode( "\n", $db->queries ) );
    t( '翻完後 trp_get_existing_translations 上沒有留下本外掛的回呼', [] === array_merge( ...array_values( $GLOBALS['ystp_r_filters']['trp_get_existing_translations'] ?? [ [] ] ) ) );

    // 一般字串沒有譯文、Gettext 有：3.0.6 用 Gettext 譯文且不寫入一般字串表；舊核心照 0.18.4 寫入一般字串表
    [ $query, $db ] = $ystp_r_gettext_request( '/en/wp-json/ys-ecommerce-headless/v1/cart/items', $ystp_r_gettext_rows() );
    unset( $query->dict['en_US']['已加入購物車。'] );
    $out      = ystp_r_echo( $added, '/ys-ecommerce-headless/v1/cart/items', 'POST', [ 'product_id' => 101, 'qty' => 1 ] );
    $want     = $ystp_r_expect( '已加入購物車。', '已加入購物車。' );
    $inserted = in_array( '已加入購物車。', $query->inserted, true );
    t( '一般字串沒有譯文的「已加入購物車。」：' . ( $want !== '已加入購物車。' ? '用 Gettext 譯文，不寫進一般字串表' : '回原文並寫進一般字串表（0.18.4 行為）' ),
        is_array( $out ) && $want === $out['message'] && ( $want !== '已加入購物車。' ? ! $inserted : $inserted ),
        ystp_r_compact_json( [ 'message' => is_array( $out ) ? $out['message'] : null, 'inserted' => $query->inserted ] ) );

    // Gettext 有這筆但沒有可用的譯文（未翻譯、相似字串、別的網域、有 context、複數形）：照查一般字串
    [ $query, $db ] = $ystp_r_gettext_request( '/en/wp-json/ys-ecommerce-headless/v1/cart/coupon', [
        $ystp_r_gt( '優惠碼無效或已停用。', '', [ 'status' => 0 ] ),
        $ystp_r_gt( '優惠碼無效或已停用。', 'Similar text', [ 'status' => 3 ] ),
        $ystp_r_gt( '優惠碼無效或已停用。', 'Other domain', [ 'domain' => 'woocommerce' ] ),
        $ystp_r_gt( '優惠碼無效或已停用。', 'With context', [ 'context' => 'button' ] ),
        $ystp_r_gt( '優惠碼無效或已停用。', 'Plural form', [ 'plural_form' => 1 ] ),
    ] );
    $out = ystp_r_echo( $coupon, '/ys-ecommerce-headless/v1/cart/coupon', 'POST', [ 'code' => 'SAVE10' ] );
    t( 'Gettext 字串沒有可用的譯文（未翻譯、相似字串、別的網域、有 context、複數形）：照用一般字串的譯文',
        is_array( $out ) && 'This coupon code is invalid or no longer active.' === $out['message'], is_array( $out ) ? (string) $out['message'] : '' );

    // 名稱（溫層名稱）、組合小字、HTML 片段裡的字句
    [ $query, $db ] = $ystp_r_gettext_request( '/en/wp-json/ys-ecommerce-headless/v1/cart', $ystp_r_gettext_rows() );
    $in   = ystp_r_names_payload( [ 'c1' => ystp_r_line( '經典禮盒', '', [ 'combo_note' => '套組內' ] ) ], [ ystp_r_partition( 'default', '一般商品', true ) ] );
    $in['data']['notice_html'] = '<p class="ys-ec-notice">已加入購物車。</p>';
    $out  = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', [ 'navigation_surface' => 'mini_cart' ] );
    $want_partition = $ystp_r_expect( '一般商品', 'Regular items' );
    $want_note      = $ystp_r_expect( '套組內', 'Kit item' );
    $want_html      = $ystp_r_expect( '已加入購物車。', 'Added to cart.' );
    t( "溫層名稱「一般商品」應為 {$want_partition}、組合小字「套組內」應為 {$want_note}；商品名照查一般字串",
        is_array( $out ) && $want_partition === $out['data']['partitions'][0]['title'] && $want_note === $out['data']['items']['c1']['combo_note']
        && 'Classic Gift Box' === $out['data']['items']['c1']['title'], ystp_r_compact_json( is_array( $out ) ? $out['data'] : $out ) );
    t( "HTML 片段裡的「已加入購物車。」應為 {$want_html}", is_array( $out ) && false !== strpos( (string) $out['data']['notice_html'], '>' . $want_html . '</p>' ),
        is_array( $out ) ? (string) $out['data']['notice_html'] : '' );

    // 有佔位符的字句：迷你購物車重畫時的預購件數句
    [ $query, $db ] = $ystp_r_gettext_request( '/en/wp-json/ys-ecommerce-headless/v1/cart?navigation_surface=mini_cart', $ystp_r_gettext_rows() );
    $out   = ystp_r_echo( ystp_r_preorder_payload( (object) [ 0 => YSTP_R_PRE1_ZH, 3 => YSTP_R_PRE3_ZH, 5 => '預購 兩 件（以下單當下為準）' ] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
    $lines = is_array( $out ) ? (array) $out['meta']['mini_cart_preorder']['lines'] : [];
    $want1 = ( $ystp_r_gate && ( '' === $ystp_r_core_dir || isset( $ystp_r_core_gettext['預購 %d 件（以下單當下為準）'] ) ) ) ? '1 on pre-order (as of when you order)' : YSTP_R_PRE1_EN;
    $want3 = ( $ystp_r_gate && ( '' === $ystp_r_core_dir || isset( $ystp_r_core_gettext['預購 %d 件（以下單當下為準）'] ) ) ) ? '3 on pre-order (as of when you order)' : YSTP_R_PRE3_EN;
    t( "預購件數句（Gettext 原文 預購 %d 件…）：件數帶進譯文（應為 {$want1}／{$want3}）；佔位符位置不是數字的句子不算",
        $want1 === ( $lines['0'] ?? $lines[0] ?? null ) && $want3 === ( $lines['3'] ?? $lines[3] ?? null ) && '預購 兩 件（以下單當下為準）' === ( $lines['5'] ?? $lines[5] ?? null ),
        ystp_r_compact_json( $lines ) );

    if ( $ystp_r_gate ) {
        // 譯文的佔位符與原文不同（sprintf 會出錯）：不用，照查一般字串
        [ $query, $db ] = $ystp_r_gettext_request( '/en/wp-json/ys-ecommerce-headless/v1/cart?navigation_surface=mini_cart', [
            $ystp_r_gt( '預購 %d 件（以下單當下為準）', '%s on pre-order and %d more' ),
        ] );
        $out   = ystp_r_echo( ystp_r_preorder_payload( (object) [ 3 => YSTP_R_PRE3_ZH ] ), '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
        $lines = is_array( $out ) ? (array) $out['meta']['mini_cart_preorder']['lines'] : [];
        t( '有佔位符的 Gettext 譯文與原文的佔位符不同：不用，照用一般字串的譯文', YSTP_R_PRE3_EN === ( $lines['3'] ?? $lines[3] ?? null ), ystp_r_compact_json( $lines ) );

        // 撇號：頁面上的寫法（&#039;）與 Gettext 原文（'）對得上；譯文的 HTML 經過 TranslatePress 的清理
        [ $query, $db ] = $ystp_r_gettext_request( '/en/wp-json/ys-ecommerce-headless/v1/cart', [
            $ystp_r_gt( "Tom's 套組", "Tom's kit<script>alert(1)</script>" ),
        ] );
        $in  = ystp_r_names_payload( [ 'c1' => ystp_r_line( "Tom's 套組" ) ], [] );
        $out = ystp_r_echo( $in, '/ys-ecommerce-headless/v1/cart', 'GET', $mini );
        t( "名稱以 esc_html() 的寫法送出（Tom&#039;s 套組）也對得上 Gettext 原文，譯文的 script 拿掉、實體解回",
            is_array( $out ) && "Tom's kit" === $out['data']['items']['c1']['title'], is_array( $out ) ? (string) $out['data']['items']['c1']['title'] : '' );

        // 站方讓 REST 也套用 Gettext（字句已帶 TranslatePress 的 gettext 標記）：不重複翻、不寫進一般字串表
        [ $query, $db ] = $ystp_r_gettext_request( '/en/wp-json/ys-ecommerce-headless/v1/cart/items', $ystp_r_gettext_rows() );
        $marked            = $added;
        $marked['message'] = '#!trpst#trp-gettext data-trpgettextoriginal=12#!trpen#Added to your cart.#!trpst#/trp-gettext#!trpen#';
        $out = ystp_r_echo( $marked, '/ys-ecommerce-headless/v1/cart/items', 'POST', [ 'product_id' => 101, 'qty' => 1 ] );
        t( '字句已帶 gettext 標記（站方讓 REST 套用 Gettext）：輸出譯文本身、沒有標記，不寫進一般字串表',
            is_array( $out ) && 'Added to your cart.' === $out['message'] && ! in_array( 'Added to your cart.', $query->inserted, true ),
            ystp_r_compact_json( [ 'message' => is_array( $out ) ? $out['message'] : null, 'inserted' => $query->inserted ] ) );

        // Gettext 字串表不存在：照 0.18.4 查一般字串，不報錯
        [ $query, $db ] = $ystp_r_gettext_request( '/en/wp-json/ys-ecommerce-headless/v1/cart/items', $ystp_r_gettext_rows(), false );
        $out = ystp_r_echo( $added, '/ys-ecommerce-headless/v1/cart/items', 'POST', [ 'product_id' => 101, 'qty' => 1 ] );
        t( 'Gettext 字串表不存在：照用一般字串的譯文、不查 Gettext 字串', is_array( $out ) && 'Added to cart.' === $out['message'] && 0 === $db->gettext_selects() );

        // 預設語言：不查 Gettext 字串
        [ $query, $db ] = $ystp_r_gettext_request( '/wp-json/ys-ecommerce-headless/v1/cart/items', $ystp_r_gettext_rows() );
        $GLOBALS['TRP_LANGUAGE'] = 'zh_TW';
        $out = ystp_r_echo( $added, '/ys-ecommerce-headless/v1/cart/items', 'POST', [ 'product_id' => 101, 'qty' => 1 ] );
        t( '預設語言：回應逐字不變、不查 Gettext 字串', ystp_r_same( $out, $added ) && [] === $db->queries );
    } else {
        t( '沒有改用 Gettext（YS CART 3.0.5.x 以前或未定義版本）：不查 Gettext 字串表', 0 === $db->gettext_selects(), implode( "\n", $db->queries ) );
    }
    unset( $GLOBALS['wpdb'] );
}

t( '本外掛與測試程式碼無 PHP 警告／注意', empty( $GLOBALS['ystp_r_notices'] ), implode( ' | ', array_slice( $GLOBALS['ystp_r_notices'], 0, 3 ) ) );

$pass = (int) $GLOBALS['ystp_r_pass'];
$fail = (int) $GLOBALS['ystp_r_fail'];
echo "\nRESULT: {$pass} passed, {$fail} failed\n";
exit( 0 === $fail ? 0 : 1 );
