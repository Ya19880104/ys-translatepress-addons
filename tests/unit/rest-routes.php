<?php
/**
 * 單元測試：YS CART 登入註冊、會員中心、訂單查詢、門市、型錄的 REST 回應（YSTPAddonsRestTranslation 0.18.6 新增的路由）
 *
 * 執行：php tests/unit/rest-routes.php --tp=<translatepress-multilingual 目錄>
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Support\YSTPAddonsBuiltinTranslation as Builtin;
use YangSheep\TPAddons\Support\YSTPAddonsRestTranslation as Rest;

if ( ! $GLOBALS['ystp_has_tp'] ) {
    echo "SKIP: 找不到 TranslatePress（請以 --tp= 指定）\n";
    exit( 2 );
}
define( 'YS_ECOMMERCE_VERSION', '3.0.6' );

/** 送出一份回應，回傳 [ 輸出的回應, 字串表替身 ] */
$echo = static function ( string $path, array $payload, array $dict = [], string $lang = 'en_US' ): array {
    $query       = ystp_request( $lang, '/en/wp-json/ys-ecommerce-headless/v1' . $path, [], [ Rest::class, Builtin::class ] );
    $query->dict = [ 'en_US' => $dict ];
    $request     = new class( $path ) {
        private string $path;
        public function __construct( string $path ) { $this->path = $path; }
        public function get_route() { return '/ys-ecommerce-headless/v1' . $this->path; }
        public function get_method() { return 'GET'; }
        public function get_param( $key ) { return null; }
    };
    return [ apply_filters( 'rest_pre_echo_response', $payload, null, $request ), $query ];
};
$envelope = static fn( $data, array $meta = [], string $message = '' ): array => [ 'success' => true, 'code' => 'ok', 'message' => $message, 'data' => $data, 'meta' => $meta ];

echo "== 1. 登入註冊、會員中心、訂單、門市 ==\n";
foreach ( [
    '/auth/login'                             => [ '帳號或密碼錯誤，請重新輸入。', 'Incorrect username or password. Please try again.' ],
    '/auth/register'                          => [ '請填寫生日。', 'Please enter your birthday.' ],
    '/account/subscriptions/5/pause'          => [ '操作失敗', null ],
    '/orders/lookup'                          => [ '找不到符合的訂單。', null ],
    '/stores/change'                          => [ '無權操作此訂單', null ],
] as $path => [ $message, $english ] ) {
    [ $out ] = $echo( $path, [ 'success' => false, 'code' => 'x', 'message' => $message, 'data' => null ] );
    if ( null !== $english ) {
        same( "{$path} 的訊息（內建英文）", $out['message'], $english );
        continue;
    }
    [ $out ] = $echo( $path, [ 'success' => false, 'code' => 'x', 'message' => $message, 'data' => null ], [ $message => 'Store wording' ] );
    same( "{$path} 的訊息（店家的譯文）", $out['message'], 'Store wording' );
}
[ $out ] = $echo( '/auth/register', [ 'success' => false, 'code' => 'validation', 'message' => '請填寫生日。', 'data' => [ 'errors' => [ 'birthday' => '請填寫生日。', 'code' => 'required' ] ] ] );
same( '逐欄錯誤', $out['data']['errors'], [ 'birthday' => 'Please enter your birthday.', 'code' => 'required' ] );

$orders  = [ 'orders' => [ [ 'id' => 9, 'order_number' => 'EC2026122200012', 'status' => 'processing', 'status_display' => '處理中', 'payment_state' => '', 'payment_method' => 'ys_ecpay' ] ], 'customer' => [ 'display_name' => '處理中', 'email' => 'buyer@example.test' ] ];
[ $out, $query ] = $echo( '/account/bootstrap', $envelope( $orders ) );
same( '訂單狀態文字翻、其他欄位不動', $out['data'], array_replace_recursive( $orders, [ 'orders' => [ [ 'status_display' => 'Processing' ] ] ] ) );
same( '顧客資料沒有送去查', array_values( array_intersect( $query->looked_up, [ 'EC2026122200012', 'buyer@example.test' ] ) ), [] );

