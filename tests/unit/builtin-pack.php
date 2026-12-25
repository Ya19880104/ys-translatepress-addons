<?php
/**
 * 單元測試：內建英文的資料檔與比對（YSTPAddonsBuiltinPack、languages/builtin/ys-cart-en.php、ys-cart-flavor-kit-en.php）
 *
 * 1. 資料檔逐句檢查：佔位符、HTML 標籤與原文相同、譯文沒有中文、單複數兩句都完整
 * 2. 比對：整句、前後空白、HTML 實體、sprintf 與 {名稱} 句型、單複數、代入值再翻、多行與多句
 * 3. 整頁文字分不出是不是 YS CART 的字，比對條件較嚴，不可誤翻店家自己的內容
 * 4. 給 --core= 時：該版 YS CART 前台範本、前台類別、前台腳本字典的 __() 字句都有英文；給 --flavor= 時對照自選口味外掛
 *
 * 執行：php tests/unit/builtin-pack.php [--core=<ys-cart 目錄>] [--flavor=<ys-cart-flavor-kit 目錄>]
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Support\YSTPAddonsBuiltinPack as Pack;

const YSTP_HOLDER = '/%(?:\d+\$)?[sd]|%%|\{\/?[a-zA-Z_]+\}|<\/?[a-z][^>]*>/';

/** 佔位符與標籤的種類與數量（排序後比對，順序可以照英文語序） */
function ystp_holders( string $text ): string {
    preg_match_all( YSTP_HOLDER, $text, $m );
    sort( $m[0] );
    return implode( ' ', $m[0] );
}

echo "== 1. 資料檔 ==\n";
$file    = YS_TP_PLUGIN_DIR . 'languages/builtin/ys-cart-en.php';
$source  = is_file( $file ) ? (string) file_get_contents( $file ) : '';
$strings = is_file( $file ) ? require $file : null;
t( '資料檔回傳陣列，2,600 句以上', is_array( $strings ) && count( $strings ) >= 2600, is_array( $strings ) ? (string) count( $strings ) : '沒有檔案' );
$strings = is_array( $strings ) ? $strings : [];
$file          = YS_TP_PLUGIN_DIR . 'languages/builtin/ys-cart-flavor-kit-en.php';
$flavor_source = is_file( $file ) ? (string) file_get_contents( $file ) : '';
$flavors       = is_file( $file ) ? require $file : [];
t( '自選口味外掛的資料檔', count( $flavors ) >= 60, (string) count( $flavors ) );

