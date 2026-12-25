<?php
/**
 * 單元測試：用店家在 TranslatePress 填的譯名搜尋商品（YSTPAddonsProductSearch）、結構化資料的名稱與說明（YSTPAddonsSchemaText）
 *
 * 執行：php tests/unit/store-names.php [--tp=<translatepress-multilingual 目錄>] [--core=<ys-cart 目錄>]
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks as Packs;
use YangSheep\TPAddons\Support\YSTPAddonsBuiltinTranslation as Builtin;
use YangSheep\TPAddons\Support\YSTPAddonsProductSearch as Search;
use YangSheep\TPAddons\Support\YSTPAddonsSchemaText as Schema;

if ( ! class_exists( Search::class ) || ! class_exists( Schema::class ) ) {
    t( '搜尋與結構化資料的類別存在', false );
    ystp_finish();
}
define( 'YS_ECOMMERCE_VERSION', '3.0.6' );

/** 商品表替身：只認依主鍵分批讀編號與名稱的查詢，而且要經過 prepare() */
class YSTP_Wpdb {
    public string $prefix     = 'wp_';
    public string $last_error = '';
    public bool $broken       = false;
    /** @var array<int, string> */
    public array $products = [];
    /** @var list<string> */
    public array $queries = [];
    private array $prepared = [];
    public function prepare( $sql, ...$values ) {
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
        if ( ! isset( $this->prepared[ $sql ] ) || 1 !== preg_match( '/^SELECT id, title FROM `wp_ys_ec_products` WHERE id > (\d+) ORDER BY id ASC LIMIT (\d+)$/', $sql, $m ) ) {
            throw new RuntimeException( '沒有預期的查詢：' . $sql );
        }
        if ( $this->broken ) {
            $this->last_error = 'Table is missing';
            return [];
        }
        $this->last_error = '';
        $out              = [];
        ksort( $this->products );
        foreach ( $this->products as $id => $title ) {
            if ( $id > (int) $m[1] && count( $out ) < (int) $m[2] ) {
                $out[] = (object) [ 'id' => (string) $id, 'title' => $title ];
            }
        }
        return $out;
    }
}

$products = [ 1 => '經典耳環', 2 => "Tom's 銀戒", 3 => '珍珠項鍊', 4 => '限定項鍊', 5 => '黑曜石手鍊', 7 => '免運費' ];
$dict     = [ 'en_US' => [
    '經典耳環'            => 'Classic Gold Earrings',
    'Tom&#039;s 銀戒'     => 'Tom&#8217;s Silver Ring &amp; Box',
    '珍珠項鍊'            => [ 'Pearl <b>Necklace</b>', 1 ],
    '黑曜石手鍊'          => [ '', 0 ],
    '限定項鍊'            => '限定項鍊',
] ];
$frontend = [ 'visibility' => 'frontend', 'status' => 'published' ];

/** 一次搜尋請求 */
$request = static function ( string $lang, array $settings = [] ) use ( $products, $dict ): YSTP_Query {
    $query               = ystp_request( $lang, '/en/shop/', $settings, [ Builtin::class, Search::class, Schema::class ] );
    $query->dict         = $dict;
    $GLOBALS['wpdb']           = new YSTP_Wpdb();
    $GLOBALS['wpdb']->products = $products;
    return $query;
};
$search = static fn( $phrase, ?array $args = null, $ids = [] ) => apply_filters( 'ys_ec_product_search_ids', $ids, $phrase, $args ?? [ 'visibility' => 'frontend', 'status' => 'published' ] );

echo "== 1. 譯名搜尋 ==\n";
$request( 'en_US' );
same( '英文商品名（部分、不分大小寫）', $search( 'gold earr' ), [ 1 ] );
same( '每個字都有、順序不同', $search( 'Earrings classic' ), [ 1 ] );
same( '有一個字沒有就不算', $search( 'classic ring box' ), [] );
same( '一般撇號找得到排版用撇號；實體解回', $search( "tom's silver ring & box" ), [ 2 ] );
same( '自動翻譯的譯名也算；標籤拿掉', $search( 'pearl necklace' ), [ 3 ] );
same( '還沒翻的商品找不到（與原來相同）', [ $search( '黑曜石' ), $search( '限定' ) ], [ [], [] ] );
same( '內建譯文不當成商品的譯名', $search( 'free shipping' ), [] );
same( '其他外掛已經找到的照留', $search( 'pearl', null, [ 9 ] ), [ 9, 3 ] );
same( '空白搜尋字', $search( '   ' ), [] );
same( '回傳值不是陣列時原樣回傳', apply_filters( 'ys_ec_product_search_ids', null, 'pearl', $frontend ), null );

echo "\n== 2. 什麼時候不處理 ==\n";
$request( 'en_US' );
same( '後台商品列表（沒有 visibility）', $search( 'pearl', [ 'status' => '' ] ), [] );
same( '而且沒有查資料庫', $GLOBALS['wpdb']->queries, [] );
$request( 'zh_TW' );
same( '預設語言頁', [ $search( 'pearl' ), $GLOBALS['wpdb']->queries ], [ [], [] ] );
$request( 'en_US', [ 'publish-languages' => [ 'zh_TW' ] ] );
same( '還沒發佈的語言', [ $search( 'pearl' ), $GLOBALS['wpdb']->queries ], [ [], [] ] );