$lookup = [
    'order_number'            => 'EC2026122200012',
    'customer_name_masked'    => '王**',
    'status'                  => 'processing',
    'status_display'          => '處理中',
    'coupon_discount_display' => [ 'label' => '優惠券折扣', 'amount' => '−$100' ],
    'preorder_display'        => [ [ 'title' => '經典耳環', 'variant_label' => '金色', 'quantity' => 2, 'text' => '現貨 1／預購 1', 'note' => '預計一月出貨' ] ],
    'total_display'           => '$1,200',
];
[ $out ] = $echo( '/orders/lookup', $envelope( $lookup ), [ '經典耳環' => 'Classic Earrings', '金色' => 'Gold', '預計一月出貨' => 'Ships in January' ] );
same( '查單：折扣名稱、狀態', [ $out['data']['coupon_discount_display'], $out['data']['status_display'], $out['data']['customer_name_masked'] ], [ [ 'label' => 'Coupon discount', 'amount' => '−$100' ], 'Processing', '王**' ] );
same( '查單：預購列的商品名、規格、說明', array_intersect_key( $out['data']['preorder_display'][0], [ 'title' => 1, 'variant_label' => 1, 'note' => 1 ] ), [ 'title' => 'Classic Earrings', 'variant_label' => 'Gold', 'note' => 'Ships in January' ] );
same( '查單：現貨／預購件數', $out['data']['preorder_display'][0]['text'], 'In stock 1 / Pre-order 1' );
$rows = [
    'payment_note'          => '這張訂單已經取消。我們有收到您先前的付款資料，店家正在確認，請不要再付一次。',
    'discount_rows_display' => [ [ 'label' => '套組優惠：Tom&Jerry 三件組', 'amount' => '−$50' ], [ 'label' => '滿千折百 & 加碼', 'amount' => '−$100' ] ],
    'tier_discount_display' => [ 'label' => '會員折扣', 'amount' => '−$30' ],
];
[ $out ] = $echo( '/orders/lookup', $envelope( $rows + [ 'order_number' => 'EC1' ] ), [ '滿千折百 &amp; 加碼' => 'NT$100 off & more' ] );
same( '查單：付款狀態、活動折扣（店家的活動名稱用店家的譯文）、會員折扣', $out['data'], [
    'payment_note'          => 'This order has been cancelled. We’ve received your earlier payment details and are checking them. Please don’t pay again.',
    'discount_rows_display' => [ [ 'label' => 'Bundle discount: Tom&Jerry 三件組', 'amount' => '−$50' ], [ 'label' => 'NT$100 off & more', 'amount' => '−$100' ] ],
    'tier_discount_display' => [ 'label' => 'Member discount', 'amount' => '−$30' ],
    'order_number'          => 'EC1',
] );
$remit   = [ 'order_number' => 'EC1', 'status_label' => '待付款', 'payment_method_title' => '銀行轉帳', 'to_account' => [ 'bank_name' => '台灣銀行', 'account_name' => '某某公司' ], 'remit' => [ 'state' => 'rejected', 'reject_reason' => '金額不符' ] ];
[ $out ] = $echo( '/orders/remit-report/lookup', $envelope( $remit ), [ '銀行轉帳' => 'Bank transfer (store wording)' ] );
same( '轉帳回報：付款方式名稱用店家的譯文', $out['data']['payment_method_title'], 'Bank transfer (store wording)' );
same( '轉帳回報：訂單狀態', $out['data']['status_label'], 'Pending payment' );
same( '轉帳回報：收款帳戶與店家填的原因不動', [ $out['data']['to_account'], $out['data']['remit'] ], [ $remit['to_account'], $remit['remit'] ] );