/** TranslatePress 3.4.3 is_sprintf_compatible() 的樣式：佔位符和原文不完全相同的譯文，它整句不採用（「100% off」的「% o」也算佔位符） */
$trp   = static function ( string $text ): array {
    preg_match_all( "/%(?:\d+\\\$)?[-+0 #]*(?:'.)?\d*(?:\.\d+)?[bcdeEfFgGhHosuxX%]/", $text, $m );
    $found = array_values( array_diff( $m[0], [ '%%' ] ) );
    sort( $found );
    return $found;
};
$bad   = [ 'type' => [], 'holder' => [], 'han' => [], 'plural' => [], 'punct' => [], 'button' => [] ];
foreach ( $strings + $flavors as $zh => $en ) {
    // 請顧客按「某按鈕」的句子：英文寫的要是那個按鈕自己的英文，顧客才找得到
    preg_match_all( '/按[^「」，。]{0,12}「([^「」]+)」/u', (string) $zh, $m );
    foreach ( $m[1] as $name ) {
        // 續約單取消訂閱那幾句同時講給店家聽，英文只留給顧客的部分
        if ( isset( $strings[ $name ] ) && ! str_contains( (string) $en, "“{$strings[ $name ]}”" ) && ! str_contains( (string) $zh, '店家請先' ) ) {
            $bad['button'][] = "{$strings[ $name ]}：{$en}";
        }
    }
    if ( ! is_string( $zh ) || ! is_string( $en ) || '' === trim( $en ) || 1 !== preg_match( '/\p{Han}|[\x{3000}-\x{303F}\x{FF00}-\x{FFEF}×]/u', $zh ) ) {
        $bad['type'][] = var_export( [ $zh, $en ], true );
        continue;
    }
    foreach ( explode( ' || ', $en ) as $one ) {
        if ( '' === trim( $one ) ) {
            $bad['plural'][] = $zh;
        }
        if ( ystp_holders( $zh ) !== ystp_holders( $one ) || $trp( $zh ) !== $trp( $one ) ) {
            $bad['holder'][] = "{$zh} => {$one}";
        }
    }
    if ( substr_count( $en, ' || ' ) > 1 || ( str_contains( $en, ' || ' ) && 1 !== preg_match( '/%(?:\d+\$)?[sd]|\{[a-z]+\}/', $zh ) ) ) {
        $bad['plural'][] = "{$zh} => {$en}";
    }
    if ( 1 === preg_match( '/\p{Han}|[\x{3001}-\x{3015}\x{FF01}-\x{FF5E}]/u', $en ) ) {
        $bad['han'][] = "{$zh} => {$en}";
    }
    if ( str_contains( $en, "'" ) || str_contains( $en, '...' ) ) {
        $bad['punct'][] = "{$zh} => {$en}";
    }
}
t( '每一筆都是「中文 => 有內容的英文」', [] === $bad['type'], implode( "\n", array_slice( $bad['type'], 0, 5 ) ) );
t( '佔位符與 HTML 標籤逐句和原文完全相同（照 TranslatePress 的比對方式）', [] === $bad['holder'], implode( "\n", array_slice( $bad['holder'], 0, 8 ) ) );
t( '英文裡沒有中文字與全形標點', [] === $bad['han'], implode( "\n", array_slice( $bad['han'], 0, 8 ) ) );
t( '單複數只分兩句、都有內容，而且原文有數字佔位符', [] === $bad['plural'], implode( "\n", array_slice( $bad['plural'], 0, 8 ) ) );
t( '撇號與省略號用排版寫法（’ 與 …）', [] === $bad['punct'], implode( "\n", array_slice( $bad['punct'], 0, 8 ) ) );
t( '句子裡提到的按鈕名稱和按鈕上的英文相同', [] === $bad['button'], implode( "\n", array_slice( $bad['button'], 0, 8 ) ) );
t( '資料檔直接用網址開啟時不執行（ABSPATH 防護）', 1 === preg_match( "/defined\( 'ABSPATH' \) \|\| exit;/", $source ) && 1 === preg_match( "/defined\( 'ABSPATH' \) \|\| exit;/", $flavor_source ) );

echo "\n== 2. 比對 ==\n";
if ( ! class_exists( Pack::class ) ) {
    t( 'YSTPAddonsBuiltinPack 存在', false );
    ystp_finish();
}

$pack = new Pack( [
    '加入購物車'                              => 'Add to cart',
    '可用優惠券：'                            => 'Available coupons: ',
    ' 次。'                                   => '.',
    '條款「甲」與"乙"'                        => 'Terms A & B',
    '共 %d 件'                                => '%d item || %d items',
    '每 %d 月'                                => 'Every %d month || Every %d months',
    '每月'                                    => 'Every month',
    '月'                                      => 'month(s)',
    '剩餘 {count} 張'                         => '{count} left',
    '加入%s'                                  => 'Add %s',
    '%s的規格'                                => 'Option for %s',
    '庫存不足（剩餘 %1$d 件，您要 %2$d 件）'  => 'You asked for %2$d but only %1$d left',
    '「%s」已加入購物車。'                    => '“%s” was added to your cart.',
    '折扣 %1$s%% 限 %2$s'                     => '%2$s only: %1$s%% off',
    '您選的%s目前缺貨。'                      => 'The %s you chose is out of stock.',
    '商品'                                    => 'Product',
    '「%s」缺貨'                              => '“%s” is out of stock',
    '下一期 %1$s（星期%2$s）可在 %3$s 前跳過' => 'Skip %1$s (%2$s) before %3$s',
    '星期五'                                  => 'Fri',
    '本期訂單{ref}已成立。'                   => 'This order{ref} is placed.',
    '訂閱說明（%s）會自動扣款。'              => 'Charged automatically (%s).',
    '{strong}總額為 $0{/strong}，不用付款。'  => '{strong}Total is $0{/strong}, nothing to pay.',
    '請輸入 Email。'                          => 'Please enter your email.',
    '請輸入密碼。'                            => 'Please enter your password.',
    '單價 $%1$s × %2$s'                       => '$%1$s × %2$s each',
] );

