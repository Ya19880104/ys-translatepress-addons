<?php
/**
 * 語言切換器連結 × TranslatePress 連結改寫 — 單元測試（不需 WordPress）
 *
 * 以最小的 WordPress 函式替身，載入「真正的」TranslatePress 網址轉換器與輸出連結處理
 * （TRP_Url_Converter、TRP_Translation_Render::handle_custom_links_and_forms／render_default_language），
 * 驗證 [ys_language_switcher] 輸出的每個語言連結，經 TranslatePress 處理頁面輸出後仍指向正確語言：
 *
 * - 各語言連結正確（含三語言、首頁、帶查詢字串）
 * - 目前語言標示正確（is-current／aria-current／切換鈕顯示）
 * - 「強制自訂連結使用目前語言」（force-language-to-custom-links）開或關
 * - 預設語言是否使用子目錄（add-subdirectory-to-default-language）
 * - 網址 slug 翻譯開或關
 * - 切換器位於 gettext 區塊內（data-trp-gettext 祖先會讓 data-no-translation 失效）
 * - 不同頁面各自產生該頁的連結（不被前一頁固定）
 * - 最終輸出不殘留 #TRPLINKPROCESSED 標記
 *
 * 執行：
 *   php tests/unit/switcher-links.php [--tp=/path/to/translatepress-multilingual]
 * 未指定 --tp 時依序找：環境變數 YS_TP_TRANSLATEPRESS_DIR → 與本外掛同層的 translatepress-multilingual。
 *
 * 結束碼：0 全部通過；1 有失敗；2 找不到 TranslatePress（略過）。
 */

// 只准命令列執行（避免被當成網頁直接存取）
if ( 'cli' !== PHP_SAPI ) {
    exit;
}

error_reporting( E_ALL );

/* ───────────── 找 TranslatePress ───────────── */

$ystp_t_tp_dir = '';
foreach ( array_slice( $argv ?? [], 1 ) as $ystp_t_arg ) {
    if ( 0 === strpos( $ystp_t_arg, '--tp=' ) ) {
        $ystp_t_tp_dir = substr( $ystp_t_arg, 5 );
    }
}
if ( '' === $ystp_t_tp_dir && getenv( 'YS_TP_TRANSLATEPRESS_DIR' ) ) {
    $ystp_t_tp_dir = (string) getenv( 'YS_TP_TRANSLATEPRESS_DIR' );
}
if ( '' === $ystp_t_tp_dir ) {
    $ystp_t_tp_dir = dirname( __DIR__, 3 ) . '/translatepress-multilingual';
}
$ystp_t_tp_dir = rtrim( str_replace( '\\', '/', $ystp_t_tp_dir ), '/' );
if ( ! is_file( $ystp_t_tp_dir . '/includes/class-translation-render.php' ) ) {
    echo "SKIP: 找不到 TranslatePress（請以 --tp= 指定 translatepress-multilingual 目錄）\n";
    exit( 2 );
}
$ystp_t_tp_version = preg_match( '/^\s*Version:\s*(\S+)/mi', (string) file_get_contents( $ystp_t_tp_dir . '/index.php' ), $ystp_t_vm ) ? $ystp_t_vm[1] : '?';
echo "TranslatePress {$ystp_t_tp_version}（{$ystp_t_tp_dir}）\n";

/* ───────────── 常數 ───────────── */

