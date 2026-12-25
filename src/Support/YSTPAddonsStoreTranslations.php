<?php
/**
 * 查店家在 TranslatePress 一般字串表的譯文
 *
 * 字串表的原文是頁面上的寫法（esc_html 之後，例：Tom&#039;s），屬性是解回後的寫法，所以每個字兩種寫法都查。
 * 只用 TranslatePress 的查詢元件，比對的是「原文」欄位（有索引）；一次最多查 CHUNK 個，超過就分批。
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsStoreTranslations {

    /** 一次查詢最多帶幾個原文 */
    private const CHUNK = 1000;

    /** 超過這個長度（位元組）的字不查：不會是名稱或介面字句 */
    private const MAX_LENGTH = 1000;

    /** 正在查：這時 trp_get_existing_translations 不補內建譯文，才分得出哪些是店家的 */
    private static bool $running = false;

    public static function is_running(): bool {
        return self::$running;
    }

    /**
     * 店家的譯文：原文（兩種寫法都有）=> 譯文；沒有譯文的不列
     *
     * @param array<int, string|int> $strings
     * @param array<string, object>  $known 這次已經查過的資料列（原文 => 資料列）
     * @return array<string, string>
     */
    public static function find( array $strings, string $language, array $known = [] ): array {
        $found = [];
        $todo  = [];
        foreach ( $strings as $string ) {
            $string = trim( (string) $string );
            if ( '' === $string || strlen( $string ) > self::MAX_LENGTH ) {
                continue;
            }
            foreach ( [ $string, esc_html( $string ) ] as $spelling ) {
                if ( isset( $known[ $spelling ] ) ) {
                    $found[ $spelling ] = self::translated( $known[ $spelling ], $spelling );
                } else {
                    $todo[ $spelling ] = true;
                }
            }
        }

        $query = [] === $todo ? null : YSTPAddonsTP::component( 'query' );
        if ( is_object( $query ) && method_exists( $query, 'get_existing_translations' ) ) {
            self::$running = true;
            try {
                foreach ( array_chunk( array_map( 'strval', array_keys( $todo ) ), self::CHUNK ) as $chunk ) {
                    $rows = $query->get_existing_translations( $chunk, $language );
                    foreach ( is_array( $rows ) ? $rows : [] as $original => $row ) {
                        // 資料表比對不分大小寫：只收逐字相同的原文
                        if ( isset( $todo[ $original ] ) ) {
                            $found[ $original ] = self::translated( $row, (string) $original );
                        }
                    }
                }
            } finally {
                self::$running = false;
            }
        }
        return array_filter( $found, static fn( $translated ) => '' !== $translated );
    }

    /**
     * 資料列的譯文；沒有、空白、與原文相同時回空字串
     *
     * @param mixed $row
     */
    public static function translated( $row, string $original ): string {
        $translated = is_object( $row ) ? ( $row->translated ?? '' ) : '';
        return is_string( $translated ) && '' !== trim( $translated ) && trim( $translated ) !== trim( $original ) ? $translated : '';
    }

    /**
     * 譯文轉純文字：拿掉標籤、實體解回一般字元
     */
    public static function plain( string $translated ): string {
        return trim( html_entity_decode( wp_strip_all_tags( $translated ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
    }
}