same( '整句', $pack->translate( '加入購物車', Pack::CODE ), 'Add to cart' );
same( '前後空白照留', $pack->translate( "\n  加入購物車 ", Pack::CODE ), "\n  Add to cart " );
same( '英文自己帶的空白照用', $pack->translate( '可用優惠券：', Pack::CODE ), 'Available coupons: ' );
same( '原文帶前後空白的片段（腳本拼接用）整段相同時照英文寫法', $pack->translate( ' 次。', Pack::CODE ), '.' );
same( '頁面上的寫法（HTML 實體）', $pack->translate( '條款「甲」與&quot;乙&quot;', Pack::PAGE ), 'Terms A &amp; B' );
same( '沒有中文的字不處理', $pack->translate( 'Add to cart', Pack::CODE ), null );
same( '沒有收錄的中文', $pack->translate( '店家自己的公告', Pack::CODE ), null );
same( '腳本字典的原句（還沒代入）：佔位符照留、用複數', $pack->translate( '共 %d 件', Pack::CODE ), '%d items' );
same( '單數', $pack->translate( '共 1 件', Pack::CODE ), '1 item' );
same( '複數（含千分位）', $pack->translate( '共 1,200 件', Pack::CODE ), '1,200 items' );
same( '%d 只對數字', $pack->translate( '共三件', Pack::CODE ), null );
same( '{名稱} 句型', $pack->translate( '剩餘 3 張', Pack::CODE ), '3 left' );
same( '佔位符換順序', $pack->translate( '庫存不足（剩餘 2 件，您要 5 件）', Pack::CODE ), 'You asked for 5 but only 2 left' );
same( '%% 變成一個 %', $pack->translate( '折扣 10% 限 VIP', Pack::CODE ), 'VIP only: 10% off' );
same( '錢字號緊接佔位符', $pack->translate( '單價 $120 × 3', Pack::CODE ), '$120 × 3 each' );
same( '佔位符以外的字比較多的句型優先（每 3 月 不套「每 %s」類）', $pack->translate( '每 3 月', Pack::CODE ), 'Every 3 months' );
same( '代入值是已收錄的中文：一起翻', $pack->translate( '您選的商品目前缺貨。', Pack::CODE ), 'The Product you chose is out of stock.' );
same( '句子中間的「每月」開頭改小寫', $pack->translate( '訂閱說明（每月）會自動扣款。', Pack::CODE ), 'Charged automatically (every month).' );
same( '星期幾', $pack->translate( '下一期 12/25（星期五）可在 12/24 前跳過', Pack::CODE ), 'Skip 12/25 (Fri) before 12/24' );
same( '{ref} 可以是空的', $pack->translate( '本期訂單已成立。', Pack::CODE ), 'This order is placed.' );
same( '{ref} 前後的空白不重複', $pack->translate( '本期訂單 EC123 已成立。', Pack::CODE ), 'This order EC123 is placed.' );
same( '{strong} 對頁面上的標籤', $pack->translate( '<strong>總額為 $0</strong>，不用付款。', Pack::CODE ), '<strong>Total is $0</strong>, nothing to pay.' );
same( '多行訊息逐行翻', $pack->translate( "請輸入 Email。\n請輸入密碼。", Pack::CODE ), "Please enter your email.\nPlease enter your password." );
same( '多句接在一起逐句翻', $pack->translate( '請輸入 Email。 請輸入密碼。', Pack::CODE ), 'Please enter your email. Please enter your password.' );
same( '多句中間沒有空白時補一個', $pack->translate( '請輸入 Email。請輸入密碼。', Pack::CODE ), 'Please enter your email. Please enter your password.' );
same( '其中一句沒有收錄：整段都不翻', $pack->translate( '請輸入 Email。這句沒有收錄。', Pack::CODE ), null );

