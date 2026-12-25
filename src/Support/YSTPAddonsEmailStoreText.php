<?php
/**
 * YS CART 英文顧客信的店家文字譯文
 *
 * YS CART 寄給顧客、而且訂單語言不是站台語言時，信裡的店家文字（商品名、付款方式名稱、運送方式名稱、
 * 商品的預計出貨說明、會員等級名稱、組合購與加價購的選項小字、贈品說明、繳費銀行名稱、取貨門市名稱等）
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
    ];

    /** 同一張訂單第一次查到時，把整張訂單的商品名與規格名稱一起查的 $context */
    private const ORDER_CONTEXTS = [ 'product_name', 'preorder_display_text' ];

    /** TranslatePress 的狀態：機器翻譯、人工核可（取不到元件常數時用） */
    private const STATUS_MACHINE = 1;
    private const STATUS_HUMAN   = 2;

    /** 一次查詢最多帶幾個原文 */
    private const CHUNK = 100;

    /** 請求內快取的筆數上限（每張字串表），超過就清掉重來 */
    private const MAX_CACHE = 500;

    /** YS CART 的訂單模型（取同一張訂單的商品名） */
    private const ORDER_MODEL = '\\YangSheep\\Ecommerce\\Models\\YSOrder';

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

            $keys = $this->lookup_keys( $text );
            $want = $keys;
            if ( in_array( $context, self::ORDER_CONTEXTS, true ) && is_numeric( $order_id ) && (int) $order_id > 0 ) {
                $want = array_merge( $want, $this->order_item_keys( $table, (int) $order_id ) );
            }
            $this->fetch( $table, $want );

            foreach ( $keys as $key ) {
                $hit = $this->cache[ $table ][ $key ] ?? false;
                if ( is_string( $hit ) ) {
                    $plain = $this->plain_text( $hit );
                    if ( '' !== $plain ) {
                        return $plain;
                    }
                }
            }
        } catch ( \Throwable $e ) {
            return $text;
        }

        return $text;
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
     * 同一張訂單的商品名與規格名稱（只在這張訂單第一次查商品名時取；取不到回空陣列）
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
        }
        return $keys;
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