echo "\n== 2. 型錄 ==\n";
$items   = [
    [ 'id' => 1, 'type' => 'product', 'title' => "Tom's 銀戒", 'sku' => '銀戒', 'price' => '$990 起', 'preorder_note' => '預計一月出貨', 'tags' => [ [ 'key' => 'temperature', 'label' => '冷藏', 'tone' => 'info' ] ], 'url' => 'https://example.test/product/ring/' ],
    [ 'id' => 2, 'type' => 'product', 'title' => '沒有翻過', 'sku' => '', 'price' => '$1,200', 'preorder_note' => '', 'tags' => [], 'url' => 'https://example.test/product/x/' ],
];
$dict    = [ 'Tom&#039;s 銀戒' => 'Tom&#8217;s Silver Ring', '預計一月出貨' => 'Ships in January', '項鍊' => 'Necklace', '耳環' => 'Earrings' ];
[ $out, $query ] = $echo( '/catalog/search', $envelope( $items, [ 'search' => [ 'keywords' => [ '項鍊', 'ring' ], 'scopes' => [ 'products' ] ] ] ), $dict );
same( '搜尋結果：商品名（純文字）', array_column( $out['data'], 'title' ), [ "Tom\u{2019}s Silver Ring", '沒有翻過' ] );
same( '搜尋結果：價格的「起」', array_column( $out['data'], 'price' ), [ 'From $990', '$1,200' ] );
same( '搜尋結果：預購說明、標籤', [ $out['data'][0]['preorder_note'], $out['data'][0]['tags'][0] ], [ 'Ships in January', [ 'key' => 'temperature', 'label' => 'Refrigerated', 'tone' => 'info' ] ] );
same( '搜尋結果：貨號不翻', $out['data'][0]['sku'], '銀戒' );
// 搜尋下拉把這個值同時當按鈕文字與搜尋字；翻了以後，沒有譯名搜尋的版本會找不到商品
same( '熱門關鍵字是點下去要搜尋的字，不翻', $out['meta']['search']['keywords'], [ '項鍊', 'ring' ] );
[ $out ] = $echo( '/catalog/products', $envelope( $items, [ 'category' => [ 'id' => 3, 'name' => '項鍊', 'slug' => '項鍊' ] ] ), $dict );
same( '商品列表：分類名稱翻、網址代稱不翻', $out['meta']['category'], [ 'id' => 3, 'name' => 'Necklace', 'slug' => '項鍊' ] );
$filters = [
    'categories' => [ [ 'id' => 3, 'name' => '項鍊', 'slug' => '項鍊', 'count' => 2 ] ],
    'brands'     => [ [ 'id' => 1, 'name' => '耳環', 'count' => 1 ] ],
    'sections'   => [ [ 'key' => 't', 'title' => '溫層', 'param' => 'ys_ec_t', 'all_label' => '全部', 'options' => [ [ 'value' => 'cold', 'label' => '冷藏' ] ] ] ],
    'orderby'    => [ [ 'value' => 'price', 'label' => '價格低到高' ] ],
];
[ $out ] = $echo( '/catalog/filters', $envelope( $filters ), $dict );
same( '篩選：分類、品牌', [ $out['data']['categories'][0], $out['data']['brands'][0]['name'] ], [ [ 'id' => 3, 'name' => 'Necklace', 'slug' => '項鍊', 'count' => 2 ], 'Earrings' ] );
same( '篩選：區塊、選項、排序沒有中文', 0, preg_match( '/[\x{4E00}-\x{9FFF}]/u', json_encode( [ $out['data']['sections'], $out['data']['orderby'] ], JSON_UNESCAPED_UNICODE ) ) );
[ $out ] = $echo( '/catalog/products/1/purchase-panel', $envelope( [ 'html' => '<button class="ys-ec-btn">加入購物車</button>', 'product' => [ 'title' => "Tom's 銀戒" ] ] ), $dict );
same( '規格彈窗', [ strip_tags( $out['data']['html'] ), $out['data']['product']['title'] ], [ 'Add to cart', "Tom\u{2019}s Silver Ring" ] );
$variant = [ 'product' => [ 'title' => "Tom's 銀戒" ], 'attributes' => [ '顏色' => [ '金色' ] ], 'variants' => [ [ 'attributes' => [ '顏色' => '金色' ], 'price' => 990.0 ] ] ];
[ $out ] = $echo( '/catalog/products/1/variant-data', $envelope( $variant ), $dict + [ '金色' => 'Gold' ] );
same( '規格資料：選項是比對用的鍵，不翻', [ $out['data']['attributes'], $out['data']['variants'] ], [ $variant['attributes'], $variant['variants'] ] );