$names = static fn( string $zh ): ?string => [ '經典耳環' => 'Classic earrings', 'Tom&#039;s 耳環' => 'Tom&#039;s earrings' ][ $zh ] ?? null;
same( '商品名用店家的譯文', $pack->translate( '「經典耳環」已加入購物車。', Pack::CODE, $names ), '“Classic earrings” was added to your cart.' );
same( '商品名沒有譯文：句子翻、商品名照原文', $pack->translate( '「限定項鍊」已加入購物車。', Pack::CODE, $names ), '“限定項鍊” was added to your cart.' );
same( '原句是頁面寫法時代入值也是頁面寫法', $pack->translate( '「A&amp;B 項鍊」已加入購物車。', Pack::CODE, $names ), '“A&amp;B 項鍊” was added to your cart.' );
$xss = (string) $pack->translate( '條款「甲」與&quot;乙&quot;', Pack::PAGE ) . $pack->translate( '「&lt;img src=x onerror=alert(1)&gt;」已加入購物車。', Pack::CODE );
t( '代入值裡的 &lt; 不會被解成標籤', ! str_contains( $xss, '<img' ), $xss );

echo "\n== 3. 整頁文字（分不出是不是 YS CART 的字） ==\n";
same( '整句照翻', $pack->translate( '加入購物車', Pack::PAGE ), 'Add to cart' );
same( '店家的字「加入我們」不套「加入%s」', $pack->translate( '加入我們', Pack::PAGE ), null );
same( '店家的字「加入LINE」不套「加入%s」', $pack->translate( '加入LINE', Pack::PAGE ), null );
same( '店家的字「這款戒指的規格」不套「%s的規格」', $pack->translate( '這款戒指的規格', Pack::PAGE, $names ), null );
same( '短句型的代入值是店家翻過的名稱（三個字以上）：套用', $pack->translate( '加入經典耳環', Pack::PAGE, $names ), 'Add Classic earrings' );
same( '兩個字的不套（「加入我們」，就算「我們」有譯文）', $pack->translate( '加入我們', Pack::PAGE, static fn( $v ) => '我們' === $v ? 'us' : null ), null );
same( '內建收錄的字不算店家翻過的名稱', $pack->translate( '加入加入購物車', Pack::PAGE ), null );
same( '數字句型照翻', $pack->translate( '共 3 件', Pack::PAGE ), '3 items' );
same( '長句型的中文代入值沒有譯文：不套', $pack->translate( '您選的限定項鍊目前缺貨。', Pack::PAGE, $names ), null );
same( '長句型的中文代入值有譯文：套用', $pack->translate( '您選的經典耳環目前缺貨。', Pack::PAGE, $names ), 'The Classic earrings you chose is out of stock.' );
same( '單獨一個「月」字不翻（店家日曆等）', $pack->translate( '月', Pack::PAGE ), null );
same( '短句型用「」包住商品名，而且商品名有譯文：套用', [ $pack->translate( '「經典耳環」缺貨', Pack::PAGE, $names ), $pack->translate( '「限定項鍊」缺貨', Pack::PAGE, $names ) ], [ '“Classic earrings” is out of stock', null ] );
same( '確定是 YS CART 的「月」照翻', $pack->translate( '月', Pack::CODE ), 'month(s)' );
same( 'REST 回應：短句型的代入值要有譯文', [ $pack->translate( '加入經典耳環', Pack::RESPONSE, $names ), $pack->translate( '加入我們', Pack::RESPONSE, $names ) ], [ 'Add Classic earrings', null ] );
same( 'REST 回應：長句型的商品名沒有譯文時照原文代入', $pack->translate( '「限定項鍊」已加入購物車。', Pack::RESPONSE, $names ), '“限定項鍊” was added to your cart.' );

