<?php
/**
 * 單元測試共用：TranslatePress 主類別替身，找得到原始碼時載入真正的頁面翻譯程式
 *
 * @package YangSheep\TPAddons\Tests
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}

class TRP_Translate_Press {
    public static $instance = null;
    public array $components = [];
    public static function get_trp_instance() { return self::$instance; }
    public function get_component( $name ) { return $this->components[ $name ] ?? null; }
}

/** 取譯文裡原文的標記去除（只有第二版切換器等用到） */
class TRP_Translation_Manager {
    public static function strip_gettext_tags( $s ) { return $s; }
}

if ( $GLOBALS['ystp_has_tp'] ) {
    $GLOBALS['wp_rewrite'] = new stdClass();
    foreach ( [ '/assets/lib/simplehtmldom/simple_html_dom.php', '/includes/class-uri.php', '/includes/functions.php', '/includes/external-functions.php', '/includes/class-url-converter.php', '/includes/class-translation-render.php' ] as $ystp_file ) {
        require_once $GLOBALS['ystp_args']['tp'] . $ystp_file;
    }
    $ystp_ver = preg_match( '/^\s*Version:\s*(\S+)/mi', (string) file_get_contents( $GLOBALS['ystp_args']['tp'] . '/index.php' ), $ystp_m ) ? $ystp_m[1] : '?';
    echo "TranslatePress {$ystp_ver}（{$GLOBALS['ystp_args']['tp']}）\n";
}

/**
 * 模擬一次新的請求：TranslatePress 已依網址決定語言
 *
 * @param list<class-string> $boot 要開機的本外掛類別
 */
function ystp_request( string $lang, string $uri = '/', array $settings = [], array $boot = [] ): YSTP_Query {
    ystp_reset_wp();
    $settings                               = ystp_settings( $settings );
    $GLOBALS['ystp_options']['trp_settings'] = $settings;
    $GLOBALS['TRP_LANGUAGE']                = $lang;
    $_SERVER['REQUEST_URI']                 = $uri;

    $query                    = new YSTP_Query();
    $trp                      = new TRP_Translate_Press();
    $trp->components['query'] = $query;
    if ( $GLOBALS['ystp_has_tp'] ) {
        $trp->components['url_converter']       = new TRP_Url_Converter( $settings );
        $trp->components['translation_render']  = new TRP_Translation_Render( $settings );
        $trp->components['translation_manager'] = new YSTP_Manager();
    }
    TRP_Translate_Press::$instance = $trp;

    $tp = new ReflectionClass( \YangSheep\TPAddons\Support\YSTPAddonsTP::class );
    $tp->getProperty( 'trp' )->setValue( null, null );
    $tp->getProperty( 'components' )->setValue( null, [] );
    // 本外掛自己的設定（資料表替身不必認得讀設定的查詢）
    ( new ReflectionClass( \YangSheep\TPAddons\Database\YSTPAddonsSettingsRepo::class ) )->getProperty( 'cache' )->setValue( null, ( $GLOBALS['ystp_addon_settings'] ?? [] ) + [ 'builtin_mode' => null ] );
    foreach ( $boot as $class ) {
        if ( class_exists( $class ) ) {
            ( new $class() )->boot();
        }
    }
    return $query;
}

/** TranslatePress 在頁面上包住 gettext 字串的標記（translate_page() 開頭換成 <trp-gettext>） */
function ystp_gt( string $text, int $id = 5 ): string {
    return '#!trpst#trp-gettext data-trpgettextoriginal=' . $id . '#!trpen#' . $text . '#!trpst#/trp-gettext#!trpen#';
}