echo "\n== 2b. 購物車的選項列（option_lines） ==\n";
$dict  = [ '大杯' => 'Large cup', '原味' => 'Original', '起司 &amp; 蜂蜜' => 'Cheese &amp; honey', '經典耳環' => 'Classic Earrings' ];
$lines = [ '大杯：每組 原味 ×2', '大杯：起司 & 蜂蜜 ×1', '大杯：香草 ×2', '刻字：生日快樂' ];
$span  = static fn( string $line ): string => '<span class="ys-ec-cart-item-trial" data-ys-ec-cart-option-line>' . esc_html( $line ) . '</span>';
$item  = [ 'title' => '經典耳環', 'option_lines' => $lines ];
same( '自選口味外掛沒有啟用：不動', $echo( '/cart', $envelope( [ 'items' => [ 'a1' => $item ] ] ), $dict )[0]['data']['items']['a1']['option_lines'], $lines );
// PHP 8.2 的 class_alias() 不接受 PHP 內建類別
final class YSTP_Flavor_Kit {}
class_alias( YSTP_Flavor_Kit::class, 'YangSheep\\YSCartFlavorKit\\Plugin' );
\YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks::reset();
$want            = [ 'Large cup: Original × 2 per set', 'Large cup: Cheese & honey × 1', '大杯：香草 ×2', '刻字：生日快樂' ];
[ $out, $query ] = $echo( '/cart', $envelope( [ 'items' => [ 'a1' => $item, 'a2' => [ 'title' => '經典耳環', 'option_lines' => [ '大杯：原味 ×2' ] ] ], 'option_lines' => $lines ], [ 'cart_page' => [ 'items_html' => implode( '', array_map( $span, $lines ) ) ] ] ), $dict );
same( '迷你購物車重畫：整列有譯文才換，其他照原文；商品名照舊', [ $out['data']['items']['a1'], $out['data']['items']['a2'] ], [ [ 'title' => 'Classic Earrings', 'option_lines' => $want ], [ 'title' => 'Classic Earrings', 'option_lines' => [ 'Large cup: Original × 2' ] ] ] );
preg_match_all( '/<span[^>]*>([^<]*)<\/span>/', $out['meta']['cart_page']['items_html'], $m );
same( '購物車整段重畫與 option_lines 是同樣的字', array_map( 'html_entity_decode', $m[1] ), $want );
same( '其他位置的 option_lines 不動', $out['data']['option_lines'], $lines );
[ $out, $query ] = $echo( '/checkout/bootstrap', $envelope( [ 'cart' => [ 'items' => [ 'a1' => [ 'option_lines' => $lines ] ] ] ] ), $dict );
same( '結帳的購物車列', $out['data']['cart']['items']['a1']['option_lines'], $want );
same( '只查，不收進字串表：顧客自己填的字、英文都不會多出新的一列', $query->inserted, [] );
add_filter( 'ys_tp_builtin_strings', static function () { throw new RuntimeException( 'x' ); } );
\YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks::reset();
$broken = \YangSheep\TPAddons\Support\YSTPAddonsBuiltinTranslation::option_lines( $lines, 'en_US' );
same( '比對出錯時照原文，不影響回應的其他欄位', $broken, [] );
\YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks::reset();
[ $out ] = $echo( '/cart', $envelope( [ 'items' => [ 'a1' => $item ] ] ), $dict, 'zh_TW' );
same( '中文頁不動', $out['data']['items']['a1']['option_lines'], $lines );