define( 'ABSPATH', rtrim( str_replace( '\\', '/', sys_get_temp_dir() ), '/' ) . '/ystp-unit-no-such-root/' );
define( 'WP_HOME', 'https://example.test' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
$_SERVER['HTTPS'] = 'on';

/* ───────────── 最小 WordPress 替身 ───────────── */

$GLOBALS['ystp_t_filters']    = [];
$GLOBALS['ystp_t_cache']      = [];
$GLOBALS['ystp_t_transients'] = [];
$GLOBALS['ystp_t_options']    = [];
$GLOBALS['wp_current_filter'] = [];

function add_filter( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['ystp_t_filters'][ $tag ][ $priority ][] = [ $cb, (int) $accepted_args ];
    return true;
}
function add_action( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
    return add_filter( $tag, $cb, $priority, $accepted_args );
}
function apply_filters( $tag, $value, ...$rest ) {
    if ( empty( $GLOBALS['ystp_t_filters'][ $tag ] ) ) {
        return $value;
    }
    $by_priority = $GLOBALS['ystp_t_filters'][ $tag ];
    ksort( $by_priority );
    foreach ( $by_priority as $callbacks ) {
        foreach ( $callbacks as [ $cb, $accepted ] ) {
            $args  = array_slice( array_merge( [ $value ], $rest ), 0, max( 1, $accepted ) );
            $value = call_user_func_array( $cb, $args );
        }
    }
    return $value;
}
function add_shortcode( $tag, $cb ) {}
function is_admin() { return false; }
function is_multisite() { return false; }
function get_current_blog_id() { return 1; } // TranslatePress 3.4 起 URL 轉換器建構時會取用
function did_action( $tag ) { return 1; }    // 模擬前台渲染時點：wp_loaded 等核心動作都已觸發
function wp_allowed_protocols() {           // WordPress 預設清單；TranslatePress 3.4 剝標記時會檢查
    return [ 'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs', 'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn' ];
}
function current_user_can( $cap ) { return false; }
function get_locale() { return 'zh_TW'; }
function get_option( $name, $default = false ) {
    return $GLOBALS['ystp_t_options'][ $name ] ?? $default;
}
function home_url( $path = '' ) { return WP_HOME . ( '' === $path ? '' : '/' . ltrim( (string) $path, '/' ) ); }
function admin_url( $path = '' ) { return WP_HOME . '/wp-admin/' . ltrim( (string) $path, '/' ); }
function wp_login_url() { return WP_HOME . '/wp-login.php'; }
function plugins_url( $path = '' ) { return WP_HOME . '/wp-content/plugins/' . ltrim( (string) $path, '/' ); }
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
    // 與 WordPress 顯示用 esc_url 相同：保留 #、轉義 & 與單引號
    return str_replace( [ '&', "'" ], [ '&#038;', '&#039;' ], esc_url_raw( $url ) );
}
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function __( $s, $d = 'default' ) { return $s; }
function esc_attr__( $s, $d = 'default' ) { return esc_attr( $s ); }
function esc_html__( $s, $d = 'default' ) { return esc_html( $s ); }
function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
    $k = $group . '|' . $key;
    if ( array_key_exists( $k, $GLOBALS['ystp_t_cache'] ) ) {
        $found = true;
        return $GLOBALS['ystp_t_cache'][ $k ];
    }
    $found = false;
    return false;
}
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
    $GLOBALS['ystp_t_cache'][ $group . '|' . $key ] = $data;
    return true;
}
function get_transient( $k ) { return $GLOBALS['ystp_t_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $e = 0 ) { $GLOBALS['ystp_t_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['ystp_t_transients'][ $k ] ); return true; }

/* ───────────── TranslatePress 外殼替身（只替代主實例與 gettext 標籤清理） ───────────── */

class TRP_Translate_Press {
    public static $instance = null;
    public array $components = [];
    public static function get_trp_instance() { return self::$instance; }
    public function get_component( $name ) { return $this->components[ $name ] ?? null; }
}
class TRP_Translation_Manager {
    public static function strip_gettext_tags( $s ) { return $s; }
}
class YSTP_T_Languages {
    public function get_language_names( $codes, $type = 'english_name' ) {
        $all = [ 'zh_TW' => '繁體中文', 'en_US' => 'English', 'ja' => '日本語' ];
        $out = [];
        foreach ( (array) $codes as $c ) {
            $out[ $c ] = $all[ $c ] ?? $c;
        }
        return $out;
    }
}

/* ───────────── 載入真正的 TranslatePress 程式 ───────────── */

require_once $ystp_t_tp_dir . '/assets/lib/simplehtmldom/simple_html_dom.php';
require_once $ystp_t_tp_dir . '/includes/class-uri.php';
require_once $ystp_t_tp_dir . '/includes/functions.php';
require_once $ystp_t_tp_dir . '/includes/class-url-converter.php';
require_once $ystp_t_tp_dir . '/includes/class-translation-render.php';

/* ───────────── 載入本外掛 ───────────── */

