<?php
/**
 * YS CART 商店 REST 回應翻譯
 *
 * TranslatePress 不翻譯 REST 回應：非預設語言時 REST 網址帶語言前綴（例 /en/wp-json/），
 * TranslatePress 的頁面輸出處理遇到 REST 內容只移除標記、不翻譯，只有在 rest_pre_echo_response
 * 濾器內才翻，而它內建的路由規則不含 YS CART 的命名空間。結帳頁選物流、套優惠券、用購物金時
 * 會重新取得訂單摘要 HTML，英文頁的摘要因此又變回原文。
 *
 * 本類別在 rest_pre_echo_response 把 YS CART 購物車／結帳路由回應裡，給顧客看的 HTML 片段與訊息
 * 交給 TranslatePress 翻譯：
 * - 只處理 ys-ecommerce-headless/v1 命名空間下第一段為 cart、checkout 的路由
 * - 只翻白名單欄位（依鍵名，見 KIND_* 常數）；金額、ID、網址、nonce、代碼等其他欄位一律不碰
 * - 名稱欄位（迷你購物車重畫時顯示的商品名、規格名稱、溫層名稱，與購物車頁重畫折扣列的折扣名稱）只認從回應最外層
 *   算起的完整路徑，見 NAME_PATHS。YS CART 模板以 esc_html() 輸出這些名稱，TranslatePress 首次渲染時以頁面上的寫法
 *   查字串表；送翻前比照轉換，查到的就是首次渲染同一筆譯文。沒有譯文時回原值，一個字元都不改
 * - 迷你購物車重畫組合購列的小字（combo_note）也只認完整路徑，當純文字欄位翻，見 TEXT_PATHS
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
    private const DEFAULT_ROUTE_GROUPS = [ 'cart', 'checkout' ];

    /** 欄位種類：HTML 片段（譯文原樣使用） */
    private const KIND_HTML = 'html';

    /** 欄位種類：純文字（前端以文字顯示，譯文解回 HTML 實體） */
    private const KIND_TEXT = 'text';

    /** 欄位種類：名稱（前端以文字顯示；送翻前轉成頁面上的寫法，譯文解回 HTML 實體） */
    private const KIND_NAME = 'name';

    /**
     * 名稱欄位的完整路徑（從回應最外層算起的鍵；null＝任一鍵）
     *
     * 購物車快照（GET /cart 與購物車寫入路由的 data）裡，迷你購物車重畫用到的商品名 items.*.title、
     * 規格名稱 items.*.variant_label、溫層分頁的溫層名稱 partitions.*.title，以及購物車頁重畫折扣列時
     * 讀的折扣明細名稱 totals.breakdown.*.title（活動名、會員等級折扣、「優惠券：代碼」）。其他位置的 title、name 不算。
     */
    private const NAME_PATHS = [
        [ 'data', 'items', null, 'title' ],
        [ 'data', 'items', null, 'variant_label' ],
        [ 'data', 'partitions', null, 'title' ],
        [ 'data', 'totals', 'breakdown', null, 'title' ],
    ];

    /**
     * 只認完整路徑的純文字欄位（從回應最外層算起的鍵；null＝任一鍵）
     *
     * 迷你購物車重畫組合購列時顯示的小字 items.*.combo_note（例：套組內、連動配件）。
     * 其他位置的 combo_note 不算；同一行的 option_lines（顧客填的選項值）不翻。
     */
    private const TEXT_PATHS = [
        [ 'data', 'items', null, 'combo_note' ],
    ];

    /** HTML 片段欄位：鍵名完全相符，另含所有以 _html 結尾的鍵 */
    private const HTML_KEYS = [ 'html', 'addon_offers' ];

    /** HTML 片段欄位的鍵名結尾 */
    private const HTML_SUFFIX = '_html';

    /** 純文字欄位：鍵名完全相符 */
    private const TEXT_KEYS = [ 'message' ];

    /** 純文字欄位的鍵名結尾 */
    private const TEXT_SUFFIXES = [ '_message', '_notice', '_sentence' ];

    /** 每個元素都是一句話的清單（cart_notices），或每個值都是一句話的對照表（texts） */
    private const TEXT_LIST_KEYS = [ 'cart_notices', 'texts' ];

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

    /**
     * 掛上濾器
     */
    public function boot(): void {
        add_filter( 'rest_pre_echo_response', [ $this, 'translate_response' ], 20, 3 );
    }

    /**
     * rest_pre_echo_response：翻譯 YS CART 購物車／結帳回應中的白名單欄位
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
        if ( ! $this->route_in_scope( $route ) || ! YSTPAddonsTP::is_available() ) {
            return $result;
        }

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
            $strings = [];
            $this->walk( $result, static function ( string $value, string $kind ) use ( &$strings ): string {
                $strings[ self::prepare( $value, $kind ) ] = true;
                return $value;
            } );
            if ( [] === $strings ) {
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

            $map = $this->translate_strings( $render, array_map( 'strval', array_keys( $strings ) ) );

            return $this->walk( $result, static function ( string $value, string $kind ) use ( $map ): string {
                $sent = self::prepare( $value, $kind );
                return isset( $map[ $sent ] ) ? self::finish( $value, $sent, $map[ $sent ], $kind ) : $value;
            } );
        } catch ( \Throwable $e ) {
            // 翻譯出錯一律回原回應，不擋購物車與結帳
            return $result;
        } finally {
            if ( $overridden ) {
                $TRP_LANGUAGE = $previous;
            }
        }
    }

    /**
     * 路由是否在處理範圍：ys-ecommerce-headless/v1 且第一段在允許清單
     */
    private function route_in_scope( string $route ): bool {
        $prefix = '/' . self::REST_NAMESPACE . '/';
        $route  = strtolower( $route );
        if ( 0 !== strpos( $route, $prefix ) ) {
            return false;
        }
        $first = explode( '/', substr( $route, strlen( $prefix ) ), 2 )[0];
        if ( '' === $first ) {
            return false;
        }

        $groups = apply_filters( 'ys_tp_rest_translation_route_groups', self::DEFAULT_ROUTE_GROUPS );
        if ( ! is_array( $groups ) ) {
            return false;
        }
        foreach ( $groups as $group ) {
            if ( is_string( $group ) && strtolower( $group ) === $first ) {
                return true;
            }
        }
        return false;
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
                $kind = self::path_kind( $path, $key ) ?? $list_kind ?? self::kind_of( $key );
                if ( null !== $kind && self::translatable( $value ) ) {
                    $node[ $key ] = $visit( $value, $kind );
                }
                continue;
            }
            $child_path = array_merge( $path, [ $key ] );
            $text_map   = self::is_text_map( $child_path );
            if ( is_array( $value ) ) {
                $child_kind   = ( $text_map || ( is_string( $key ) && in_array( $key, self::TEXT_LIST_KEYS, true ) ) ) ? self::KIND_TEXT : null;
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
     * 依完整路徑決定的種類：在 NAME_PATHS 是名稱、在 TEXT_PATHS 是純文字，都不在回 null（改依鍵名判斷）
     *
     * @param array<int|string> $path 從回應最外層到父節點的鍵
     * @param int|string        $key  字串自己的鍵
     */
    private static function path_kind( array $path, $key ): ?string {
        $full = array_merge( $path, [ $key ] );
        if ( self::matches_any( $full, self::NAME_PATHS ) ) {
            return self::KIND_NAME;
        }
        if ( self::matches_any( $full, self::TEXT_PATHS ) ) {
            return self::KIND_TEXT;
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
    private static function kind_of( $key ): ?string {
        if ( ! is_string( $key ) ) {
            return null;
        }
        if ( in_array( $key, self::HTML_KEYS, true ) || str_ends_with( $key, self::HTML_SUFFIX ) ) {
            return self::KIND_HTML;
        }
        if ( in_array( $key, self::TEXT_KEYS, true ) ) {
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
     * 送去翻譯的寫法
     *
     * 名稱欄位比照 YS CART 模板以 esc_html() 轉成頁面上的寫法（例：' 變 &#039;、& 變 &amp;），
     * TranslatePress 首次渲染時就是用這個寫法查字串表。其他欄位原樣送出。
     */
    private static function prepare( string $value, string $kind ): string {
        if ( self::KIND_NAME !== $kind ) {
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
