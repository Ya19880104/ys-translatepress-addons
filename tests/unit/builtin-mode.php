<?php
/**
 * 單元測試：內建英文「保留現有／用內建覆蓋」與各影響幾句（YSTPAddonsBuiltinTranslation、YSTPAddonsBuiltinImpact）
 *
 * 執行：php tests/unit/builtin-mode.php --tp=<translatepress-multilingual 目錄>
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Support\YSTPAddonsBuiltinImpact as Impact;
use YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks as Packs;
use YangSheep\TPAddons\Support\YSTPAddonsBuiltinTranslation as Builtin;
use YangSheep\TPAddons\Support\YSTPAddonsRestTranslation as Rest;

if ( ! $GLOBALS['ystp_has_tp'] ) {
    echo "SKIP: 找不到 TranslatePress（請以 --tp= 指定）\n";
    exit( 2 );
}
define( 'YS_ECOMMERCE_VERSION', '3.0.6' );

$dict    = [ '購物車' => 'My basket', '會員中心' => [ 'Member zone', 1 ], '經典耳環' => 'Classic Earrings', '關於我們' => 'About us' ];
$gettext = static fn(): array => [
    'trp_context::0::ys-cart::會員中心'      => [ 'id' => 1, 'original' => '會員中心', 'domain' => 'ys-cart', 'translated' => 'Members', 'status' => 2 ],
    'trp_context::0::ys-cart::結帳'          => [ 'id' => 2, 'original' => null, 'tt_original' => '結帳', 'domain' => null, 'tt_domain' => 'ys-cart', 'translated' => 'Pay now', 'status' => 2 ],
    'trp_context::0::ys-cart::搜尋'          => [ 'id' => 3, 'original' => '搜尋', 'domain' => 'ys-cart', 'translated' => '', 'status' => 0 ],
    'trp_context::0::ys-cart::店家自己的字'  => [ 'id' => 4, 'original' => '店家自己的字', 'domain' => 'ys-cart', 'translated' => 'Own', 'status' => 2 ],
    'trp_context::0::other::會員中心'        => [ 'id' => 5, 'original' => '會員中心', 'domain' => 'other', 'translated' => 'Members', 'status' => 2 ],
];
/** 一次前台請求（$mode：keep、override） */
$request = static function ( string $mode, string $lang = 'en_US', array $settings = [], bool $preview = false ) use ( $dict, $gettext ): YSTP_Query {
    $GLOBALS['ystp_addon_settings'] = [ 'builtin_mode' => $mode ];
    $query                          = ystp_request( $lang, '/en/cart/', $settings, [ Rest::class, Builtin::class ] );
    $query->dict                    = [ 'en_US' => $dict ];
    if ( $preview ) {
        $_REQUEST['trp-edit-translation'] = 'preview';
    }
    $GLOBALS['trp_translated_gettext_texts'] = $gettext();
    do_action( 'init' );
    return $query;
};
$render = static fn( string $html ): string => TRP_Translate_Press::$instance->get_component( 'translation_render' )->translate_page( '<!DOCTYPE html><html><head><title>x</title></head><body><div class="ys-ec-page">' . $html . '</div></body></html>' );
$shown  = static fn( string $html ): string => trim( (string) preg_replace( '/\s*\|\s*$/', '', wp_strip_all_tags( str_replace( '</p>', ' | ', (string) preg_replace( '~^.*<body>|</body>.*$~s', '', $html ) ) ) ) );
$page   = '<p>購物車</p><p>會員中心</p><p>經典耳環</p><p>關於我們</p><p>運送方式</p><p>' . ystp_gt( '購物車' ) . '</p>';
$texts  = static fn(): array => array_column( $GLOBALS['trp_translated_gettext_texts'], 'translated', 'id' );

echo "== 1. 保留現有（預設） ==\n";
$query = $request( 'keep' );
same( '站上有譯文的照用，沒有的用內建', $shown( $render( $page ) ), 'My basket | Member zone | Classic Earrings | About us | Shipping method | My basket' );
same( 'Gettext 譯文不動', $GLOBALS['trp_translated_gettext_texts'], $gettext() );
$GLOBALS['ystp_addon_settings'] = [];
ystp_request( 'en_US', '/en/cart/', [], [ Builtin::class ] );
same( '沒有設定過：保留現有', Builtin::overrides(), false );

echo "\n== 2. 用內建覆蓋 ==\n";
$query = $request( 'override' );
same( '內建有的都用內建；內建沒有的（商品名、店家自己的頁面）照用站上的譯文', $shown( $render( $page ) ), 'Cart | My Account | Classic Earrings | About us | Shipping method | Cart' );
same( '沒有寫進字串表', $query->inserted, array_values( array_intersect( $query->inserted, [ 'x' ] ) ) );
same( 'Gettext：YS CART 網域、內建有收錄、已經有譯文的換成內建；其他不動', $texts(), [ 1 => 'My Account', 2 => 'Checkout', 3 => '', 4 => 'Own', 5 => 'Members' ] );
$rest = new class() {
    public function get_route() { return '/ys-ecommerce-headless/v1/checkout/process'; }
    public function get_method() { return 'POST'; }
    public function get_param( $key ) { return null; }
};
$query                              = $request( 'override' );
$query->dict['en_US']['庫存不足'] = 'Own words';
same( 'REST 回應', apply_filters( 'rest_pre_echo_response', [ 'success' => false, 'message' => '會員中心' ], null, $rest )['message'], 'My Account' );

