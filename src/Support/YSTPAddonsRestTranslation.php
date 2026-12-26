<?php
/**
 * YS CART 商店 REST 回應翻譯
 *
 * TranslatePress 不翻譯 REST 回應：非預設語言時 REST 網址帶語言前綴（例 /en/wp-json/），
 * TranslatePress 的頁面輸出處理遇到 REST 內容只移除標記、不翻譯，只有在 rest_pre_echo_response
 * 濾器內才翻，而它內建的路由規則不含 YS CART 的命名空間。結帳頁選物流、套優惠券、用購物金時
 * 會重新取得訂單摘要 HTML，英文頁的摘要因此又變回原文。
 *
 * 本類別在 rest_pre_echo_response 把 YS CART 商店路由回應裡，給顧客看的 HTML 片段與訊息
 * 交給 TranslatePress 翻譯：
 * - 只處理 ys-ecommerce-headless/v1 命名空間下第一段為 cart、checkout、auth、account、orders、stores、catalog 的路由
 *   （後五種自 0.18.6 起；多認的欄位見 GROUP_TEXT_KEYS、GROUP_NAME_PATHS、GROUP_TEXT_PATHS；購物車路由不套用，結帳只多付款說明與分期選項）
 * - 只翻白名單欄位（依鍵名，見 KIND_* 常數）；金額、ID、網址、nonce、代碼等其他欄位一律不碰
 * - 名稱欄位（迷你購物車重畫時顯示的商品名、規格名稱、溫層名稱，與購物車頁重畫折扣列的折扣名稱）只認從回應最外層
 *   算起的完整路徑，見 NAME_PATHS。YS CART 模板以 esc_html() 輸出這些名稱，TranslatePress 首次渲染時以頁面上的寫法
 *   查字串表；送翻前比照轉換，查到的就是首次渲染同一筆譯文。沒有譯文時回原值，一個字元都不改
 * - 迷你購物車重畫組合購列的標頭與小字（combo_head、combo_note、combo_limit_note）也只認完整路徑，當純文字欄位翻，見 TEXT_PATHS
 * - 套組標頭與折扣列名稱（LABEL_PATHS）先由 YSTPAddonsBuiltinTranslation::labels() 比對，與頁面上同一列的字相同；優惠碼照原字，不收進字串表
 * - 沒有內建譯文的語言（日文等）：帶數字、日期、名稱的句子改送原句型與名稱各一筆（「【套組】%1$s × %2$d 組」「花語三件組」），回來再代入，
 *   不會每一種組數、金額、日期各存一筆；店家填過整句譯文的照用，見 split_sentences()
 * - 購物車行的選項列（option_lines，例「大杯：原味 ×2」）不交給 TranslatePress，由 YSTPAddonsBuiltinTranslation::option_lines()
 *   比對，與頁面上同一列的字相同，見 OPTION_PATHS；沒有內建譯文的語言照舊不動
 * - SDK 結帳回應的購物車行（data.cart.items）的商品名、規格名稱、組合小字比照購物車行處理
 * - YS CART 3.0.6 起以 __() 輸出的字句：TranslatePress 查字串表時先用 Gettext 字串（網域 ys-cart）的譯文，
 *   見 gettext_injector()；YS CART 3.0.5.x 維持查一般字串
 * - 物件只進入 meta.mini_cart_preorder.lines（迷你購物車重畫時的預購件數句，購物車行 key => 句子；
 *   從回應最外層算起的完整路徑），只翻其中的字串值，仍輸出同鍵、同順序的物件；其他物件原樣保留
 * - 語言：TranslatePress 依網址前綴決定的語言；網址沒有語言前綴時，才看請求帶的 trp-form-language
 *   （TranslatePress 在非預設語言頁的表單自動加上的語言參數）
 * - 預設語言、TranslatePress 不可用、濾器關閉時完全不動
 * - 翻譯出錯時回原字串，不擋購物車與結帳
 * - 每次請求只取一次翻譯元件；字串去重後合併成一份內容，只呼叫一次 translate_page()
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.3
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsRestTranslation {

    /** YS CART 商店 REST 命名空間 */
    public const REST_NAMESPACE = 'ys-ecommerce-headless/v1';

    /** 請求帶語言的參數名稱（值為 TranslatePress 的語言網址 slug，例 en） */
    public const LANGUAGE_PARAM = 'trp-form-language';

    /** 預設處理的路由第一段 */
    private const DEFAULT_ROUTE_GROUPS = [ 'cart', 'checkout', 'auth', 'account', 'orders', 'stores', 'catalog' ];

    /** 欄位種類：HTML 片段（譯文原樣使用） */
    private const KIND_HTML = 'html';

    /** 欄位種類：純文字（前端以文字顯示，譯文解回 HTML 實體） */
    private const KIND_TEXT = 'text';

    /** 欄位種類：名稱（前端以文字顯示；送翻前轉成頁面上的寫法，譯文解回 HTML 實體） */
    private const KIND_NAME = 'name';

    /** 欄位種類：一句話，裡面可能有代入的數字、日期、名稱（處理同純文字；沒有內建譯文的語言拆成原句型與名稱） */
    private const KIND_SENTENCE = 'sentence';

    /** 欄位種類：固定字接上名稱或優惠碼（套組標頭、折扣列名稱；不是這種寫法的值照名稱處理） */
    private const KIND_LABEL = 'label';

    /** 欄位種類：選項列（裡面可能有顧客自己填的內容；只查，不送翻） */
    private const KIND_OPTION = 'option';

    /**
     * 名稱欄位的完整路徑（從回應最外層算起的鍵；null＝任一鍵）
     *
     * 購物車快照（GET /cart 與購物車寫入路由的 data）裡，迷你購物車重畫用到的商品名 items.*.title、
     * 規格名稱 items.*.variant_label、溫層分頁的溫層名稱 partitions.*.title；優惠券說明 totals.coupon_note。
     * 0.18.5：SDK 結帳（POST /checkout/bootstrap）回應的購物車行在 data.cart.items，結帳頁品項表讀同樣的
     * title、variant_label，比照購物車行處理。其他位置的 title、name 不算（data.cart 的 partitions、totals 也不算）。
     */
    private const NAME_PATHS = [
        [ 'data', 'items', null, 'title' ],
        [ 'data', 'items', null, 'variant_label' ],
        [ 'data', 'partitions', null, 'title' ],
        [ 'data', 'totals', 'coupon_note' ],
        [ 'data', 'cart', 'items', null, 'title' ],
        [ 'data', 'cart', 'items', null, 'variant_label' ],
    ];

    /**
     * 固定字接上名稱或優惠碼的欄位（寫法同 NAME_PATHS）
     *
     * 迷你購物車重畫的套組標頭 items.*.combo_head（例：【套組】花語三件組 × 1 組；結帳啟動資料在 cart.items）；購物車頁重畫折扣列的
     * 折扣明細名稱 totals.breakdown.*.title（活動名、會員等級折扣、「套組優惠：名稱」「優惠券：代碼」）。
     */
    private const LABEL_PATHS = [
        [ 'data', 'items', null, 'combo_head' ],
        [ 'data', 'cart', 'items', null, 'combo_head' ],
        [ 'data', 'totals', 'breakdown', null, 'title' ],
    ];

    /** 只在這種路由認的（寫法同 LABEL_PATHS）。結帳試算：折扣明細名稱；訂單查詢：活動折扣列、優惠券折扣列、只記錄代碼的券、免運費那一行 */
    private const GROUP_LABEL_PATHS = [
        'checkout' => [ [ 'data', 'breakdown', null, 'title' ] ],
        'orders'   => [
            [ 'data', 'discount_rows_display', null, 'label' ],
            [ 'data', 'coupon_discount_display', 'label' ],
            [ 'data', 'coupon_code_display' ],
            [ 'data', 'shipping_display' ],
        ],
    ];

    /** 系統給收件地址的名稱：只有這個值翻，顧客自己取的名稱不送翻、不收進字串表 */
    private const SYSTEM_NAME       = '預設地址';
    private const SYSTEM_NAME_PATHS = [
        [ 'data', 'addresses', 'saved', null, 'label' ],
        [ 'data', 'addresses', 'default', 'label' ],
    ];

    /**
     * 只認完整路徑的純文字欄位（從回應最外層算起的鍵；null＝任一鍵）
     *
     * 迷你購物車重畫組合購列時顯示的小字 items.*.combo_note（例：套組內、連動配件）；SDK 結帳回應的
     * 購物車行 cart.items.*.combo_note 是同一個欄位。其他位置的 combo_note 不算。
     * 0.18.6：同一列不能用折扣與優惠券的小字 combo_limit_note；
     * 折扣列下面的同一句小字 combo_notes（組鍵 => 句子）在購物車與結帳啟動資料的 totals、結帳試算的 data。
     */
    private const TEXT_PATHS = [
        [ 'data', 'items', null, 'combo_note' ],
        [ 'data', 'items', null, 'combo_limit_note' ],
        [ 'data', 'cart', 'items', null, 'combo_note' ],
        [ 'data', 'cart', 'items', null, 'combo_limit_note' ],
        [ 'data', 'totals', 'combo_notes', null ],
        [ 'data', 'combo_notes', null ],
    ];

    /** 選項列清單的完整路徑（寫法同 TEXT_PATHS）；其他位置的 option_lines 不算 */
    private const OPTION_PATHS = [
        [ 'data', 'items', null, 'option_lines' ],
        [ 'data', 'cart', 'items', null, 'option_lines' ],
    ];

    /** 會員中心、訂單路由另外認的純文字欄位（路由第一段 => 鍵名）：訂單狀態、付款方式名稱 */
    private const GROUP_TEXT_KEYS = [
        'account' => [ 'status_display' ],
        'orders'  => [ 'status_display', 'status_label', 'payment_method_title' ],
    ];

    /**
     * 會員中心、訂單查詢、型錄路由的名稱欄位（路由第一段 => 完整路徑，寫法同 NAME_PATHS）
     *
     * 會員中心：更改收件資料視窗裡，目前的物流方式與可以改選的物流方式。
     * 結帳試算、訂單查詢：優惠券說明；訂單查詢另有預購列的商品名與規格。
     * 型錄：搜尋結果與商品列表的商品名、規格彈窗的商品名、分類與品牌名稱。
     * 貨號、網址代稱、規格選項（前台用來比對的鍵）、熱門關鍵字（點下去就拿來搜尋的字）不翻。
     */
    private const GROUP_NAME_PATHS = [
        'account'  => [
            [ 'data', 'shipping_method_label' ],
            [ 'data', 'methods', null, 'title' ],
        ],
        'checkout' => [ [ 'data', 'coupon_note' ] ],
        'orders'   => [
            [ 'data', 'coupon_note', 'text' ],
            [ 'data', 'preorder_display', null, 'title' ],
            [ 'data', 'preorder_display', null, 'variant_label' ],
        ],
        'catalog'  => [
            [ 'data', null, 'title' ],
            [ 'data', 'categories', null, 'name' ],
            [ 'data', 'brands', null, 'name' ],
            [ 'meta', 'category', 'name' ],
        ],
    ];

    /**
     * 只在某一種路由認的純文字欄位（路由第一段 => 完整路徑，寫法同 TEXT_PATHS）
     *
     * 會員中心：取消訂閱沒有做完時接在訊息後面的說明、恢復訂閱時內容變了重新顯示的每一行、
     * 提前續訂確認視窗的每一行與確認鈕。
     * 結帳：回到結帳頁時，已成立那張訂單的付款說明；結帳設定裡的分期選項；結帳試算給的一起購買小字（YS CART 3.0.7，
     * 換運送或付款方式後，結帳頁照它換商品下面的「套組內」「其中 N 件在套組內」）。
     * 訂單查詢：已取消的訂單店家還在核對款項時的付款狀態、會員折扣的名稱。
     */
    private const GROUP_TEXT_PATHS = [
        'account'  => [
            [ 'data', 'step', 'hints', null ],
            [ 'data', 'lines', null ],
            [ 'data', 'confirm' ],
        ],
        'checkout' => [
            [ 'data', 'payment', 'note' ],
            [ 'data', 'combo_rows', null, 'note' ],
            [ 'data', 'config', 'ysEcCheckout', 'installment_options', null, 'label' ],
            [ 'data', 'config', 'ysEcCheckout', 'shopline_installment_options', null, 'label' ],
        ],
        'orders'   => [
            [ 'data', 'payment_note' ],
            [ 'data', 'tier_discount_display', 'label' ],
            [ 'data', 'preorder_display', null, 'text' ],
            [ 'data', 'preorder_display', null, 'note' ],
        ],
        'catalog'  => [
            [ 'data', null, 'price' ],
            [ 'data', null, 'preorder_note' ],
            [ 'data', null, 'tags', null, 'label' ],
            [ 'data', 'sections', null, 'title' ],
            [ 'data', 'sections', null, 'all_label' ],
            [ 'data', 'sections', null, 'options', null, 'label' ],
            [ 'data', 'orderby', null, 'label' ],
        ],
    ];

    /** HTML 片段欄位：鍵名完全相符，另含所有以 _html 結尾的鍵 */
    private const HTML_KEYS = [ 'html', 'addon_offers' ];

    /** HTML 片段欄位的鍵名結尾 */
    private const HTML_SUFFIX = '_html';

    /** 純文字欄位：鍵名完全相符 */
    private const TEXT_KEYS = [ 'message' ];

    /** 純文字欄位的鍵名結尾 */
    private const TEXT_SUFFIXES = [ '_message', '_notice', '_sentence' ];

    /** 每個元素都是一句話的清單（cart_notices），或每個值都是一句話的對照表（texts；errors＝欄位 => 錯誤說明） */
    private const TEXT_LIST_KEYS = [ 'cart_notices', 'texts', 'errors' ];

    /**
     * 句子對照表的完整路徑（從回應最外層算起的鍵）。值是物件（輸出成 JSON {}）或陣列，其中直接的字串值都是一句話，
     * 例：meta.mini_cart_preorder.lines＝{ 購物車行 key: 預購件數句 }。物件只有這些路徑會進入；
     * 其他位置出現同名的 mini_cart_preorder.lines 不算。
     */
    private const TEXT_MAP_PATHS = [ [ 'meta', 'mini_cart_preorder', 'lines' ] ];

    /** 整段不進入的子樹：金流表單欄位、資源網址 */
    private const SKIP_KEYS = [ 'form_data', 'assets' ];

    /** 走訪深度上限 */
    private const MAX_DEPTH = 12;

    /** 合併翻譯時包住每個字串的標籤與屬性 */
    private const SEGMENT_TAG  = 'ystp-rest-seg';
    private const SEGMENT_ATTR = 'data-ystp-seg';

    /** YS CART 的 gettext 網域 */
    private const GETTEXT_DOMAIN = 'ys-cart';

    /** 從這個 YS CART 版本起，REST 回應的字句改以 __() 輸出、由 Gettext 字串的譯文接手（較舊的版本維持查一般字串） */
    private const GETTEXT_MIN_CORE = '3.0.6';

    /** TranslatePress 的狀態：機器翻譯、人工核可（取不到元件常數時用） */
    private const STATUS_MACHINE = 1;
    private const STATUS_HUMAN   = 2;

    /** sprintf 佔位符（與 TranslatePress is_sprintf_compatible() 相同的寫法） */
    private const PLACEHOLDER = '/%(?:\d+\$)?[-+0 #]*(?:\'.)?\d*(?:\.\d+)?[bcdeEfFgGhHosuxX%]/';

    /**
     * @var array<string, array{exact: array<string, string>, templates: list<array{regex: string, translated: string, literal: int, args: list<int>}>, status: int}|null>
     *      語言 => 這個請求載入的 YS CART Gettext 譯文（null＝不可用）
     */
    private array $gettext = [];

    /** 正在處理的路由第一段（決定多認哪些欄位） */
    private string $group = '';

    /** 正在翻譯 YS CART 的 REST 回應 */
    private static bool $translating = false;

    /**
     * 是否正在翻譯 YS CART 的 REST 回應（這時送翻的字都是 YS CART 輸出的，不是整頁文字）
     */
    public static function is_translating(): bool {
        return self::$translating;
    }

    /**
     * 掛上濾器
     */
    public function boot(): void {
        add_filter( 'rest_pre_echo_response', [ $this, 'translate_response' ], 20, 3 );
    }

    /**
     * rest_pre_echo_response：翻譯 YS CART 商店回應中的白名單欄位
     *
     * TranslatePress 只在 current_filter() 為 rest_pre_echo_response 時翻譯 REST 內容，
     * 所以 translate_page() 必須直接在這個回呼裡呼叫，不可包在其他濾器裡。
     *
     * @param mixed $result  即將輸出的回應資料
     * @param mixed $server  WP_REST_Server
     * @param mixed $request WP_REST_Request
     * @return mixed
     */
    public function translate_response( $result, $server = null, $request = null ) {
        if ( ! is_array( $result ) || [] === $result || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
            return $result;
        }
        if ( method_exists( $request, 'get_method' ) && 'HEAD' === strtoupper( (string) $request->get_method() ) ) {
            return $result;
        }

        $route = (string) $request->get_route();
        $group = $this->route_group( $route );
        if ( null === $group || ! YSTPAddonsTP::is_available() ) {
            return $result;
        }
        $this->group = $group;

        $target = $this->target_language( $request );
        if ( null === $target ) {
            return $result;
        }

        if ( ! apply_filters( 'ys_tp_rest_translation_enabled', true, $route, $request ) ) {
            return $result;
        }

        global $TRP_LANGUAGE;
        $previous   = $TRP_LANGUAGE ?? null;
        $overridden = false;
        try {
            // 以送出的寫法去重：同一個原值在名稱欄位與文字欄位的送法可能不同
            $strings   = [];
            $options   = [];
            $labels    = [];
            $sentences = [];
            $this->walk( $result, static function ( string $value, string $kind ) use ( &$strings, &$options, &$labels, &$sentences ): string {
                if ( self::KIND_OPTION === $kind ) {
                    $options[ $value ] = true;
                } elseif ( self::KIND_LABEL === $kind ) {
                    $labels[ $value ] = true;
                } else {
                    $sent             = self::prepare( $value, $kind );
                    $strings[ $sent ] = true;
                    if ( self::KIND_SENTENCE === $kind ) {
                        $sentences[ $sent ] = true;
                    }
                }
                return $value;
            } );
            if ( [] === $strings && [] === $options && [] === $labels ) {
                return $result;
            }

            $render = YSTPAddonsTP::component( 'translation_render' );
            if ( ! is_object( $render ) || ! method_exists( $render, 'translate_page' ) ) {
                return $result;
            }

            if ( $target['override'] ) {
                $TRP_LANGUAGE = $target['language'];
                $overridden   = true;
            }

            // YS CART 3.0.6 起以 __() 輸出的字句：TranslatePress 查字串表時先用 Gettext 字串的譯文（只在這次翻譯期間掛著）
            $gettext = $this->gettext_injector( $target['language'] );
            if ( null !== $gettext ) {
                add_filter( 'trp_get_existing_translations', $gettext, 20, 4 );
            }

            self::$translating = true;
            $labels = array_map( 'strval', array_keys( $labels ) );
            $named  = [] === $labels ? [] : YSTPAddonsBuiltinTranslation::labels( $labels, $target['language'] );
            foreach ( $labels as $label ) {
                if ( ! isset( $named[ $label ] ) ) {
                    $sent               = self::prepare( $label, self::KIND_LABEL );
                    $strings[ $sent ]   = true;
                    $sentences[ $sent ] = true;
                }
            }
            $split   = $this->split_sentences( array_map( 'strval', array_keys( $sentences ) ), $target['language'] );
            $strings = array_diff_key( $strings, $split );
            foreach ( $split as [ $template, $values ] ) {
                $strings += array_fill_keys( array_filter( [ $template, ...$values ], [ YSTPAddonsBuiltinPack::class, 'has_chinese' ] ), true );
            }
            $map     = [] === $strings ? [] : $this->translate_strings( $render, array_map( 'strval', array_keys( $strings ) ) );
            $map    += array_filter( array_map( static fn( array $one ): ?string => self::fill_template( $one[0], $one[1], $map ), $split ), 'is_string' );
            $options = [] === $options ? [] : YSTPAddonsBuiltinTranslation::option_lines( array_map( 'strval', array_keys( $options ) ), $target['language'] );

            return $this->walk( $result, static function ( string $value, string $kind ) use ( $map, $options, $named ): string {
                if ( self::KIND_OPTION === $kind ) {
                    return $options[ $value ] ?? $value;
                }
                if ( self::KIND_LABEL === $kind && isset( $named[ $value ] ) ) {
                    return $named[ $value ];
                }
                $sent = self::prepare( $value, $kind );
                return isset( $map[ $sent ] ) ? self::finish( $value, $sent, $map[ $sent ], $kind ) : $value;
            } );
        } catch ( \Throwable $e ) {
            // 翻譯出錯一律回原回應，不擋購物車與結帳
            return $result;
        } finally {
            self::$translating = false;
            if ( $overridden ) {
                $TRP_LANGUAGE = $previous;
            }
            if ( isset( $gettext ) && null !== $gettext ) {
                remove_filter( 'trp_get_existing_translations', $gettext, 20 );
            }
        }
    }

    /**
     * 處理範圍內的路由第一段：ys-ecommerce-headless/v1 且第一段在允許清單；不處理時回 null
     */
    private function route_group( string $route ): ?string {
        $prefix = '/' . self::REST_NAMESPACE . '/';
        $route  = strtolower( $route );
        if ( 0 !== strpos( $route, $prefix ) ) {
            return null;
        }
        $first = explode( '/', substr( $route, strlen( $prefix ) ), 2 )[0];
        if ( '' === $first ) {
            return null;
        }

        $groups = apply_filters( 'ys_tp_rest_translation_route_groups', self::DEFAULT_ROUTE_GROUPS );
        foreach ( is_array( $groups ) ? $groups : [] as $group ) {
            if ( is_string( $group ) && strtolower( $group ) === $first ) {
                return $first;
            }
        }
        return null;
    }

    /**
     * 目標語言
     *
     * 先看 TranslatePress 依網址前綴決定的 $TRP_LANGUAGE；是預設語言、且網址本身沒有語言前綴時，
     * 再看請求帶的 trp-form-language（比照 TranslatePress：值必須與某語言的網址 slug 完全相同），
     * 且該語言已發佈、不是預設語言，才在翻譯期間暫時切換 $TRP_LANGUAGE。
     * 網址帶語言前綴（含開啟「預設語言也加子目錄」時的預設語言前綴）時以網址為準。
     *
     * @param object $request WP_REST_Request
     * @return array{language: string, override: bool}|null null＝不翻
     */
    private function target_language( object $request ): ?array {
        $settings = YSTPAddonsTP::settings();
        $default  = (string) ( $settings['default-language'] ?? '' );
        if ( '' === $default ) {
            return null;
        }

        global $TRP_LANGUAGE;
        $current = is_string( $TRP_LANGUAGE ?? null ) ? $TRP_LANGUAGE : '';
        if ( '' !== $current && $current !== $default ) {
            return [ 'language' => $current, 'override' => false ];
        }

        if ( ! method_exists( $request, 'get_param' ) ) {
            return null;
        }
        $slug = $request->get_param( self::LANGUAGE_PARAM );
        if ( ! is_string( $slug ) || '' === trim( $slug ) ) {
            return null;
        }

        // 網址本身帶語言前綴時以網址為準，不讓表單參數改語言
        if ( ! $this->url_without_language_prefix() ) {
            return null;
        }

        $slugs     = $settings['url-slugs'] ?? [];
        $published = $settings['publish-languages'] ?? [];
        if ( ! is_array( $slugs ) || ! is_array( $published ) ) {
            return null;
        }
        $code = array_search( trim( $slug ), $slugs, true );
        if ( ! is_string( $code ) || $code === $default || ! in_array( $code, $published, true ) ) {
            return null;
        }
        return [ 'language' => $code, 'override' => true ];
    }

    /**
     * 目前網址確定沒有語言前綴
     *
     * 用 TranslatePress 的 get_lang_from_url_string()：網址路徑第一段對到已發佈語言的 slug 就回該語言，否則回 null。
     * 取不到網址轉換器或判斷出錯時回 false：無法確認網址沒有前綴，就不採用表單參數。
     */
    private function url_without_language_prefix(): bool {
        $converter = YSTPAddonsTP::component( 'url_converter' );
        if ( ! is_object( $converter ) || ! method_exists( $converter, 'get_lang_from_url_string' ) ) {
            return false;
        }
        try {
            return null === $converter->get_lang_from_url_string();
        } catch ( \Throwable $e ) {
            return false;
        }
    }

    /**
     * 走訪回應，對每個白名單字串呼叫 $visit( 原字串, 種類 ) 並以回傳值取代
     *
     * 只走陣列；物件（例如輸出成 JSON {} 的 stdClass）原樣保留，只有 TEXT_MAP_PATHS 位置的 stdClass
     * 會進入（見 walk_text_object()）。NAME_PATHS 位置的字串視為名稱、TEXT_PATHS 位置的字串視為純文字，優先於依鍵名判斷。
     *
     * @param array<mixed>     $node
     * @param callable         $visit     function( string $value, string $kind ): string
     * @param int              $depth
     * @param string|null      $list_kind 清單／對照表內的直接字串一律視為這個種類
     * @param array<int|string> $path     從回應最外層到這個節點的鍵
     * @return array<mixed>
     */
    private function walk( array $node, callable $visit, int $depth = 0, ?string $list_kind = null, array $path = [] ): array {
        if ( $depth > self::MAX_DEPTH ) {
            return $node;
        }
        foreach ( $node as $key => $value ) {
            if ( is_string( $key ) && in_array( $key, self::SKIP_KEYS, true ) ) {
                continue;
            }
            if ( is_string( $value ) ) {
                $kind = self::SYSTEM_NAME === $value && self::matches_any( array_merge( $path, [ $key ] ), self::SYSTEM_NAME_PATHS )
                    ? self::KIND_TEXT
                    : $this->path_kind( $path, $key ) ?? $list_kind ?? $this->kind_of( $key );
                if ( null !== $kind && self::translatable( $value ) ) {
                    $node[ $key ] = $visit( $value, $kind );
                }
                continue;
            }
            $child_path = array_merge( $path, [ $key ] );
            $text_map   = self::is_text_map( $child_path );
            if ( is_array( $value ) ) {
                $child_kind   = ( $text_map || ( is_string( $key ) && in_array( $key, self::TEXT_LIST_KEYS, true ) ) ) ? self::KIND_TEXT : null;
                $child_kind   = self::matches_any( $child_path, self::OPTION_PATHS ) ? self::KIND_OPTION : $child_kind;
                $node[ $key ] = $this->walk( $value, $visit, $depth + 1, $child_kind, $child_path );
                continue;
            }
            if ( $text_map && is_object( $value ) && \stdClass::class === get_class( $value ) ) {
                $node[ $key ] = self::walk_text_object( $value, $visit );
            }
        }
        return $node;
    }

    /**
     * 這個路徑是否為句子對照表（與 TEXT_MAP_PATHS 其中一條完全相同，鍵的型別也要相同）
     *
     * @param array<int|string> $path 從回應最外層算起的鍵
     */
    private static function is_text_map( array $path ): bool {
        return in_array( $path, self::TEXT_MAP_PATHS, true );
    }

    /**
     * 依完整路徑決定的種類：在 NAME_PATHS（與這種路由的 GROUP_NAME_PATHS）是名稱、在 LABEL_PATHS（GROUP_LABEL_PATHS）是固定字接名稱、
     * 在 TEXT_PATHS（GROUP_TEXT_PATHS）是一句話，都不在回 null（改依鍵名判斷）
     *
     * @param array<int|string> $path 從回應最外層到父節點的鍵
     * @param int|string        $key  字串自己的鍵
     */
    private function path_kind( array $path, $key ): ?string {
        $full = array_merge( $path, [ $key ] );
        if ( self::matches_any( $full, self::NAME_PATHS ) || self::matches_any( $full, self::GROUP_NAME_PATHS[ $this->group ] ?? [] ) ) {
            return self::KIND_NAME;
        }
        if ( self::matches_any( $full, self::LABEL_PATHS ) || self::matches_any( $full, self::GROUP_LABEL_PATHS[ $this->group ] ?? [] ) ) {
            return self::KIND_LABEL;
        }
        if ( self::matches_any( $full, self::TEXT_PATHS ) || self::matches_any( $full, self::GROUP_TEXT_PATHS[ $this->group ] ?? [] ) ) {
            return self::KIND_SENTENCE;
        }
        return null;
    }

    /**
     * 路徑是否與其中一條樣式長度相同、逐段相同（null 位置任一鍵都算）
     *
     * @param array<int|string>                   $full     從回應最外層算起的鍵
     * @param array<int, array<int, string|null>> $patterns
     */
    private static function matches_any( array $full, array $patterns ): bool {
        foreach ( $patterns as $pattern ) {
            if ( count( $pattern ) !== count( $full ) ) {
                continue;
            }
            foreach ( $pattern as $i => $expected ) {
                if ( null !== $expected && $expected !== $full[ $i ] ) {
                    continue 2;
                }
            }
            return true;
        }
        return false;
    }

    /**
     * 走訪物件形式的句子對照表：直接的字串值視為純文字交給 $visit，其他值原樣保留
     *
     * 回傳複本：鍵、順序與型別（stdClass，輸出成 JSON {}）不變；原物件不被改寫，出錯時回傳的原回應仍是原文。
     *
     * @param callable $visit function( string $value, string $kind ): string
     */
    private static function walk_text_object( \stdClass $object, callable $visit ): \stdClass {
        $copy = clone $object;
        foreach ( get_object_vars( $object ) as $key => $value ) {
            if ( is_string( $value ) && self::translatable( $value ) ) {
                $copy->{(string) $key} = $visit( $value, self::KIND_TEXT );
            }
        }
        return $copy;
    }

    /**
     * 依鍵名判斷欄位種類；不在白名單回 null
     *
     * @param int|string $key
     */
    private function kind_of( $key ): ?string {
        if ( ! is_string( $key ) ) {
            return null;
        }
        if ( in_array( $key, self::HTML_KEYS, true ) || str_ends_with( $key, self::HTML_SUFFIX ) ) {
            return self::KIND_HTML;
        }
        if ( in_array( $key, self::TEXT_KEYS, true ) || in_array( $key, self::GROUP_TEXT_KEYS[ $this->group ] ?? [], true ) ) {
            return self::KIND_TEXT;
        }
        foreach ( self::TEXT_SUFFIXES as $suffix ) {
            if ( str_ends_with( $key, $suffix ) ) {
                return self::KIND_TEXT;
            }
        }
        return null;
    }

    /**
     * 值是否值得送翻譯：有文字（不是空白、純數字或符號）、不是網址、不含本類別的分段標籤
     */
    private static function translatable( string $value ): bool {
        $trimmed = trim( $value );
        if ( '' === $trimmed || 1 !== preg_match( '/\p{L}/u', $trimmed ) ) {
            return false;
        }
        if ( false !== filter_var( $trimmed, FILTER_VALIDATE_URL ) ) {
            return false;
        }
        return false === stripos( $value, self::SEGMENT_TAG );
    }

    /**
     * 沒有內建譯文的語言：帶代入值的句子拆成 [ 原句型, 代入值 ]；店家填過整句譯文的、不認得的不列
     *
     * 原句型用英文那包的原文（「【套組】%1$s × %2$d 組」）。有內建譯文的語言不拆：句型在內建譯文裡，不會收進字串表。
     * 內建譯文載入失敗時也不拆：照整句送翻，店家的譯文照常有效。
     *
     * @param list<string> $sentences 送出的寫法
     * @return array<string, array{0: string, 1: list<string>}>
     */
    private function split_sentences( array $sentences, string $language ): array {
        if ( [] === $sentences ) {
            return [];
        }
        try {
            $pack = null === YSTPAddonsBuiltinPacks::for_language( $language ) ? YSTPAddonsBuiltinPacks::for_language( 'en' ) : null;
        } catch ( \Throwable $e ) {
            $pack = null;
        }
        if ( null === $pack ) {
            return [];
        }
        $own = YSTPAddonsStoreTranslations::find( $sentences, $language );
        $out = [];
        foreach ( $sentences as $sentence ) {
            $found = isset( $own[ $sentence ] ) ? null : $pack->template( $sentence );
            if ( null !== $found ) {
                $out[ $sentence ] = $found;
            }
        }
        return $out;
    }

    /**
     * 原句型的譯文代入原本的值（值有譯文的用譯文）；原句型沒有譯文、或譯文的佔位符和原句型不同時回 null（照原文顯示）
     *
     * @param list<string>          $values 照原句型裡出現的先後
     * @param array<string, string> $map    送出的字串 => 譯文
     */
    private static function fill_template( string $template, array $values, array $map ): ?string {
        $translated = $map[ $template ] ?? $template;
        if ( $translated === $template || self::placeholders( $translated ) !== self::placeholders( $template ) ) {
            return null;
        }
        $pattern = '/%(?:(\d+)\$)?[sd]|%%/';
        $by_key  = [];
        $next    = 0;
        preg_match_all( $pattern, $template, $found, PREG_SET_ORDER );
        foreach ( $found as $m ) {
            if ( '%%' !== $m[0] ) {
                $key              = '' !== ( $m[1] ?? '' ) ? (int) $m[1] : ++$next;
                $by_key[ $key ] ??= (string) array_shift( $values );
            }
        }
        $next = 0;
        return (string) preg_replace_callback( $pattern, static function ( array $m ) use ( $by_key, $map, &$next ): string {
            if ( '%%' === $m[0] ) {
                return '%';
            }
            $value = $by_key[ '' !== ( $m[1] ?? '' ) ? (int) $m[1] : ++$next ] ?? '';
            return $map[ $value ] ?? $value;
        }, $translated );
    }

    /**
     * 翻譯一組字串，回傳 送出的字串 => 譯文
     *
     * 先合併成一份內容只翻一次；合併結果拆不回時改逐字串翻；仍失敗的字串保留原文。
     *
     * @param object   $render  TranslatePress 的 translation_render 元件
     * @param string[] $strings 已去重的送出字串（見 prepare()）
     * @return array<string, string>
     */
    private function translate_strings( object $render, array $strings ): array {
        $strings    = array_values( $strings );
        $translated = $this->translate_batch( $render, $strings );
        if ( null === $translated ) {
            $translated = [];
            foreach ( $strings as $i => $string ) {
                $one              = $this->translate_batch( $render, [ $string ] );
                $translated[ $i ] = null === $one ? $string : $one[0];
            }
        }

        $map = [];
        foreach ( $strings as $i => $string ) {
            $value          = $translated[ $i ] ?? $string;
            $map[ $string ] = ( is_string( $value ) && '' !== trim( $value ) ) ? $value : $string;
        }
        return $map;
    }

    /**
     * 把字串逐一包進分段標籤、合併後呼叫一次 translate_page()，再依標籤拆回
     *
     * @param object   $render
     * @param string[] $strings
     * @return array<int, string>|null 拆不回或出錯時回 null
     */
    private function translate_batch( object $render, array $strings ): ?array {
        $content = '';
        foreach ( $strings as $i => $string ) {
            $content .= '<' . self::SEGMENT_TAG . ' ' . self::SEGMENT_ATTR . '="' . (int) $i . '">' . $string . '</' . self::SEGMENT_TAG . '>';
        }

        try {
            $output = $render->translate_page( $content );
        } catch ( \Throwable $e ) {
            return null;
        }
        if ( ! is_string( $output ) || '' === $output ) {
            return null;
        }
        return $this->split_segments( $output, count( $strings ) );
    }

    /**
     * 依分段標籤拆回各字串；每段都要剛好出現一次，否則回 null
     *
     * @return array<int, string>|null
     */
    private function split_segments( string $output, int $count ): ?array {
        $tag     = preg_quote( self::SEGMENT_TAG, '#' );
        $pattern = '#<' . $tag . '(\s[^>]*)?>(.*?)</' . $tag . '\s*>#is';
        if ( false === preg_match_all( $pattern, $output, $matches, PREG_SET_ORDER ) || count( $matches ) !== $count ) {
            return null;
        }

        $attr     = preg_quote( self::SEGMENT_ATTR, '/' );
        $segments = [];
        foreach ( $matches as $match ) {
            if ( 1 !== preg_match( '/\s' . $attr . '\s*=\s*(["\']?)(\d+)\1/i', $match[1] ?? '', $found ) ) {
                return null;
            }
            $index = (int) $found[2];
            if ( $index >= $count || isset( $segments[ $index ] ) ) {
                return null;
            }
            $segments[ $index ] = $match[2];
        }
        ksort( $segments );
        return $segments;
    }

    /**
     * YS CART 3.0.6 起：TranslatePress 查字串表時，先用 Gettext 字串（網域 ys-cart）的譯文
     *
     * 3.0.6 把購物車／結帳 REST 回應裡的字句改成 __() 輸出；頁面上這些字由 TranslatePress 的 Gettext 字串翻譯，
     * REST 請求裡 TranslatePress 不套用 Gettext 譯文，回應仍是原文。這裡在 translate_page() 期間掛
     * trp_get_existing_translations：TranslatePress 要查的字串有 Gettext 譯文（機器翻譯或人工核可、沒有 context、
     * 不是複數形）時，換成那筆譯文並標成已翻譯，所以
     * - 回應顯示的是與頁面同一筆 Gettext 譯文；Gettext 字串優先，一般字串只在沒有 Gettext 譯文時使用
     * - 有 Gettext 譯文的字句不會再寫進一般字串表、也不會送自動翻譯
     * 有佔位符的字句（例 預購 %d 件）比照 sprintf 對回：原文的佔位符以外逐字相同才算，數值帶進譯文。
     * YS CART 3.0.5.x 的這些字句是寫死的中文，維持查一般字串（回 null，不掛濾器）。
     *
     * @return callable|null 掛在 trp_get_existing_translations 的回呼；不適用或讀不到 Gettext 譯文時回 null
     */
    private function gettext_injector( string $language ): ?callable {
        if ( ! defined( 'YS_ECOMMERCE_VERSION' ) || ! self::core_uses_gettext( constant( 'YS_ECOMMERCE_VERSION' ) ) ) {
            return null;
        }

        $gettext = $this->gettext_strings( $language );
        if ( null === $gettext || ( [] === $gettext['exact'] && [] === $gettext['templates'] ) ) {
            return null;
        }

        return function ( $dictionary, $prepared_query = '', $strings = [], $language_code = '' ) use ( $language, $gettext ) {
            if ( $language_code !== $language || ! is_array( $strings ) || false === $dictionary ) {
                return $dictionary;
            }
            $dictionary = is_array( $dictionary ) ? $dictionary : [];
            foreach ( $strings as $string ) {
                if ( ! is_string( $string ) && ! is_int( $string ) ) {
                    continue;
                }
                $translated = self::gettext_translation( $gettext, (string) $string );
                if ( null !== $translated ) {
                    $dictionary[ $string ] = (object) [
                        'original'   => (string) $string,
                        'translated' => $translated,
                        'status'     => $gettext['status'],
                    ];
                }
            }
            return $dictionary;
        };
    }

    /**
     * 這個 YS CART 版號是否已改用 __() 輸出（3.0.6 以上）
     *
     * 只取版號開頭的數字部分比對：3.0.6-rc、3.0.6-beta2 這類帶後綴的版號算 3.0.6（version_compare 會把它們排在 3.0.6 之前）。
     * 開頭不是數字、或不是字串時回 false。
     *
     * @param mixed $version YS_ECOMMERCE_VERSION
     */
    private static function core_uses_gettext( $version ): bool {
        if ( ! is_string( $version ) || 1 !== preg_match( '/^\d+(?:\.\d+)*/', trim( $version ), $m ) ) {
            return false;
        }
        return version_compare( $m[0], self::GETTEXT_MIN_CORE, '>=' );
    }

    /**
     * 讀這個語言的 YS CART Gettext 譯文（每個請求每種語言只查一次）
     *
     * @return array{exact: array<string, string>, templates: list<array{regex: string, translated: string, literal: int, args: list<int>}>, status: int}|null
     */
    private function gettext_strings( string $language ): ?array {
        if ( array_key_exists( $language, $this->gettext ) ) {
            return $this->gettext[ $language ];
        }
        $this->gettext[ $language ] = null;

        global $wpdb;
        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return null;
        }

        $query     = YSTPAddonsTP::component( 'query' );
        $table     = $query && method_exists( $query, 'get_gettext_table_name' )
            ? (string) $query->get_gettext_table_name( $language )
            : (string) $wpdb->prefix . 'trp_gettext_' . strtolower( $language );
        $originals = $query && method_exists( $query, 'get_table_name_for_gettext_original_strings' )
            ? (string) $query->get_table_name_for_gettext_original_strings()
            : (string) $wpdb->prefix . 'trp_gettext_original_strings';
        foreach ( [ $table, $originals ] as $name ) {
            // 表名只會是英數與底線（TranslatePress 語言碼無效時回的是錯誤字樣，也擋在這裡）
            if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $name ) || false !== strpos( $name, 'trp_language_code_is_invalid_error' ) || ! $this->table_exists( $name ) ) {
                return null;
            }
        }

        $machine = $query && method_exists( $query, 'get_constant_machine_translated' ) ? (int) $query->get_constant_machine_translated() : self::STATUS_MACHINE;
        $human   = $query && method_exists( $query, 'get_constant_human_reviewed' ) ? (int) $query->get_constant_human_reviewed() : self::STATUS_HUMAN;
        $rows    = $wpdb->get_results( $wpdb->prepare(
            "SELECT COALESCE( ot.original, tt.original ) AS original, tt.translated, tt.plural_form, ot.context FROM `{$table}` AS tt LEFT JOIN `{$originals}` AS ot ON tt.original_id = ot.id WHERE COALESCE( ot.domain, tt.domain ) = %s AND tt.translated <> '' AND tt.status IN ( %d, %d )",
            self::GETTEXT_DOMAIN,
            $machine,
            $human
        ) );
        if ( ! is_array( $rows ) ) {
            return null;
        }

        $exact     = [];
        $templates = [];
        foreach ( $rows as $row ) {
            $row        = (array) $row;
            $original   = $row['original'] ?? null;
            $translated = $row['translated'] ?? null;
            $context    = $row['context'] ?? null;
            if ( ! is_string( $original ) || '' === trim( $original ) || ! is_string( $translated ) || '' === trim( $translated )
                || ( null !== $context && '' !== $context && 'trp_context' !== $context )
                || 0 !== (int) ( $row['plural_form'] ?? 0 ) ) {
                continue;
            }
            $original = trim( $original );
            if ( trim( $translated ) === $original ) {
                continue;
            }
            if ( 1 === preg_match( self::PLACEHOLDER, $original ) ) {
                $template = self::gettext_template( $original, $translated );
                if ( null !== $template ) {
                    $templates[] = $template;
                }
                continue;
            }
            if ( ! isset( $exact[ $original ] ) ) {
                $exact[ $original ] = $translated;
            }
        }

        $this->gettext[ $language ] = [ 'exact' => $exact, 'templates' => $templates, 'status' => $human ];
        return $this->gettext[ $language ];
    }

    /**
     * 資料表是否存在
     */
    private function table_exists( string $table ): bool {
        global $wpdb;
        if ( ! method_exists( $wpdb, 'get_var' ) ) {
            return false;
        }
        $like  = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : $table;
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
        return is_string( $found ) && strtolower( $found ) === strtolower( $table );
    }

    /**
     * 有佔位符的 Gettext 原文轉成比對樣式；譯文的佔位符與原文不同（sprintf 會出錯）、或原文佔位符以外沒有文字時回 null
     *
     * @return array{regex: string, translated: string, literal: int, args: list<int>}|null
     */
    private static function gettext_template( string $original, string $translated ): ?array {
        if ( self::placeholders( $original ) !== self::placeholders( $translated ) ) {
            return null;
        }
        if ( false === preg_match_all( self::PLACEHOLDER, $original, $found, PREG_OFFSET_CAPTURE ) ) {
            return null;
        }

        $regex   = '';
        $literal = '';
        $args    = [];
        $next    = 1;
        $cursor  = 0;
        foreach ( $found[0] as [ $token, $offset ] ) {
            $text     = substr( $original, $cursor, $offset - $cursor );
            $regex   .= preg_quote( $text, '/' );
            $literal .= $text;
            $cursor   = $offset + strlen( $token );
            if ( '%%' === $token ) {
                $regex   .= '%';
                $literal .= '%';
                continue;
            }
            $number = preg_match( '/^%(\d+)\$/', $token, $m ) ? (int) $m[1] : $next++;
            $type   = substr( $token, -1 );
            $regex .= in_array( $type, [ 'd', 'u' ], true ) ? '(-?\d+)' : ( in_array( $type, [ 'e', 'E', 'f', 'F', 'g', 'G' ], true ) ? '(-?\d+(?:\.\d+)?)' : '(.+?)' );
            $args[] = $number;
        }
        $tail     = substr( $original, $cursor );
        $regex   .= preg_quote( $tail, '/' );
        $literal .= $tail;
        if ( 1 !== preg_match( '/\p{L}/u', $literal ) ) {
            return null;
        }
        return [ 'regex' => '/^' . $regex . '$/us', 'translated' => $translated, 'literal' => strlen( $literal ), 'args' => $args ];
    }

    /**
     * 字串裡的 sprintf 佔位符（不含 %%），排序後回傳
     *
     * @return list<string>
     */
    private static function placeholders( string $text ): array {
        preg_match_all( self::PLACEHOLDER, $text, $m );
        $list = array_values( array_filter( $m[0], static fn( $p ) => '%%' !== $p ) );
        sort( $list );
        return $list;
    }

    /**
     * TranslatePress 要查的字串對應的 Gettext 譯文；沒有回 null
     *
     * 先比完整字串（原樣、實體解回後各比一次），再比有佔位符的原文（取佔位符以外文字最長的那筆）。
     *
     * @param array{exact: array<string, string>, templates: list<array{regex: string, translated: string, literal: int, args: list<int>}>, status: int} $gettext
     */
    private static function gettext_translation( array $gettext, string $string ): ?string {
        $candidates = array_values( array_unique( [ trim( $string ), trim( html_entity_decode( $string, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ] ) );
        foreach ( $candidates as $candidate ) {
            if ( '' !== $candidate && isset( $gettext['exact'][ $candidate ] ) ) {
                return self::sanitize_translation( $gettext['exact'][ $candidate ] );
            }
        }

        $best = null;
        foreach ( $gettext['templates'] as $template ) {
            if ( null !== $best && $template['literal'] <= $best['literal'] ) {
                continue;
            }
            foreach ( $candidates as $candidate ) {
                if ( 1 !== preg_match( $template['regex'], $candidate, $m ) ) {
                    continue;
                }
                $values = [];
                foreach ( $template['args'] as $i => $number ) {
                    $value = $m[ $i + 1 ];
                    if ( isset( $values[ $number ] ) && $values[ $number ] !== $value ) {
                        continue 2;
                    }
                    $values[ $number ] = $value;
                }
                ksort( $values );
                if ( array_keys( $values ) !== range( 1, count( $values ) ) && [] !== $values ) {
                    continue;
                }
                try {
                    $formatted = vsprintf( $template['translated'], array_values( $values ) );
                } catch ( \Throwable $e ) {
                    continue;
                }
                if ( is_string( $formatted ) && '' !== trim( $formatted ) ) {
                    $best = [ 'literal' => $template['literal'], 'translated' => $formatted ];
                    break;
                }
            }
        }
        return null === $best ? null : self::sanitize_translation( $best['translated'] );
    }

    /**
     * 譯文比照 TranslatePress 處理 Gettext 譯文的方式清理（trp_sanitize_string；取不到時用 wp_kses_post）
     */
    private static function sanitize_translation( string $translated ): ?string {
        if ( function_exists( 'trp_sanitize_string' ) ) {
            $clean = trp_sanitize_string( $translated );
        } elseif ( function_exists( 'wp_kses_post' ) ) {
            $clean = wp_kses_post( $translated );
        } else {
            $clean = htmlspecialchars( $translated, ENT_QUOTES, 'UTF-8', false );
        }
        return is_string( $clean ) && '' !== trim( $clean ) ? $clean : null;
    }

    /**
     * 送去翻譯的寫法
     *
     * 名稱欄位（含固定字接名稱的）比照 YS CART 模板以 esc_html() 轉成頁面上的寫法（例：' 變 &#039;、& 變 &amp;），
     * TranslatePress 首次渲染時就是用這個寫法查字串表。其他欄位原樣送出。
     */
    private static function prepare( string $value, string $kind ): string {
        if ( ! in_array( $kind, [ self::KIND_NAME, self::KIND_LABEL ], true ) ) {
            return $value;
        }
        return function_exists( 'esc_html' ) ? (string) esc_html( $value ) : htmlspecialchars( $value, ENT_QUOTES, 'UTF-8', false );
    }

    /**
     * 依欄位種類整理譯文
     *
     * 回來的字串與送出的字串相同（沒有譯文）時回原值。
     * 純文字與名稱欄位：原值沒有 HTML 實體時，把譯文裡的實體解回（TranslatePress 存譯文時會把 & 寫成 &amp;，
     * 前端以文字顯示會直接看到 &amp;）。HTML 片段原樣使用。
     *
     * @param string $original   原值
     * @param string $sent       送去翻譯的寫法（見 prepare()）
     * @param string $translated TranslatePress 回來的字串
     */
    private static function finish( string $original, string $sent, string $translated, string $kind ): string {
        if ( $translated === $sent ) {
            return $original;
        }
        if ( self::KIND_HTML !== $kind && 1 !== preg_match( '/&(?:[a-z][a-z0-9]*|#[0-9]+|#x[0-9a-f]+);/i', $original ) ) {
            return html_entity_decode( $translated, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        }
        return $translated;
    }
}
