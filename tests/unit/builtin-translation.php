<?php
/**
 * 單元測試：YS CART 內建英文接到 TranslatePress（YSTPAddonsBuiltinTranslation、YSTPAddonsBuiltinPacks）
 *
 * 1. 只在「目前頁面語言是英文、網站預設語言是中文」時作用；網站語言設成英文但沒有切換語言時一個字都不變
 * 2. 店家在 TranslatePress 填過的譯文優先，只補沒有譯文的；補的字不寫進資料庫、不送自動翻譯
 * 3. 不掛任何 gettext 濾器：YS CART 執行 __() 拿到的還是中文，寫進訂單、備註、日誌的字不會變英文；寄信期間不補
 * 4. 真正的 TranslatePress translate_page()：gettext 標記、屬性、腳本字典、JSON 屬性、內嵌腳本
 * 5. YS CART 停用、TranslatePress 停用、資料表查詢失敗時不出錯
 *
 * 執行：php tests/unit/builtin-translation.php --tp=<translatepress-multilingual 目錄> [--core=<ys-cart 目錄>]
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Support\YSTPAddonsBuiltinPack as Pack;
use YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks as Packs;
use YangSheep\TPAddons\Support\YSTPAddonsBuiltinTranslation as Builtin;

const YSTP_BOOT = [ Builtin::class ];

if ( ! class_exists( Builtin::class ) || ! class_exists( Packs::class ) ) {
    t( '內建英文的類別存在', false );
    ystp_finish();
}

/** 查一批字串，回傳 原文 => 譯文（沒有的不列） */
function ystp_lookup( YSTP_Query $query, array $strings, string $lang = 'en_US' ): array {
    $rows = $query->get_existing_translations( $strings, $lang );
    return is_array( $rows ) ? array_map( static fn( $r ) => $r->translated, $rows ) : [ 'result' => $rows ];
}

echo "== 1. 沒有 YS CART 時不作用 ==\n";
$query = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
same( 'YS CART 沒有啟用：不補', ystp_lookup( $query, [ '加入購物車' ] ), [] );
same( '頁面內容逐字不變', apply_filters( 'trp_before_translate_content', '<p><trp-gettext data-trpgettextoriginal=5>加入購物車</trp-gettext></p>' ), '<p><trp-gettext data-trpgettextoriginal=5>加入購物車</trp-gettext></p>' );

define( 'YS_ECOMMERCE_VERSION', '3.0.6' );
Packs::reset();

echo "\n== 2. 語言條件 ==\n";
$page  = '<p><trp-gettext data-trpgettextoriginal=5>加入購物車</trp-gettext></p><script id="ys-ec-cart-js-extra">var ysEcCart = {"texts":{"add":"加入購物車"}};</script>';
$query = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
same( '英文頁：沒有譯文的 YS CART 字句補英文', ystp_lookup( $query, [ '加入購物車', '共 3 件', '店家公告' ] ), [ '加入購物車' => 'Add to cart', '共 3 件' => '3 items' ] );
$rows = $query->get_existing_translations( [ '加入購物車' ], 'en_US' );
same( '補的資料列帶原文與「已翻譯」狀態（TranslatePress 才會採用、不當成相似字串）', [ $rows['加入購物車']->original, $rows['加入購物車']->status ], [ '加入購物車', 2 ] );
$query = ystp_request( 'en_GB', '/en/', [ 'publish-languages' => [ 'zh_TW', 'en_GB' ], 'translation-languages' => [ 'zh_TW', 'en_GB' ], 'url-slugs' => [ 'zh_TW' => 'zh', 'en_GB' => 'en' ] ], YSTP_BOOT );
same( '英式英文頁也補', ystp_lookup( $query, [ '加入購物車' ], 'en_GB' ), [ '加入購物車' => 'Add to cart' ] );

$query = ystp_request( 'ja', '/ja/', [], YSTP_BOOT );
same( '日文頁不補', ystp_lookup( $query, [ '加入購物車' ], 'ja' ), [] );
same( '日文頁內容逐字不變', apply_filters( 'trp_before_translate_content', $page ), $page );

$query = ystp_request( 'zh_TW', '/', [], YSTP_BOOT );
same( '預設語言（中文）頁內容逐字不變', apply_filters( 'trp_before_translate_content', $page ), $page );

// 網站語言是英文、TranslatePress 預設語言也是英文（沒有切換語言）
$GLOBALS['ystp_options']['WPLANG'] = 'en_US';
$query = ystp_request( 'en_US', '/', [ 'default-language' => 'en_US', 'publish-languages' => [ 'en_US', 'zh_TW' ] ], YSTP_BOOT );
same( '網站語言 en_US、沒有切換語言：查字不補', ystp_lookup( $query, [ '加入購物車' ] ), [] );
same( '網站語言 en_US、沒有切換語言：頁面一個字都不變', apply_filters( 'trp_before_translate_content', $page ), $page );
same( '網站語言 en_US、沒有切換語言：節點清單不變', apply_filters( 'trp_node_accessors', [ 'x' => [ 'accessor' => 'title' ] ] ), [ 'x' => [ 'accessor' => 'title' ] ] );
$query = ystp_request( 'en_US', '/en/', [ 'default-language' => 'ja', 'publish-languages' => [ 'ja', 'en_US' ] ], YSTP_BOOT );
same( '預設語言不是中文：不補', ystp_lookup( $query, [ '加入購物車' ] ), [] );
// 網站語言 en_US，但 TranslatePress 預設語言是中文、目前在英文頁：照英文頁處理
$query = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
same( '網站語言 en_US、中文為 TranslatePress 預設語言、在英文頁：照樣補', ystp_lookup( $query, [ '加入購物車' ] ), [ '加入購物車' => 'Add to cart' ] );
unset( $GLOBALS['ystp_options']['WPLANG'] );

echo "\n== 3. 店家的譯文優先 ==\n";
$query       = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
$query->dict = [ 'en_US' => [ '加入購物車' => [ 'Add to bag', 2 ], '結帳' => [ 'Check out now', 1 ], '免運費' => [ '', 0 ], '小計' => [ '', 1 ] ] ];
same( '人工核可與自動翻譯的譯文照用；還沒翻的（狀態 0）與空白譯文才補', ystp_lookup( $query, [ '加入購物車', '結帳', '免運費', '小計' ] ),
    [ '加入購物車' => 'Add to bag', '結帳' => 'Check out now', '小計' => 'Subtotal', '免運費' => 'Free' ] );
same( '沒有寫進字串表', $query->inserted, [] );
$query       = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
$query->dict = [ 'en_US' => [ '經典耳環' => 'Classic earrings' ] ];
$found       = ystp_lookup( $query, [ '「經典耳環」已售罄。', '「限定項鍊」已售罄。', '訂單 #EC100 已成立' ] );
same( '句子裡的商品名用店家譯文；商品名沒有譯文的整頁文字不套句型', [ $found['「經典耳環」已售罄。'] ?? null, $found['「限定項鍊」已售罄。'] ?? null ], [ '“Classic earrings” is sold out.', null ] );
same( '查詢失敗（false）原樣回傳', apply_filters( 'trp_get_existing_translations', false, '', [ '加入購物車' ], 'en_US', null ), false );
$_REQUEST['trp-edit-translation'] = 'preview';
$query->dict['en_US']['結帳']      = [ '', 0 ];
same( '翻譯編輯器預覽：照樣顯示英文', ystp_lookup( $query, [ '加入購物車', '結帳', '經典耳環' ] ), [ '經典耳環' => 'Classic earrings', '加入購物車' => 'Add to cart', '結帳' => 'Checkout' ] );
same( '翻譯編輯器預覽：把還沒收錄的字以「未翻譯」收進字串表，店家才能點選修改；已有的不重複收', $query->inserted, [ '加入購物車' ] );