echo "\n== 3b. 真正的資料檔 ==\n";
$real = new Pack( $strings );
foreach ( [
    // YS CART 3.0.5.x 的前台腳本用畫面上的字判斷運費是不是 0，只認「免運費」與 Free
    '免運費'                       => 'Free',
    '每 3 天'                     => 'Every 3 days',
    '共 1 筆'                      => '1 record',
    '免運費（SAVE10）'             => 'Free shipping (SAVE10)',
    '優惠券折扣（SAVE10）'         => 'Coupon discount (SAVE10)',
    '請填寫生日。'                 => 'Please enter your birthday.',
    // 佈景主題整合外掛的頁首元件（預設文字與報讀名稱）
    '購物車'                       => 'Cart',
    '帳號'                         => 'Account',
    '會員中心'                     => 'My Account',
    '登入'                         => 'Log in',
    '搜尋'                         => 'Search',
    '目前沒有可用的配送方式，請聯絡本店。' => 'No delivery methods are available right now. Please contact us.',
] as $zh => $want ) {
    same( $zh, $real->translate( $zh, Pack::CODE ), $want );
}
echo "\n== 3c. 範本把字接在一起的句子（頁面上看到的樣子） ==\n";
$names    = static fn( string $v ): ?string => [ '經典耳環' => 'Classic earrings' ][ $v ] ?? null;
$sentences = [
    '領取後 7 天內有效', '領取後 7 天內有效，最晚到 2026/12/31', '有效至 2026/12/31', '滿 $500 可用', '剩餘 12 張', '共 5 筆', '共 1 筆', '3 項', '訂單 #EC100',
    '上次：12/20 10:30', '5 分鐘前', '3 小時前', '2 天前', '剛剛', '領取優惠券 SAVE10', '10% 折扣', '$100 折抵', '將於 3 天後到期（2026/12/31）', '優惠券即將到期 SAVE10',
    '購物金到期計算方式已更新：已用掉的購物金到期時不再重複扣除，您的餘額已依新方式更正為 NT$ 100。',
    '每 3 月', '每月', '已申請取消：服務到 2026/12/31 為止，之後不再扣款。期間內可隨時撤回。', '本期訂單已成立，預定 2026/12/31 10:00 扣款', '下一期 2026/12/31',
    '已跳過本期 2026/12/31（下次扣款日 2027/01/31）', '已跳過 2026/12/31（下次扣款日 2027/01/31）',
    '已登記跳過 2026/12/31（星期四）那一期：本期付清後生效，下次扣款日會改為 2027/01/31。', '登記跳過的 2026/12/31 已失效（本期訂單已由店家處理）；如仍要跳過，請重新登記。',
    '本期扣款失敗：金流拒絕了這次扣款。請於 2026/12/31 前按「前往付款」完成本期付款，逾期訂閱將自動取消。更換扣款卡片不會自動扣款，只用於之後每期。',
    '本期自動扣款在送出前就停下，訂單 EC100 尚未扣款', '本期訂單 EC100 尚待您完成付款', '已超過可重啟期限（30 天）', 'Visa **** 4242（有效期限 12/28）', '卡片 #3',
    '【套組】經典耳環', '「經典耳環」組數', '2 組', '移除整組「經典耳環」', '移除贈品「經典耳環」', '3 件商品', '折$100', '折$100（滿$500）', '10% OFF（滿$500）',
    '3 期', '$100 / 期', '自取時間：', '自取時間：2026/12/31 10:00-12:00', '免運（滿$500）', '特價 $80', '分期費率（3 期）', '經典耳環的規格', '第 1 組搭配', '« 上一頁', '下一頁 »', '&laquo; 上一頁', '下一頁 &raquo;', '3 欄',
];
$left = array_filter( $sentences, static fn( $s ) => null === $real->translate( $s, Pack::PAGE, $names ) );
t( '接在一起的句子都有英文', [] === $left, implode( "\n", $left ) );
$mixed = array_filter( array_map( static fn( $s ) => $real->translate( $s, Pack::PAGE, $names ), $sentences ), static fn( $e ) => null !== $e && 1 === preg_match( '/[\x{4E00}-\x{9FFF}\x{3000}-\x{303F}\x{FF00}-\x{FFEF}]/u', $e ) );
t( '譯文裡沒有剩下中文', [] === $mixed, implode( "\n", $mixed ) );

