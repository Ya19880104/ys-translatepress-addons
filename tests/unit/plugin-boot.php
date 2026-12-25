<?php
/**
 * 單元測試：外掛開機時，YS CART 相關功能與語言切換器的濾器都有掛上
 *
 * 執行：php tests/unit/plugin-boot.php
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Database\YSTPAddonsSettingsRepo;
use YangSheep\TPAddons\Support\YSTPAddonsModules;
use YangSheep\TPAddons\YSTPAddonsPlugin;

/**
 * 重新開機一次，回傳掛上的 濾器名稱 => [ 順位 => [ 類別, … ] ]
 *
 * @param list<string> $modules 啟用的模組
 */
$boot = static function ( array $modules, bool $admin ): array {
    ystp_request( 'en_US', '/en/' );
    $GLOBALS['ystp_is_admin']                        = $admin;
    $GLOBALS['ystp_options']['ys_tp_schema_version'] = YS_TP_VERSION;
    $status                                          = array_fill_keys( array_keys( YSTPAddonsModules::all() ), false );
    foreach ( $modules as $module ) {
        $status[ $module ] = true;
    }
    $key = ( new ReflectionClass( YSTPAddonsModules::class ) )->getConstant( 'STATUS_KEY' );
    ( new ReflectionProperty( YSTPAddonsSettingsRepo::class, 'cache' ) )->setValue( null, [ $key => $status, 'builtin_mode' => 'keep', 'hide_tp_upsell' => 0, 'switcher_floating_enabled' => 0, 'compat_auto_disable' => 0 ] );
    ( new ReflectionProperty( YSTPAddonsModules::class, 'status_cache' ) )->setValue( null, null );
    ( new ReflectionProperty( YSTPAddonsPlugin::class, 'instance' ) )->setValue( null, null );
    YSTPAddonsPlugin::instance();
    $out = [];
    foreach ( $GLOBALS['ystp_filters'] as $tag => $by_priority ) {
        foreach ( $by_priority as $priority => $callbacks ) {
            foreach ( $callbacks as [ $callback ] ) {
                $out[ $tag ][ $priority ][] = is_array( $callback ) ? basename( str_replace( '\\', '/', is_object( $callback[0] ) ? get_class( $callback[0] ) : $callback[0] ) ) . '::' . $callback[1] : 'other';
            }
        }
    }
    return $out;
};

$filters = $boot( [], false );
foreach ( [
    [ 'rest_pre_echo_response', 'YSTPAddonsRestTranslation' ],
    [ 'trp_before_translate_content', 'YSTPAddonsBuiltinTranslation' ],
    [ 'trp_node_accessors', 'YSTPAddonsBuiltinTranslation' ],
    [ 'init', 'YSTPAddonsBuiltinTranslation' ],
    [ 'trp_translateable_strings', 'YSTPAddonsPersonalData' ],
    [ 'wp_mail', 'YSTPAddonsPersonalData' ],
    [ 'wp_mail', 'YSTPAddonsStoreMail' ],
    [ 'ys_ec_product_search_ids', 'YSTPAddonsProductSearch' ],
    [ 'ys_ec_seo_text', 'YSTPAddonsSchemaText' ],
] as [ $tag, $class ] ) {
    t( "{$tag} ← {$class}", str_contains( json_encode( $filters[ $tag ] ?? [] ), $class . '::' ) );
}
$order = [];
foreach ( $filters['trp_get_existing_translations'] ?? [] as $priority => $callbacks ) {
    $order[ $priority ] = $callbacks;
}
ksort( $order );
$order = array_merge( ...array_values( $order ) );
$place = static fn( string $class ) => array_key_first( array_filter( $order, static fn( $name ) => str_starts_with( $name, $class ) ) );
t( '查字串的順序：先補內建譯文，再擋顧客資料', null !== $place( 'YSTPAddonsBuiltinTranslation' ) && null !== $place( 'YSTPAddonsPersonalData' ) && $place( 'YSTPAddonsBuiltinTranslation' ) < $place( 'YSTPAddonsPersonalData' ), implode( ' → ', $order ) );
t( 'TranslatePress 翻信（順位 1）之前記下收件人、之後清掉', isset( $filters['wp_mail'][0] ) && isset( $filters['wp_mail'][ PHP_INT_MAX ] ) );
t( '語言切換器模組停用：不碰 TranslatePress 切換器的檔案', ! str_contains( json_encode( $filters ), 'YSTPAddonsNativeSwitcherAssets' ) );

$switcher = array_key_first( array_filter( YSTPAddonsModules::all(), static fn( $meta ) => str_ends_with( (string) ( $meta['class'] ?? '' ), 'YSTPAddonsLanguageSwitcher' ) ) );
$filters  = $boot( [ (string) $switcher ], false );
t( '語言切換器模組啟用：頁面沒用到 TranslatePress 切換器時拿掉它的檔案', str_contains( json_encode( $filters['template_redirect'] ?? [] ), 'YSTPAddonsNativeSwitcherAssets::start' ) );

ystp_finish();