echo "\n== 3b. 金額符號：YS CART 3.0.7 起翻譯頁寫「NT\$」 ==\n";
unset( $_REQUEST['trp-edit-translation'] );
$nt = static fn() => apply_filters( 'ys_ec_translates_nt_symbol', false );
ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
same( '英文頁：告訴 YS CART 句子裡可以寫「NT$」', $nt(), true );
ystp_request( 'zh_TW', '/', [], YSTP_BOOT );
same( '中文頁不變', $nt(), false );
ystp_request( 'ja', '/ja/', [], YSTP_BOOT );
same( '沒有內建譯文的語言（日文）不變：店家填過的整句是用「$」對的', $nt(), false );
same( '別的外掛已經回 true 時照它的', apply_filters( 'ys_ec_translates_nt_symbol', true ), true );
$query       = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
$query->dict = [ 'en_US' => [ '滿 $500 可用' => [ 'Orders over $500 only', 2 ] ] ];
same( '店家對「$」的整句填過的譯文照用，符號跟著換；沒填過的用內建的', ystp_lookup( $query, [ '滿 NT$500 可用', '滿 NT$800 可用', '滿 $500 可用' ] ),
    [ '滿 $500 可用' => 'Orders over $500 only', '滿 NT$500 可用' => 'Orders over NT$500 only', '滿 NT$800 可用' => str_replace( '$', 'NT$', ystp_lookup( $query, [ '滿 $800 可用' ] )['滿 $800 可用'] ) ] );
$row = static fn( string $words ): string => '<p class="ys-ec-hint"><trp-gettext data-trpgettextoriginal=5>' . $words . '</trp-gettext></p>';
same( '輸出層（用 __() 寫的字）也一樣', apply_filters( 'trp_before_translate_content', $row( '滿 NT$500 可用' ) . $row( '滿 $500 可用' ) ), $row( 'Orders over NT$500 only' ) . $row( 'Orders over $500 only' ) );
same( '沒有寫進字串表', $query->inserted, [] );

echo "\n== 4. 寫進資料庫的字維持中文 ==\n";
$query = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
$hooks = array_values( array_filter( array_keys( $GLOBALS['ystp_filters'] ), static fn( $h ) => 1 === preg_match( '/gettext|textdomain|locale|^trp_process_gettext/', (string) $h ) ) );
same( '沒有掛 gettext、語系檔、語系判斷的濾器', $hooks, [] );
same( 'YS CART 執行 __() 拿到的是中文', [ __( '加入購物車', 'ys-cart' ), apply_filters( 'gettext', '加入購物車', '加入購物車', 'ys-cart' ), apply_filters( 'gettext_ys-cart', '加入購物車', '加入購物車', 'ys-cart' ) ], [ '加入購物車', '加入購物車', '加入購物車' ] );
$plugin_files = '';
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( YS_TP_PLUGIN_DIR . 'languages', FilesystemIterator::SKIP_DOTS ) ) as $f ) {
    $plugin_files .= basename( (string) $f ) . "\n";
}
t( '外掛沒有附 ys-cart 的 .mo／.l10n.php／.json 語言檔', 1 !== preg_match( '/^ys-cart.*\.(?:mo|po|l10n\.php|json)$/m', $plugin_files ), $plugin_files );
$mail_seen = null;
add_filter( 'wp_mail', static function ( $args ) use ( $query, $page, &$mail_seen ) {
    $mail_seen = [ ystp_lookup( $query, [ '加入購物車' ] ), apply_filters( 'trp_before_translate_content', $page ) ];
    return $args;
} );
apply_filters( 'wp_mail', [ 'message' => '' ] );
same( '寄信期間不補（店家收到的信維持中文）', $mail_seen, [ [], $page ] );
$GLOBALS['ystp_is_admin'] = true;
same( '後台不補', ystp_lookup( $query, [ '加入購物車' ] ), [] );
$GLOBALS['ystp_is_ajax'] = true;
same( '前台發出的 admin-ajax 照補', ystp_lookup( $query, [ '加入購物車' ] ), [ '加入購物車' => 'Add to cart' ] );
$_REQUEST['action'] = 'trp_get_translations_regular';
same( 'TranslatePress 編輯器自己的 ajax 不補（編輯器要看到真正的字串表）', ystp_lookup( $query, [ '加入購物車' ] ), [] );

echo "\n== 5. 開關與附加外掛的字 ==\n";
$query = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
add_filter( 'ys_tp_builtin_translations_enabled', '__return_false' );
same( '濾器 ys_tp_builtin_translations_enabled 可以整個關掉', ystp_lookup( $query, [ '加入購物車' ] ), [] );
$query = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
add_filter( 'ys_tp_builtin_packs', static function ( $packs ) {
    $packs['demo-addon'] = [ 'languages' => [ 'en' => [ '選擇口味' => 'Choose flavors', '加入購物車' => 'Add-on wording' ] ], 'active' => true ];
    $packs['off-addon']  = [ 'languages' => [ 'en' => [ '沒啟用的外掛' => 'Inactive' ] ], 'active' => false ];
    $packs['bad']        = 'not an array';
    return $packs;
} );
Packs::reset();
same( '附加外掛可以各自登記一包；同一句以 YS CART 那包為準；沒啟用與格式不對的包略過', ystp_lookup( $query, [ '選擇口味', '加入購物車', '沒啟用的外掛' ] ), [ '選擇口味' => 'Choose flavors', '加入購物車' => 'Add to cart' ] );
$query = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
Packs::reset();
add_filter( 'ys_tp_builtin_strings', static fn( $strings, $language, $pack ) => 'ys-cart' === $pack ? array_merge( $strings, [ '加入購物車' => 'Add to basket' ] ) : $strings, 10, 3 );
same( '濾器 ys_tp_builtin_strings 可以改單一句', ystp_lookup( $query, [ '加入購物車' ] ), [ '加入購物車' => 'Add to basket' ] );
ystp_request( 'en_US' );
Packs::reset();

echo "\n== 6. 輸出層：gettext 標記、屬性、腳本 ==\n";
$run = static fn( string $html ): string => (string) apply_filters( 'trp_before_translate_content', $html );
$gt  = static fn( string $text, int $id = 5 ): string => "<trp-gettext data-trpgettextoriginal={$id}>{$text}</trp-gettext>";

$query       = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
$query->dict = [ 'en_US' => [ '經典耳環' => 'Classic &amp; "gold" earrings', '會員折扣' => 'VIP discount' ] ];
same( 'gettext 標記裡的中文換英文、標記照留', $run( '<h2>' . $gt( '加入購物車' ) . '</h2>' ), '<h2>' . $gt( 'Add to cart' ) . '</h2>' );
same( '已經是英文的（店家填過譯文）不動', $run( $gt( 'Add to bag' ) ), $gt( 'Add to bag' ) );
same( '店家以前在一般字串填過同一句：用店家的', $run( $gt( '會員折扣' ) ), $gt( 'VIP discount' ) );
same( '代入值之後的句子', $run( $gt( '共 3 件' ) ), $gt( '3 items' ) );
same( '商品名用店家譯文，引號不會弄壞屬性', $run( '<a aria-label="' . $gt( '加入經典耳環' ) . '">x</a>' ), '<a aria-label="' . $gt( 'Add Classic &amp; &quot;gold&quot; earrings' ) . '">x</a>' );
same( '商品名沒有譯文：句子翻、商品名照原文', $run( $gt( '「限定項鍊」已售罄。' ) ), $gt( '“限定項鍊” is sold out.' ) );
same( '標記裡還有標記：整句先比', $run( $gt( '共 ' . $gt( '3', 6 ) . ' 件' ) ), $gt( '3 items' ) );
same( '標記裡還有標記：整句沒收錄時翻裡面那句', $run( $gt( '店家公告 ' . $gt( '加入購物車', 6 ) . ' 結尾' ) ), $gt( '店家公告 ' . $gt( 'Add to cart', 6 ) . ' 結尾' ) );
same( '標記裡有 HTML：逐段翻', $run( $gt( '<b>加入購物車</b><i>結帳</i>' ) ), $gt( '<b>Add to cart</b><i>Checkout</i>' ) );
same( '跳脫過的標記（屬性內）', $run( '<i title="&lt;trp-gettext data-trpgettextoriginal=5&gt;加入購物車&lt;/trp-gettext&gt;">x</i>' ), '<i title="&lt;trp-gettext data-trpgettextoriginal=5&gt;Add to cart&lt;/trp-gettext&gt;">x</i>' );
same( '重複執行結果不變', $run( $run( '<h2>' . $gt( '加入購物車' ) . '</h2>' ) ), '<h2>' . $gt( 'Add to cart' ) . '</h2>' );
same( '沒有標記的文字留給 TranslatePress（不在這裡改）', $run( '<p>加入購物車</p>' ), '<p>加入購物車</p>' );
same( '陣列等非字串原樣回傳', apply_filters( 'trp_before_translate_content', null ), null );

