<?php
/**
 * 單元測試共用：最小 WordPress 與 TranslatePress 替身（不需要 WordPress 與資料庫）
 *
 * 參數：
 *   --tp=<translatepress-multilingual 目錄>   載入真正的 TranslatePress 頁面翻譯程式（沒給時依序找環境變數
 *                                             YS_TP_TRANSLATEPRESS_DIR、與本外掛同層的 translatepress-multilingual）
 *   --core=<ys-cart 目錄>                     與該版 YS CART 的原始碼對照
 *   --flavor=<ys-cart-flavor-kit 目錄>        與該版自選口味外掛的原始碼對照
 *
 * @package YangSheep\TPAddons\Tests
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}

error_reporting( E_ALL );

$GLOBALS['ystp_args'] = [ 'tp' => '', 'core' => '', 'flavor' => '', 'access' => '' ];
foreach ( array_slice( $argv ?? [], 1 ) as $ystp_arg ) {
    if ( preg_match( '/^--(tp|core|flavor|access)=(.*)$/s', $ystp_arg, $ystp_m ) ) {
        $GLOBALS['ystp_args'][ $ystp_m[1] ] = rtrim( str_replace( '\\', '/', $ystp_m[2] ), '/' );
    }
}
if ( '' === $GLOBALS['ystp_args']['tp'] ) {
    $GLOBALS['ystp_args']['tp'] = (string) getenv( 'YS_TP_TRANSLATEPRESS_DIR' ) ?: str_replace( '\\', '/', dirname( __DIR__, 4 ) ) . '/translatepress-multilingual';
}
$GLOBALS['ystp_has_tp'] = is_file( $GLOBALS['ystp_args']['tp'] . '/includes/class-translation-render.php' );

define( 'ABSPATH', rtrim( str_replace( '\\', '/', sys_get_temp_dir() ), '/' ) . '/ystp-unit-no-such-root/' );
define( 'WP_HOME', 'https://example.test' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'YS_TP_VERSION', '0.0.0-test' );
define( 'YS_TP_PLUGIN_DIR', str_replace( '\\', '/', dirname( __DIR__, 3 ) ) . '/' );
define( 'YS_TP_PLUGIN_URL', WP_HOME . '/wp-content/plugins/ys-translatepress-addons/' );
define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
$_SERVER['HTTPS'] = 'on';

/* ───────────── WordPress 函式 ───────────── */

function ystp_reset_wp(): void {
    $GLOBALS['ystp_filters']      = [];
    $GLOBALS['ystp_cache']        = [];
    $GLOBALS['ystp_transients']   = [];
    $GLOBALS['ystp_transient_ttl'] = [];
    $GLOBALS['ystp_is_admin']     = false;
    $GLOBALS['ystp_is_ajax']      = false;
    $GLOBALS['ystp_caps']         = [];
    $GLOBALS['wp_current_filter'] = [];
    $_REQUEST                     = [];
    $_GET                         = [];
}
$GLOBALS['ystp_options'] = [];
ystp_reset_wp();