foreach ( [
    // 兩句用「，」接成一個代入值：每一句各自比，不能把前一句的結尾當成後一句的
    '分享您的專屬推薦碼給朋友。對方首筆訂單付款成功後，對方可獲得 $100 購物金，您可獲得 $50 購物金。' => 'Share your referral code with friends. Once a friend pays for their first order, they get $100 in store credit, you get $50 in store credit.',
    '分享您的專屬推薦碼給朋友。對方首筆訂單付款成功後，對方可獲得 100 點購物金，您可獲得 1 點購物金。' => 'Share your referral code with friends. Once a friend pays for their first order, they get 100 points in store credit, you get 1 point in store credit.',
    '填寫推薦人的推薦碼（選填）。首筆訂單付款成功後，您可獲得 $100 購物金。' => 'Enter a referral code (optional). Once your first order is paid, you get $100 in store credit.',
    '（其中 $30 退回已到期批次，已作廢；已於 1/31 到期，作廢未用 $20）' => ' ($30 of this was returned to credit that had already expired, so it was voided; Expired on 1/31; $20 unused and voided)',
    '（已於 1/31 到期）'             => ' (Expired on 1/31)',
    '付款失敗，退回購物金抵扣'        => 'Store credit returned, payment failed',
    '商店核對後找不到符合的入帳紀錄：金額不符。請確認後重新回報，或聯絡本店。' => 'We couldn’t find a matching payment: 金額不符. Please check and report again, or contact us.',
    // 顧客的姓名、單號包在 data-no-translation 裡：剛好和收錄的字相同也不翻
    '您好，<span data-no-translation>會員</span>' => 'Hello, <span data-no-translation>會員</span>',
    '訂單 <span data-no-translation>EC1</span>' => 'Order <span data-no-translation>EC1</span>',
    '經典耳環（缺貨）'               => 'Classic earrings (Out of stock)',
    '「經典耳環」庫存剩 3 件，數量已改成 3 件。' => 'Only 3 of “Classic earrings” left in stock. The quantity was changed to 3.',
    '「店家自己的商品（紅）」庫存剩 3 件，數量已改成 3 件。' => 'Only 3 of “店家自己的商品（紅）” left in stock. The quantity was changed to 3.',
    '優惠券折扣（SAVE10）：'          => 'Coupon discount (SAVE10): ',
    '再消費 <strong>$1,000</strong> 即可升級至' => 'Spend <strong>$1,000</strong> more to reach',
    '<strong>1</strong> 人'         => '<strong>1</strong> person',
    '<strong>12</strong> 筆'        => '<strong>12</strong> records',
    'VISA ****1234（12/28）'         => 'VISA ****1234 (12/28)',
    '複製物流單號'                   => 'Copy Tracking number',
    '已升級至「經典耳環」，已產生差額訂單 EC2' => 'Upgraded to “Classic earrings”. An order for the difference has been created: EC2',
] as $zh => $want ) {
    same( $zh, $real->translate( $zh, Pack::CODE, $names ), $want );
}
same( '整頁文字分不出來源：單獨的標點、「名稱（說明）」「名稱：」不套', array_map( static fn( $s ) => $real->translate( $s, Pack::PAGE, $names ), [ '：', '，', '；', '經典耳環（缺貨）', '經典耳環：', '（經典耳環）', '「經典耳環」', '「經典耳環（金色）」' ] ), array_fill( 0, 8, null ) );

// 購物車頁、結帳頁第一次打開時的折扣列：冒號後面是優惠碼才套，店家自己寫的句子不動
foreach ( [
    '優惠券：SAVE10'       => 'Coupon: SAVE10',
    '免運券：FREE99'       => 'Free shipping coupon: FREE99',
    '優惠券：請看說明'     => null,
    '免運券：請看說明'     => null,
    '優惠券：Save 10% off' => null,
    '我的優惠券：SAVE10'   => null,
    '加入SAVE10'           => null,
] as $zh => $want ) {
    same( '折扣列「' . $zh . '」', $real->translate( $zh, Pack::PAGE, $names ), $want );
}