echo "\n== 2c. 組合購的標頭與小字、取消與恢復訂閱的說明、付款結果 ==\n";
$kit  = [ 'title' => '經典耳環', 'combo_head' => '【套組】經典耳環 × 2 組', 'combo_note' => '套組內', 'combo_notice' => '活動已結束，這組已改回單買價格。', 'combo_limit_note' => '這個組合不再套用會員折扣和優惠券。' ];
$want = [ 'title' => 'Classic Earrings', 'combo_head' => '[Bundle] Classic Earrings × 2', 'combo_note' => 'Bundle item', 'combo_notice' => 'This offer has ended, so this set is back to regular prices.', 'combo_limit_note' => 'Member discounts and coupons no longer apply to this bundle.' ];
[ $out ] = $echo( '/cart', $envelope( [ 'items' => [ 'k1' => $kit ], 'totals' => [ 'combo_notes' => [ 'g1' => '這個組合不再套用優惠券。' ] ], 'combo_head' => '套組內' ] ), $dict );
same( '迷你購物車重畫：標頭、小字、改回單買價格的原因', $out['data']['items']['k1'], $want );
same( '購物車頁重畫：折扣列下面的小字', $out['data']['totals']['combo_notes'], [ 'g1' => 'Coupons no longer apply to this bundle.' ] );
same( '其他位置的同名欄位不動', $out['data']['combo_head'], '套組內' );
[ $out ] = $echo( '/checkout/bootstrap', $envelope( [ 'cart' => [ 'items' => [ 'k1' => $kit ] ] ] ), $dict );
same( '結帳的購物車列', $out['data']['cart']['items']['k1'], $want );
[ $out ] = $echo( '/checkout/review', $envelope( [ 'combo_notes' => [ 'g1' => '這個組合不再套用會員折扣。' ] ] ) );
same( '結帳試算：折扣列下面的小字', $out['data']['combo_notes'], [ 'g1' => 'Member discounts no longer apply to this bundle.' ] );
$config = static fn( string $label ): array => [ 'config' => [ 'ysEcCheckout' => [ 'price_rounding' => 'floor', 'installment_options' => [ [ 'periods' => 3, 'fee_rate' => 0.0, 'label' => $label ] ] ] ] ];
[ $out ] = $echo( '/checkout/ui', $envelope( $config( '3 期 0 利率' ) ) );
same( '結帳設定：分期選項', $out['data'], $config( '3 installments, no interest' ) );
[ $out ] = $echo( '/checkout/attempt-result', $envelope( [ 'payment' => [ 'state' => 'payable', 'message' => '訂單已建立，還沒有完成付款。', 'note' => '這次刷卡沒有成功，沒有扣款。' ] ] ) );
same( '回到結帳頁：付款結果與說明', $out['data']['payment'], [ 'state' => 'payable', 'message' => 'Your order has been placed, but the payment isn’t complete yet.', 'note' => 'Your card payment didn’t go through and you weren’t charged.' ] );

