<?php
/**
 * 單元測試：TranslatePress 停用（沒有 TRP_Translate_Press 類別）、YS CART 停用時，新功能都不作用也不出錯
 *
 * 執行：php tests/unit/without-translatepress.php
 *
 * @package YangSheep\TPAddons\Tests
 */

define( 'YSTP_WITHOUT_TRANSLATEPRESS', true );
require __DIR__ . '/support/bootstrap.php';

$classes = [ 'YSTPAddonsBuiltinTranslation', 'YSTPAddonsProductSearch', 'YSTPAddonsSchemaText', 'YSTPAddonsPersonalData', 'YSTPAddonsStoreMail', 'YSTPAddonsRestTranslation' ];
foreach ( $classes as $name ) {
    $class = 'YangSheep\\TPAddons\\Support\\' . $name;
    if ( ! class_exists( $class ) ) {
        t( "{$name} 存在", false );
        continue;
    }
    ( new $class() )->boot();
}
t( '前提：沒有 TranslatePress', ! class_exists( 'TRP_Translate_Press' ) );

$GLOBALS['TRP_LANGUAGE']                 = 'en_US';
$GLOBALS['ystp_options']['trp_settings'] = ystp_settings();
$page = '<h2 class="ys-ec-title"><trp-gettext data-trpgettextoriginal=5>加入購物車</trp-gettext></h2>';
same( '頁面內容不變', apply_filters( 'trp_before_translate_content', $page ), $page );
same( '查字不補', apply_filters( 'trp_get_existing_translations', [], '', [ '加入購物車' ], 'en_US', null ), [] );
same( '信件不變', apply_filters( 'wp_mail', [ 'to' => 'a@example.org', 'message' => '王小明' ] ), [ 'to' => 'a@example.org', 'message' => '王小明' ] );
$GLOBALS['ystp_options']['admin_email'] = 'owner@example.test';
same( '寄給店家的信不變，也不動 TranslatePress 的頁面語言', [ apply_filters( 'wp_mail', [ 'to' => 'owner@example.test', 'message' => '王小明' ] )['message'], $GLOBALS['TRP_LANGUAGE'] ], [ '王小明', 'en_US' ] );
same( '節點清單不變', apply_filters( 'trp_node_accessors', [] ), [] );
same( '商品搜尋不加', apply_filters( 'ys_ec_product_search_ids', [ 3 ], 'ring', [ 'visibility' => 'frontend' ] ), [ 3 ] );
same( '結構化資料文字不變', apply_filters( 'ys_ec_seo_text', '經典耳環', 'schema', [] ), '經典耳環' );
$payload = [ 'data' => [ 'message' => '加入購物車' ] ];
$request = new class() {
    public function get_route() { return '/ys-ecommerce-headless/v1/cart'; }
    public function get_method() { return 'GET'; }
    public function get_param( $key ) { return null; }
};
same( 'REST 回應不變', apply_filters( 'rest_pre_echo_response', $payload, null, $request ), $payload );
t( '內建譯文取不到', ! class_exists( \YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks::class ) || null === \YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks::current() );

ystp_finish();
