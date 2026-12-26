<?php
/**
 * 清掉以前匯入的 YS CART 程式字串英文
 *
 * 0.18.6 以前要在英文頁顯示英文，得把譯文匯入 TranslatePress 的 Gettext 字串。但 Gettext 字串有譯文時，
 * 英文頁的請求裡 __() 直接回傳英文，結帳時寫進訂單備註的字也變成英文。0.18.6 起英文由內建譯文在顯示時補上，
 * 不需要這些匯入的譯文。
 *
 * 只認原文與譯文都和當時的匯入檔相同的（清單 languages/builtin/ys-cart-en-imported.php）；店家改過的對不上，不列也不清。
 * 清掉＝譯文清空、狀態改回未翻譯，資料列留著。外掛網域不比對：以前的匯入照原文寫，同一句在別的外掛也會寫到。
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsImportedGettextCleaner extends YSTPAddonsCleaner {

    /** 匯入檔的語言 */
    public const LANGUAGE = 'en_US';

    /** 一次讀幾列 */
    private const READ = 2000;

    /** 有譯文、會用在頁面上的列（1 機器翻譯、2 人工核可；4 是語言檔來的，不是匯入的） */
    private const TRANSLATED = " AND translated <> '' AND status IN ( 1, 2 )";

    /** @var array<string, int>|null 匯入檔的清單：md5 => 序號 */
    private static ?array $imported = null;

    public function scan( string $cursor ): array {
        global $wpdb;
        $table = $this->table();
        if ( null === $table ) {
            return [ 'items' => [], 'cursor' => '', 'percent' => 100 ];
        }
        $after    = (int) $cursor;
        $items    = [];
        $language = self::language_name( strtolower( self::LANGUAGE ) );
        $until    = microtime( true ) + static::SECONDS;
        do {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- 表名來自 SHOW TABLES 並檢查過字元，條件是本類別的固定字串。
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, original, translated FROM `{$table}` WHERE id > %d" . self::TRANSLATED . ' ORDER BY id ASC LIMIT %d', $after, self::READ ) );
            $rows = is_array( $rows ) ? $rows : [];
            foreach ( $rows as $row ) {
                $after = max( $after, (int) $row->id );
                if ( $this->is_imported( $row ) ) {
                    $items[ (string) $row->original ] = [
                        'text'         => (string) $row->original,
                        'translations' => [ [ 'language' => $language, 'text' => (string) $row->translated ] ],
                        'reason'       => __( '原文與譯文都和匯入檔相同', 'ys-translatepress-addons' ),
                        'checked'      => true,
                    ];
                }
            }
            $more = count( $rows ) === self::READ;
        } while ( $more && microtime( true ) < $until );
        return [
            'items'   => array_values( $items ),
            'cursor'  => $more ? (string) $after : '',
            'percent' => $more ? (int) min( 99, 100 * $after / max( 1, $this->last_id( $table ) ) ) : 100,
        ];
    }

    public function remove( array $texts ): int {
        global $wpdb;
        $table = $this->table();
        if ( null === $table ) {
            return 0;
        }
        $clear = [];
        $done  = [];
        foreach ( $this->rows_of( $table, $texts, 'id, original, translated', self::TRANSLATED ) as $row ) {
            if ( $this->is_imported( $row ) ) {
                $clear[]                        = [ 'id' => (int) $row->id, 'translated' => '', 'status' => self::STATUS_NONE ];
                $done[ (string) $row->original ] = true;
            }
        }
        if ( [] === $clear ) {
            return 0;
        }
        $query  = YSTPAddonsTP::component( 'query' );
        $writer = is_object( $query ) && method_exists( $query, 'get_query_component' ) ? $query->get_query_component( 'gettext_insert_update' ) : null;
        foreach ( array_chunk( $clear, self::BATCH ) as $batch ) {
            if ( is_object( $writer ) && method_exists( $writer, 'update_gettext_strings' ) ) {
                $writer->update_gettext_strings( $batch, self::LANGUAGE, [ 'id', 'translated', 'status' ] );
                continue;
            }
            foreach ( $batch as $row ) {
                $wpdb->update( $table, [ 'translated' => '', 'status' => self::STATUS_NONE ], [ 'id' => $row['id'] ], [ '%s', '%d' ], [ '%d' ] );
            }
        }
        return '' === (string) $wpdb->last_error ? count( $done ) : 0;
    }

    /**
     * 英文的程式字串表；沒有內建英文可以接手時回 null（清掉就沒有英文了）
     */
    private function table(): ?string {
        if ( ! in_array( self::LANGUAGE, YSTPAddonsBuiltinPacks::languages(), true ) ) {
            return null;
        }
        return $this->tables( 'trp_gettext_' . strtolower( self::LANGUAGE ) )[0] ?? null;
    }

    private function is_imported( object $row ): bool {
        return self::matches( (string) $row->original, (string) $row->translated );
    }

    /** 原文與譯文都和匯入檔相同 */
    public static function matches( string $original, string $translated ): bool {
        if ( null === self::$imported ) {
            $list           = include YS_TP_PLUGIN_DIR . 'languages/builtin/ys-cart-en-imported.php';
            self::$imported = array_flip( is_array( $list ) ? $list : [] );
        }
        return isset( self::$imported[ md5( $original . "\n" . $translated ) ] );
    }
}