$GLOBALS['ystp_t_plugin_src'] = str_replace( '\\', '/', dirname( __DIR__, 2 ) . '/src/' );
spl_autoload_register( static function ( $class ) {
    $prefix = 'YangSheep\\TPAddons\\';
    if ( 0 !== strncmp( $prefix, $class, strlen( $prefix ) ) ) {
        return;
    }
    $file = $GLOBALS['ystp_t_plugin_src'] . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
    if ( is_file( $file ) ) {
        require_once $file;
    }
} );

use YangSheep\TPAddons\Support\YSTPAddonsTP;
use YangSheep\TPAddons\Modules\LanguageSwitcher\YSTPAddonsLanguageSwitcher;
use YangSheep\TPAddons\Modules\Seo\YSTPAddonsSlugTranslator;

/* 本外掛程式碼發出的 PHP 警告／注意一律算失敗 */
$GLOBALS['ystp_t_notices'] = [];
set_error_handler( static function ( $errno, $errstr, $errfile, $errline ) {
    $file = str_replace( '\\', '/', (string) $errfile );
    if ( 0 === strpos( $file, $GLOBALS['ystp_t_plugin_src'] ) ) {
        $GLOBALS['ystp_t_notices'][] = "{$errstr} @ {$file}:{$errline}";
    }
    return true;
} );

/* ───────────── 測試工具 ───────────── */

$GLOBALS['ystp_t_pass'] = 0;
$GLOBALS['ystp_t_fail'] = 0;

function t( string $name, bool $ok, string $detail = '' ): void {
    echo ( $ok ? 'PASS' : 'FAIL ***' ) . "  {$name}\n";
    if ( ! $ok && '' !== $detail ) {
        echo "        {$detail}\n";
    }
    $ok ? $GLOBALS['ystp_t_pass']++ : $GLOBALS['ystp_t_fail']++;
}

/** TranslatePress 設定 */
function ystp_t_settings( array $over = [] ): array {
    return array_merge( [
        'default-language'                     => 'zh_TW',
        'publish-languages'                    => [ 'zh_TW', 'en_US' ],
        'translation-languages'                => [ 'zh_TW', 'en_US' ],
        'url-slugs'                            => [ 'zh_TW' => 'zh', 'en_US' => 'en', 'ja' => 'ja' ],
        'add-subdirectory-to-default-language' => 'no',
        'force-language-to-custom-links'       => 'yes',
        'native_or_english_name'               => 'native_name',
    ], $over );
}

/**
 * 模擬一次新的前台請求
 *
 * @param bool $slug 是否開啟網址 slug 翻譯（英文 about → about-us）
 */
function ystp_t_request( array $settings, string $lang, string $request_uri, bool $slug = false ): void {
    global $TRP_LANGUAGE;
    $GLOBALS['ystp_t_options']['trp_settings'] = $settings;
    $GLOBALS['ystp_t_cache']                   = []; // TP 的 trp 快取群組為 non-persistent：每請求重來
    $GLOBALS['ystp_t_filters']                 = [];
    $GLOBALS['ystp_t_transients']              = [];
    $TRP_LANGUAGE                              = $lang;
    $_SERVER['REQUEST_URI']                    = $request_uri;

    $trp                                     = new TRP_Translate_Press();
    $trp->components['url_converter']        = new TRP_Url_Converter( $settings );
    $trp->components['translation_render']   = new TRP_Translation_Render( $settings );
    $trp->components['languages']            = new YSTP_T_Languages();
    TRP_Translate_Press::$instance           = $trp;

    $r = new ReflectionClass( YSTPAddonsTP::class );
    $r->getProperty( 'trp' )->setValue( null, null );
    $r->getProperty( 'components' )->setValue( null, [] );

    $rs = new ReflectionClass( YSTPAddonsSlugTranslator::class );
    $rs->getProperty( 'map_cache' )->setValue( null, [] );
    if ( $slug ) {
        set_transient( 'ys_tp_slugmap_' . md5( 'en_US' ), [
            'out' => [ 'about' => 'about-us', 'contact' => 'contact-us' ],
            'in'  => [ 'about-us' => 'about', 'contact-us' => 'contact' ],
        ] );
        ( new YSTPAddonsSlugTranslator() )->boot(); // 前台：掛 trp_get_url_for_language（outbound）
    }
}

