<?php
/**
 * YS CART 英文顧客信的店家文字譯文
 *
 * YS CART 寄給顧客、而且訂單語言不是站台語言時，信裡的店家文字（商品名、付款方式名稱、運送方式名稱、
 * 商品的預計出貨說明、會員等級名稱、組合購與加價購的選項小字、贈品說明、繳費銀行名稱、取貨門市名稱、折扣列的組合與活動名稱等）
 * 會先經過 ys_ec_email_store_text 濾器（$text, $context, $locale, $order_id）。這些字在頁面上由
 * TranslatePress 的一般字串翻譯；信件不經過 TranslatePress，所以本類別到 TranslatePress
 * 字串表（站台語言 → $locale 的一般字串表）查同一筆譯文：
 * - 認 CONTEXTS 列的 $context，全部用同一套查法；download_filename（下載檔名）與清單以外的 $context 原樣回傳、不查資料庫
 * - $locale 要是 TranslatePress 設定裡的翻譯語言、而且不是預設語言；TranslatePress 不可用、字串表不存在時原樣回傳
 * - 字串表的原文是頁面上的寫法（esc_html 之後），所以先以 esc_html() 的寫法查，再查原值；原文要完全相符
 *   （資料表比對不分大小寫，查回來再逐字比一次）
 * - 只用機器翻譯或人工核可的譯文（TranslatePress 狀態 1、2），沒有譯文回原值
 * - 回傳純文字：譯文的 HTML 標籤拿掉、實體解回一般字元（輸出時的轉義由 YS CART 負責）
 * - 同一張訂單第一次查商品名或預計出貨說明時，把這張訂單所有商品名與規格名稱一起查（一次查詢）；
 *   查過的字在同一個請求內不再查
 * - 出錯時回原值，不擋寄信
 *
 * 選項列（item_option，例：原味 ×2、藍莓 ×2）字串表沒有整段的譯文時，照頁面上同一列的拆法：固定字用內建英文，
 * 名稱用字串表的譯文；有一個名稱沒有譯文就整段照原字。
 *
 * 品項表的組合標頭（例：[Bundle] 花語三件組 × 1 set）YS CART 不送濾器，寄出時（wp_mail）才把組合名稱換成同一張字串表的譯文；
 * 名稱取自訂單項目記下的組合，標頭以外的地方不動。
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.5
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsEmailStoreText {

    /** YS CART 的濾器名稱 */
    public const FILTER = 'ys_ec_email_store_text';

    /**
     * 會處理的 $context：YS CART 送來的店家文字清單去掉 download_filename，全部用同一套查法
     *
     * - product_name：商品名與規格名稱；payment_method_title、shipping_method_title：付款方式、運送方式名稱
     * - preorder_display_text：商品的預計出貨說明；tier_name：會員等級名稱
     * - item_option：組合購與加價購的選項小字；gift_note：贈品說明
     * - bank_name：繳費銀行名稱；pickup_store：取貨門市名稱
     * - discount_name：折扣列的組合與活動名稱
     *
     * download_filename（下載檔名）不翻：顧客下載時存下來的檔名是原檔名（YS CART 下載端點以原檔名送出），
     * 信裡改成譯文，顧客對不到實際拿到的檔案。另外檔名常含副檔名、版本號，字串表裡的機器翻譯會連這些一起改。
     * 所以 download_filename 跟清單以外的 $context 一樣原樣回傳、不查資料庫。
     */
    public const CONTEXTS = [
        'product_name',
        'payment_method_title',
        'shipping_method_title',
        'preorder_display_text',
        'tier_name',
        'item_option',
        'gift_note',
        'bank_name',
        'pickup_store',
        'discount_name',
    ];

    /** 同一張訂單第一次查到時，把整張訂單的商品名與規格名稱一起查的 $context */
    private const ORDER_CONTEXTS = [ 'product_name', 'preorder_display_text' ];

    /** 可以拆開翻的 $context：選項列的標籤與內容 */
    private const OPTION_CONTEXT = 'item_option';

    /** TranslatePress 的狀態：機器翻譯、人工核可（取不到元件常數時用） */
    private const STATUS_MACHINE = 1;
    private const STATUS_HUMAN   = 2;

    /** 一次查詢最多帶幾個原文 */
    private const CHUNK = 100;

    /** 請求內快取的筆數上限（每張字串表），超過就清掉重來 */
    private const MAX_CACHE = 500;

    /** YS CART 的訂單模型（取同一張訂單的商品名） */
    private const ORDER_MODEL = '\\YangSheep\\Ecommerce\\Models\\YSOrder';

    /** YS CART 英文信品項表的組合標頭：「[Bundle] 」接名稱，後面是組數、金額或結尾 */
    private const COMBO_HEAD = '~(?<=>)(\[(?:Bundle|Buy together|Linked set)\] )(%s)(?=(?: × \d+ sets?)?(?: · |</))~u';

    /** @var array<string, string> 這個請求裡英文訂單信的組合名稱 => 字串表 */
    private array $combos = [];

    /** @var array<string, array<string, string|false>> 字串表 => 原文 => 譯文（false＝沒有譯文） */
    private array $cache = [];

    /** @var array<string, bool> 字串表 => 是否存在 */
    private array $tables = [];

    /** @var array<string, bool> 「字串表|訂單 ID」 => 已一起查過這張訂單的商品名與規格名稱 */
    private array $prefetched = [];

    /**
     * 掛上濾器
     */
    public function boot(): void {
        add_filter( self::FILTER, [ $this, 'translate' ], 10, 4 );
        // 0：排在 TranslatePress 翻信（1）之前
        add_filter( 'wp_mail', [ $this, 'translate_combo_heads' ], 0 );
    }

    /**
     * ys_ec_email_store_text：回傳店家文字在 $locale 的譯文，沒有譯文時回原值
     *
     * @param mixed $text     店家文字（商品名、付款方式名稱、運送方式名稱、預計出貨說明、會員等級名稱等）
     * @param mixed $context  CONTEXTS 列的其中一種；其他（含 download_filename）原樣回傳
     * @param mixed $locale   訂單語言（WordPress locale，例 en_US）
     * @param mixed $order_id 訂單 ID
     * @return mixed
     */
    public function translate( $text, $context = '', $locale = '', $order_id = 0 ) {
        if ( ! is_string( $text ) || '' === trim( $text ) || ! in_array( $context, self::CONTEXTS, true ) || ! is_string( $locale ) ) {
            return $text;
        }

        try {
            $table = $this->dictionary_table( $locale );
            if ( null === $table ) {
                return $text;
            }

            $want = $this->lookup_keys( $text );
            if ( in_array( $context, self::ORDER_CONTEXTS, true ) && is_numeric( $order_id ) && (int) $order_id > 0 ) {
                $want = array_merge( $want, $this->order_item_keys( $table, (int) $order_id ) );
            }
            $this->fetch( $table, $want );

            return $this->found( $table, $text )
                ?? ( self::OPTION_CONTEXT === $context ? $this->option_text( $table, $text, $locale ) : null )
                ?? $text;
        } catch ( \Throwable $e ) {
            return $text;
        }
    }

    /**
     * wp_mail：英文訂單信品項表的組合標頭，名稱換成譯文（沒有譯文的照原字）
     *
     * @param mixed $args wp_mail 的參數
     * @return mixed
     */
    public function translate_combo_heads( $args ) {
        if ( [] === $this->combos || ! is_array( $args ) || ! is_string( $args['message'] ?? null ) || ! str_contains( $args['message'], '>[' ) ) {
            return $args;
        }
        try {
            $names = [];
            foreach ( $this->combos as $title => $table ) {
                $title = (string) $title;
                $this->fetch( $table, $this->lookup_keys( $title ) );
                $found = $this->found( $table, $title );
                if ( null !== $found ) {
                    $names[ self::mail_text( $title ) ] = self::mail_text( $found );
                }
            }
            if ( [] !== $names ) {
                $pattern         = implode( '|', array_map( static fn( $name ): string => preg_quote( (string) $name, '~' ), array_keys( $names ) ) );
                $args['message'] = preg_replace_callback( str_replace( '%s', $pattern, self::COMBO_HEAD ), static fn( array $m ): string => $m[1] . $names[ $m[2] ], $args['message'] ) ?? $args['message'];
            }
        } catch ( \Throwable $e ) {
            return $args;
        }
        return $args;
    }

    /**
     * 選項列的標籤或內容，照內建譯文的句型拆開翻；有一段中文沒有譯文、或這個語言沒有內建譯文時回 null
     */
    private function option_text( string $table, string $text, string $locale ): ?string {
        $pack = YSTPAddonsBuiltinPack::has_chinese( $text ) && [] !== YSTPAddonsBuiltinPacks::domains( $locale ) ? YSTPAddonsBuiltinPacks::for_language( $locale ) : null;
        if ( null === $pack ) {
            return null;
        }
        // 先走一遍收集要查的名稱，一次查完再換字
        $want = [];
        $pack->translate( $text, YSTPAddonsBuiltinPack::RESPONSE, function ( string $name ) use ( &$want ): ?string {
            array_push( $want, ...$this->lookup_keys( $name ) );
            return null;
        } );
        $this->fetch( $table, $want );
        return $pack->translate( $text, YSTPAddonsBuiltinPack::RESPONSE, fn( string $name ): ?string => $this->found( $table, $name ) );
    }

    /** YS CART 信件內文的跳脫寫法 */
    private static function mail_text( string $text ): string {
        return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
    }

    /** 已經查過的字的譯文（純文字）；沒有譯文回 null */
    private function found( string $table, string $text ): ?string {
        foreach ( $this->lookup_keys( $text ) as $key ) {
            $hit   = $this->cache[ $table ][ $key ] ?? false;
            $plain = is_string( $hit ) ? $this->plain_text( $hit ) : '';
            if ( '' !== $plain ) {
                return $plain;
            }
        }
        return null;
    }

    /**
     * $locale 的一般字串表名稱；不是 TranslatePress 的翻譯語言、是預設語言、表不存在時回 null
     */
    private function dictionary_table( string $locale ): ?string {
        if ( '' === $locale || ! YSTPAddonsTP::is_available() ) {
            return null;
        }
        $settings  = YSTPAddonsTP::settings();
        $default   = $settings['default-language'] ?? '';
        $languages = $settings['translation-languages'] ?? [];
        if ( ! is_string( $default ) || '' === $default || $locale === $default
            || ! is_array( $languages ) || ! in_array( $locale, $languages, true ) ) {
            return null;
        }

        global $wpdb;
        if ( ! is_object( $wpdb ) ) {
            return null;
        }

        $table = '';
        $query = YSTPAddonsTP::component( 'query' );
        if ( $query && method_exists( $query, 'get_table_name' ) ) {
            $table = (string) $query->get_table_name( $locale );
        } else {
            $table = (string) $wpdb->prefix . 'trp_dictionary_' . strtolower( $default ) . '_' . strtolower( $locale );
        }
        // 表名只會是英數與底線（TranslatePress 語言碼無效時回的是錯誤字樣，也擋在這裡）
        if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) || false !== strpos( $table, 'trp_language_code_is_invalid_error' ) ) {
            return null;
        }

        if ( ! isset( $this->tables[ $table ] ) ) {
            $like                   = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : $table;
            $found                  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
            $this->tables[ $table ] = is_string( $found ) && strtolower( $found ) === strtolower( $table );
        }
        return $this->tables[ $table ] ? $table : null;
    }

    /**
     * 查字串表用的原文：頁面上的寫法（esc_html）在前，原值在後
     *
     * @return list<string>
     */
    private function lookup_keys( string $text ): array {
        $raw  = trim( $text );
        $page = trim( function_exists( 'esc_html' ) ? (string) esc_html( $text ) : htmlspecialchars( $text, ENT_QUOTES, 'UTF-8', false ) );
        $keys = [];
        foreach ( [ $page, $raw ] as $key ) {
            if ( '' !== $key && ! in_array( $key, $keys, true ) ) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    /**
     * 同一張訂單的商品名、規格名稱與組合名稱（只在這張訂單第一次查商品名時取；取不到回空陣列）
     *
     * @return list<string>
     */
    private function order_item_keys( string $table, int $order_id ): array {
        $marker = $table . '|' . $order_id;
        if ( isset( $this->prefetched[ $marker ] ) ) {
            return [];
        }
        $this->prefetched[ $marker ] = true;

        $model = self::ORDER_MODEL;
        if ( ! class_exists( $model ) || ! method_exists( $model, 'get_items' ) ) {
            return [];
        }
        $items = $model::get_items( $order_id );
        if ( ! is_array( $items ) ) {
            return [];
        }

        $keys = [];
        foreach ( $items as $item ) {
            if ( ! is_object( $item ) ) {
                continue;
            }
            // YS CART 以 product_name 送來的有商品名與規格名稱（variant_label）
            foreach ( [ 'product_title', 'product_name', 'variant_label' ] as $field ) {
                $name = $item->{$field} ?? null;
                if ( is_string( $name ) && '' !== trim( $name ) ) {
                    $keys = array_merge( $keys, $this->lookup_keys( $name ) );
                }
            }
            $combo = $this->combo_title( $item );
            if ( '' !== $combo ) {
                $this->combos[ $combo ] = $table;
                $keys                   = array_merge( $keys, $this->lookup_keys( $combo ) );
            }
        }
        return $keys;
    }

    /** 訂單項目下單時記的組合名稱（meta.combo.title，meta 是 JSON 字串或陣列）；不是組合時是空字串 */
    private function combo_title( object $item ): string {
        $meta  = $item->meta ?? null;
        $meta  = is_string( $meta ) ? json_decode( $meta, true ) : $meta;
        $title = is_array( $meta ) && is_array( $meta['combo'] ?? null ) ? ( $meta['combo']['title'] ?? '' ) : '';
        return is_string( $title ) ? trim( $title ) : '';
    }

    /**
     * 把還沒查過的原文一次查完，結果放進請求內快取
     *
     * @param list<string> $keys
     */
    private function fetch( string $table, array $keys ): void {
        $cached = $this->cache[ $table ] ?? [];
        $todo   = [];
        foreach ( $keys as $key ) {
            if ( ! array_key_exists( $key, $cached ) && ! in_array( $key, $todo, true ) ) {
                $todo[] = $key;
            }
        }
        if ( [] === $todo ) {
            return;
        }
        if ( count( $cached ) + count( $todo ) > self::MAX_CACHE ) {
            // 快取清空：這次要用、原本已在快取裡的字也一起重查（不然清空後這些字查不到譯文，信裡會是原文）
            $this->cache[ $table ] = [];
            $todo                  = [];
            foreach ( $keys as $key ) {
                if ( ! in_array( $key, $todo, true ) ) {
                    $todo[] = $key;
                }
            }
        }

        global $wpdb;
        [ $machine, $human ] = $this->statuses();
        foreach ( array_chunk( $todo, self::CHUNK ) as $chunk ) {
            $placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
            $sql          = $wpdb->prepare(
                "SELECT original, translated, status FROM `{$table}` WHERE status IN ( %d, %d ) AND translated <> '' AND original IN ( {$placeholders} )",
                array_merge( [ $machine, $human ], $chunk )
            );
            $rows = $wpdb->get_results( $sql );
            if ( ! is_array( $rows ) ) {
                // 查詢失敗：這一批不記成「沒有譯文」，下次再查
                continue;
            }

            $found = [];
            foreach ( $rows as $row ) {
                $original   = is_object( $row ) ? ( $row->original ?? null ) : ( is_array( $row ) ? ( $row['original'] ?? null ) : null );
                $translated = is_object( $row ) ? ( $row->translated ?? null ) : ( is_array( $row ) ? ( $row['translated'] ?? null ) : null );
                $status     = is_object( $row ) ? ( $row->status ?? null ) : ( is_array( $row ) ? ( $row['status'] ?? null ) : null );
                if ( ! is_string( $original ) || ! is_string( $translated ) || '' === trim( $translated )
                    || ! in_array( (int) $status, [ $machine, $human ], true ) ) {
                    continue;
                }
                // 資料表比對不分大小寫：只收逐字相同的原文
                if ( in_array( $original, $chunk, true ) && ! isset( $found[ $original ] ) ) {
                    $found[ $original ] = $translated;
                }
            }
            foreach ( $chunk as $key ) {
                $this->cache[ $table ][ $key ] = $found[ $key ] ?? false;
            }
        }
    }

    /**
     * TranslatePress 的「機器翻譯」「人工核可」狀態值
     *
     * @return array{0:int,1:int}
     */
    private function statuses(): array {
        $query   = YSTPAddonsTP::component( 'query' );
        $machine = $query && method_exists( $query, 'get_constant_machine_translated' ) ? (int) $query->get_constant_machine_translated() : self::STATUS_MACHINE;
        $human   = $query && method_exists( $query, 'get_constant_human_reviewed' ) ? (int) $query->get_constant_human_reviewed() : self::STATUS_HUMAN;
        return [ $machine, $human ];
    }

    /**
     * 譯文轉純文字：拿掉 HTML 標籤、實體解回一般字元（解回後出現的標籤也拿掉；不是標籤的 < 照留）
     */
    private function plain_text( string $translated ): string {
        $text = $this->strip_tags( $translated );
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        return trim( $this->strip_tags( $text ) );
    }

    /**
     * 拿掉 HTML：script、style 連內容一起拿掉，其餘只拿掉真正的標籤形狀與註解
     *
     * - 標籤形狀：< 後面接英文字母或 /字母（屬性值可用引號包住，裡面可以有 >）、<!…>（DOCTYPE、CDATA）、<?…?>、<!--…-->
     * - 反覆拿到內容不再變化（拆開或巢狀的寫法如 <scr<script>ipt> 拿掉一層後會拼出新的標籤）
     * 不用 strip_tags()／wp_strip_all_tags()：它們把「<5cm」「<3」這類文字裡的 < 當成標籤開頭，會把後面整段截掉。
     */
    private function strip_tags( string $text ): string {
        do {
            $before = $text;
            $text   = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text );
            $text   = (string) preg_replace( '@<!--.*?-->|<![^<>]*>|<\?.*?\?>|</?[A-Za-z](?:[^<>"\']|"[^"]*"|\'[^\']*\')*>@s', '', $text );
        } while ( $text !== $before );
        return trim( $text );
    }
}