$own = [ '加入我們', '關於我們', '這款戒指的規格', '最新消息', '聯絡我們', '門市資訊', '至 101 門市', '限量耳環', '加入會員享優惠', '每日一句', '付款須知', '品牌故事', '全館滿千免運' ];
$hit = array_filter( $own, static fn( $s ) => null !== $real->translate( $s, Pack::PAGE ) );
t( '店家常見的頁面文字不會被句型誤翻', [] === $hit, implode( '、', $hit ) );
$start = microtime( true );
for ( $i = 0; $i < 400; $i++ ) {
    $real->translate( "店家自己寫的第 {$i} 段商品介紹，內容很長，介紹材質、尺寸與保養方式，並附上搭配建議。", Pack::PAGE );
}
$ms = ( microtime( true ) - $start ) * 1000;
t( '一頁 400 段沒收錄的文字，比對在 1 秒內', $ms < 1000, round( $ms ) . ' ms' );
echo 'INFO: 400 段 ' . round( $ms ) . " ms\n";

echo "\n== 3d. 自選口味外掛 ==\n";
$real  = new Pack( $strings + $flavors );
$names = static fn( string $v ): ?string => [ '起司（季節限定）' => 'Cheese of the season', '起司' => 'Cheese', '季節限定' => 'seasonal', '原味' => 'Original', '草莓' => 'Strawberry', '大杯' => 'Large cup', '隨身包' => 'Travel pack', '包' => 'pack(s)' ][ $v ] ?? null;
foreach ( [
    '選口味'                         => 'Choose a flavor',
    '選 3 份'                        => 'Choose 3 serving(s)',
    '已選 1／3 份'                   => '1 of 3 serving(s) selected',
    '已選滿 3 杯'                    => 'All selected: 3 cup(s)',
    '第 2 份'                        => 'Serving 2',
    '0 份'                           => '0 serving(s)',
    '草莓（售完）'                   => 'Strawberry (sold out)',
    '大杯：原味 ×2、草莓 ×1'         => 'Large cup: Original × 2, Strawberry × 1',
    '固定：原味 ×2、草莓 ×1（不用選）' => 'Included automatically: Original × 2, Strawberry × 1',
    '每組 原味 ×2'                   => 'Original × 2 per set',
    '目前只可查看已選口味。'         => 'You can only view your selected flavors right now.',
    '附贈：隨身包 ×4 包'             => 'Bonus items: Travel pack × 4 pack(s)',
    '以下口味暫時售完，請改選其他口味：大杯「原味」、大杯「草莓」。' => 'These flavors are temporarily sold out. Please choose alternatives: Large cup: Original, Large cup: Strawberry.',
    // 口味沒有譯文：句子翻，口味照店家的寫法
    '固定：原味 ×2、香草 ×1（不用選）' => 'Included automatically: 原味 ×2、香草 ×1',
    '小杯：香草 ×2'                  => null,
    '大杯：起司（季節限定）'         => 'Large cup: Cheese of the season',
] as $zh => $want ) {
    same( $zh, $real->translate( $zh, Pack::CODE, $names ), $want );
}
same( '整頁文字分不出來源：店家自己寫的「份」「3 份」與「名稱：內容」不套', array_map( static fn( $s ) => $real->translate( $s, Pack::PAGE, $names ), [ '份', '3 份', '第 3 杯', '大杯：原味 ×2', '大杯「原味」' ] ), [ null, null, null, null, null ] );
same( '拆姓名用的代入值不含「名稱 ×數量」這種只有標點的寫法', $real->values( '安心 ×2' ), [] );
$asked = [];
$real->translate( '固定：原味 ×2、草莓 ×1（不用選）', Pack::CODE, static function ( string $v ) use ( &$asked ) { $asked[ $v ] = true; return null; } );
$real->translate( '大杯「香草」缺貨', Pack::RESPONSE, static function ( string $v ) use ( &$asked ) { $asked[ $v ] = true; return null; } );
same( '先收集要查的名稱時，列舉的每一項都問到', array_values( array_diff( [ '原味', '草莓' ], array_keys( $asked ) ) ), [] );
$asked = [];
$real->translate( '大杯「草莓」', Pack::CODE, static function ( string $v ) use ( &$asked ) { $asked[ $v ] = true; return null; } );
same( '一句裡的每個代入值都問到', array_values( array_diff( [ '大杯', '草莓' ], array_keys( $asked ) ) ), [] );
$kit = $GLOBALS['ystp_args']['flavor'];
if ( '' === $kit ) {
    echo "SKIP: 沒有給 --flavor=\n";
} else {
    $missing = [];
    $count   = 0;
    foreach ( [ 'AccountFlavors', 'CartEditor', 'CartOptions', 'CartSelection', 'Picker', 'Selection', 'StorefrontPicker' ] as $class ) {
        preg_match_all( "/\\b(?:__|esc_html__|esc_attr__)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'ys-cart-flavor-kit'/", (string) file_get_contents( "{$kit}/src/{$class}.php" ), $m );
        foreach ( array_unique( $m[1] ) as $msgid ) {
            $count++;
            if ( '%1$d %2$s' !== $msgid && ! isset( $flavors[ $msgid ] ) && ! isset( $strings[ $msgid ] ) ) {
                $missing[] = "{$class}: {$msgid}";
            }
        }
    }
    echo "INFO: 對照 {$count} 處口味外掛的 __() 字句\n";
    t( '自選口味外掛的前台 __() 字句都有英文', $count > 60 && [] === $missing, implode( "\n", $missing ) );
}