$json = '{"nonce":"a1b2","texts":{"cart.add":"\u52a0\u5165\u8cfc\u7269\u8eca","cart.count":"<trp-gettext data-trpgettextoriginal=9>\u5171 %d \u4ef6<\/trp-gettext>","own":"\u5e97\u5bb6\u516c\u544a"},"items":{},"cart":{"title":"\u52a0\u5165\u8cfc\u7269\u8eca","city":"\u53f0\u5317\u5e02"},"rate":1.50}';
$want = '{"nonce":"a1b2","texts":{"cart.add":"Add to cart","cart.count":"%d items","own":"\u5e97\u5bb6\u516c\u544a"},"items":{},"cart":{"title":"\u52a0\u5165\u8cfc\u7269\u8eca","city":"\u53f0\u5317\u5e02"},"rate":1.50}';
same( '腳本字典：texts 裡的值換英文；商品名、地址等資料、空物件、數字寫法都不變', $run( "<script id=\"ys-ec-cart-js-extra\">\nvar ysEcCart = {$json};\n//# sourceURL=x\n</script>" ), "<script id=\"ys-ec-cart-js-extra\">\nvar ysEcCart = {$want};\n//# sourceURL=x\n</script>" );
same( '腳本字典：labels、componentLabels 也換；鍵名是中文時不動', $run( '<script id="ys-ec-storefront-sdk-js-extra">var a = {"labels":{"加入購物車":"結帳"},"componentLabels":{"mini":{"title":"購物車"}}};</script>' ), '<script id="ys-ec-storefront-sdk-js-extra">var a = {"labels":{"加入購物車":"Checkout"},"componentLabels":{"mini":{"title":"Cart"}}};</script>' );
$gated = static fn( string $empty, string $open ): string => '<script id="ys-ca-frontend-js-before">window.YS_CA_Frontend = ' . json_encode( [ 'namespace' => 'ys-cart/v1', 'endpoints' => [ 'read' => '/ys-cart/v1/read' ], 'i18n' => [ 'empty' => $empty, 'open' => $open ] ], JSON_UNESCAPED_UNICODE ) . ';</script>';
same( '內容權限外掛的可閱讀清單：腳本裡用 __() 寫的字換英文，沒有標記的資料不動', [ $run( $gated( $gt( '購物車' ), $gt( '結帳' ) ) ), $run( $gated( '購物車', $gt( '結帳' ) ) ) ], [ $gated( 'Cart', 'Checkout' ), $gated( '購物車', 'Checkout' ) ] );
same( '別的外掛的腳本不動', $run( '<script id="other-js-extra">var a = {"texts":{"x":"加入購物車"}};</script>' ), '<script id="other-js-extra">var a = {"texts":{"x":"加入購物車"}};</script>' );
same( 'JSON-LD 不在這裡改', $run( '<script type="application/ld+json">{"name":"加入購物車","x":"ys-ec-"}</script>' ), '<script type="application/ld+json">{"name":"加入購物車","x":"ys-ec-"}</script>' );
$inline = "<script>\n(function(){ var f = document.getElementById('ys-ec-form'); // 說明：'加入購物車'\n/* \"結帳\" */ f.textContent = '加入購物車'; f.title = \"結帳\"; f.name = '店家公告'; f.x = 'it\\'s 加入購物車'; })();\n</script>";
$expect = "<script>\n(function(){ var f = document.getElementById('ys-ec-form'); // 說明：'加入購物車'\n/* \"結帳\" */ f.textContent = 'Add to cart'; f.title = \"Checkout\"; f.name = '店家公告'; f.x = 'it\\'s 加入購物車'; })();\n</script>";
same( '範本裡的內嵌腳本：整個字面字相同才換，註解與其他字不動', $run( $inline ), $expect );
$inline = '<script>var form = document.getElementById("ys-ec-form"); var LABEL = "' . str_replace( '/', '\\/', $gt( '%s：' ) ) . '"; var OWN = "' . str_replace( '/', '\\/', $gt( '店家公告' ) ) . '";</script>';
same( '內嵌腳本裡用 __() 寫的字串變數：帶著 TranslatePress 標記也認得；沒有收錄的不動', $run( $inline ), str_replace( '"' . str_replace( '/', '\\/', $gt( '%s：' ) ) . '"', '"%s: "', $inline ) );
$inline = "<script>var parts = document.getElementById('ys-ec-form').value.split('，'); var x = '；' + '：';</script>";
same( '內嵌腳本裡只有標點：不動（可能是拿來拆字的）', $run( $inline ), $inline );
$mark   = static fn( string $text ): string => str_replace( '/', '\\/', $gt( $text ) );
$inline = "<script>var form = document.getElementById('ys-ec-form'); add('訂單編號：', LABELS['訂單編號'].replace('%s', number)); var LABELS = {\"訂單編號\":\"" . $mark( '複製訂單編號 %s' ) . "\",\"物流單號\":\"複製物流單號 %s\"}; add('物流單號：', LABELS['物流單號']); text.textContent = '複製'; cart.title = '購物車';</script>";
$expect = "<script>var form = document.getElementById('ys-ec-form'); add('Order number: ', LABELS['訂單編號'].replace('%s', number)); var LABELS = {\"訂單編號\":\"Copy order number %s\",\"物流單號\":\"複製物流單號 %s\"}; add('Tracking number: ', LABELS['物流單號']); text.textContent = 'Copy'; cart.title = 'Cart';</script>";
same( '內嵌腳本用中文當鍵查字典：鍵不動、用 __() 寫的值換英文，沒有標記的值不動', $run( $inline ), $expect );
$inline = '<script>var form = document.getElementById("ys-ec-form"); var MAP = {"\u8a02\u55ae\u7de8\u865f":1}; show(MAP["訂單編號"], "複製");</script>';
same( '鍵寫成 \\u 編碼也認得', $run( $inline ), str_replace( '"複製"', '"Copy"', $inline ) );
$query->dict = [ 'en_US' => [ '會員' => 'Member', '王小明' => 'Ming' ] ];
foreach ( [ '會員', '王小明' ] as $name ) {
    same( "顧客的名稱「{$name}」包在 data-no-translation 裡：句子翻、名稱不動", $run( '<h2>' . $gt( "您好，<span data-no-translation>{$name}</span>" ) . '</h2>' ), '<h2>' . $gt( "Hello, <span data-no-translation>{$name}</span>" ) . '</h2>' );
    same( "句子沒有收錄時，裡面的「{$name}」也不動", $run( $gt( "店家公告 <b data-no-translation=\"\">{$name}</b><i>結帳</i>" ) ), $gt( "店家公告 <b data-no-translation=\"\">{$name}</b><i>Checkout</i>" ) );
}
$query->dict = [ 'en_US' => [ '經典耳環' => 'Classic &amp; "gold" earrings', '會員折扣' => 'VIP discount' ] ];
$attr = static fn( array $v ): string => esc_attr( (string) json_encode( $v ) );
same( 'JSON 屬性：按鈕字、價格標籤換英文；規格名稱、商品名不動', $run( '<div data-ys-ec-combo="' . $attr( [ 'button_label' => '加入購物車', 'price_label' => '結帳', 'lines' => [ [ 'title' => '加入購物車', 'variants' => [ [ 'label' => '結帳' ] ] ] ] ] ) . '"></div>' ),
    '<div data-ys-ec-combo="' . $attr( [ 'button_label' => 'Add to cart', 'price_label' => 'Checkout', 'lines' => [ [ 'title' => '加入購物車', 'variants' => [ [ 'label' => '結帳' ] ] ] ] ] ) . '"></div>' );