$step    = [ 'kind' => 'paid', 'message' => '這筆款項已經收到，這次沒有取消。', 'hints' => [ '要取消訂閱，請再按一次「取消訂閱」。' ], 'retry_at' => null, 'changed' => true, 'again' => true ];
[ $out ] = $echo( '/account/subscriptions/5/cancel', [ 'success' => false, 'code' => 'payment_paid', 'message' => $step['message'], 'data' => [ 'step' => $step ] ] );
// 網頁把訊息和說明直接接在一起，中間沒有空白：說明的英文自己帶開頭的空白
same( '取消訂閱：訊息與說明接起來是兩句英文', $out['message'] . implode( '', $out['data']['step']['hints'] ), 'This payment has been received, so nothing was cancelled. To cancel the subscription, click “Cancel subscription” again.' );
same( '取消訂閱：其他欄位不動', array_diff_key( $out['data']['step'], [ 'message' => 1, 'hints' => 1 ] ), array_diff_key( $step, [ 'message' => 1, 'hints' => 1 ] ) );
$lines   = [ '剛才看到的內容已經變了，這次還沒有重新啟用；下面是現在的內容。', '下次扣款日：原本 2026/12/20 → 恢復後 2027/01/20。', '這一期已經收到 $990，恢復後下次扣款日是 2027/01/20。' ];
[ $out ] = $echo( '/account/subscriptions/5/reactivate', [ 'success' => false, 'code' => 'subscription_resume_preview_changed', 'message' => '訂閱不存在。', 'data' => [ 'lines' => $lines, 'resume_preview' => 'abc' ] ] );
same( '恢復訂閱：內容變了時重新顯示的每一行', $out['data'], [ 'lines' => [
    'The details just changed, so the subscription hasn’t been resumed yet. Here are the current details.',
    'Next charge: 2026/12/20 now → 2027/01/20 after you resume.',
    'We’ve received $990 for this cycle. After you resume, your next charge is on 2027/01/20.',
], 'resume_preview' => 'abc' ] );
// 會員中心「更改收件資料」：目前的物流方式與可以改的物流方式；物流代碼與收件資料不動
$current = [ 'shipping_method_id' => 'ys_payuni_tcat', 'shipping_method_label' => 'PayUni 黑貓宅配', 'destination' => [ 'recipient_name' => '黑貓宅配', 'store_name' => '出貨日' ] ];
[ $out ] = $echo( '/account/subscriptions/5/fulfillment', $envelope( $current ) );
same( '更改收件資料：目前的物流方式', $out['data'], array_replace( $current, [ 'shipping_method_label' => 'Black Cat home delivery' ] ) );
$methods = [ 'methods' => [ [ 'id' => 'ys_payuni_tcat', 'title' => 'PayUni 黑貓宅配', 'type' => 'home' ], [ 'id' => 'own', 'title' => '店家專送 & 自取', 'type' => 'home' ] ] ];
[ $out ] = $echo( '/account/subscriptions/5/fulfillment/options', $envelope( $methods ), [ '店家專送 &amp; 自取' => 'Our delivery & pickup' ] );
same( '更改收件資料：可以選的物流方式', $out['data'], array_replace_recursive( $methods, [ 'methods' => [ [ 'title' => 'Black Cat home delivery' ], [ 'title' => 'Our delivery & pickup' ] ] ] ) );
[ $out ] = $echo( '/cart', $envelope( [ 'lines' => $lines, 'step' => [ 'hints' => $step['hints'] ], 'payment' => [ 'note' => '沒有設定' ] ] ) );
same( '別種路由的同名欄位不動', $out['data'], [ 'lines' => $lines, 'step' => [ 'hints' => $step['hints'] ], 'payment' => [ 'note' => '沒有設定' ] ] );

echo "\n== 3. 不在範圍的 ==\n";
$other = $envelope( [ 'title' => '經典耳環', 'orders' => [ [ 'status_display' => '處理中' ] ] ], [], '處理中' );
foreach ( [ '/admin/orders', '/print/invoice/3', '/options', '/llms.txt' ] as $path ) {
    [ $out, $query ] = $echo( $path, $other );
    same( "{$path} 原樣、不查", [ $out, $query->lookups ], [ $other, 0 ] );
}
[ $out ] = $echo( '/cart', $envelope( [ 'title' => '經典耳環', 'status_label' => '待付款' ] ), [ '經典耳環' => 'Classic Earrings' ] );
same( '購物車路由不套用型錄與訂單的欄位', $out['data'], [ 'title' => '經典耳環', 'status_label' => '待付款' ] );
[ $out ] = $echo( '/account/bootstrap', $envelope( $orders ), [], 'zh_TW' );
same( '預設語言不動', $out['data'], $orders );

ystp_finish();