echo "\n== 3. 不作用的時候 ==\n";
$request( 'override', 'en_US', [], true );
same( '翻譯編輯器預覽：顯示站上的譯文，店家才看得到自己填的', [ strpos( $render( '<p>購物車</p>' ), 'My basket' ) > 0, $GLOBALS['trp_translated_gettext_texts'] ], [ true, $gettext() ] );
$request( 'override', 'ja' );
same( '沒有內建譯文的語言', $GLOBALS['trp_translated_gettext_texts'], $gettext() );
$request( 'override', 'en_US', [ 'default-language' => 'ja' ] );
same( '預設語言不是中文', $GLOBALS['trp_translated_gettext_texts'], $gettext() );
$GLOBALS['ystp_addon_settings'] = [ 'builtin_mode' => 'override' ];
ystp_request( 'en_US', '/wp-admin/', [], [ Builtin::class ] );
$GLOBALS['ystp_is_admin']                = true;
$GLOBALS['trp_translated_gettext_texts'] = $gettext();
do_action( 'init' );
same( '後台頁面', $GLOBALS['trp_translated_gettext_texts'], $gettext() );

echo "\n== 4. 各影響幾句 ==\n";
class YSTP_ImpactDb {
    public string $prefix = 'wp_';
    public array $rows = [];
    public array $queries = [];
    private array $prepared = [];
    public function prepare( $sql, ...$values ) {
        $this->prepared[ $sql ] = 1 === count( $values ) && is_array( $values[0] ) ? $values[0] : $values;
        return $sql;
    }
    public function esc_like( $s ) { return $s; }
    public function get_var( $sql ) { return $this->prepared[ $sql ][0] ?? null; }
    public function get_results( $sql ) {
        $this->queries[] = $sql;
        if ( 1 !== preg_match( '/^SELECT original, translated, status FROM `wp_trp_(dictionary_zh_tw|gettext)_en_us` WHERE (original IN \( [%s, ]+ \)|domain LIKE %s) AND status <> 0 AND translated <> \'\'$/', $sql, $m ) ) {
            throw new RuntimeException( '沒有預期的查詢：' . $sql );
        }
        $wanted = $this->prepared[ $sql ];
        $rows   = array_filter( $this->rows[ $m[1] ] ?? [], static fn( $r ) => 0 !== $r[2] && ( 'gettext' === $m[1] ? 0 === strpos( $r[3], rtrim( $wanted[0], '%' ) ) : in_array( str_replace( '…', '...', $r[0] ), $wanted, true ) || in_array( $r[0], $wanted, true ) ) );
        return array_map( static fn( $r ) => (object) [ 'original' => $r[0], 'translated' => $r[1], 'status' => (string) $r[2] ], array_values( $rows ) );
    }
}
ystp_request( 'zh_TW', '/wp-admin/admin.php', [], [] );
add_filter( 'ys_tp_builtin_packs', static fn() => [ 'x' => [ 'active' => true, 'languages' => [ 'en' => [ '購物車' => 'Cart', '會員中心' => 'My Account', '結帳' => 'Checkout', '搜尋' => 'Search', '載入中...' => 'Loading…', '共 %d 件' => '%d item || %d items' ] ] ] ] );
Packs::reset();
$GLOBALS['wpdb']       = new YSTP_ImpactDb();
$GLOBALS['wpdb']->rows = [
    'dictionary_zh_tw' => [ [ '購物車', 'My basket', 2 ], [ '會員中心', 'My Account', 1 ], [ '搜尋', '', 0 ], [ '載入中…', 'Please wait', 2 ] ],
    'gettext'          => [ [ '結帳', 'Checkout', 3, 'ys-cart' ], [ '結帳', 'Pay', 1, 'ys-cart' ], [ '購物車', 'Cart', 2, 'ys-cart' ], [ '搜尋', 'Find', 2, 'other' ], [ '共 %d 件', '%d items', 2, 'ys-cart' ] ],
];
same( '有內建譯文的語言', Packs::languages(), [ 'en_US' ] );
same( '全部 6 句：站上有 4 句（一般字串或 Gettext 任一個有就算，寫法只差省略號的不算）、寫法不同 2 句、其中人工核可 1 句；和舊匯入檔相同的 Gettext 2 句', Impact::for_language( 'en_US' ), [ 'total' => 6, 'store' => 4, 'different' => 2, 'reviewed' => 1, 'imported' => 2 ] );
same( '沒有內建譯文的語言', Impact::for_language( 'ja' ), null );
ystp_request( 'zh_TW', '/wp-admin/admin.php', [ 'default-language' => 'en_US' ], [] );
Packs::reset();
same( '預設語言不是中文：沒有可用的語言', Packs::languages(), [] );
Packs::reset();

ystp_finish();