same( '規格資料（前台用來比對選項）完全不動', $run( '<input type="hidden" class="ys-ec-variants-data" value="' . $attr( [ [ 'attributes' => [ '顏色' => '預設' ], 'label' => '預設', 'message' => '加入購物車' ] ] ) . '">' ),
    '<input type="hidden" class="ys-ec-variants-data" value="' . $attr( [ [ 'attributes' => [ '顏色' => '預設' ], 'label' => '預設', 'message' => '加入購物車' ] ] ) . '">' );
$lookups = $query->lookups;
$run( str_repeat( '<h2>' . $gt( '加入購物車' ) . '</h2>' . $gt( '「經典耳環」已售罄。' ), 50 ) );
t( '一頁最多查兩次字串表（整句一次、代入的名稱一次）', $query->lookups - $lookups <= 2, (string) ( $query->lookups - $lookups ) );
$plain = str_repeat( '<p>hello</p>', 100 );
$run( $plain );
same( '頁面沒有標記也沒有 YS CART 腳本時不查字串表', $query->lookups - $lookups <= 2, true );

echo "\n== 6b. 自選口味外掛 ==\n";
$picker = '<fieldset class="ys-flavor-kit-group" data-ys-flavor-kit-unit="份"><legend>x</legend></fieldset>';
$dict   = '<script id="ys-cart-flavor-kit-picker-js-extra">var ysFlavorKitPickerText = {"unit":"\u4efd","quantity":"%1$d %2$s","count":"\u5df2\u9078 %1$d\uff0f%2$d %3$s"};</script>';
$query  = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
Packs::reset();
same( '外掛沒有啟用：不補', [ ystp_lookup( $query, [ '選口味' ] ), $run( '<p class="ys-ec-x">' . $gt( '選口味' ) . '</p>' . $picker . $dict ) ], [ [], '<p class="ys-ec-x">' . $gt( '選口味' ) . '</p>' . $picker . $dict ] );
// PHP 8.2 的 class_alias() 不接受 PHP 內建類別
final class YSTP_Flavor_Kit {}
class_alias( YSTP_Flavor_Kit::class, 'YangSheep\\YSCartFlavorKit\\Plugin' );
Packs::reset();
$query       = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
$query->dict = [ 'en_US' => [ '原味' => 'Original', '草莓' => 'Strawberry' ] ];
same( '啟用後補上', $run( '<p class="ys-ec-x">' . $gt( '選口味' ) . '</p>' ), '<p class="ys-ec-x">' . $gt( 'Choose a flavor' ) . '</p>' );
same( '口味清單用店家的譯文（每一項都查得到）', $run( $gt( '固定：' . $gt( '原味 ×2', 6 ) . $gt( '、', 7 ) . $gt( '草莓 ×1', 6 ) . '（不用選）' ) ), $gt( 'Included automatically: Original × 2, Strawberry × 1' ) );
same( '單位屬性（腳本重算份數時讀它）', $run( '<p class="ys-ec-x"></p>' . $picker ), '<p class="ys-ec-x"></p>' . str_replace( 'data-ys-flavor-kit-unit="份"', 'data-ys-flavor-kit-unit="serving(s)" data-no-translation-data-ys-flavor-kit-unit=""', $picker ) );
same( '腳本字典 ysFlavorKitPickerText：整份都是字句', $run( '<p class="ys-ec-x"></p>' . $dict ), '<p class="ys-ec-x"></p><script id="ys-cart-flavor-kit-picker-js-extra">var ysFlavorKitPickerText = {"unit":"serving(s)","quantity":"%1$d %2$s","count":"%1$d of %2$d %3$s selected"};</script>' );
$plans = static fn( array $labels ): string => '<p class="ys-ec-x"></p><script id="ys-ec-checkout-js-extra">var ysEcCheckout = ' . json_encode( [ 'nonce' => 'a1', 'defaultAddress' => [ 'label' => '1 期' ], 'installment_options' => array_map( static fn( string $label ): array => [ 'periods' => 3, 'fee_rate' => 0, 'label' => $label ], $labels ), 'shopline_installment_options' => [ [ 'periods' => 6, 'fee_rate' => 3, 'label' => $labels[2] ] ] ], JSON_UNESCAPED_UNICODE ) . ';</script>';
same( '結帳頁的分期選項：三種寫法都換，同名的其他欄位不動', $run( $plans( [ '1 期', '3 期 0 利率', '6 期 (3.5%)' ] ) ), $plans( [ '1 installment', '3 installments, no interest', '6 installments (3.5%)' ] ) );
// 綠界外掛：結帳頁改付款方式時的提示，整份字典沒有 texts 這一層
$ecpay = static fn( string $collection, string $prepaid ): string => '<p class="ys-ec-x"></p><script id="ys-cart-ecpay-checkout-store-js-extra">var ysCartEcpayCheckoutStore = {"codMethod":"ys_cod","toCollection":"' . $collection . '","toPrepaid":"' . $prepaid . '"};</script>';
same( '腳本字典 ysCartEcpayCheckoutStore：兩句提示都換', $run( $ecpay( '付款方式改成貨到付款，請重新選擇門市。', '付款方式從貨到付款改成其他方式，請重新選擇門市。' ) ), $ecpay( 'You’ve switched to cash on delivery. Please choose a store again.', 'You’ve switched from cash on delivery to another payment method. Please choose a store again.' ) );
$other = '<p class="ys-ec-x"></p><script>var shopText = {"unit":"份"}; var ysFlavorKitData = {"unit":"份"}; var ysText = 1;</script>';
same( '名稱不是「ys…Text」的資料、別的外掛的字典不動', $run( $other ), $other );