/**
 * 依 TranslatePress 輸出緩衝的分流處理整頁（start_output_buffer）：
 * - 預設語言 → render_default_language()
 * - 其他語言 → translate_page() 最後一步的 handle_custom_links_and_forms()
 */
function ystp_t_tp_process( string $fragment ): string {
    global $TRP_LANGUAGE;
    $render   = TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' );
    $settings = $GLOBALS['ystp_t_options']['trp_settings'];
    $doc      = '<!DOCTYPE html><html><head></head><body>' . $fragment . '</body></html>';
    if ( $TRP_LANGUAGE === $settings['default-language'] ) {
        return (string) $render->render_default_language( $doc );
    }
    $html = \TranslatePress\str_get_html( $doc, true, true, TRP_DEFAULT_TARGET_CHARSET, false, TRP_DEFAULT_BR_TEXT, TRP_DEFAULT_SPAN_TEXT );
    $html = $render->handle_custom_links_and_forms( $html );
    return (string) $html->save();
}

/** 取出所有帶 lang 屬性的 <a>：[ [lang, href], ... ] */
function ystp_t_links( string $html ): array {
    preg_match_all( '/<a\b([^>]*)>/i', $html, $m );
    $out = [];
    foreach ( $m[1] as $attrs ) {
        if ( ! preg_match( '/\blang="([^"]*)"/i', $attrs, $l ) ) {
            continue;
        }
        $href  = preg_match( '/\bhref="([^"]*)"/i', $attrs, $h ) ? html_entity_decode( $h[1], ENT_QUOTES ) : '';
        $out[] = [ 'lang' => $l[1], 'href' => $href ];
    }
    return $out;
}

const YSTP_T_STYLES = [ 'dropdown', 'inline', 'popup', 'floating', 'map' ];
const YSTP_T_NAMES  = [ 'zh_TW' => '繁體中文', 'en_US' => 'English', 'ja' => '日本語' ];

/**
 * 跑一個情境：五種樣式 × 連結正確 × 目前語言標示 × 無殘留標記
 *
 * @param array<string,string> $expected 語言碼 => 期望網址
 * @param callable|null        $wrap     包裝切換器 HTML（模擬所在位置）
 */
function ystp_t_scenario( string $label, array $settings, string $lang, string $uri, array $expected, bool $slug = false, ?callable $wrap = null ): void {
    echo "\n== {$label} ==\n";
    ystp_t_request( $settings, $lang, $uri, $slug );
    $switcher = new YSTPAddonsLanguageSwitcher();

    foreach ( YSTP_T_STYLES as $style ) {
        $raw   = $switcher->render( $style, 'both', 'bottom-right' );
        $final = ystp_t_tp_process( $wrap ? $wrap( $raw ) : $raw );
        $links = ystp_t_links( $final );

        $bad  = [];
        $seen = [];
        foreach ( $links as $l ) {
            $seen[ $l['lang'] ] = true;
            $want               = $expected[ $l['lang'] ] ?? '(未預期的語言)';
            if ( $l['href'] !== $want ) {
                $bad[] = "{$l['lang']}: {$l['href']}（應為 {$want}）";
            }
        }
        $missing = array_diff( array_keys( $expected ), array_keys( $seen ) );
        t( "[{$style}] 各語言連結經 TranslatePress 處理後正確", empty( $bad ) && empty( $missing ),
            implode( '；', $bad ) . ( $missing ? '；缺少 ' . implode( ',', $missing ) : '' ) );
        t( "[{$style}] 最終輸出無殘留 #TRPLINKPROCESSED", false === strpos( $final, 'TRPLINKPROCESSED' ) );

        // 目前語言標示
        preg_match_all( '/<li class="ystp-ls-item is-current"><a [^>]*\blang="([^"]+)"/', $raw, $cur_li );
        preg_match_all( '/<a [^>]*\blang="([^"]+)"[^>]*aria-current="true"/', $raw, $cur_aria );
        $li_ok   = ! empty( $cur_li[1] ) && [ $lang ] === array_values( array_unique( $cur_li[1] ) );
        $aria_ok = 'map' === $style ? empty( $cur_aria[1] ) : ( [ $lang ] === array_values( array_unique( $cur_aria[1] ) ) );
        $btn_ok  = true;
        if ( 'inline' !== $style ) {
            $btn_ok = (bool) preg_match( '/<button[^>]*class="ystp-ls-(?:toggle|fab)"[^>]*>(.*?)<\/button>/s', $raw, $btn )
                && false !== strpos( $btn[1], '>' . YSTP_T_NAMES[ $lang ] . '<' );
        }
        $pin_ok = true;
        if ( 'map' === $style ) {
            preg_match_all( '/<a class="ystp-ls-pin is-current"[^>]*\blang="([^"]+)"/', $raw, $pins );
            $pin_ok = [ $lang ] === array_values( array_unique( $pins[1] ) );
        }
        t( "[{$style}] 目前語言（{$lang}）標示正確", $li_ok && $aria_ok && $btn_ok && $pin_ok,
            'li=' . implode( ',', $cur_li[1] ) . ' aria=' . implode( ',', $cur_aria[1] ) . ' btn=' . ( $btn_ok ? 'ok' : 'ng' ) . ' pin=' . ( $pin_ok ? 'ok' : 'ng' ) );
    }
}