echo "\n== 4. 與 YS CART 原始碼對照 ==\n";
$core = $GLOBALS['ystp_args']['core'];
if ( '' === $core ) {
    echo "SKIP: 沒有給 --core=\n";
} else {
    $missing = [];
    $count   = 0;
    foreach ( [ 'templates', 'src/Frontend', 'src/Services/Storefront', 'src/Services/Combo', 'src/Services/Cart' ] as $dir ) {
        foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "{$core}/{$dir}", FilesystemIterator::SKIP_DOTS ) ) as $path ) {
            $path = str_replace( '\\', '/', (string) $path );
            if ( ! str_ends_with( $path, '.php' ) || 1 === preg_match( '~/templates/(?:admin|email|print)/|/YSInstall~', $path ) ) {
                continue;
            }
            preg_match_all( "/\\b(?:__|_x|_e|_ex|esc_html__|esc_attr__|esc_html_e|esc_attr_e)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'ys-cart'/", (string) file_get_contents( $path ), $m );
            foreach ( $m[1] as $msgid ) {
                $msgid = str_replace( [ "\\'", '\\\\' ], [ "'", '\\' ], $msgid );
                if ( 1 !== preg_match( '/\p{Han}/u', $msgid ) ) {
                    continue;
                }
                $count++;
                if ( null === $real->translate( $msgid, Pack::CODE ) ) {
                    $missing[ $msgid ] = basename( $path );
                }
            }
        }
    }
    echo "INFO: 對照 {$count} 處 __() 字句\n";
    t( '前台 __() 字句都有英文', $count > 1000 && [] === $missing, implode( "\n", array_map( static fn( $k, $v ) => "{$v}: {$k}", array_keys( $missing ), $missing ) ) );
}

echo "\n== 代入值帶標籤 ==\n";
$tagged = new Pack( [ '訂單 %s' => 'Order %s', '訂單 %1$s %2$s' => 'Order %1$s: %2$s', '已取消' => 'Cancelled', '免運門檻 %s，差 %s' => 'Free shipping over %s, %s to go' ] );
$number = '<span data-no-translation class="a b">ECS1024</span>';
same( '標籤不會從中間切開', $tagged->translate( "訂單 {$number}", Pack::CODE ), "Order {$number}" );
same( '標籤後面還有字', $tagged->translate( "訂單 {$number} 已取消", Pack::CODE ), "Order {$number}: Cancelled" );
same( '兩個值都帶標籤', $tagged->translate( '免運門檻 <b data-x="1，差 2">$990</b>，差 <b>$10</b>', Pack::CODE ), 'Free shipping over <b data-x="1，差 2">$990</b>, <b>$10</b> to go' );
same( '不是標籤的 < 照常', $tagged->translate( '訂單 <5kg', Pack::CODE ), 'Order <5kg' );

ystp_finish();