function add_filter( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['ystp_filters'][ $tag ][ $priority ][] = [ $cb, (int) $accepted_args ];
    return true;
}
function add_action( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
    return add_filter( $tag, $cb, $priority, $accepted_args );
}
function remove_filter( $tag, $cb, $priority = 10 ) {
    foreach ( $GLOBALS['ystp_filters'][ $tag ][ $priority ] ?? [] as $i => [ $registered ] ) {
        if ( $registered === $cb ) {
            unset( $GLOBALS['ystp_filters'][ $tag ][ $priority ][ $i ] );
            return true;
        }
    }
    return false;
}
function has_filter( $tag ) { return ! empty( $GLOBALS['ystp_filters'][ $tag ] ); }
/** 與 WordPress 相同：執行期間把濾器名稱放上 $wp_current_filter */
function apply_filters( $tag, $value, ...$rest ) {
    $GLOBALS['wp_current_filter'][] = $tag;
    try {
        $by_priority = $GLOBALS['ystp_filters'][ $tag ] ?? [];
        ksort( $by_priority );
        foreach ( $by_priority as $callbacks ) {
            foreach ( $callbacks as [ $cb, $accepted ] ) {
                $value = call_user_func_array( $cb, array_slice( array_merge( [ $value ], $rest ), 0, max( 1, $accepted ) ) );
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
    return empty( $GLOBALS['wp_current_filter'] ) ? false : end( $GLOBALS['wp_current_filter'] );
}
function doing_filter( $tag = null ) {
    return null === $tag ? ! empty( $GLOBALS['wp_current_filter'] ) : in_array( $tag, $GLOBALS['wp_current_filter'], true );
}
function add_shortcode( $tag, $cb ) {}
function did_action( $tag ) { return 1; }
function __return_false() { return false; }
function __return_true() { return true; }
function __return_empty_string() { return ''; }
function is_admin() { return $GLOBALS['ystp_is_admin']; }
function wp_doing_ajax() { return $GLOBALS['ystp_is_ajax']; }
function is_multisite() { return false; }
function is_feed() { return false; }
function is_customize_preview() { return false; }
function get_current_blog_id() { return 1; }
function current_user_can( $cap ) { return in_array( $cap, $GLOBALS['ystp_caps'] ?? [], true ); }
function get_locale() { return $GLOBALS['ystp_options']['WPLANG'] ?? 'zh_TW'; }
function determine_locale() { return get_locale(); }
function get_option( $name, $default = false ) { return $GLOBALS['ystp_options'][ $name ] ?? $default; }
function update_option( $name, $value ) { $GLOBALS['ystp_options'][ $name ] = $value; return true; }
function home_url( $path = '' ) { return WP_HOME . ( '' === $path ? '' : '/' . ltrim( (string) $path, '/' ) ); }
function admin_url( $path = '' ) { return WP_HOME . '/wp-admin/' . ltrim( (string) $path, '/' ); }
function wp_login_url() { return WP_HOME . '/wp-login.php'; }
function plugins_url( $path = '' ) { return WP_HOME . '/wp-content/plugins/' . ltrim( (string) $path, '/' ); }
/** TranslatePress 在非預設語言把 home_url 加上語言前綴，REST 根網址因此帶 /en/ */
function get_rest_url() {
    $settings = $GLOBALS['ystp_options']['trp_settings'] ?? [];
    $lang     = $GLOBALS['TRP_LANGUAGE'] ?? '';
    $slug     = $settings['url-slugs'][ $lang ] ?? '';
    return WP_HOME . ( ( '' !== $slug && $lang !== ( $settings['default-language'] ?? '' ) ) ? '/' . $slug : '' ) . '/wp-json/';
}
function get_permalink() { return WP_HOME . '/'; }
function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_json_encode( $data, $flags = 0, $depth = 512 ) { return json_encode( $data, $flags, $depth ); }
function esc_url_raw( $url, $protocols = null ) {
    return preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\\x80-\\xff]|i', '', str_replace( ' ', '%20', trim( (string) $url ) ) );
}
function esc_url( $url ) { return str_replace( [ '&', "'" ], [ '&#038;', '&#039;' ], esc_url_raw( $url ) ); }
function wp_strip_all_tags( $text, $remove_breaks = false ) {
    $text = strip_tags( (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text ) );
    return trim( $remove_breaks ? (string) preg_replace( '/[\r\n\t ]+/', ' ', $text ) : $text );
}
function wp_allowed_protocols() { return [ 'http', 'https', 'mailto', 'tel' ]; }
/** 與 WordPress 相同：已是實體的不再轉一次 */
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8', false ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8', false ); }
function wp_kses_post( $s ) {
    return preg_replace( '/&(?![a-zA-Z][a-zA-Z0-9]*;|#[0-9]+;|#x[0-9a-fA-F]+;)/', '&amp;', (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s ) );
}
function __( $s, $d = 'default' ) { return $s; }
function esc_attr__( $s, $d = 'default' ) { return esc_attr( $s ); }
function esc_html__( $s, $d = 'default' ) { return esc_html( $s ); }
function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
    $found = array_key_exists( $group . '|' . $key, $GLOBALS['ystp_cache'] );
    return $found ? $GLOBALS['ystp_cache'][ $group . '|' . $key ] : false;
}
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) { $GLOBALS['ystp_cache'][ $group . '|' . $key ] = $data; return true; }
function get_transient( $k ) { return $GLOBALS['ystp_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $e = 0 ) { $GLOBALS['ystp_transients'][ $k ] = $v; $GLOBALS['ystp_transient_ttl'][ $k ] = $e; return true; }
function delete_transient( $k ) { unset( $GLOBALS['ystp_transients'][ $k ] ); return true; }

/* ───────────── 本外掛的類別 ───────────── */

$GLOBALS['ystp_src'] = YS_TP_PLUGIN_DIR . 'src/';
spl_autoload_register( static function ( $class ) {
    $prefix = 'YangSheep\\TPAddons\\';
    if ( 0 !== strncmp( $prefix, $class, strlen( $prefix ) ) ) {
        return;
    }
    $file = $GLOBALS['ystp_src'] . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
    if ( is_file( $file ) ) {
        require_once $file;
    }
} );

/* ───────────── 記錄警告、回報結果 ───────────── */

$GLOBALS['ystp_notices'] = [];
set_error_handler( static function ( $errno, $errstr, $errfile, $errline ) {
    $file = str_replace( '\\', '/', (string) $errfile );
    if ( 0 === strpos( $file, YS_TP_PLUGIN_DIR ) ) {
        $GLOBALS['ystp_notices'][] = "{$errstr} @ {$file}:{$errline}";
    }
    return true;
} );

$GLOBALS['ystp_pass'] = 0;
$GLOBALS['ystp_fail'] = 0;

function t( string $name, bool $ok, string $detail = '' ): void {
    echo ( $ok ? 'PASS' : 'FAIL ***' ) . "  {$name}\n";
    if ( ! $ok && '' !== $detail ) {
        echo '        ' . str_replace( "\n", "\n        ", $detail ) . "\n";
    }
    $ok ? $GLOBALS['ystp_pass']++ : $GLOBALS['ystp_fail']++;
}

/** 相等檢查；不同時印出實際值與應有值 */
function same( string $name, $got, $want ): void {
    $show = static fn( $v ) => is_string( $v ) ? $v : (string) json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    t( $name, $got === $want, "實際：{$show( $got )}\n應為：{$show( $want )}" );
}

function ystp_finish(): void {
    t( '本外掛與測試程式碼沒有 PHP 警告', [] === $GLOBALS['ystp_notices'], implode( "\n", array_slice( $GLOBALS['ystp_notices'], 0, 5 ) ) );
    echo "\nRESULT: {$GLOBALS['ystp_pass']} passed, {$GLOBALS['ystp_fail']} failed\n";
    exit( 0 === $GLOBALS['ystp_fail'] ? 0 : 1 );
}

/* ───────────── TranslatePress 外殼 ───────────── */

function ystp_settings( array $over = [] ): array {
    return array_merge( [
        'default-language'                     => 'zh_TW',
        'publish-languages'                    => [ 'zh_TW', 'en_US', 'ja' ],
        'translation-languages'                => [ 'zh_TW', 'en_US', 'ja' ],
        'url-slugs'                            => [ 'zh_TW' => 'zh', 'en_US' => 'en', 'ja' => 'ja' ],
        'add-subdirectory-to-default-language' => 'no',
        'force-language-to-custom-links'       => 'yes',
        'native_or_english_name'               => 'native_name',
    ], $over );
}

/**
 * 字串表替身：與 TRP_Query 相同，狀態 0（未翻譯）的不回、結果最後經過 trp_get_existing_translations 濾器
 */
class YSTP_Query {
    /** @var array<string, array<string, array{0: string, 1: int}|string>> 語言 => 原文 => 譯文（或 [譯文, 狀態]） */
    public array $dict = [];
    public int $lookups = 0;
    /** @var list<string> */
    public array $looked_up = [];
    /** @var list<string> TranslatePress 交來新增（未翻譯）的字串 */
    public array $inserted = [];
    public function get_table_name( $language ) { return 'wp_trp_dictionary_zh_tw_' . strtolower( (string) $language ); }
    public function get_existing_translations( $strings, $language ) {
        if ( ! is_array( $strings ) || [] === $strings ) {
            return [];
        }
        $this->lookups++;
        $out = [];
        foreach ( $strings as $s ) {
            $this->looked_up[] = (string) $s;
            $row               = $this->dict[ $language ][ $s ] ?? null;
            if ( null !== $row ) {
                [ $translated, $status ] = is_array( $row ) ? $row : [ $row, 2 ];
                if ( 0 !== $status ) {
                    $out[ $s ] = (object) [ 'original' => $s, 'translated' => $translated, 'status' => $status ];
                }
            }
        }
        return apply_filters( 'trp_get_existing_translations', $out, 'SELECT ...', $strings, $language, null );
    }
    public function get_untranslated_strings( $strings, $language ) {
        $out = [];
        foreach ( (array) $strings as $s ) {
            $row = $this->dict[ $language ][ $s ] ?? null;
            if ( is_array( $row ) && 0 === $row[1] ) {
                $out[ $s ] = (object) [ 'original' => $s, 'id' => 1 ];
            }
        }
        return $out;
    }
    public function insert_strings( $strings, $language, $block_type = null ) {
        foreach ( (array) $strings as $s ) {
            $this->inserted[] = (string) $s;
        }
    }
    public function get_string_ids( $strings, $language ) {
        $out = [];
        foreach ( (array) $strings as $s ) {
            if ( isset( $this->dict[ $language ][ $s ] ) || in_array( $s, $this->inserted, true ) ) {
                $out[ $s ] = (object) [ 'id' => 7, 'original' => $s ];
            }
        }
        return $out;
    }
    public function original_strings_sync( $language, $strings ) { return []; }
    public function get_all_translation_blocks( $language ) { return []; }
    public function get_constant_not_translated() { return 0; }
    public function get_constant_machine_translated() { return 1; }
    public function get_constant_human_reviewed() { return 2; }
    public function get_constant_similar_translated() { return 3; }
    public function __call( $name, $args ) { return []; }
}
class YSTP_Manager {
    public function get_merge_rules() { return [ 'top_parents' => [ 'p', 'div', 'li', 'body' ], 'self_object_type' => [ 'translate-press' ], 'incompatible_self_closing_tags' => [] ]; }
    public function string_groups() { return [ 'metainformation' => 'Meta Information', 'stringlist' => 'String List', 'text' => 'Text', 'forms' => 'Forms', 'images' => 'Images', 'videos' => 'Videos', 'audios' => 'Audios', 'dynamicstrings' => 'Dynamic Strings' ]; }
}

if ( ! defined( 'YSTP_WITHOUT_TRANSLATEPRESS' ) ) {
    require_once __DIR__ . '/translatepress-shell.php';
}