/* ═════════════ 情境 ═════════════ */

$base = ystp_t_settings();
$home = WP_HOME;

ystp_t_scenario( 'A. 英文頁｜預設語言無子目錄｜強制自訂連結＝開（實際回報情境）', $base, 'en_US', '/en/about/',
    [ 'zh_TW' => "{$home}/about/", 'en_US' => "{$home}/en/about/" ] );

ystp_t_scenario( 'B. 英文頁｜強制自訂連結＝關', ystp_t_settings( [ 'force-language-to-custom-links' => 'no' ] ), 'en_US', '/en/about/',
    [ 'zh_TW' => "{$home}/about/", 'en_US' => "{$home}/en/about/" ] );

ystp_t_scenario( 'C. 中文（預設語言）頁｜強制自訂連結＝開', $base, 'zh_TW', '/about/',
    [ 'zh_TW' => "{$home}/about/", 'en_US' => "{$home}/en/about/" ] );

ystp_t_scenario( 'C2. 中文（預設語言）頁｜強制自訂連結＝關', ystp_t_settings( [ 'force-language-to-custom-links' => 'no' ] ), 'zh_TW', '/about/',
    [ 'zh_TW' => "{$home}/about/", 'en_US' => "{$home}/en/about/" ] );

$subdir = ystp_t_settings( [ 'add-subdirectory-to-default-language' => 'yes' ] );
ystp_t_scenario( 'D. 英文頁｜預設語言使用子目錄（/zh/）｜強制自訂連結＝開', $subdir, 'en_US', '/en/about/',
    [ 'zh_TW' => "{$home}/zh/about/", 'en_US' => "{$home}/en/about/" ] );

ystp_t_scenario( 'D2. 英文頁｜預設語言使用子目錄｜強制自訂連結＝關', ystp_t_settings( [ 'add-subdirectory-to-default-language' => 'yes', 'force-language-to-custom-links' => 'no' ] ), 'en_US', '/en/about/',
    [ 'zh_TW' => "{$home}/zh/about/", 'en_US' => "{$home}/en/about/" ] );

$subdir_first_en = ystp_t_settings( [ 'add-subdirectory-to-default-language' => 'yes', 'publish-languages' => [ 'en_US', 'zh_TW' ] ] );
ystp_t_scenario( 'E. 中文頁｜子目錄＋第一發佈語言非預設（預設語言頁也會處理連結）', $subdir_first_en, 'zh_TW', '/zh/about/',
    [ 'zh_TW' => "{$home}/zh/about/", 'en_US' => "{$home}/en/about/" ] );

ystp_t_scenario( 'F. 英文頁｜網址 slug 翻譯＝開（about → about-us）｜強制自訂連結＝開', $base, 'en_US', '/en/about/',
    [ 'zh_TW' => "{$home}/about/", 'en_US' => "{$home}/en/about-us/" ], true );

ystp_t_scenario( 'F2. 英文頁｜網址 slug 翻譯＝開｜強制自訂連結＝關', ystp_t_settings( [ 'force-language-to-custom-links' => 'no' ] ), 'en_US', '/en/about/',
    [ 'zh_TW' => "{$home}/about/", 'en_US' => "{$home}/en/about-us/" ], true );

