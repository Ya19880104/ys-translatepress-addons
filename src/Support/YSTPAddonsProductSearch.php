<?php
/**
 * 非預設語言頁用譯名搜尋 YS CART 商品
 *
 * YS CART 的商品搜尋只比對資料庫裡的商品名稱與貨號，英文頁搜尋英文商品名找不到。YS CART 3.0.6 起搜尋時會問
 * ys_ec_product_search_ids（$ids, $search, $args），外掛可以多回傳一些商品編號；這裡回傳譯名符合搜尋字的商品。
 * 上架狀態、上下架時間、隱藏分類、價格等條件仍由 YS CART 套用，隱藏的商品不會因此被找到。
 *
 * - 只處理前台（$args['visibility'] 是 frontend）、目前頁面不是預設語言時
 * - 譯名是店家在 TranslatePress 填的那一筆（頁面上顯示的商品名）
 * - 商品名稱依主鍵分批讀，最多 MAX_PRODUCTS 個；以商品名稱查字串表的「原文」欄位（有索引），不掃譯文
 * - 「商品編號 => 譯名」快取 10 分鐘，新填的譯名最慢 10 分鐘後搜尋得到
 * - 搜尋字整句出現在譯名裡、或每個字都出現在譯名裡就算符合，不分大小寫；一次最多 MAX_RESULTS 個
 * - 沒有這個濾器的 YS CART 版本、TranslatePress 停用、查詢失敗時，搜尋結果照舊
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsProductSearch {

    /** YS CART 的濾器名稱 */
    public const FILTER = 'ys_ec_product_search_ids';

    private const MAX_PRODUCTS = 5000;
    private const BATCH        = 500;
    private const MAX_RESULTS  = 500;

    /** 快取秒數 */
    private const TTL = 600;

    /** @var array<string, array<int, string>> 語言 => 商品編號 => 譯名（小寫） */
    private array $names = [];

    public function boot(): void {
        add_filter( self::FILTER, [ $this, 'find' ], 10, 3 );
    }

    /**
     * ys_ec_product_search_ids：加上譯名符合搜尋字的商品編號
     *
     * @param mixed $ids    其他外掛已經找到的商品編號
     * @param mixed $search 搜尋字
     * @param mixed $args   YS CART 這次的查詢條件
     * @return mixed
     */
    public function find( $ids, $search = '', $args = [] ) {
        if ( ! is_array( $ids ) || ! is_string( $search ) || ! is_array( $args ) || 'frontend' !== ( $args['visibility'] ?? '' ) || ! YSTPAddonsTP::is_available() ) {
            return $ids;
        }
        $phrase   = self::normalize( $search );
        $language = YSTPAddonsTP::current_language();
        if ( '' === $phrase || $language === YSTPAddonsTP::default_language() || ! in_array( $language, YSTPAddonsTP::published_language_codes(), true ) ) {
            return $ids;
        }

        try {
            $words = array_slice( array_unique( explode( ' ', $phrase ) ), 0, 10 );
            foreach ( $this->names( $language ) as $id => $name ) {
                if ( count( $ids ) >= self::MAX_RESULTS ) {
                    break;
                }
                foreach ( $words as $word ) {
                    if ( false === strpos( $name, $word ) ) {
                        continue 2;
                    }
                }
                $ids[] = $id;
            }
        } catch ( \Throwable $e ) {
            return $ids;
        }
        return $ids;
    }

    /**
     * 有譯名的商品：商品編號 => 譯名（正規化後）
     *
     * @return array<int, string>
     */
    private function names( string $language ): array {
        if ( isset( $this->names[ $language ] ) ) {
            return $this->names[ $language ];
        }
        $key    = 'ys_tp_product_names_' . strtolower( $language );
        $cached = get_transient( $key );
        if ( ! is_array( $cached ) ) {
            $cached = $this->read_names( $language );
            if ( null === $cached ) {
                return []; // 查詢失敗：這次不加，也不快取
            }
            set_transient( $key, $cached, self::TTL );
        }
        return $this->names[ $language ] = $cached;
    }

    /**
     * 讀商品名稱與譯名；查詢失敗回 null
     *
     * @return array<int, string>|null
     */
    private function read_names( string $language ): ?array {
        global $wpdb;
        if ( ! defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) || ! is_object( $wpdb ) ) {
            return null;
        }
        $table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'products';
        $names = [];
        $last  = 0;
        for ( $read = 0; $read < self::MAX_PRODUCTS; $read += self::BATCH ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名由 WordPress 前綴與常數組成。
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, title FROM `{$table}` WHERE id > %d ORDER BY id ASC LIMIT %d", $last, self::BATCH ) );
            if ( ! is_array( $rows ) || ( [] === $rows && '' !== (string) ( $wpdb->last_error ?? '' ) ) ) {
                return null;
            }
            $titles = [];
            foreach ( $rows as $row ) {
                $last  = max( $last, (int) $row->id );
                $title = trim( (string) $row->title );
                if ( '' !== $title ) {
                    $titles[ (int) $row->id ] = $title;
                }
            }
            $store = YSTPAddonsStoreTranslations::find( $titles, $language );
            foreach ( $titles as $id => $title ) {
                $found = $store[ esc_html( $title ) ] ?? $store[ $title ] ?? '';
                $name  = self::normalize( YSTPAddonsStoreTranslations::plain( $found ) );
                if ( '' !== $name ) {
                    $names[ $id ] = $name;
                }
            }
            if ( count( $rows ) < self::BATCH ) {
                break;
            }
        }
        return $names;
    }

    /**
     * 比對用的寫法：小寫、連續空白收成一個、排版用的引號與撇號換成一般寫法
     */
    private static function normalize( string $text ): string {
        $text = strtr( $text, [ '’' => "'", '‘' => "'", '“' => '"', '”' => '"' ] );
        $text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
    }
}