echo "\n== 6c. 選項列（購物車、迷你購物車、結帳、感謝頁、會員中心訂單的「大杯：原味 ×2」） ==\n";
$span        = static fn( string $mark, string $text ): string => "<span class=\"ys-ec-x\" {$mark}>{$text}</span>";
$query       = ystp_request( 'en_US', '/en/cart/', [], YSTP_BOOT );
$query->dict = [ 'en_US' => [ '大杯' => 'Large cup', '原味' => 'Original', '草莓' => 'Strawberry', '隨身包' => 'Travel pack', '包' => 'pack(s)', '起司 &amp; 蜂蜜' => 'Cheese &amp; honey', '小杯：原味 ×1' => 'Small, plain x1' ] ];
foreach ( [ 'data-ys-ec-cart-option-line', 'data-ys-ec-mini-cart-option-line', 'data-ys-ec-checkout-option-line', 'data-ys-ec-ty-option', 'data-ys-ec-order-option' ] as $mark ) {
    same( "{$mark}：第一次輸出就是英文，標成不翻（英文不會被收進字串表）", $run( $span( $mark, '大杯：原味 ×2、草莓 ×1' ) ), $span( $mark . ' data-no-translation=""', 'Large cup: Original × 2, Strawberry × 1' ) );
}
$mark = 'data-ys-ec-cart-option-line';
foreach ( [
    '大杯：每組 原味 ×2、草莓 ×1'                               => 'Large cup: Original × 2, Strawberry × 1 per set',
    '大杯：' . $gt( '每組 原味 ×2' )                           => 'Large cup: Original × 2 per set',
    '附贈：每組 隨身包 ×4 包'                                   => 'Bonus items: Travel pack × 4 pack(s) per set',
    '附贈：每組 隨身包 ×4 包、草莓 ×1'                          => 'Bonus items: Travel pack × 4 pack(s), Strawberry × 1 per set',
    '口味：請重新選擇這件商品的口味，並選滿每個尺寸的份數。'       => 'Flavor: Choose this item’s flavors again and select the required number for each size.',
    '口味：以下口味現在不能選，請重新選擇：大杯「原味」、大杯「草莓」。' => 'Flavor: These flavors are no longer available. Please choose alternatives: Large cup: Original, Large cup: Strawberry.',
    '大杯：起司 &amp; 蜂蜜 ×1'                                  => 'Large cup: Cheese &amp; honey × 1',
    '小杯：原味 ×1'                                             => 'Small, plain x1',
] as $zh => $en ) {
    same( $zh, $run( $span( $mark, $zh ) ), $span( $mark . ' data-no-translation=""', $en ) );
}
same( '有一個口味沒有譯文：整列照原文，不會半中半英', $run( $span( $mark, '大杯：' . $gt( '每組 香草 ×2' ) ) ), $span( $mark, '大杯：每組 香草 ×2' ) );
same( '「附贈」後面的口味沒有譯文：整列照原文', $run( $span( $mark, '附贈：香草 ×1' ) ), $span( $mark, '附贈：香草 ×1' ) );
same( '顧客自己填的內容照原文', $run( $span( $mark, '刻字：生日快樂' ) . $span( $mark, '備註：請包裝' ) ), $span( $mark, '刻字：生日快樂' ) . $span( $mark, '備註：請包裝' ) );
same( '同樣的字不在選項列裡：不換', $run( '<p class="ys-ec-x">大杯：原味 ×2</p>' ), '<p class="ys-ec-x">大杯：原味 ×2</p>' );
$lines = static fn( array $v ): string => '<span hidden data-ys-flavor-kit-lines="' . htmlspecialchars( (string) json_encode( $v, JSON_UNESCAPED_UNICODE ), ENT_QUOTES, 'UTF-8' ) . '"></span>';
$text  = static fn( string $html ): string => html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
$one   = [ '大杯：起司 & 蜂蜜 ×1', '小杯：香草 ×2' ];
$many  = [ '大杯：每組 起司 & 蜂蜜 ×1', '小杯：' . $gt( '每組 香草 ×2' ) ];
$out   = $run( $lines( [ $one, $many ] ) );
preg_match( '/^<span hidden data-ys-flavor-kit-lines="([^"]*)"><\/span>$/', $out, $m );
same( '改數量時腳本換字用的兩種寫法，與頁面上的字相同', json_decode( html_entity_decode( $m[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ), true ), array_map( static fn( array $set ): array => array_map( static fn( string $s ): string => $text( $run( $span( $mark, str_replace( ' & ', ' &amp; ', $s ) ) ) ), $set ), [ $one, $many ] ) );
t( '換過的寫法真的是英文', str_contains( $out, 'Large cup: Cheese ' ) && str_contains( $out, ' per set' ) && ! str_contains( $out, 'trp-gettext' ), $out );
// 結帳頁改數量：口味外掛的 line-sets.js 把 perSet 以 %s 切開，兩邊的字都逐段拿掉後相同才換
$sets = $run( '<p class="ys-ec-x"></p><script id="ys-cart-flavor-kit-line-sets-js-extra">var ysFlavorKitSetText = ' . json_encode( [ 'perSet' => $gt( '每組 %s' ) ] ) . ';</script>' );
preg_match( '/ysFlavorKitSetText = (\{.*?\});/', $sets, $m );
$parts = explode( '%s', (string) ( json_decode( $m[1] ?? '', true )['perSet'] ?? '' ) );
$bare  = static fn( string $line ): string => array_reduce( $parts, static fn( string $rest, string $part ): string => '' === $part ? $rest : implode( '', explode( $part, $rest, 2 ) ), $line );
$shown = static fn( string $line ): string => $text( $run( $span( $mark, $line ) ) );
foreach ( [ '有譯文' => '原味', '沒有譯文' => '香草' ] as $title => $name ) {
    same( "結帳頁改數量，{$title}的列：買一組與買好幾組認得出是同一列", $bare( $shown( "大杯：每組 {$name} ×2" ) ), $bare( $shown( "大杯：{$name} ×2" ) ) );
}
t( '不同口味的列不會被當成同一列', $bare( $shown( '大杯：每組 原味 ×2' ) ) !== $bare( $shown( '大杯：草莓 ×2' ) ), $sets );
$_REQUEST['trp-edit-translation'] = 'preview';
same( '翻譯編輯器預覽：照原樣，店家才能點選整列填譯文', $run( $span( $mark, '小杯：原味 ×1' ) . $lines( [ $one, $many ] ) ), $span( $mark, '小杯：原味 ×1' ) . $lines( [ $one, $many ] ) );
unset( $_REQUEST['trp-edit-translation'] );
$rows = static fn( $rows ) => apply_filters( 'ys_ec_cart_line_option_rows', $rows, 'ys-flavor', [], [] );
same( 'YS CART 收到的列沒有 TranslatePress 標記（標籤超過 40 字會被截斷，剩下的標記會顯示出來）', $rows( [ [ 'label' => ystp_gt( '口味', 1234 ), 'value' => '大杯 ' . ystp_gt( '每組 原味 ×2' ) ], [ 'label' => '大杯', 'value' => '原味 ×2' ] ] ), [ [ 'label' => '口味', 'value' => '大杯 每組 原味 ×2' ], [ 'label' => '大杯', 'value' => '原味 ×2' ] ] );
same( '列的格式不對時原樣交回', [ $rows( null ), $rows( [ 'x', [ 'label' => 5 ] ] ) ], [ null, [ 'x', [ 'label' => 5 ] ] ] );

echo "\n== 6d. 套組標頭與折扣列名稱：固定字是英文，名稱自己一段 ==\n";
$wrap = static fn( string $text ): string => '<trp-wrap class="trp-wrap" data-no-translation="">' . $text . '</trp-wrap>';
$cell = static fn( string $class, string $text ): string => "<span class=\"{$class}\">{$text}</span>";
$paid = '【一起購買】花語 &amp; 香氛 × 1 組　套組價 $2,990（省 $370）';
$head = '【套組】花語三件組';
$fields = [
    // 訂單完成頁、會員中心訂單明細：核心寫死的字
    '完成頁的套組標頭'             => [ '<span class="ys-ec-ty-item__meta" data-ys-ec-ty-combo>%s</span>', $paid, $wrap( '[Buy together] ' ) . '花語 &amp; 香氛' . $wrap( ' × 1 set, bundle price $2,990 (save $370)' ) ],
    '會員訂單的套組標頭'           => [ '<span data-ys-ec-order-combo>%s</span>', '【連動組合】花束　省 $400', $wrap( '[Linked set] ' ) . '花束' . $wrap( ', save $400' ) ],
    '完成頁的套組優惠'             => [ '<span class="ys-ec-ty-summary__label">%s</span>', "\n\t套組優惠：花語三件組\n", "\n\t" . $wrap( 'Bundle discount: ' ) . "花語三件組\n" ],
    '會員訂單的套組優惠'           => [ '<div class="ys-ec-order-detail__summary-row"><span>%s</span><strong>-$370</strong></div>', '套組優惠：花語三件組', $wrap( 'Bundle discount: ' ) . '花語三件組' ],
    // 購物車、迷你購物車、結帳：用 __() 寫的字帶著標記，翻譯編輯器照樣點得到固定字
    '購物車的套組標頭'             => [ '<span class="ys-ec-cart-combo-title">%s</span>', $gt( $head ), $gt( '[Bundle] ' ) . '花語三件組' ],
    '結帳的套組標頭'               => [ '<span class="ys-ec-x" data-ys-ec-checkout-combo-head>%s</span>', $gt( $head ) . ' × ' . $gt( '2 組', 6 ), $gt( '[Bundle] ' ) . '花語三件組' . $gt( ' × 2 sets', 6 ) ],
    '迷你購物車的套組標頭'         => [ '<div data-ys-ec-mini-cart-combo-head class="x">%s <span>x</span></div>', $gt( $head ) . ' × ' . $gt( '1 組', 6 ), $gt( '[Bundle] ' ) . '花語三件組' . $gt( ' × 1 set', 6 ) ],
    '購物車的活動折扣（英文名稱）' => [ $cell( 'ys-ec-cart-discount-label', '%s' ), $gt( '折扣：Summer Sale' ), $gt( 'Discount: ' ) . 'Summer Sale' ],
    '結帳的自動免運（英文名稱）'   => [ '<span class="ys-ec-summary-label" style="color:#666;">%s</span>', $gt( '免運：Summer Sale' ), $gt( 'Free shipping: ' ) . 'Summer Sale' ],
    // 優惠碼照原字，不查、不收；店家字串表剛好有同樣的字也一樣
    '中文優惠碼'                   => [ $cell( 'ys-ec-cart-discount-label', '%s' ), '優惠券：夏季優惠', $wrap( 'Coupon: 夏季優惠' ) ],
    '含空白的優惠碼'               => [ $cell( 'ys-ec-summary-label', '%s' ), '免運優惠券：Save 10% off', $wrap( 'Free shipping coupon: Save 10% off' ) ],
    '完成頁的優惠碼'               => [ $cell( 'ys-ec-ty-summary__label', '%s' ), '優惠券折扣（夏季優惠）', $wrap( 'Coupon discount (夏季優惠)' ) ],
    // 查單頁：名稱後面再接「：」，外面多一層標記
    '查單頁的套組優惠'             => [ '<div class="ys-ec-order-result"><p><strong>%s</strong>-$370</p></div>', $gt( '套組優惠：花語三件組：' ), $gt( 'Bundle discount: ' ) . '花語三件組' . $gt( ': ' ) ],
    '查單頁的優惠碼'               => [ '<div class="ys-ec-order-result"><p><strong>%s</strong>-$370</p></div>', $gt( $gt( '優惠券折扣（夏季優惠）', 6 ) . '：' ), $gt( 'Coupon discount (夏季優惠): ', 6 ) ],
];
$query       = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
$query->dict = [ 'en_US' => [ '夏季優惠' => 'Summer deals' ] ];
foreach ( $fields as $title => [ $html, $zh, $en ] ) {
    same( $title, $run( str_replace( '%s', $zh, $html ) ), str_replace( '%s', $en, $html ) );
    same( "{$title}：再跑一次不變", $run( str_replace( '%s', $en, $html ) ), str_replace( '%s', $en, $html ) );
}
$_REQUEST['trp-edit-translation'] = 'preview';
[ $html, $zh, $en ] = $fields['完成頁的套組標頭'];
same( '翻譯編輯器預覽也拆開：店家點得到單獨的組合名稱', $run( str_replace( '%s', $zh, $html ) ), str_replace( '%s', $en, $html ) );
unset( $_REQUEST['trp-edit-translation'] );
$query->dict = [ 'en_US' => [ '套組優惠：花語三件組' => 'Flower set deal', '優惠券：夏季優惠' => 'Code: 夏季優惠' ] ];
$kept        = $cell( 'ys-ec-cart-discount-label', '套組優惠：花語三件組' ) . $cell( 'ys-ec-summary-label', '優惠券：夏季優惠' );
same( '店家以前填過整句譯文的：不拆，留給 TranslatePress 用店家的', $run( $kept ), $kept );
$query->dict = [ 'en_US' => [] ];
$other       = '<p>【套組】花語三件組 × 1 組</p><span class="price">優惠券：請看說明</span><p><strong>優惠碼：請看公告</strong></p>' . $cell( 'ys-ec-summary-label', '注意事項：請先閱讀' ) . $cell( 'my-ys-ec-summary-label', '折扣：請看公告' );
same( '店家自己寫的同樣幾個字、不是這幾種句型的：不動', $run( $other ), $other );
$query       = ystp_request( 'en_US', '/en/', [ 'default-language' => 'en_US', 'publish-languages' => [ 'en_US', 'zh_TW' ] ], YSTP_BOOT );
same( '預設語言是英文：不動', $run( $kept ), $kept );
$query       = ystp_request( 'ja', '/ja/', [], YSTP_BOOT );
same( '日文頁：不動', $run( $kept ), $kept );
// 訂閱結帳：第一次打開是兩個 __()，用 REST 重畫時接成同一段字
$query       = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
same( '訂閱每期金額的說明', [ ystp_lookup( $query, [ '商品 $500 ＋ 運費 $100' ] ), $run( '<small class="ys-ec-x">' . $gt( '商品' ) . ' $500 ' . $gt( '＋ 運費', 6 ) . ' $100</small>' ) ], [ [ '商品 $500 ＋ 運費 $100' => 'Product $500 + Shipping $100' ], '<small class="ys-ec-x">' . $gt( 'Product' ) . ' $500 ' . $gt( '+ Shipping', 6 ) . ' $100</small>' ] );

echo "\n== 7. 節點清單（圖片替代文字、表格標題等） ==\n";
$query     = ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
$accessors = apply_filters( 'trp_node_accessors', [ 'text' => [ 'accessor' => 'outertext', 'attribute' => false ] ] );
$by        = [];
foreach ( $accessors as $key => $a ) {
    $by[ $a['accessor'] ][] = [ $key, $a ];
}
foreach ( [ 'alt', 'data-label', 'data-copied-label', 'data-ys-confirm', 'data-confirm', 'data-ys-ec-label', 'data-base-label', 'data-ys-ec-birthday-required-message' ] as $name ) {
    t( "登記 {$name}", isset( $by[ $name ] ) && true === $by[ $name ][0][1]['attribute'] && 0 === strpos( $by[ $name ][0][0], 'ys_ec_' ) );
}
$loose = [];
foreach ( $accessors as $key => $a ) {
    foreach ( isset( $a['selector'] ) ? explode( ',', $a['selector'] ) : [] as $selector ) {
        if ( ! str_contains( $selector, 'ys-ec-' ) && ! str_contains( $selector, 'data-ys-' ) ) {
            $loose[] = "{$key}: {$selector}";
        }
    }
}
t( '每個選擇器都只限 YS CART 的元素', [] === $loose, implode( "\n", $loose ) );
$_REQUEST['trp-edit-translation'] = 'preview';
$accessors = apply_filters( 'trp_node_accessors', [] );
t( '翻譯編輯器預覽不登記 alt（避免蓋掉 TranslatePress 的圖片欄位），其他照登記', ! in_array( 'alt', array_column( $accessors, 'accessor' ), true ) && in_array( 'data-label', array_column( $accessors, 'accessor' ), true ) );
unset( $_REQUEST['trp-edit-translation'] );
$accessors = apply_filters( 'trp_node_accessors', [ 'image_alt' => [ 'selector' => 'img[alt]', 'accessor' => 'alt', 'attribute' => true ] ] );
same( '已經登記過所有圖片的 alt（SEO 模組設定）時不重複登記', count( array_filter( $accessors, static fn( $a ) => 'alt' === $a['accessor'] ) ), 1 );
$own       = [ 'my_alt' => [ 'selector' => '.my-gallery img[alt]', 'accessor' => 'alt', 'attribute' => true ] ];
$accessors = apply_filters( 'trp_node_accessors', $own );
same( '網站自己登記了某些圖片的 alt：照樣加上 YS CART 的，網站自己的不動', [ $accessors['my_alt'] ?? null, $accessors['ys_ec_alt']['selector'] ?? null ], [ $own['my_alt'], '[class*="ys-ec-"] img[alt], img[class*="ys-ec-"][alt]' ] );

echo "\n== 8. 真正的 TranslatePress 頁面 ==\n";
if ( ! $GLOBALS['ystp_has_tp'] ) {
    echo "SKIP: 找不到 TranslatePress（請以 --tp= 指定目錄）\n";
} else {
    $m    = static fn( string $text, int $id = 5 ): string => ystp_gt( $text, $id );
    $html = '<html><head><title>商店</title></head><body>'
        . '<nav><a href="https://example.test/join/">加入我們</a></nav>'
        . '<div class="ys-ec-product-card"><a href="https://example.test/shop/ring/"><img src="https://example.test/ring.jpg" alt="經典耳環"></a><h3>經典耳環</h3><button type="button" class="ys-ec-btn" data-ys-ec-label="加入購物車" aria-label="' . esc_attr( $m( '加入經典耳環' ) ) . '">' . $m( '加入購物車', 11 ) . '</button></div>'
        . '<table class="ys-ec-table"><tr><td data-label="單價">$100</td></tr></table>'
        . '<table class="other"><tr><td data-label="單價">$100</td></tr></table>'
        . '<form id="ys-ec-register-form" data-ys-ec-birthday-required-message="' . esc_attr( $m( '請填寫生日。' ) ) . '"><p>結帳</p><span>共 2 筆</span><p>店家公告</p></form>'
        . '<script id="ys-ec-auth-js-extra">var ysEcAuth = ' . json_encode( [ 'nonce' => 'n1', 'texts' => [ 'login' => $m( '登入', 12 ), 'raw' => '會員登入' ] ] ) . ';</script>'
        . '</body></html>';
    $query       = ystp_request( 'en_US', '/en/shop/', [], YSTP_BOOT );
    $query->dict = [ 'en_US' => [ '經典耳環' => 'Classic earrings', '店家公告' => 'Notice from us' ] ];
    $render      = TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' );
    $out         = (string) $render->translate_page( $html );
    $has         = static function ( string $name, string $needle ) use ( $out ) {
        t( $name, str_contains( $out, $needle ), $out );
    };
    $has( '按鈕（gettext）', '>Add to cart</button>' );
    $has( '按鈕的 aria-label 帶商品英文名', 'aria-label="Add Classic earrings"' );
    $has( '按鈕還原字的屬性', 'data-ys-ec-label="Add to cart"' );
    $has( '商品圖 alt 跟商品名用同一筆譯文', 'alt="Classic earrings"' );
    $has( 'YS CART 表格的手機版欄名', '<table class="ys-ec-table"><tr><td data-label="Price"' );
    $has( '別的表格不動', '<table class="other"><tr><td data-label="單價">' );
    $has( '生日必填訊息', 'data-ys-ec-birthday-required-message="Please enter your birthday."' );
    $has( '寫死的字', '<p>Checkout</p>' );
    $has( '代入數字的字', '<span>2 records</span>' );
    $has( '店家自己的字用店家譯文', '<p>Notice from us</p>' );
    $has( '店家選單「加入我們」沒有被句型誤翻', '>加入我們</a>' );
    $has( '腳本字典', '"texts":{"login":"Log in","raw":"' );
    t( '沒有殘留 TranslatePress 標記', ! str_contains( $out, '<trp-gettext' ) && ! str_contains( $out, 'data-trpgettextoriginal' ) && ! str_contains( $out, '#!trp' ), $out );
    t( '內建有英文的字不寫進字串表，沒有英文的照收', ! in_array( '結帳', $query->inserted, true ) && ! in_array( '共 2 筆', $query->inserted, true ) && in_array( '加入我們', $query->inserted, true ), implode( '、', $query->inserted ) );

    // 網站自己登記了一部分圖片的 alt：YS CART 的圖片照翻；兩邊都認得的那一張只換一次
    $images      = '<html><body><div class="ys-ec-product-card"><img src="/ring.jpg" alt="Ring"><img class="ys-ec-thumb" src="/ear.jpg" alt="經典耳環"></div><div class="my-gallery"><img src="/m.jpg" alt="店家公告"></div></body></html>';
    $query       = ystp_request( 'en_US', '/en/shop/', [], YSTP_BOOT );
    $query->dict = [ 'en_US' => [ 'Ring' => 'Ring Set', '經典耳環' => 'Classic earrings', '店家公告' => 'Notice from us' ] ];
    add_filter( 'trp_node_accessors', static fn( $list ) => $list + [ 'my_alt' => [ 'selector' => '.ys-ec-product-card img[src="/ring.jpg"], .my-gallery img[alt]', 'accessor' => 'alt', 'attribute' => true ] ] );
    preg_match_all( '/ alt="([^"]*)"/', (string) TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' )->translate_page( $images ), $found );
    same( '網站自己登記了 alt：三張圖都翻好，兩邊都認得的只換一次', $found[1], [ 'Ring Set', 'Classic earrings', 'Notice from us' ] );

    // 選項列：第一次輸出就是英文；英文與顧客填的字都不會變成新的譯文列
    $cart        = '<html><body><div class="ys-ec-cart-item"><span class="ys-ec-cart-item-trial" data-ys-ec-cart-option-line>大杯：' . $m( '每組 原味 ×2' ) . '</span><span class="ys-ec-cart-item-trial" data-ys-ec-cart-option-line>大杯：' . $m( '每組 香草 ×2' ) . '</span>'
        . '<span hidden data-ys-flavor-kit-lines="' . htmlspecialchars( (string) json_encode( [ [ '大杯：原味 ×2' ], [ '大杯：' . $m( '每組 原味 ×2' ) ] ], JSON_UNESCAPED_UNICODE ), ENT_QUOTES, 'UTF-8' ) . '"></span></div></body></html>';
    $query       = ystp_request( 'en_US', '/en/cart/', [], YSTP_BOOT );
    $query->dict = [ 'en_US' => [ '大杯' => 'Large cup', '原味' => 'Original' ] ];
    $out         = (string) TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' )->translate_page( $cart );
    preg_match_all( '/data-ys-ec-cart-option-line[^>]*>([^<]*)</', $out, $found );
    same( '選項列：有譯文的整列英文，缺一個的整列中文', $found[1], [ 'Large cup: Original × 2 per set', '大杯：每組 香草 ×2' ] );
    preg_match( '/data-ys-flavor-kit-lines="([^"]*)"/', $out, $found );
    same( '選項列：腳本用的寫法', json_decode( html_entity_decode( $found[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ), true ), [ [ 'Large cup: Original × 2' ], [ 'Large cup: Original × 2 per set' ] ] );
    same( '選項列：英文沒有收進字串表；沒有譯文的整列照收，店家可以自己填', $query->inserted, [ '大杯：每組 香草 ×2' ] );

    // 套組標頭、折扣列名稱：固定字英文、組合名稱自己一筆；優惠碼照原字，不收進字串表
    $bundle = '<html><body><ul><li><span class="ys-ec-ty-item__meta" data-ys-ec-ty-combo>【套組】花語 &amp; 香氛 × 2 組　套組價 $2,990（省 $370）</span></li><li><span data-ys-ec-ty-combo>【套組】組合商品 × 1 組　套組價 $990（省 $10）</span></li></ul>'
        . '<div class="ys-ec-ty-summary"><span class="ys-ec-ty-summary__label">套組優惠：花語 &amp; 香氛</span><span class="ys-ec-ty-summary__label">優惠券折扣（夏季 優惠）</span></div>'
        . '<span class="ys-ec-cart-combo-title">' . $m( '【套組】花語 &amp; 香氛' ) . '</span></body></html>';
    $shown  = static fn( string $out ): array => array_map( static fn( string $s ): string => trim( strip_tags( $s ) ), preg_match_all( '~<span[^>]*>(.*?)</span>~s', $out, $all ) ? $all[1] : [] );
    foreach ( [ '沒有譯文' => [ [], '花語 &amp; 香氛' ], '店家填了組合名稱' => [ [ '花語 &amp; 香氛' => 'Flowers &amp; scents' ], 'Flowers &amp; scents' ] ] as $title => [ $dict, $name ] ) {
        $query       = ystp_request( 'en_US', '/en/order-received/', [], YSTP_BOOT );
        $query->dict = [ 'en_US' => $dict ];
        $out         = (string) TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' )->translate_page( $bundle );
        same( "套組標頭與折扣名稱（{$title}）", $shown( $out ), [ "[Bundle] {$name} × 2 sets, bundle price \$2,990 (save \$370)", '[Bundle] Bundle × 1 set, bundle price $990 (save $10)', "Bundle discount: {$name}", 'Coupon discount (夏季 優惠)', "[Bundle] {$name}" ] );
        same( "套組標頭與折扣名稱（{$title}）：字串表只收單獨的組合名稱", array_values( array_unique( $query->inserted ) ), [] === $dict ? [ '花語 &amp; 香氛' ] : [] );
        t( "套組標頭與折扣名稱（{$title}）：沒有殘留標記", ! str_contains( $out, 'trp-wrap' ) && ! str_contains( $out, 'trp-gettext' ), $out );
    }
    $query = ystp_request( 'en_US', '/en/order-received/', [], YSTP_BOOT );
    $_REQUEST['trp-edit-translation'] = 'preview';
    $GLOBALS['ystp_caps']             = [ 'manage_options' ];
    $out   = (string) TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' )->translate_page( $bundle );
    t( '翻譯編輯器：單獨的組合名稱收進字串表，才點得到', in_array( '花語 &amp; 香氛', $query->inserted, true ) && [] === preg_grep( '/套組|優惠券/u', $query->inserted ), implode( '、', $query->inserted ) . "\n" . $out );
    unset( $_REQUEST['trp-edit-translation'] );

    // 號碼與複製鈕：外層與按鈕的 aria-label 都是 __() 的句子，號碼標成不翻譯
    $copy        = '<span class="ys-ec-copy-number"><span class="ys-ec-copy-number__value" data-no-translation>EC1024</span><button type="button" class="ys-ec-ty-copy-btn" data-copy-text="EC1024" data-no-translation-aria-label aria-label="' . esc_attr( $m( '複製物流單號 EC1024' ) ) . '"><span class="ys-ec-ty-copy-btn__label">複製</span></button></span>';
    $orders      = '<html><body><div class="ys-ec-orders-tracking">' . $m( '物流單號 ' . $copy, 9 ) . '</div><ol><li data-ys-ec-sub-terms-auto-cancel>' . $m( '進入「需處理」後 <strong>7</strong> 天仍未付款，訂閱與本期訂單會自動取消。' ) . '</li></ol></body></html>';
    $query       = ystp_request( 'en_US', '/en/my-account/', [], YSTP_BOOT );
    $query->dict = [ 'en_US' => [] ];
    $out         = (string) TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' )->translate_page( $orders );
    t( '號碼複製鈕：外層句子、按鈕的字、讀屏的字都是英文，號碼不動', 1 === preg_match( '~<div class="ys-ec-orders-tracking"[^>]*>Tracking number <span class="ys-ec-copy-number"><span class="ys-ec-copy-number__value" data-no-translation(?:="")?>EC1024</span><button[^>]* aria-label="Copy tracking number EC1024"[^>]*><span class="ys-ec-ty-copy-btn__label">Copy</span></button></span></div>~', $out ), $out );
    t( '訂閱說明：天數保留粗體', str_contains( $out, '>If payment is still due <strong>7</strong> days after the subscription changes to “Needs attention”, the subscription and this cycle’s order are cancelled automatically.</li>' ), $out );
    same( '號碼與英文都沒有收進字串表', $query->inserted, [] );

    // 網站語言 en_US、TranslatePress 預設語言 en_US：與沒有本外掛時逐位元組相同
    $settings = [ 'default-language' => 'en_US', 'publish-languages' => [ 'en_US', 'zh_TW' ] ];
    ystp_request( 'en_US', '/shop/', $settings );
    $without = (string) TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' )->translate_page( $html );
    ystp_request( 'en_US', '/shop/', $settings, YSTP_BOOT );
    $with = (string) TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' )->translate_page( $html );
    same( '網站語言 en_US、沒有切換語言：整頁與沒有這個功能時逐字相同', $with, $without );

    // 商品多的頁面：選擇器不拖慢
    $cards = '';
    for ( $i = 0; $i < 150; $i++ ) {
        $cards .= '<div class="ys-ec-product-card"><div class="ys-ec-product-card__media"><a class="ys-ec-product-card__link" href="https://example.test/p/' . $i . '/"><img src="https://example.test/' . $i . '.jpg" alt="商品 ' . $i . ' 號"></a></div><div class="ys-ec-product-card__body"><h3 class="ys-ec-product-card__title">商品 ' . $i . ' 號</h3><span class="ys-ec-price">$' . $i . '</span><button class="ys-ec-btn">' . $m( '加入購物車' ) . '</button></div></div>';
    }
    $big  = '<html><body><div class="ys-ec-shop"><div class="ys-ec-shop__grid">' . $cards . '</div></div></body></html>';
    $time = static function ( array $boot ) use ( $big ): float {
        ystp_request( 'en_US', '/en/shop/', [], $boot );
        $render = TRP_Translate_Press::get_trp_instance()->get_component( 'translation_render' );
        $start  = microtime( true );
        $render->translate_page( $big );
        return ( microtime( true ) - $start ) * 1000;
    };
    $time( [] );
    $base = $time( [] );
    $ours = $time( YSTP_BOOT );
    echo 'INFO: 150 張商品卡，沒有內建英文 ' . round( $base ) . ' ms，有 ' . round( $ours ) . " ms\n";
    t( '150 張商品卡多花不到 0.6 秒', $ours - $base < 600, round( $ours - $base ) . ' ms' );
}

echo "\n== 9. YS CART 的前台腳本用中文做的判斷 ==\n";
$core = $GLOBALS['ystp_args']['core'];
if ( '' === $core ) {
    echo "SKIP: 沒有給 --core=\n";
} else {
    $sdk = (string) file_get_contents( $core . '/assets/js/frontend/ys-ec-storefront-sdk.js' );
    t( '運費列：腳本同時認「字典裡的運費、免運費」（字典與摘要用同一份英文就對得上）', str_contains( $sdk, "storefrontText('summary.shippingFree', texts)" ) && str_contains( $sdk, "storefrontText('summary.shipping', texts)" ) );
    $pack = Packs::for_language( 'en_US' );
    $free = $pack ? $pack->translate( '免運費', Pack::CODE ) : null;
    same( '摘要（整頁或回應）與腳本字典的「免運費」同一個英文', [ $free, $pack ? $pack->translate( '免運費', Pack::PAGE ) : null, $pack ? $pack->translate( '免運費', Pack::RESPONSE ) : null ], [ 'Free', 'Free', 'Free' ] );
    // 3.0.5.x 的腳本不讀字典，只認寫死的兩種字；不在裡面的話，運費 0 的訂單在英文頁會被當成金額已過期、送不出去
    t( '內建的「免運費」是腳本寫死認得的字（沒有字典可讀的版本也對得上）', is_string( $free ) && str_contains( $sdk, "text === '{$free}'" ), (string) $free );
    // 範本裡的內嵌腳本：每個中文字面字都有英文
    $left = [];
    foreach ( [ 'src/Frontend/YSOrderTrackingShortcode.php', 'src/Frontend/YSBankRemitReportShortcode.php' ] as $file ) {
        if ( 1 !== preg_match( '#<script>.*?</script>#s', (string) file_get_contents( "{$core}/{$file}" ), $found ) ) {
            $left[] = "{$file}: 找不到內嵌腳本";
            continue;
        }
        ystp_request( 'en_US', '/en/', [], YSTP_BOOT );
        $done = (string) apply_filters( 'trp_before_translate_content', $found[0] );
        $code = (string) preg_replace( [ '#/\*.*?\*/#s', '#(^|\s)//[^\n]*#' ], ' ', $done );
        if ( preg_match_all( "/'[^'\\n]*[\\p{Han}\\x{3000}-\\x{303F}\\x{FF01}-\\x{FF5E}][^'\\n]*'/u", $code, $rest ) ) {
            $left = array_merge( $left, array_map( static fn( $s ) => basename( $file ) . ": {$s}", $rest[0] ) );
        }
    }
    t( '訂單查詢與轉帳回報頁的內嵌腳本沒有剩下中文字', [] === $left, implode( "\n", $left ) );
}

echo "\n== 10. REST 請求 ==\n";
define( 'REST_REQUEST', true );
ystp_request( 'en_US', '/en/wp-json/ys-ecommerce-headless/v1/checkout/submit', [], YSTP_BOOT );
$rest = static fn() => apply_filters( 'trp_get_existing_translations', [], '', [ '加入購物車' ], 'en_US', null );
$part = '<p class="ys-ec-note"><trp-gettext data-trpgettextoriginal=5>加入購物車</trp-gettext></p>';
same( '處理途中（可能要寫進訂單、備註、日誌）：查字不補', $rest(), [] );
same( '處理途中：內容不換', apply_filters( 'trp_before_translate_content', $part ), $part );
$echo = null;
add_filter( 'rest_pre_echo_response', static function ( $payload ) use ( $rest, &$echo ) {
    $echo = $rest();
    return $payload;
} );
apply_filters( 'rest_pre_echo_response', [], null, null );
same( '準備輸出時才補', array_map( static fn( $row ) => $row->translated, $echo ), [ '加入購物車' => 'Add to cart' ] );

echo "\n== 11. TranslatePress 停用 ==\n";
TRP_Translate_Press::$instance = null;
$tp = new ReflectionClass( \YangSheep\TPAddons\Support\YSTPAddonsTP::class );
$tp->getProperty( 'trp' )->setValue( null, null );
$tp->getProperty( 'components' )->setValue( null, [] );
$out = apply_filters( 'trp_before_translate_content', $page );
t( '取不到 TranslatePress 元件時不出錯', is_string( $out ) );

ystp_finish();