ystp_t_scenario( 'F3. 中文頁｜網址 slug 翻譯＝開', $base, 'zh_TW', '/about/',
    [ 'zh_TW' => "{$home}/about/", 'en_US' => "{$home}/en/about-us/" ], true );

ystp_t_scenario( 'G. 英文頁｜切換器位於 gettext 區塊內（data-trp-gettext 祖先）', $base, 'en_US', '/en/about/',
    [ 'zh_TW' => "{$home}/about/", 'en_US' => "{$home}/en/about/" ], false,
    static fn( string $h ): string => '<div data-no-translation data-trp-gettext>' . $h . '</div>' );

$three = ystp_t_settings( [ 'publish-languages' => [ 'zh_TW', 'en_US', 'ja' ], 'translation-languages' => [ 'zh_TW', 'en_US', 'ja' ] ] );
ystp_t_scenario( 'H. 日文頁｜三語言', $three, 'ja', '/ja/about/',
    [ 'zh_TW' => "{$home}/about/", 'en_US' => "{$home}/en/about/", 'ja' => "{$home}/ja/about/" ] );

ystp_t_scenario( 'I. 英文首頁', $base, 'en_US', '/en/',
    [ 'zh_TW' => "{$home}/", 'en_US' => "{$home}/en/" ] );

ystp_t_scenario( 'J. 英文頁帶查詢字串', $base, 'en_US', '/en/about/?ref=x',
    [ 'zh_TW' => "{$home}/about/?ref=x", 'en_US' => "{$home}/en/about/?ref=x" ] );

ystp_t_scenario( 'K. 另一頁（不被前一頁的連結固定）', $base, 'en_US', '/en/contact/',
    [ 'zh_TW' => "{$home}/contact/", 'en_US' => "{$home}/en/contact/" ] );

/* ───────────── 結構與介面契約 ───────────── */

echo "\n== 結構與介面契約 ==\n";
ystp_t_request( $base, 'en_US', '/en/about/' );
$switcher = new YSTPAddonsLanguageSwitcher();
foreach ( YSTP_T_STYLES as $style ) {
    $raw = $switcher->render( $style, 'both', 'bottom-right' );
    t( "[{$style}] 切換器外層帶 data-no-translation", (bool) preg_match( '/^<div class="ystp-ls [^"]*"[^>]*\sdata-no-translation[\s>]/', $raw ), substr( $raw, 0, 120 ) );
}

// 同一請求內指定其他網址：switcher_items 不記憶前一次結果
$items_about   = YSTPAddonsTP::switcher_items( "{$home}/en/about/" );
$items_contact = YSTPAddonsTP::switcher_items( "{$home}/en/contact/" );
$u = static fn( array $items, string $code ): string => (string) ( array_column( $items, 'url', 'code' )[ $code ] ?? '' );
t( 'switcher_items 依傳入網址各自計算（about／contact 不同）',
    0 === strpos( $u( $items_about, 'zh_TW' ), "{$home}/about/" ) && 0 === strpos( $u( $items_contact, 'zh_TW' ), "{$home}/contact/" ),
    $u( $items_about, 'zh_TW' ) . ' / ' . $u( $items_contact, 'zh_TW' ) );

// url_for_language 供重導／hreflang／sitemap 使用：絕不帶標記
t( 'url_for_language（重導／hreflang／sitemap 用）不帶標記',
    "{$home}/about/" === YSTPAddonsTP::url_for_language( 'zh_TW', "{$home}/en/about/" )
    && "{$home}/en/about/" === YSTPAddonsTP::url_for_language( 'en_US', "{$home}/en/about/" ) );

t( '本外掛程式碼無 PHP 警告／注意', empty( $GLOBALS['ystp_t_notices'] ), implode( ' | ', array_slice( $GLOBALS['ystp_t_notices'], 0, 3 ) ) );

$pass = (int) $GLOBALS['ystp_t_pass'];
$fail = (int) $GLOBALS['ystp_t_fail'];
echo "\nRESULT: {$pass} passed, {$fail} failed\n";
exit( 0 === $fail ? 0 : 1 );