echo "\n== 3. 查詢量 ==\n";
$query = $request( 'en_US' );
$search( 'pearl' );
$search( 'gold' );
same( '同一個請求只讀一次商品表、一次字串表', [ count( $GLOBALS['wpdb']->queries ), $query->lookups ], [ 1, 1 ] );
same( '快取 10 分鐘', array_values( $GLOBALS['ystp_transient_ttl'] ), [ 600 ] );
$kept  = $GLOBALS['ystp_transients'];
$query = $request( 'en_US' );
$GLOBALS['ystp_transients'] = $kept;
same( '下一個請求用快取、不查資料庫', [ $search( 'pearl' ), $GLOBALS['wpdb']->queries, $query->lookups ], [ [ 3 ], [], 0 ] );
$many = [];
$rows = [];
for ( $i = 1; $i <= 5600; $i++ ) {
    $many[ $i ]            = "商品{$i}";
    $rows[ "商品{$i}" ]    = "Item {$i}";
}
$query       = $request( 'en_US' );
$query->dict = [ 'en_US' => $rows ];
$GLOBALS['wpdb']->products = $many;
$found = $search( 'item' );
same( '一次最多 500 個', count( $found ), 500 );
same( '最多讀 5,000 個商品，每批 500 個', [ count( $GLOBALS['wpdb']->queries ), $search( 'item 5001' ), $search( 'item 5000' ) ], [ 10, [], [ 5000 ] ] );
$request( 'en_US' );
$GLOBALS['wpdb']->broken = true;
same( '商品表讀不到：不加、不快取', [ $search( 'pearl' ), $GLOBALS['ystp_transients'] ], [ [], [] ] );
unset( $GLOBALS['wpdb'] );
same( '沒有資料庫連線：不出錯', $search( 'pearl' ), [] );

echo "\n== 4. 結構化資料 ==\n";
$seo = static fn( $text, string $context = 'schema' ) => apply_filters( 'ys_ec_seo_text', $text, $context, [ 'object_type' => 'product', 'object_id' => 1, 'field' => 'title', 'locale' => 'en_US' ] );
$query = $request( 'en_US' );
Packs::reset();
$query->dict['en_US'] += [ '手工製作' => 'Handmade', '925 銀 &amp; 珍珠' => '925 silver &amp; pearls, 5 &lt; 6 mm', '第一行' => 'Line one', '第二行' => 'Line two' ];
same( '商品名：純文字（實體解回）', $seo( "Tom's 銀戒" ), "Tom\u{2019}s Silver Ring & Box" );
same( '譯文的標籤拿掉', $seo( '珍珠項鍊' ), 'Pearl Necklace' );
same( '說明逐段換；沒有譯文的段落照原文', $seo( "<p>手工製作</p>\n<p>925 銀 &amp; 珍珠</p><p>沒有翻過</p>" ), "<p>Handmade</p>\n<p>925 silver & pearls, 5 &lt; 6 mm</p><p>沒有翻過</p>" );
same( '說明用換行分段', $seo( "第一行\r\n第二行" ), "Line one\r\nLine two" );
same( '店家沒翻、內建有收錄的分類名稱', $seo( '全部商品' ), 'All products' );
same( '沒有譯文回原值', $seo( '限定項鍊' ), '限定項鍊' );
same( 'title、meta 原樣回傳（由 TranslatePress 處理）', [ $seo( '經典耳環', 'title' ), $seo( '經典耳環', 'meta' ) ], [ '經典耳環', '經典耳環' ] );
same( '非字串、空白原樣回傳', [ $seo( null ), $seo( ' ' ) ], [ null, ' ' ] );
$before = $query->lookups;
$seo( '經典耳環' );
$seo( '經典耳環' );
same( '同一段文字一個請求只查一次', $query->lookups - $before, 1 );
$query = $request( 'zh_TW' );
same( '預設語言頁：原值、不查', [ $seo( '經典耳環' ), $query->lookups ], [ '經典耳環', 0 ] );
$query              = $request( 'ja' );
$query->dict['ja']  = [ '經典耳環' => 'クラシックイヤリング' ];
same( '其他語言用店家的譯文、不用內建英文', [ $seo( '經典耳環' ), $seo( '全部商品' ) ], [ 'クラシックイヤリング', '全部商品' ] );

echo "\n== 5. 與 YS CART 原始碼對照 ==\n";
$core = $GLOBALS['ystp_args']['core'];
if ( '' === $core || ! is_file( $core . '/src/Models/YSProduct.php' ) ) {
    echo "SKIP: 沒有給 --core=\n";
} else {
    $model = (string) file_get_contents( $core . '/src/Models/YSProduct.php' );
    if ( ! str_contains( $model, 'ys_ec_product_search_ids' ) ) {
        echo "SKIP: 這版 YS CART 沒有 ys_ec_product_search_ids（搜尋照舊）\n";
    } else {
        t( 'YS CART 以（空陣列, 搜尋字, 查詢條件）呼叫', str_contains( $model, "apply_filters( 'ys_ec_product_search_ids', [], \$search, \$args )" ) );
        t( '前台查詢條件的 visibility 是 frontend', str_contains( $model, "'frontend' === (string) \$args['visibility']" ) );
    }
    $seo_file = $core . '/src/Frontend/YSSeoLanguage.php';
    if ( ! is_file( $seo_file ) ) {
        echo "SKIP: 這版 YS CART 沒有 ys_ec_seo_text（JSON-LD 照舊）\n";
    } else {
        t( 'YS CART 以 ys_ec_seo_text（文字, context, 參數）呼叫', str_contains( (string) file_get_contents( $seo_file ), "'ys_ec_seo_text'" ) );
    }
}

ystp_finish();
